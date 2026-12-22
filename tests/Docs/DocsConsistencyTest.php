<?php

namespace App\Tests\Docs;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * La documentation de formation reste fidèle au projet : fichiers présents, liens et ancres valides, versions,
 * routes et réglages chiffrés identiques au code. Seul le test des routes démarre l'application, pour lire le routeur.
 */
final class DocsConsistencyTest extends KernelTestCase
{
    private const string ROOT = __DIR__.'/../..';

    public function testRequiredDocsExist(): void
    {
        foreach (['README.md', 'docs/arborescence.md', 'docs/versions.md', 'docs/docker.md', 'docs/ci-cd.md', 'docs/sources.md', 'docs/formations/index.md'] as $file) {
            self::assertFileExists(self::ROOT.'/'.$file);
        }
    }

    public function testRelativeLinksResolve(): void
    {
        $checked = 0;
        $broken = [];
        foreach ($this->markdownFiles() as $file) {
            foreach ($this->relativeLinks($file) as $link) {
                ++$checked;
                if (null === $this->resolve($file, $link)) {
                    $broken[] = $this->fromRoot($file).' -> '.$link;
                }
            }
        }

        self::assertGreaterThan(0, $checked, 'Aucun lien relatif trouvé.');
        self::assertSame([], $broken, 'Liens relatifs cassés.');
    }

    public function testDocsHideLocalPathsAndRealAddresses(): void
    {
        $found = [];
        foreach ([...$this->markdownFiles(), self::ROOT.'/AGENTS.md'] as $file) {
            $content = (string) file_get_contents($file);
            if (str_contains($content, '/Users/')) {
                $found[] = $this->fromRoot($file).' : chemin /Users/';
            }
            // Un domaine sans point, comme dans « when@test », n'est pas une adresse.
            preg_match_all('/[\w.%+-]+@([\w-]+(?:\.[\w-]+)+)/u', $content, $matches);
            foreach (array_unique($matches[1]) as $domain) {
                if (!\in_array(strtolower($domain), ['example.com', 'example.org'], true)) {
                    $found[] = $this->fromRoot($file).' : adresse en @'.$domain;
                }
            }
        }

        self::assertSame([], $found, 'Chemin local ou adresse email réelle dans la doc.');
    }

    public function testAnchorsPointToAnExistingHeading(): void
    {
        $checked = 0;
        $broken = [];
        foreach ($this->markdownFiles() as $file) {
            foreach ($this->relativeLinks($file, withInternalAnchors: true) as $link) {
                [$path, $anchor] = explode('#', $link, 2) + [1 => ''];
                $target = '' === $path ? $file : \dirname($file).'/'.$path;
                if ('' === $anchor || !str_ends_with($target, '.md')) {
                    continue;
                }
                ++$checked;
                if (!\in_array($anchor, $this->anchors($target), true)) {
                    $broken[] = $this->fromRoot($file).' -> '.$link;
                }
            }
        }

        self::assertGreaterThan(0, $checked, 'Aucune ancre trouvée.');
        self::assertSame([], $broken, 'Ancres sans titre correspondant.');
    }

    public function testEveryConceptFileLinksToProjectCode(): void
    {
        $files = glob(self::ROOT.'/docs/formations/0*.md') ?: [];
        self::assertCount(8, $files);

        foreach ($files as $file) {
            $targets = array_map(fn (string $link): ?string => $this->resolve($file, $link), $this->relativeLinks($file));
            $codeLinks = array_filter($targets, static fn (?string $target): bool => null !== $target
                && 'README.md' !== $target
                && !str_starts_with($target, 'docs/'));

            self::assertNotEmpty($codeLinks, $this->fromRoot($file).' ne renvoie vers aucun fichier du projet.');
        }
    }

    public function testVersionsMatchLockFile(): void
    {
        $versions = $this->read('docs/versions.md');
        $composer = json_decode($this->read('composer.json'), true, flags: \JSON_THROW_ON_ERROR);
        $lock = json_decode($this->read('composer.lock'), true, flags: \JSON_THROW_ON_ERROR);

        $locked = array_column([...$lock['packages'], ...$lock['packages-dev']], 'version', 'name');
        $direct = array_keys([...$composer['require'], ...$composer['require-dev']]);
        $packages = array_filter($direct, static fn (string $name): bool => str_contains($name, '/'));
        self::assertNotEmpty($packages);

        foreach ($packages as $package) {
            self::assertArrayHasKey($package, $locked);
            self::assertVersionRow($package, $locked[$package], $versions);
        }

        // La base est épinglée par digest ; son étiquette, qui donne les versions, est écrite en commentaire au-dessus.
        $dockerfile = $this->read('Dockerfile');
        self::assertMatchesRegularExpression('/^FROM dunglas\/frankenphp@sha256:[0-9a-f]{64}$/m', $dockerfile);
        if (1 !== preg_match('/^# dunglas\/frankenphp:([\d.]+)-php([\d.]+)-/m', $dockerfile, $image)) {
            self::fail('Le Dockerfile doit écrire l\'étiquette de sa base en commentaire.');
        }
        self::assertVersionRow('FrankenPHP', $image[1], $versions);
        self::assertVersionRow('PHP', $image[2], $versions);
        self::assertVersionRow('Symfony', $composer['extra']['symfony']['require'], $versions);

        // Redis et l'image des sources factices sont épinglés par digest : versions.md recopie le début de chacun.
        if (1 !== preg_match('/^\s*image:\s*redis@sha256:([0-9a-f]{64})$/m', $this->read('compose.yaml'), $redis)) {
            self::fail('compose.yaml doit épingler Redis par digest.');
        }
        self::assertStringContainsString(substr($redis[1], 0, 12), $versions, 'versions.md doit citer le digest de Redis.');
        if (1 !== preg_match('/^\s*image:\s*php@sha256:([0-9a-f]{64})$/m', $this->read('tests/fake-sources/compose.yaml'), $fake)) {
            self::fail('fake-sources doit épingler son image PHP par digest.');
        }
        self::assertStringContainsString(substr($fake[1], 0, 12), $versions, 'versions.md doit citer le digest de l\'image de fake-sources.');
    }

    /**
     * Les deux routes de l'application et leurs méthodes : le tableau du README suit le routeur.
     */
    public function testRoutesTableMatchesTheRouter(): void
    {
        $readme = $this->read('README.md');
        $routes = self::getContainer()->get('router')->getRouteCollection();

        $checked = 0;
        foreach ($routes as $name => $route) {
            if (str_starts_with((string) $name, '_')) {
                continue;
            }
            ++$checked;
            $methods = implode(', ', array_map(static fn (string $m): string => '`'.$m.'`', $route->getMethods()));
            self::assertStringContainsString(
                sprintf('| `%s` | %s | `%s` |', $name, $methods, $route->getPath()),
                $readme,
                sprintf('Le tableau des routes du README doit contenir la route %s.', $name),
            );
        }
        self::assertGreaterThan(0, $checked);
        self::assertSame($checked, preg_match_all('/^\| `app_\w+` \|/m', $readme), 'Le README décrit une route qui n\'existe pas.');
    }

    /**
     * Les chiffres que les fiches répètent viennent de la configuration : une valeur changée sans la doc fait échouer.
     */
    public function testDocumentedFiguresMatchTheConfiguration(): void
    {
        $client = Yaml::parseFile(self::ROOT.'/config/packages/http_client.yaml')['framework']['http_client'];
        $options = $client['default_options'];
        $retry = $client['scoped_clients']['geocoding.client']['retry_failed'];
        $delays = $this->read('docs/formations/03-delais-et-nouvelles-tentatives.md');
        foreach (['timeout: '.$options['timeout'], 'max_duration: '.$options['max_duration'], 'max_retries: '.$retry['max_retries'], 'delay: '.$retry['delay']] as $text) {
            self::assertStringContainsString('`'.$text.'`', $delays, sprintf('La fiche 3 doit citer `%s`.', $text));
        }
        foreach (['open_meteo.client', 'metno.client', 'wttr.client'] as $name) {
            self::assertArrayNotHasKey('retry_failed', $client['scoped_clients'][$name], 'La fiche 3 dit que les clients météo n\'ont pas retry_failed.');
        }

        $limiter = Yaml::parseFile(self::ROOT.'/config/packages/rate_limiter.yaml')['rate_limiter']['weather'];
        $limits = $this->read('docs/formations/07-limiter-les-requetes.md');
        self::assertStringContainsString(sprintf('`limit: %d`', $limiter['limit']), $limits);
        self::assertStringContainsString(sprintf("`interval: '%s'`", $limiter['interval']), $limits);
        self::assertStringContainsString('`lock_factory: null`', $limits);
        self::assertNull($limiter['lock_factory']);

        self::assertSame(21600, \App\Weather\LastReadingStore::MAX_AGE_SECONDS, 'La documentation dit 6 h.');
        $stale = $this->read('docs/formations/06-reponse-degradee.md');
        self::assertStringContainsString("## Le relevé de plus de 6 h est refusé\n", $stale);
        self::assertStringContainsString('`MAX_AGE_SECONDS` vaut 21 600 (6 h)', $stale);
    }

    /**
     * Cherche une ligne de tableau : le nom et la version doivent être sur la même ligne.
     */
    private static function assertVersionRow(string $name, string $version, string $markdown): void
    {
        $row = sprintf('/^\|\s*`?%s`?\s*\|\s*`?%s`?\s*\|/m', preg_quote($name, '/'), preg_quote($version, '/'));

        self::assertMatchesRegularExpression($row, $markdown, sprintf('versions.md doit indiquer %s en version %s.', $name, $version));
    }

    /**
     * @return list<string>
     */
    private function markdownFiles(): array
    {
        $files = [self::ROOT.'/README.md'];
        if (!is_dir(self::ROOT.'/docs')) {
            return $files;
        }

        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT.'/docs', \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ('md' === $file->getExtension()) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

    /**
     * Renvoie les cibles des liens Markdown, sans les URL absolues. Les ancres de la page même (« #titre ») sont sur demande.
     *
     * @return list<string>
     */
    private function relativeLinks(string $file, bool $withInternalAnchors = false): array
    {
        // [^)\n \t] et non \s : après un setlocale() d'un autre test, \s reconnaît l'octet 0xA0, qui coupe un lien contenant « à ».
        preg_match_all('/\]\(([^)\n \t]*)[^)]*\)/', $this->withoutFences($file), $matches);

        $links = [];
        foreach ($matches[1] as $target) {
            if (!preg_match('#^https?://#', $target) && ($withInternalAnchors || !str_starts_with($target, '#'))) {
                $links[] = $target;
            }
        }

        return $links;
    }

    /**
     * Les ancres que GitHub donne aux titres : minuscules, accents gardés, ponctuation retirée, espaces en tirets.
     * Un titre répété reçoit « -1 », puis « -2 ».
     *
     * @return list<string>
     */
    private function anchors(string $file): array
    {
        preg_match_all('/^#{1,6} +(.+)$/m', $this->withoutFences($file), $matches);

        $anchors = [];
        $seen = [];
        foreach ($matches[1] as $heading) {
            $text = self::replace('/\[([^\]]*)\]\([^)]*\)/', '$1', trim($heading));
            $anchor = str_replace(' ', '-', self::replace('/[^\p{L}\p{M}\p{N}_ -]/u', '', mb_strtolower($text)));
            $count = $seen[$anchor] ?? 0;
            $seen[$anchor] = $count + 1;
            $anchors[] = 0 === $count ? $anchor : $anchor.'-'.$count;
        }

        return $anchors;
    }

    /**
     * preg_replace() rend null si l'expression échoue (UTF-8 invalide, par exemple) : le test doit alors échouer.
     */
    private static function replace(string $pattern, string $replacement, string $subject): string
    {
        $result = preg_replace($pattern, $replacement, $subject);
        self::assertIsString($result, sprintf('Expression %s en échec sur « %s ».', $pattern, $subject));

        return $result;
    }

    /**
     * Le texte sans les blocs de code, y compris ceux d'une liste, qui sont en retrait.
     */
    private function withoutFences(string $file): string
    {
        return is_file($file) ? self::replace('/^ *```.*?^ *```/ms', '', self::contents($file)) : '';
    }

    /**
     * Renvoie le chemin de la cible depuis la racine, ou null si elle n'existe pas dans le projet.
     */
    private function resolve(string $file, string $link): ?string
    {
        $target = strtok($link, '#');
        $path = false === $target ? false : realpath(dirname($file).'/'.$target);
        if (false === $path) {
            return null;
        }

        $root = self::root();
        if ($path !== $root && !str_starts_with($path, $root.'/')) {
            return null;
        }

        return substr($path, strlen($root) + 1);
    }

    private function fromRoot(string $file): string
    {
        return substr(realpath($file) ?: $file, strlen(self::root()) + 1);
    }

    private function read(string $file): string
    {
        return file_exists(self::ROOT.'/'.$file) ? self::contents(self::ROOT.'/'.$file) : '';
    }

    private static function contents(string $path): string
    {
        $contents = file_get_contents($path);
        self::assertIsString($contents, sprintf('Lecture impossible : %s.', $path));

        return $contents;
    }

    private static function root(): string
    {
        $root = realpath(self::ROOT);
        self::assertIsString($root, 'La racine du projet est introuvable.');

        return $root;
    }
}
