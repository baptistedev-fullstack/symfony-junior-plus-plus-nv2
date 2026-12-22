<?php

namespace App\Tests\Weather;

use App\City\City;
use App\Tests\Support\BrokenCachePool;
use App\Tests\Support\OutageHttpClient;
use App\Weather\CacheTag;
use App\Weather\LastReadingStore;
use App\Weather\Reading;
use App\Weather\Source\MetNorwaySource;
use App\Weather\Source\OpenMeteoSource;
use App\Weather\Source\WeatherSource;
use App\Weather\Source\WttrSource;
use App\Weather\SourceStatus;
use App\Weather\WeatherComparator;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Contracts\Cache\TagAwareCacheInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Toutes les sources sont rejouées par OutageHttpClient : aucun appel réseau, aucun enregistrement à refaire.
 */
final class WeatherComparatorTest extends KernelTestCase
{
    private const string OPEN_METEO = 'api.open-meteo.com';
    private const string MET_NORWAY = 'api.met.no';
    private const string WTTR = 'wttr.in';
    private const array HOSTS = [self::OPEN_METEO, self::MET_NORWAY, self::WTTR];

    private MockClock $clock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->clock = new MockClock();
    }

    protected function tearDown(): void
    {
        OutageHttpClient::forgetCuts();

        parent::tearDown();
    }

    public function testThreeSourcesAnswer(): void
    {
        $this->answerAll(5.0, 6.0, 8.0);

        $comparison = $this->comparator()->compare($this->paris());

        self::assertSame(['Open-Meteo', 'MET Norway', 'wttr.in'], array_map(static fn ($r) => $r->label, $comparison->results));
        self::assertSame([SourceStatus::Fresh, SourceStatus::Fresh, SourceStatus::Fresh], array_map(static fn ($r) => $r->status, $comparison->results));
        self::assertSame([5.0, 6.0, 8.0], array_map(static fn ($r) => $r->reading?->temperatureCelsius, $comparison->results));
        self::assertSame(3.0, $comparison->temperatureGap());
    }

    public function testAllRequestsStartBeforeAnyIsRead(): void
    {
        $log = [];
        $sources = [$this->spySource('a', $log), $this->spySource('b', $log), $this->spySource('c', $log)];
        $comparator = new WeatherComparator($sources, $this->store(), new TagAwareAdapter(new ArrayAdapter()), new class extends AbstractLogger {
            public function log($level, string|\Stringable $message, array $context = []): void
            {
            }
        });

        $comparator->compare($this->paris());

        self::assertSame(['request:a', 'request:b', 'request:c', 'parse:a', 'parse:b', 'parse:c'], $log);
    }

    public function testACutSourceShowsItsLastReading(): void
    {
        $comparator = $this->comparator();
        $this->answerAll(5.0, 6.0, 8.0);
        $first = $comparator->compare($this->paris());

        // Le cache HTTP est vidé et MET Norway tombe : seule la mémoire du dernier relevé reste.
        $this->httpCache()->clear();
        OutageHttpClient::forgetCuts();
        $this->answerAll(5.5, 6.5, 8.5);
        $this->cutHost(self::MET_NORWAY, static fn (): MockResponse => new MockResponse('', ['error' => 'Connection refused']));

        $comparison = $comparator->compare($this->paris());

        self::assertSame([SourceStatus::Fresh, SourceStatus::Stale, SourceStatus::Fresh], array_map(static fn ($r) => $r->status, $comparison->results));
        self::assertEquals($first->results[1]->reading, $comparison->results[1]->reading);
        self::assertSame(6.0, $comparison->results[1]->reading?->temperatureCelsius);
        self::assertSame(5.5, $comparison->results[0]->reading?->temperatureCelsius);
        self::assertSame(8.5, $comparison->results[2]->reading?->temperatureCelsius);
        self::assertSame(3.0, $comparison->temperatureGap(), 'Le relevé ancien ne compte pas dans l\'écart.');
    }

    public function testAStaleReadingOlderThanSixHoursIsGivenUp(): void
    {
        $comparator = $this->comparator();
        $this->answerAll(5.0, 6.0, 8.0);
        $comparator->compare($this->paris());

        $this->httpCache()->clear();
        OutageHttpClient::forgetCuts();
        $this->clock->sleep(6 * 3600 + 60);
        $this->cutAll(static fn (): MockResponse => new MockResponse('', ['http_code' => 503]));

        $comparison = $comparator->compare($this->paris());

        self::assertSame([SourceStatus::Unavailable, SourceStatus::Unavailable, SourceStatus::Unavailable], array_map(static fn ($r) => $r->status, $comparison->results));
    }

    public function testACutSourceWithoutHistoryIsUnavailable(): void
    {
        $this->answerAll(5.0, 6.0, 8.0);
        $this->cutHost(self::WTTR, static fn (): MockResponse => new MockResponse('', ['error' => 'Connection refused']));

        $comparison = $this->comparator()->compare($this->paris());

        self::assertSame([SourceStatus::Fresh, SourceStatus::Fresh, SourceStatus::Unavailable], array_map(static fn ($r) => $r->status, $comparison->results));
        self::assertNull($comparison->results[2]->reading);
        self::assertSame(1.0, $comparison->temperatureGap());
    }

    public function testAllSourcesCut(): void
    {
        $this->cutAll(static fn (): MockResponse => new MockResponse('', ['error' => 'Connection refused']));

        $comparison = $this->comparator()->compare($this->paris());

        self::assertCount(3, $comparison->results);
        foreach ($comparison->results as $result) {
            self::assertSame(SourceStatus::Unavailable, $result->status);
            self::assertNull($result->reading);
        }
        self::assertNull($comparison->temperatureGap());
    }

    public function testAnUnreadableAnswerIsNotKeptInCache(): void
    {
        $this->answerAll(5.0, 6.0, 8.0);
        $this->cutHost(self::OPEN_METEO, static fn (): MockResponse => new MockResponse('<html>Bad gateway</html>'));
        $comparator = $this->comparator();

        $first = $comparator->compare($this->paris());
        self::assertSame(SourceStatus::Unavailable, $first->results[0]->status);

        // Réparée : la page HTML n'est pas resservie par le cache HTTP.
        $this->cutHost(self::OPEN_METEO, fn (): MockResponse => new MockResponse($this->openMeteoBody(5.0), ['response_headers' => ['Cache-Control: max-age=600']]));
        $second = $comparator->compare($this->paris());

        self::assertSame(SourceStatus::Fresh, $second->results[0]->status);
    }

    /**
     * @param callable(): MockResponse $failure
     */
    #[DataProvider('failures')]
    public function testEveryKindOfFailureIsContained(callable $failure): void
    {
        $this->cutAll($failure);

        $comparison = $this->comparator()->compare($this->paris());

        foreach ($comparison->results as $result) {
            self::assertSame(SourceStatus::Unavailable, $result->status);
        }
        // Les réponses en erreur sont détruites ici : aucune exception ne doit en sortir.
        unset($comparison);
        gc_collect_cycles();
    }

    /**
     * @return iterable<string, array{callable(): MockResponse}>
     */
    public static function failures(): iterable
    {
        yield 'connexion refusée' => [static fn (): MockResponse => new MockResponse('', ['error' => 'Connection refused'])];
        yield 'délai dépassé' => [static fn (): MockResponse => new MockResponse((static function () {
            yield new TimeoutException('Idle timeout reached');
        })())];
        yield '429' => [static fn (): MockResponse => new MockResponse('Too many requests', ['http_code' => 429])];
        yield '500' => [static fn (): MockResponse => new MockResponse('Oups', ['http_code' => 500])];
        yield '404' => [static fn (): MockResponse => new MockResponse('Not found', ['http_code' => 404])];
        yield '200 illisible' => [static fn (): MockResponse => new MockResponse('<html>Maintenance</html>')];
    }

    public function testFailuresAreLogged(): void
    {
        $this->answerAll(5.0, 6.0, 8.0);
        $this->cutHost(self::MET_NORWAY, static fn (): MockResponse => new MockResponse('Oups', ['http_code' => 500]));
        $logger = $this->recordingLogger();

        $this->comparator(logger: $logger)->compare($this->paris());

        $warnings = array_values(array_filter($logger->records, static fn (array $r) => 'warning' === $r[0]));
        self::assertCount(1, $warnings);
        self::assertSame('met-norway', $warnings[0][2]['source']);
        $text = $warnings[0][1].json_encode($warnings[0][2]);
        self::assertStringNotContainsString('48.85', $text);
        self::assertStringNotContainsString('2.35', $text);
        self::assertStringNotContainsString('https://', $text);
    }

    /**
     * @param list<string> $headers
     */
    #[DataProvider('cachedErrors')]
    public function testAnErrorCarryingCacheHeadersDoesNotBlockTheRecoveredSource(string $host, int $index, array $headers): void
    {
        $this->answerAll(5.0, 6.0, 8.0);
        $this->httpCache()->clear();
        $this->cutHost($host, static fn (): MockResponse => new MockResponse('Oups', ['http_code' => 500, 'response_headers' => $headers]));
        $comparator = $this->comparator();

        $down = $comparator->compare($this->paris());
        self::assertSame(SourceStatus::Unavailable, $down->results[$index]->status);

        // La source est rétablie : sa 500 (avec « Expires » ou « max-age ») ne doit pas être resservie. Le comparateur lit avec getContent(),
        // qui lève avant d'avoir lu le corps : le cache HTTP n'a rien gardé. Ce test garde la propriété ; l'invalidation est prouvée à part.
        OutageHttpClient::forgetCuts();
        $this->answerAll(5.0, 6.0, 8.0);
        $up = $comparator->compare($this->paris());

        self::assertSame(SourceStatus::Fresh, $up->results[$index]->status);
        self::assertNotSame([], array_filter(OutageHttpClient::requests(), static fn (string $r) => str_starts_with($r, 'GET https://'.$host.'/')), 'La source rétablie a été rappelée.');
    }

    /**
     * @return iterable<string, array{string, int, list<string>}> l'hôte, la place de la source, les en-têtes de l'erreur
     */
    public static function cachedErrors(): iterable
    {
        yield 'MET Norway, Expires' => [self::MET_NORWAY, 1, ['Expires: Tue, 22 Dec 2037 12:10:00 GMT', 'Last-Modified: Tue, 22 Dec 2026 12:00:00 GMT']];
        yield 'MET Norway, max-age' => [self::MET_NORWAY, 1, ['Cache-Control: max-age=600']];
        yield 'wttr.in, max-age' => [self::WTTR, 2, ['Cache-Control: max-age=600']];
        yield 'wttr.in, Expires' => [self::WTTR, 2, ['Expires: Tue, 22 Dec 2037 12:10:00 GMT']];
    }

    /**
     * Un code d'erreur ou un 200 illisible a pu être gardé par le cache HTTP : l'étiquette de la ville saute.
     * Une panne de transport (connexion, délai) ne laisse rien en cache : rien à invalider.
     *
     * @param callable(): MockResponse $failure
     */
    #[DataProvider('answeredFailures')]
    public function testAnAnsweredFailureInvalidatesTheHttpCacheTag(callable $failure, int $invalidations): void
    {
        $this->answerAll(5.0, 6.0, 8.0);
        $this->cutHost(self::MET_NORWAY, $failure);
        $tags = new class implements TagAwareCacheInterface {
            /** @var list<string> */
            public array $invalidated = [];

            /** @param array<string, mixed>|null $metadata */
            public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed
            {
                throw new \LogicException('Non utilisé.');
            }

            public function delete(string $key): bool
            {
                throw new \LogicException('Non utilisé.');
            }

            public function invalidateTags(array|string $tags): bool
            {
                array_push($this->invalidated, ...(array) $tags);

                return true;
            }
        };

        $this->comparator(httpCache: $tags)->compare($this->paris());

        self::assertSame(array_fill(0, $invalidations, 'weather-met-norway-2988507'), $tags->invalidated);
    }

    /**
     * @return iterable<string, array{callable(): MockResponse, int}> la panne, et combien de fois l'étiquette doit sauter
     */
    public static function answeredFailures(): iterable
    {
        // La 500 est relancée une fois : son étiquette saute avant chaque tentative, soit deux fois.
        $invalidations = ['connexion refusée' => 0, 'délai dépassé' => 0, '429' => 1, '500' => 2, '404' => 1, '200 illisible' => 1];
        foreach (self::failures() as $name => [$failure]) {
            yield $name => [$failure, $invalidations[$name]];
        }
    }

    /**
     * @param callable(): MockResponse $failure
     */
    #[DataProvider('retriedFailures')]
    public function testOnlyServerAndTransportFailuresAreRetriedOnce(callable $failure, int $calls): void
    {
        $this->answerAll(5.0, 6.0, 8.0);
        $this->cutHost(self::MET_NORWAY, $failure);

        $this->comparator()->compare($this->paris());

        $metCalls = array_filter(OutageHttpClient::requests(), static fn (string $r) => str_starts_with($r, 'GET https://'.self::MET_NORWAY.'/'));
        self::assertCount($calls, $metCalls);
    }

    /**
     * @return iterable<string, array{callable(): MockResponse, int}>
     */
    public static function retriedFailures(): iterable
    {
        $expected = ['connexion refusée' => 2, 'délai dépassé' => 2, '429' => 1, '500' => 2, '404' => 1, '200 illisible' => 1];
        foreach (self::failures() as $name => [$failure]) {
            yield $name => [$failure, $expected[$name]];
        }
    }

    public function testAFastServerErrorFollowedByASuccessIsFresh(): void
    {
        $this->answerAll(5.0, 6.0, 8.0);
        $calls = 0;
        $this->cutHost(self::WTTR, function () use (&$calls): MockResponse {
            return 1 === ++$calls ? new MockResponse('Oups', ['http_code' => 500]) : new MockResponse($this->wttrBody(8.0));
        });

        $result = $this->comparator()->compare($this->paris())->results[2];

        self::assertSame(SourceStatus::Fresh, $result->status);
        self::assertSame(2, $calls);
    }

    public function testTheSecondWaveHasTheRemainingTimeAndStartsOnlyTheFailedSources(): void
    {
        $maxDurations = [];
        $sources = [];
        foreach (['a', 'b', 'c'] as $key) {
            $sources[] = $this->durationSpy($key, 'b' === $key, $maxDurations);
        }
        $comparator = new WeatherComparator($sources, $this->store(), new TagAwareAdapter(new ArrayAdapter()), $this->recordingLogger());

        $startedAt = hrtime(true);
        $comparator->compare($this->paris());
        $elapsed = (hrtime(true) - $startedAt) / 1e9;

        self::assertSame(['a' => [null], 'b' => [null, $maxDurations['b'][1] ?? null], 'c' => [null]], $maxDurations);
        self::assertIsFloat($maxDurations['b'][1]);
        // Le temps restant est 3,5 s moins le temps écoulé avant la seconde vague, au plus le temps total mesuré :
        // la borne suit la lenteur du runner au lieu de supposer une machine rapide.
        self::assertGreaterThanOrEqual(3.5 - $elapsed, $maxDurations['b'][1]);
        self::assertGreaterThan(2.0, $maxDurations['b'][1], 'Un temps restant, pas une durée nulle ou fixe de 1 s.');
        self::assertLessThanOrEqual(3.3, $maxDurations['b'][1], 'La pause de 200 ms est déduite.');
    }

    public function testALogicExceptionIsNeverSwallowed(): void
    {
        // Aucune coupure pour wttr.in : le garde-fou réseau des tests lève une LogicException.
        $this->cutHost(self::OPEN_METEO, fn (): MockResponse => new MockResponse($this->openMeteoBody(5.0)));
        $this->cutHost(self::MET_NORWAY, fn (): MockResponse => new MockResponse($this->metBody(6.0)));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Appel réseau interdit en test');

        $this->comparator()->compare($this->paris());
    }

    public function testUnreadResponsesAreCancelledWhenAnotherOneRaises(): void
    {
        $unread = (new RetryableHttpClient(new MockHttpClient(new MockResponse('Oups', ['http_code' => 500]))))->request('GET', 'https://a.test/');
        $sources = [
            $this->clientSource('a', $unread),
            $this->clientSource('b', null, new \LogicException('programmation')),
        ];
        $comparator = new WeatherComparator($sources, $this->store(), new TagAwareAdapter(new ArrayAdapter()), $this->recordingLogger());

        try {
            $comparator->compare($this->paris());
            self::fail('La LogicException doit sortir.');
        } catch (\LogicException $e) {
            self::assertSame('programmation', $e->getMessage());
        }

        // La réponse de la source « a » n'a jamais été lue : elle est annulée, et sa destruction ne lève rien.
        self::assertTrue($unread->getInfo('canceled'));
        unset($sources, $comparator, $unread);
        gc_collect_cycles();
    }

    public function testABrokenLastReadingCacheDoesNotBreakTheComparison(): void
    {
        $this->answerAll(5.0, 6.0, 8.0);
        $store = new LastReadingStore(new BrokenCachePool(), $this->clock, $this->recordingLogger());

        // Écriture ratée : les trois relevés sont tout de même frais.
        $comparison = $this->comparator(store: $store)->compare($this->paris());
        foreach ($comparison->results as $result) {
            self::assertSame(SourceStatus::Fresh, $result->status);
        }

        // Lecture ratée : la source coupée est indisponible, sans exception.
        $this->httpCache()->clear();
        $this->cutHost(self::WTTR, static fn (): MockResponse => new MockResponse('', ['error' => 'Connection refused']));
        $down = $this->comparator(store: $store)->compare($this->paris());

        self::assertSame(SourceStatus::Unavailable, $down->results[2]->status);
        self::assertSame(SourceStatus::Fresh, $down->results[0]->status);
    }

    public function testABrokenHttpCacheDoesNotBreakTheComparison(): void
    {
        $this->cutAll(static fn (): MockResponse => new MockResponse('<html>Maintenance</html>'));

        // L'invalidation de l'étiquette échoue (Redis coupé) : la panne reste une panne.
        $comparison = $this->comparator(httpCache: new BrokenCachePool())->compare($this->paris());

        foreach ($comparison->results as $result) {
            self::assertSame(SourceStatus::Unavailable, $result->status);
        }
    }

    public function testAFreshReadingJustUnderSixHoursOldIsKept(): void
    {
        $this->answerAll(5.0, 6.0, 8.0);
        $this->cutHost(self::OPEN_METEO, fn (): MockResponse => new MockResponse($this->openMeteoBody(5.0, $this->clock->now()->modify('-5 hours -59 minutes'))));

        $result = $this->comparator()->compare($this->paris())->results[0];

        self::assertSame(SourceStatus::Fresh, $result->status);
    }

    public function testAReadingOlderThanSixHoursIsRefusedAsAFailure(): void
    {
        $this->answerAll(5.0, 6.0, 8.0);
        $this->cutHost(self::OPEN_METEO, fn (): MockResponse => new MockResponse($this->openMeteoBody(5.0, $this->clock->now()->modify('-6 hours -1 minute'))));
        $logger = $this->recordingLogger();

        $result = $this->comparator(logger: $logger)->compare($this->paris())->results[0];

        self::assertSame(SourceStatus::Unavailable, $result->status);
        self::assertNull($result->reading);
        self::assertSame('warning', $logger->records[0][0]);
    }

    public function testAReadingTooOldFallsBackToTheLastValidOne(): void
    {
        $this->answerAll(5.0, 6.0, 8.0);
        $comparator = $this->comparator();
        $comparator->compare($this->paris());

        $this->httpCache()->clear();
        $this->answerAll(5.0, 6.0, 8.0);
        $this->cutHost(self::OPEN_METEO, fn (): MockResponse => new MockResponse($this->openMeteoBody(9.0, $this->clock->now()->modify('-7 hours'))));
        $result = $comparator->compare($this->paris())->results[0];

        self::assertSame(SourceStatus::Stale, $result->status);
        self::assertSame(5.0, $result->reading?->temperatureCelsius);
    }

    public function testTheConfiguredServiceKeepsTheFixedOrderOfTheSources(): void
    {
        $this->cutAll(static fn (): MockResponse => new MockResponse('', ['error' => 'Connection refused']));
        $comparator = self::getContainer()->get('test.weather_comparator');
        self::assertInstanceOf(WeatherComparator::class, $comparator);

        $labels = array_map(static fn ($r) => $r->label, $comparator->compare($this->paris())->results);

        self::assertSame(['Open-Meteo', 'MET Norway', 'wttr.in'], $labels);
    }

    public function testALogicExceptionFromACacheIsNeverSwallowed(): void
    {
        $this->answerAll(5.0, 6.0, 8.0);
        $cache = new class implements CacheItemPoolInterface {
            public function getItem(string $key): CacheItemInterface
            {
                throw new \LogicException('clé invalide');
            }

            /** @return iterable<string, CacheItemInterface> */
            public function getItems(array $keys = []): iterable
            {
                return [];
            }

            public function hasItem(string $key): bool
            {
                return false;
            }

            public function clear(): bool
            {
                return true;
            }

            public function deleteItem(string $key): bool
            {
                return true;
            }

            public function deleteItems(array $keys): bool
            {
                return true;
            }

            public function save(CacheItemInterface $item): bool
            {
                return true;
            }

            public function saveDeferred(CacheItemInterface $item): bool
            {
                return true;
            }

            public function commit(): bool
            {
                return true;
            }
        };

        $this->expectException(\LogicException::class);

        $this->comparator(store: new LastReadingStore($cache, $this->clock, $this->recordingLogger()))->compare($this->paris());
    }

    public function testTheCacheTagHasASingleSource(): void
    {
        self::assertSame('weather-wttr-2988507', CacheTag::for('wttr', $this->paris()));
    }

    // --- aides ---------------------------------------------------------------------------------------------------

    private function comparator(?LastReadingStore $store = null, ?LoggerInterface $logger = null, ?TagAwareCacheInterface $httpCache = null): WeatherComparator
    {
        $logger ??= $this->recordingLogger();

        return new WeatherComparator(
            [
                new OpenMeteoSource($this->client('test.open_meteo.client')),
                new MetNorwaySource($this->client('test.metno.client'), $this->clock),
                new WttrSource($this->client('test.wttr.client'), $this->clock),
            ],
            $store ?? $this->store(),
            $httpCache ?? $this->httpCache(),
            $logger,
        );
    }

    private function store(): LastReadingStore
    {
        $pool = self::getContainer()->get('test.weather.last');
        self::assertInstanceOf(CacheItemPoolInterface::class, $pool);

        return new LastReadingStore($pool, $this->clock, $this->recordingLogger());
    }

    private function httpCache(): TagAwareCacheInterface&CacheItemPoolInterface
    {
        $pool = self::getContainer()->get('test.weather.http');
        self::assertInstanceOf(TagAwareCacheInterface::class, $pool);
        self::assertInstanceOf(CacheItemPoolInterface::class, $pool);

        return $pool;
    }

    private function client(string $service): HttpClientInterface
    {
        $client = self::getContainer()->get($service);
        self::assertInstanceOf(HttpClientInterface::class, $client);

        return $client;
    }

    private function paris(): City
    {
        return new City(2988507, 'Paris', 'Île-de-France', 'France', 48.85341, 2.34879, 'Europe/Paris');
    }

    private function answerAll(float $openMeteo, float $metNorway, float $wttr): void
    {
        $this->cutHost(self::OPEN_METEO, fn (): MockResponse => new MockResponse($this->openMeteoBody($openMeteo)));
        $this->cutHost(self::MET_NORWAY, fn (): MockResponse => new MockResponse($this->metBody($metNorway), ['response_headers' => ['Cache-Control: max-age=600']]));
        $this->cutHost(self::WTTR, fn (): MockResponse => new MockResponse($this->wttrBody($wttr), ['response_headers' => ['Cache-Control: max-age=600']]));
    }

    /**
     * @param callable(): MockResponse $response
     */
    private function cutAll(callable $response): void
    {
        foreach (self::HOSTS as $host) {
            $this->cutHost($host, $response);
        }
    }

    /**
     * @param callable(): MockResponse $response
     */
    private function cutHost(string $host, callable $response): void
    {
        OutageHttpClient::cut($host, static fn (): MockResponse => $response());
    }

    private function openMeteoBody(float $temperature, ?\DateTimeImmutable $time = null): string
    {
        return json_encode(['current' => [
            'time' => ($time ?? $this->clock->now())->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i'),
            'temperature_2m' => $temperature,
            'relative_humidity_2m' => 50,
            'wind_speed_10m' => 10,
        ]], JSON_THROW_ON_ERROR);
    }

    private function metBody(float $temperature): string
    {
        return json_encode(['properties' => ['timeseries' => [['time' => $this->clock->now()->format('Y-m-d\TH:i:s\Z'), 'data' => ['instant' => ['details' => [
            'air_temperature' => $temperature,
            'relative_humidity' => 50,
            'wind_speed' => 3,
        ]]]]]]], JSON_THROW_ON_ERROR);
    }

    private function wttrBody(float $temperature): string
    {
        return json_encode(['current_condition' => [[
            'temp_C' => (string) $temperature,
            'humidity' => '50',
            'windspeedKmph' => '10',
            'observation_time' => $this->clock->now()->format('h:i A'),
        ]]], JSON_THROW_ON_ERROR);
    }

    /**
     * @return object{records: list<array{string, string, array<string, mixed>}>}&LoggerInterface
     */
    private function recordingLogger(): LoggerInterface
    {
        return new class extends AbstractLogger {
            /** @var list<array{string, string, array<string, mixed>}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = [(string) $level, (string) $message, $context];
            }
        };
    }

    /**
     * @param list<string> $log
     */
    private function spySource(string $key, array &$log): WeatherSource
    {
        return new class($key, $log) implements WeatherSource {
            /**
             * @param list<string> $log
             */
            public function __construct(private string $key, private array &$log)
            {
            }

            public function getKey(): string
            {
                return $this->key;
            }

            public function getLabel(): string
            {
                return strtoupper($this->key);
            }

            public function request(City $city, ?float $maxDuration = null): ResponseInterface
            {
                $this->log[] = 'request:'.$this->key;

                return (new RetryableHttpClient(new MockHttpClient(new MockResponse('{}'))))->request('GET', 'https://spy.test/');
            }

            public function parse(string $body): Reading
            {
                $this->log[] = 'parse:'.$this->key;

                return new Reading(5.0, null, null, new \DateTimeImmutable());
            }
        };
    }

    private function clientSource(string $key, ?ResponseInterface $response, ?\Throwable $failure = null): WeatherSource
    {
        return new class($key, $response, $failure) implements WeatherSource {
            public function __construct(private string $key, private ?ResponseInterface $response, private ?\Throwable $failure)
            {
            }

            public function getKey(): string
            {
                return $this->key;
            }

            public function getLabel(): string
            {
                return strtoupper($this->key);
            }

            public function request(City $city, ?float $maxDuration = null): ResponseInterface
            {
                return $this->failure ? throw $this->failure : ($this->response ?? throw new \LogicException('Pas de réponse.'));
            }

            public function parse(string $body): Reading
            {
                throw new \LogicException('Jamais atteint.');
            }
        };
    }

    /**
     * Une source dont la première réponse est une 500 (si $failsOnce), puis un relevé ; garde les « max_duration » reçus.
     *
     * @param array<string, list<float|null>> $maxDurations
     */
    private function durationSpy(string $key, bool $failsOnce, array &$maxDurations): WeatherSource
    {
        return new class($key, $failsOnce, $maxDurations) implements WeatherSource {
            private int $calls = 0;

            /**
             * @param array<string, list<float|null>> $maxDurations
             */
            public function __construct(private string $key, private bool $failsOnce, private array &$maxDurations)
            {
            }

            public function getKey(): string
            {
                return $this->key;
            }

            public function getLabel(): string
            {
                return strtoupper($this->key);
            }

            public function request(City $city, ?float $maxDuration = null): ResponseInterface
            {
                $this->maxDurations[$this->key][] = $maxDuration;
                $response = $this->failsOnce && 0 === $this->calls++ ? new MockResponse('Oups', ['http_code' => 500]) : new MockResponse('{}');

                return (new MockHttpClient($response))->request('GET', 'https://spy.test/');
            }

            public function parse(string $body): Reading
            {
                return new Reading(5.0, null, null, new \DateTimeImmutable());
            }
        };
    }
}
