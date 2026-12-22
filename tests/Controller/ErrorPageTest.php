<?php

namespace App\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Twig\Environment;

final class ErrorPageTest extends WebTestCase
{
    public function testNotFoundPageIsInFrench(): void
    {
        $client = static::createClient();

        $crawler = $client->request('GET', '/cette-page-n-existe-pas');

        $this->assertResponseStatusCodeSame(404);
        $this->assertSelectorTextSame('h1', 'Cette page n\'existe pas.');
        self::assertSame('/', $crawler->filter('main a')->attr('href'));
        // Elle garde la mise en page du site.
        $this->assertSelectorExists('link[href="/css/app.css"]');
        $this->assertSelectorExists('footer');
    }

    public function testTooManyRequestsPageIsInFrench(): void
    {
        $twig = static::getContainer()->get(Environment::class);

        $html = $twig->render('@Twig/Exception/error429.html.twig', ['status_code' => 429, 'status_text' => 'Too Many Requests']);

        self::assertStringContainsString('Trop de recherches. Réessayez dans quelques instants.', $html);
        self::assertStringContainsString('<html lang="fr">', $html);
        self::assertStringContainsString('href="/css/app.css"', $html);
    }

    public function testOtherErrorsAreInFrench(): void
    {
        $client = static::createClient();

        $crawler = $client->request('POST', '/');

        $this->assertResponseStatusCodeSame(405);
        $this->assertSelectorTextSame('h1', 'Une erreur est survenue.');
        self::assertSame('/', $crawler->filter('a')->attr('href'));
        $html = (string) $client->getResponse()->getContent();
        foreach (['Exception', 'Method Not Allowed', 'Symfony', 'vendor/', 'Stack'] as $detail) {
            self::assertStringNotContainsString($detail, $html);
        }
    }

    public function testGenericTemplateIsStandaloneAndHidesDetails(): void
    {
        $twig = static::getContainer()->get(Environment::class);

        $html = $twig->render('@Twig/Exception/error.html.twig', ['status_code' => 500, 'status_text' => 'Internal Server Error', 'exception' => new \RuntimeException('secret technique')]);

        self::assertStringContainsString('Une erreur est survenue.', $html);
        self::assertStringNotContainsString('secret technique', $html);
        self::assertStringNotContainsString('Internal Server Error', $html);
        // Autonome : ni feuille de style ni script externes, qui pourraient eux-mêmes échouer.
        self::assertStringNotContainsString('<link', $html);
        self::assertStringNotContainsString('<script', $html);
        self::assertStringContainsString('<html lang="fr">', $html);
    }
}
