<?php

namespace App\Tests\Controller;

use App\Tests\Support\FakeWorld;
use App\Tests\Support\OutageHttpClient;
use App\Tests\Support\WeatherWebTestCase;

final class SearchPageTest extends WeatherWebTestCase
{
    use FakeWorld;

    public function testTheEmptyFormMakesNoRequest(): void
    {
        $client = static::createClient();

        $client->request('GET', '/');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextSame('h1', 'Comparer la météo d\'une ville');
        $this->assertSelectorExists('form input[name="ville"]');
        $this->assertSelectorExists('label[for="ville"]');
        self::assertSame([], OutageHttpClient::requests());
    }

    public function testHomonymsAreDistinguished(): void
    {
        $this->geocodingSearchReturns([
            self::cityRow(2980291, 'Saint-Denis', 'Île-de-France', 'France', 'Europe/Paris'),
            self::cityRow(935264, 'Saint-Denis', 'Réunion', null, 'Indian/Reunion'),
            self::cityRow(4781708, 'Saint-Denis', 'Virginie', 'États-Unis', 'America/New_York'),
        ]);
        $client = static::createClient();

        $crawler = $client->request('GET', '/', ['ville' => 'Saint-Denis']);

        $this->assertResponseIsSuccessful();
        $items = $crawler->filter('ul.cities li a');
        self::assertCount(3, $items);
        self::assertSame(['/ville/2980291', '/ville/935264', '/ville/4781708'], $items->each(static fn ($a): ?string => $a->attr('href')));
        // Le pays est absent pour La Réunion : la région seule, sans virgule orpheline.
        self::assertSame(['Île-de-France, France', 'Réunion', 'Virginie, États-Unis'], $items->each(static fn ($a): string => $a->filter('.place')->text()));
    }

    public function testNoResult(): void
    {
        $this->geocodingSearchReturns([]);
        $client = static::createClient();

        $client->request('GET', '/', ['ville' => 'xqzzyx']);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextSame('.notice', 'Aucune ville trouvée pour « xqzzyx ».');
    }

    public function testNameIsEscaped(): void
    {
        $this->geocodingSearchReturns([]);
        $client = static::createClient();

        $client->request('GET', '/', ['ville' => '<script>alert(1)</script>']);

        $html = (string) $client->getResponse()->getContent();
        self::assertStringNotContainsString('<script>alert', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function testNameGivenAsAnArrayIsNot500(): void
    {
        $client = static::createClient();

        $client->request('GET', '/?ville[]=x');

        $this->assertResponseStatusCodeSame(400);
        self::assertSame([], OutageHttpClient::requests());
    }

    public function testGeocodingOutageIsAMessage(): void
    {
        $this->geocodingIsDown();
        $client = static::createClient();

        $client->request('GET', '/', ['ville' => 'Paris']);

        $this->assertResponseStatusCodeSame(503);
        $this->assertSelectorTextSame('.notice', 'La recherche de ville est momentanément indisponible.');
        $this->assertSelectorExists('form input[name="ville"]');
    }

    public function testPagesLoadNothingFromOutside(): void
    {
        $this->geocodingSearchReturns([self::cityRow(2988507, 'Paris', 'Île-de-France', 'France', 'Europe/Paris')]);
        $client = static::createClient();

        $crawler = $client->request('GET', '/', ['ville' => 'Paris']);

        self::assertCount(0, $crawler->filter('script'));
        self::assertCount(0, $crawler->filter('img, iframe, link[href^="http"], link[href^="//"], style'));
        self::assertSame(['/css/app.css'], $crawler->filter('link[rel="stylesheet"]')->each(static fn ($l): ?string => $l->attr('href')));
        self::assertSame('fr', $crawler->filter('html')->attr('lang'));
    }
}
