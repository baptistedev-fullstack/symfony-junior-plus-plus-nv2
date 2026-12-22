<?php

namespace App\Tests\Controller;

use App\City\City;
use App\Tests\Support\FakeWorld;
use App\Tests\Support\OutageHttpClient;
use App\Tests\Support\WeatherWebTestCase;
use App\Weather\LastReadingStore;
use App\Weather\Reading;
use Symfony\Component\HttpClient\Response\MockResponse;

final class CityPageTest extends WeatherWebTestCase
{
    use FakeWorld;

    public function testComparisonIsShown(): void
    {
        $this->geocodingGetReturns(self::cityRow(2988507, 'Paris', 'Île-de-France', 'France', 'Europe/Paris'));
        $this->sourcesAnswer(self::recentMinute(), 5.0, 6.0, 8.0);
        $client = static::createClient();

        $crawler = $client->request('GET', '/ville/2988507');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextSame('h1', 'Paris');
        $this->assertSelectorTextSame('.place', 'Île-de-France, France');
        self::assertSame(['Open-Meteo', 'MET Norway', 'wttr.in'], $crawler->filter('.source h2')->each(static fn ($h): string => $h->text()));
        self::assertSame(['5,0 °C', '6,0 °C', '8,0 °C'], $crawler->filter('.temperature')->each(static fn ($t): string => $t->text()));
        $this->assertSelectorTextContains('.gap', '3,0 °C');
        self::assertSame(['5,0 °C', '50 %', '10 km/h'], $crawler->filter('.source')->eq(0)->filter('dd')->each(static fn ($d): string => $d->text()));

        // Les attributions, avec leurs liens, sont sur la page.
        $footer = $crawler->filter('footer');
        self::assertStringContainsString('CC BY 4.0', $footer->text());
        self::assertStringContainsString('NLOD 2.0', $footer->text());
        $links = $footer->filter('a')->each(static fn ($a): ?string => $a->attr('href'));
        foreach (['https://open-meteo.com/', 'https://www.met.no/en', 'https://wttr.in/'] as $href) {
            self::assertContains($href, $links);
        }
    }

    public function testLocalTimeOfTheCity(): void
    {
        $this->geocodingGetReturns(self::cityRow(935264, 'Saint-Denis', 'Réunion', null, 'Indian/Reunion'));
        $at = self::recentMinute();
        $this->sourcesAnswer($at, 25.0, 25.0, 25.0);
        $client = static::createClient();

        $crawler = $client->request('GET', '/ville/935264');

        // La Réunion est à UTC+4, sans heure d'été : calcul à la main, indépendant du fuseau du gabarit.
        $local = sprintf('%d h %s', ((int) $at->format('G') + 4) % 24, $at->format('i'));
        self::assertSame(
            array_fill(0, 3, 'Relevé de '.$local.' (heure locale)'),
            $crawler->filter('.status')->each(static fn ($s): string => preg_replace('/\s+/', ' ', trim($s->text())) ?? ''),
        );
        // La page ne montre pas le pays absent : région seule.
        $this->assertSelectorTextSame('.place', 'Réunion');
    }

    public function testCityNameAndRegionFromTheGeocodingAreEscaped(): void
    {
        $this->geocodingGetReturns(self::cityRow(7, '<b>"Ville"</b>', '<i>"Région"</i>', 'Pays&Co', 'Europe/Paris'));
        $this->sourcesAnswer(self::recentMinute(), 5.0, 6.0, 8.0);
        $client = static::createClient();

        $client->request('GET', '/ville/7');

        $html = (string) $client->getResponse()->getContent();
        self::assertStringNotContainsString('<b>', $html);
        self::assertStringNotContainsString('<i>', $html);
        self::assertStringContainsString('<title>Météo à &lt;b&gt;&quot;Ville&quot;&lt;/b&gt; - Météo comparée</title>', $html);
        self::assertStringContainsString('&lt;i&gt;&quot;Région&quot;&lt;/i&gt;, Pays&amp;Co', $html);
    }

    public function testMissingHumidityAndWindAreSaid(): void
    {
        $this->geocodingGetReturns(self::cityRow(2988507, 'Paris', 'Île-de-France', 'France', 'Europe/Paris'));
        $this->sourcesAnswer(self::recentMinute(), 5.0, 6.0, 8.0, null, null);
        $client = static::createClient();

        $crawler = $client->request('GET', '/ville/2988507');

        $this->assertResponseIsSuccessful();
        $first = $crawler->filter('.source')->eq(0);
        self::assertSame(['5,0 °C', 'non communiqué', 'non communiqué'], $first->filter('dd')->each(static fn ($d): string => $d->text()));
    }

    public function testPageAnswersWithASourceCut(): void
    {
        $city = new City(2988507, 'Paris', 'Île-de-France', 'France', 48.85, 2.35, 'Europe/Paris');
        $this->geocodingGetReturns(self::cityRow(2988507, 'Paris', 'Île-de-France', 'France', 'Europe/Paris'));
        $this->sourcesAnswer(self::recentMinute(), 5.0, 6.0, 8.0);
        $this->sourceIsDown(self::MET_NORWAY);
        $client = static::createClient();
        $client->disableReboot();
        $earlier = new \DateTimeImmutable('-90 minutes', new \DateTimeZone('UTC'));
        $earlier = $earlier->setTime((int) $earlier->format('G'), (int) $earlier->format('i'));
        static::getContainer()->get(LastReadingStore::class)->save('met-norway', $city, new Reading(7.0, 40, 12.0, $earlier));

        $crawler = $client->request('GET', '/ville/2988507');

        $this->assertResponseIsSuccessful();
        $met = $crawler->filter('.source')->eq(1);
        $paris = $earlier->setTimezone(new \DateTimeZone('Europe/Paris'))->format('G \h i');
        self::assertSame('Source injoignable, dernier relevé de '.$paris.' (heure locale)', preg_replace('/\s+/', ' ', trim($met->filter('.status')->text())));
        self::assertSame('7,0 °C', $met->filter('.temperature')->text());
        // Le relevé ancien ne compte pas dans l'écart : 5 et 8.
        $this->assertSelectorTextContains('.gap', '3,0 °C');
    }

    public function testPageAnswersWithEverySourceCut(): void
    {
        $this->geocodingGetReturns(self::cityRow(2988507, 'Paris', 'Île-de-France', 'France', 'Europe/Paris'));
        foreach ([self::OPEN_METEO, self::MET_NORWAY, self::WTTR] as $host) {
            $this->sourceIsDown($host);
        }
        $client = static::createClient();

        $crawler = $client->request('GET', '/ville/2988507');

        $this->assertResponseStatusCodeSame(200);
        $this->assertSelectorTextSame('.notice', 'Aucune source ne répond pour le moment. Réessayez dans quelques minutes.');
        self::assertSame(['Indisponible', 'Indisponible', 'Indisponible'], $crawler->filter('.status')->each(static fn ($s): string => $s->text()));
    }

    public function testUnknownCityIs404(): void
    {
        $this->geocodingKnowsNoCity();
        $client = static::createClient();

        $client->request('GET', '/ville/1');

        $this->assertResponseStatusCodeSame(404);
        $this->assertSelectorTextSame('h1', 'Cette page n\'existe pas.');
    }

    public function testAPlaceWithoutTimezoneIs404NotA503(): void
    {
        OutageHttpClient::cut('geocoding-api.open-meteo.com', static fn (): MockResponse => new MockResponse(
            '{"id":6255148,"name":"Europe","latitude":48.69,"longitude":9.14}',
        ));
        $client = static::createClient();

        $client->request('GET', '/ville/6255148');

        $this->assertResponseStatusCodeSame(404);
    }

    public function testImpossibleIdentifiersAre404WithoutAnyRequest(): void
    {
        $client = static::createClient();

        foreach (['/ville/2147483648', '/ville/0', '/ville/99999999999', '/ville/abc'] as $url) {
            $client->request('GET', $url);
            $this->assertResponseStatusCodeSame(404, $url);
        }
        self::assertSame([], OutageHttpClient::requests());
    }

    public function testTheLargestIdentifierIsLookedUp(): void
    {
        $this->geocodingKnowsNoCity();
        $client = static::createClient();

        $client->request('GET', '/ville/2147483647');

        $this->assertResponseStatusCodeSame(404);
        self::assertCount(1, OutageHttpClient::requests());
    }

    public function testGeocodingOutageOnACityIs503NotA500(): void
    {
        $this->geocodingIsDown();
        $client = static::createClient();

        $client->request('GET', '/ville/2988507');

        $this->assertResponseStatusCodeSame(503);
        $this->assertSelectorTextContains('.notice', 'La recherche de ville est momentanément indisponible.');
    }
}
