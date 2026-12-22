<?php

namespace App\Tests\Weather\Source;

use App\City\City;
use App\Tests\Support\OutageHttpClient;
use App\Weather\Source\WeatherSource;
use App\Weather\UnreadableResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Yaml\Yaml;
use Symfony\Contracts\Cache\TagAwareCacheInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Ce que toute source doit garantir. Chaque source ajoute ses propres cas.
 */
abstract class WeatherSourceTestCase extends KernelTestCase
{
    private const string USER_AGENT = 'symfony-junior-plus-plus-nv2/1.0 (+https://github.com/baptistedev-fullstack/symfony-junior-plus-plus-nv2)';

    protected function tearDown(): void
    {
        OutageHttpClient::forgetCuts();

        parent::tearDown();
    }

    /**
     * Les corps refusés par toutes les sources ; chaque source ajoute les siens (température null ou texte…).
     *
     * @return iterable<string, array{string}>
     */
    abstract public static function unreadableBodies(): iterable;

    abstract protected function source(?ClockInterface $clock = null): WeatherSource;

    /** L'hôte de la source, pour la couper dans un test. */
    abstract protected function host(): string;

    /** L'URL attendue pour Paris, coordonnées arrondies à 2 décimales. */
    abstract protected function parisUrl(): string;

    /** Un corps valide, pour les tests qui ne regardent pas son contenu. */
    abstract protected function validBody(): string;

    /** Un corps valide avec ces valeurs brutes ; le vent est écrit dans l'unité de la source (MET Norway : m/s). */
    abstract protected function bodyWithValues(mixed $temperature, mixed $humidity, mixed $wind): string;

    /** Le vent $kmh, écrit comme la source l'écrirait (MET Norway : en m/s, wttr.in : en chaîne). */
    abstract protected function windInput(float $kmh): mixed;

    protected function bodyWithTemperature(mixed $temperature): string
    {
        return $this->bodyWithValues($temperature, 50, $this->windInput(10.0));
    }

    public function testCoordinatesAreRounded(): void
    {
        $this->cut(new MockResponse($this->validBody()));

        // 48.85341 → 48.85 ; 2.34879 → 2.35
        $this->source()->request($this->paris())->getContent();

        self::assertSame(['GET '.$this->parisUrl()], OutageHttpClient::requests());
    }

    public function testUserAgentIdentifiesTheProject(): void
    {
        // Les options par défaut s'appliquent au transport réel, sous les décorateurs de test : on vérifie donc la
        // configuration, puis l'en-tête réellement envoyé lors de l'enregistrement.
        $config = Yaml::parseFile(dirname(__DIR__, 3).'/config/packages/http_client.yaml');
        self::assertSame(self::USER_AGENT, $config['framework']['http_client']['default_options']['headers']['User-Agent']);

        $harFile = __DIR__.'/'.(new \ReflectionClass($this))->getShortName().'/testParsesARealResponse.har';
        $har = json_decode((string) file_get_contents($harFile), true, 512, JSON_THROW_ON_ERROR);
        $sent = [];
        foreach ($har['log']['entries'][0]['request']['headers'] as $header) {
            $sent[strtolower($header['name'])] = $header['value'];
        }
        self::assertSame(self::USER_AGENT, $sent['user-agent']);
    }

    #[DataProvider('unreadableBodies')]
    public function testUnreadableBodyIsRefused(string $body): void
    {
        $this->expectException(UnreadableResponse::class);

        $this->source()->parse($body);
    }

    public function testTemperatureMustBeANumber(): void
    {
        foreach ([null, 'texte', '', [], true] as $temperature) {
            try {
                $this->source()->parse($this->bodyWithTemperature($temperature));
                self::fail('Une température illisible doit être refusée : '.json_encode($temperature));
            } catch (UnreadableResponse) {
            }
        }
    }

    public function testTemperatureBoundsAreInclusive(): void
    {
        self::assertSame(-90.0, $this->source()->parse($this->bodyWithTemperature(-90))->temperatureCelsius);
        self::assertSame(60.0, $this->source()->parse($this->bodyWithTemperature(60))->temperatureCelsius);

        foreach ([-90.1, 60.1, 1e30, -1e30] as $temperature) {
            try {
                $this->source()->parse($this->bodyWithTemperature($temperature));
                self::fail('Une température invraisemblable doit être refusée : '.$temperature);
            } catch (UnreadableResponse) {
            }
        }
    }

    #[DataProvider('humidities')]
    public function testHumidityOutsideZeroToHundredIsNull(mixed $humidity, ?int $expected): void
    {
        $reading = $this->source()->parse($this->bodyWithValues(5, $humidity, $this->windInput(10.0)));

        self::assertSame(5.0, $reading->temperatureCelsius, 'Le relevé est gardé.');
        self::assertSame($expected, $reading->humidityPercent);
    }

    /**
     * @return iterable<string, array{mixed, ?int}>
     */
    public static function humidities(): iterable
    {
        yield '0' => [0, 0];
        yield '100' => [100, 100];
        yield '57,6 arrondi' => [57.6, 58];
        yield '150' => [150, null];
        yield '100,4' => [100.4, null];
        yield '-1' => [-1, null];
        yield '1e30' => [1e30, null];
        yield '-1e30' => [-1e30, null];
    }

    #[DataProvider('winds')]
    public function testWindOutsideZeroTo500KmhIsNull(float $kmh, ?float $expected): void
    {
        $reading = $this->source()->parse($this->bodyWithValues(5, 50, $this->windInput($kmh)));

        self::assertSame(5.0, $reading->temperatureCelsius, 'Le relevé est gardé.');
        self::assertSame($expected, $reading->windKmh);
    }

    /**
     * @return iterable<string, array{float, ?float}>
     */
    public static function winds(): iterable
    {
        yield '0' => [0.0, 0.0];
        yield '500' => [500.0, 500.0];
        yield '500,1' => [500.1, null];
        yield '-1' => [-1.0, null];
        yield '1e30' => [1e30, null];
    }

    public function testResponseCarriesTheCityTag(): void
    {
        // Une source qui ne dit rien sur le cache (cas de MET Norway, wttr.in en rejeu) : on lui en impose un.
        $calls = 0;
        OutageHttpClient::cut($this->host(), function () use (&$calls): MockResponse {
            ++$calls;

            return new MockResponse($this->validBody(), ['response_headers' => ['Cache-Control: max-age=600']]);
        });

        $source = $this->source();
        $source->request($this->paris())->getContent();
        $source->request($this->paris())->getContent();
        self::assertSame(1, $calls, 'La seconde lecture doit venir du cache.');

        // Une autre ville a son étiquette : l'invalider ne touche pas Paris.
        $this->pool()->invalidateTags([sprintf('weather-%s-1', $source->getKey())]);
        $source->request($this->paris())->getContent();
        self::assertSame(1, $calls);

        $this->pool()->invalidateTags([sprintf('weather-%s-%d', $source->getKey(), $this->paris()->id)]);
        $source->request($this->paris())->getContent();
        self::assertSame(2, $calls, 'Après l\'invalidation par l\'étiquette de la ville, la source est rappelée.');
    }

    protected function paris(): City
    {
        return new City(2988507, 'Paris', 'Île-de-France', 'France', 48.85341, 2.34879, 'Europe/Paris');
    }

    protected function cut(MockResponse $response): void
    {
        OutageHttpClient::cut($this->host(), static fn (): MockResponse => $response);
    }

    protected function client(string $service): HttpClientInterface
    {
        $client = self::getContainer()->get($service);
        self::assertInstanceOf(HttpClientInterface::class, $client);

        return $client;
    }

    protected function pool(): TagAwareCacheInterface
    {
        $pool = self::getContainer()->get('test.weather.http');
        self::assertInstanceOf(TagAwareCacheInterface::class, $pool);

        return $pool;
    }
}
