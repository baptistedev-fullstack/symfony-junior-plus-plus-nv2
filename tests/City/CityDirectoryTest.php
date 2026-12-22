<?php

namespace App\Tests\City;

use App\City\City;
use App\City\CityDirectory;
use App\City\CityDirectoryUnavailable;
use App\Tests\Support\OutageHttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bridge\PhpUnit\Attribute\UseRecord;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class CityDirectoryTest extends KernelTestCase
{
    protected function tearDown(): void
    {
        OutageHttpClient::forgetCuts();

        parent::tearDown();
    }

    #[UseRecord]
    public function testSearchReturnsHomonyms(): void
    {
        $cities = $this->directory()->search('Saint-Denis');

        self::assertGreaterThan(1, count($cities));

        $reunion = array_values(array_filter($cities, static fn (City $city): bool => 935264 === $city->id));
        self::assertCount(1, $reunion);
        self::assertSame('Indian/Reunion', $reunion[0]->timezone);
        self::assertSame('Réunion', $reunion[0]->region);
        // Open-Meteo ne donne pas de pays pour La Réunion : country_code vaut RE, mais `country` est absent.
        self::assertNull($reunion[0]->country);
    }

    #[UseRecord]
    public function testUnknownNameGivesAnEmptyList(): void
    {
        self::assertSame([], $this->directory()->search('xqzzyx'));
    }

    public function testShortNameMakesNoRequest(): void
    {
        // Sans #[UseRecord] : le garde-fou refuserait le moindre appel.
        self::assertSame([], $this->directory()->search('a'));
        self::assertSame([], $this->directory()->search('  '));
        self::assertSame([], $this->directory()->search(' b '));
        self::assertSame([], OutageHttpClient::requests());
    }

    #[UseRecord]
    public function testSameCityWrittenDifferentlyIsFetchedOnce(): void
    {
        $first = $this->directory()->search('Lyon');
        $second = $this->directory()->search('  LYON ');

        self::assertNotSame([], $first);
        self::assertEquals($first, $second);
        self::assertSame(
            ['GET https://geocoding-api.open-meteo.com/v1/search?name=lyon&count=5&language=fr'],
            OutageHttpClient::requests(),
        );
    }

    public function testSpacesAreNormalizedInTheNameAndTheCacheKey(): void
    {
        OutageHttpClient::cut('geocoding-api.open-meteo.com', static fn (): MockResponse => new MockResponse('{}'));

        $this->directory()->search("Saint\u{a0}\u{a0} Denis");
        $this->directory()->search("\u{a0}SAINT DENIS \u{2009}");

        self::assertSame(
            ['GET https://geocoding-api.open-meteo.com/v1/search?name=saint%20denis&count=5&language=fr'],
            OutageHttpClient::requests(),
        );
    }

    /**
     * @param array<mixed> $response
     */
    #[DataProvider('unusableSearchResponses')]
    public function testUnusableSearchResponseIsAnOutageAndIsNotCached(array $response): void
    {
        OutageHttpClient::cut('geocoding-api.open-meteo.com', static fn (): MockResponse => new MockResponse(...$response));

        $this->assertSearchFails();
        $requestsAfterFirstAttempt = count(OutageHttpClient::requests());

        $this->assertSearchFails();
        $requestsAfterSecondAttempt = count(OutageHttpClient::requests());

        // Rien n'est gardé : la seconde tentative appelle encore la source (une 500 est de plus retentée une fois).
        self::assertGreaterThan($requestsAfterFirstAttempt, $requestsAfterSecondAttempt);
    }

    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function unusableSearchResponses(): iterable
    {
        yield 'erreur 500' => [['{"error":true}', ['http_code' => 500]]];
        yield '200 illisible (page HTML)' => [['<html>Bad gateway</html>']];
        yield 'results n\'est pas une liste' => [['{"results":"oups"}']];
        yield 'ligne sans identifiant' => [['{"results":[{"name":"Lyon","latitude":45.7,"longitude":4.8,"timezone":"Europe/Paris"}]}']];
    }

    /**
     * La vraie API n'envoie pas de fuseau pour certains pays et continents (« Europe », « Canada »).
     *
     * @return iterable<string, array{string}>
     */
    public static function placesWithoutUsableTimezone(): iterable
    {
        yield 'fuseau absent' => [''];
        yield 'fuseau vide' => [',"timezone":""'];
        yield 'fuseau inconnu de PHP' => [',"timezone":"Mars/Phobos"'];
        yield 'fuseau qui n\'est pas du texte' => [',"timezone":42'];
        yield 'fuseau avec un octet nul' => [',"timezone":"Europe\u0000Paris"'];
    }

    #[DataProvider('placesWithoutUsableTimezone')]
    public function testSearchIgnoresAPlaceWithoutUsableTimezoneAndKeepsTheOthers(string $timezone): void
    {
        OutageHttpClient::cut('geocoding-api.open-meteo.com', static fn (): MockResponse => new MockResponse(
            '{"results":[{"id":6255148,"name":"Europe","latitude":48.69,"longitude":9.14'.$timezone.'},'
            .'{"id":2996944,"name":"Lyon","latitude":45.75,"longitude":4.85,"timezone":"Europe/Paris"}]}',
        ));

        $cities = $this->directory()->search('Europe');

        self::assertSame([2996944], array_map(static fn (City $c): int => $c->id, $cities));
    }

    #[DataProvider('placesWithoutUsableTimezone')]
    public function testGetGivesNullForAPlaceWithoutUsableTimezone(string $timezone): void
    {
        OutageHttpClient::cut('geocoding-api.open-meteo.com', static fn (): MockResponse => new MockResponse(
            '{"id":6255148,"name":"Europe","latitude":48.69,"longitude":9.14'.$timezone.'}',
        ));

        self::assertNull($this->directory()->get(6255148));
    }

    public function testAnotherBadRequestIsAnOutageNotAnUnknownId(): void
    {
        OutageHttpClient::cut('geocoding-api.open-meteo.com', static fn (): MockResponse => new MockResponse(
            '{"error":true,"reason":"Parameter id is invalid."}',
            ['http_code' => 400],
        ));

        for ($i = 0; $i < 2; ++$i) {
            try {
                $this->directory()->get(42);
                self::fail('Un 400 d\'une autre cause doit lever CityDirectoryUnavailable.');
            } catch (CityDirectoryUnavailable) {
            }
        }

        // Jamais mis en cache : les deux appels sont partis.
        self::assertSame(
            array_fill(0, 2, 'GET https://geocoding-api.open-meteo.com/v1/get?id=42&language=fr'),
            OutageHttpClient::requests(),
        );
    }

    #[UseRecord('CityDirectoryTest/testGetReturnsACity.har')]
    public function testStreamServesAReplayedAndACutResponseInParallel(): void
    {
        OutageHttpClient::cut('api.open-meteo.com', static fn (): MockResponse => new MockResponse('coupée', ['http_code' => 503]));

        $transport = self::getContainer()->get('test.http_transport');
        self::assertInstanceOf(HttpClientInterface::class, $transport);

        $replayed = $transport->request('GET', 'https://geocoding-api.open-meteo.com/v1/get?id=2996944&language=fr');
        $cut = $transport->request('GET', 'https://api.open-meteo.com/v1/forecast');

        // Lit le statut avant de streamer : une 503 lèverait sinon à la lecture d'un morceau.
        self::assertSame(200, $replayed->getStatusCode());
        self::assertSame(503, $cut->getStatusCode());

        $bodies = ['replayed' => '', 'cut' => ''];
        $finished = [];
        foreach ($transport->stream([$replayed, $cut]) as $response => $chunk) {
            $key = $response === $replayed ? 'replayed' : 'cut';
            $bodies[$key] .= $chunk->getContent();
            if ($chunk->isLast()) {
                $finished[] = $key;
            }
        }

        self::assertSame('coupée', $bodies['cut']);
        self::assertStringContainsString('"name":"Lyon"', $bodies['replayed']);
        sort($finished);
        self::assertSame(['cut', 'replayed'], $finished);
    }

    #[UseRecord]
    public function testGetReturnsACity(): void
    {
        $city = $this->directory()->get(2996944);

        self::assertInstanceOf(City::class, $city);
        self::assertSame(2996944, $city->id);
        self::assertSame('Lyon', $city->name);
        self::assertSame('Europe/Paris', $city->timezone);
    }

    #[UseRecord]
    public function testUnknownIdReturnsNull(): void
    {
        self::assertNull($this->directory()->get(1));
    }

    #[UseRecord('CityDirectoryTest/testSameCityWrittenDifferentlyIsFetchedOnce.har')]
    public function testOutageThrowsAndIsNotCached(): void
    {
        OutageHttpClient::cut('geocoding-api.open-meteo.com', static fn (): MockResponse => new MockResponse('', ['error' => 'panne']));

        try {
            $this->directory()->search('Lyon');
            self::fail('Le géocodage coupé doit lever CityDirectoryUnavailable.');
        } catch (CityDirectoryUnavailable) {
        }

        OutageHttpClient::forgetCuts();

        self::assertNotSame([], $this->directory()->search('Lyon'));
    }

    private function assertSearchFails(): void
    {
        try {
            $this->directory()->search('Lyon');
        } catch (CityDirectoryUnavailable) {
            return;
        }

        self::fail('Une réponse inutilisable doit lever CityDirectoryUnavailable.');
    }

    private function directory(): CityDirectory
    {
        $directory = self::getContainer()->get('test.city_directory');
        self::assertInstanceOf(CityDirectory::class, $directory);

        return $directory;
    }
}
