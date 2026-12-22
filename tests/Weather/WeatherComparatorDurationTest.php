<?php

namespace App\Tests\Weather;

use App\City\City;
use App\Tests\Support\FakeSourceServers;
use App\Weather\Comparison;
use App\Weather\SourceStatus;
use App\Weather\WeatherComparator;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * La durée de compare() et le nombre d'appels, sur de vrais serveurs locaux (php -S) et le vrai client HTTP : aucun appel internet.
 */
final class WeatherComparatorDurationTest extends KernelTestCase
{
    private const float LIMIT_SECONDS = 4.0;
    private const array SOURCES = ['open-meteo', 'met-norway', 'wttr'];

    private FakeSourceServers $servers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->servers = new FakeSourceServers();
    }

    protected function tearDown(): void
    {
        $this->servers->stop();

        parent::tearDown();
    }

    /**
     * Les trois sources en difficulté : jamais plus de 4 s, et le nombre d'appels attendu par source.
     */
    #[DataProvider('hardCases')]
    public function testEveryFailureAnswersInUnderFourSeconds(string $mode, int $calls): void
    {
        $this->servers->start(array_fill_keys(self::SOURCES, $mode));
        $cpuBefore = $this->cpuSeconds();

        [$comparison, $seconds] = $this->compare();

        self::assertLessThan(self::LIMIT_SECONDS, $seconds, sprintf('compare() a pris %.2f s.', $seconds));
        self::assertLessThan(0.5, $this->cpuSeconds() - $cpuBefore, 'L\'attente ne doit pas occuper le processeur.');
        foreach ($comparison->results as $result) {
            self::assertSame(SourceStatus::Unavailable, $result->status);
        }
        foreach (self::SOURCES as $source) {
            self::assertSame($calls, $this->servers->requestCount($source), $source);
        }
    }

    /**
     * @return iterable<string, array{string, int}> le comportement des serveurs, et le nombre d'appels reçus par chacun
     */
    public static function hardCases(): iterable
    {
        yield 'trois sources muettes : un appel, la durée de la panne dépasse déjà 1,5 s' => ['silent', 1];
        yield '500 après 1,8 s : pas de seconde vague' => ['slow500', 1];
        yield '500 rapide puis muettes : une seule nouvelle tentative' => ['fast500-then-silent', 2];
        yield '429 avec Retry-After: 8 : jamais relancée' => ['retry-after', 1];
        yield 'goutte-à-goutte : un octet toutes les 100 ms, sans fin' => ['drip', 1];
    }

    /**
     * Une seule source touchée, à des rangs différents : les deux autres restent fraîches.
     *
     * @param array{open-meteo: string, met-norway: string, wttr: string} $modes
     * @param list<SourceStatus>                                          $expected
     */
    #[DataProvider('oneSlowSource')]
    public function testASourceThatAnsweredInTimeStaysFresh(array $modes, array $expected): void
    {
        $this->servers->start($modes);

        [$comparison, $seconds] = $this->compare();

        self::assertLessThan(self::LIMIT_SECONDS, $seconds, sprintf('compare() a pris %.2f s.', $seconds));
        self::assertSame($expected, array_map(static fn ($r) => $r->status, $comparison->results));
        self::assertSame(['Open-Meteo', 'MET Norway', 'wttr.in'], array_map(static fn ($r) => $r->label, $comparison->results), 'L\'ordre est fixe.');
    }

    /**
     * @return iterable<string, array{array{open-meteo: string, met-norway: string, wttr: string}, list<SourceStatus>}>
     */
    public static function oneSlowSource(): iterable
    {
        $fresh = SourceStatus::Fresh;
        $down = SourceStatus::Unavailable;

        yield 'la première est muette' => [['open-meteo' => 'silent', 'met-norway' => 'ok', 'wttr' => 'ok'], [$down, $fresh, $fresh]];
        yield 'la deuxième est au goutte-à-goutte' => [['open-meteo' => 'ok', 'met-norway' => 'drip', 'wttr' => 'ok'], [$fresh, $down, $fresh]];
        yield 'la dernière est en 500 lent' => [['open-meteo' => 'ok', 'met-norway' => 'ok', 'wttr' => 'slow500'], [$fresh, $fresh, $down]];
    }

    public function testAFastServerErrorThenASuccessIsFreshAfterExactlyTwoCalls(): void
    {
        $this->servers->start(array_fill_keys(self::SOURCES, 'fast500-then-ok'));

        [$comparison, $seconds] = $this->compare();

        self::assertLessThan(self::LIMIT_SECONDS, $seconds);
        foreach ($comparison->results as $result) {
            self::assertSame(SourceStatus::Fresh, $result->status);
        }
        foreach (self::SOURCES as $source) {
            self::assertSame(2, $this->servers->requestCount($source), $source);
        }
    }

    public function testABigBodyWithPausesIsStillCached(): void
    {
        // Plus de 40 Ko en blocs avec des pauses de 100 ms, et 30 min de cache : le second compare() ne rappelle personne.
        $this->servers->start(array_fill_keys(self::SOURCES, 'big-chunks'));

        $this->compare();
        [$comparison] = $this->compare();

        foreach ($comparison->results as $result) {
            self::assertSame(SourceStatus::Fresh, $result->status);
        }
        foreach (self::SOURCES as $source) {
            self::assertSame(1, $this->servers->requestCount($source), $source);
        }
    }

    /**
     * @return array{Comparison, float}
     */
    private function compare(): array
    {
        $comparator = self::getContainer()->get('test.weather_comparator');
        self::assertInstanceOf(WeatherComparator::class, $comparator);

        $start = hrtime(true);
        $comparison = $comparator->compare(new City(2988507, 'Paris', 'Île-de-France', 'France', 48.85341, 2.34879, 'Europe/Paris'));

        return [$comparison, (hrtime(true) - $start) / 1e9];
    }

    private function cpuSeconds(): float
    {
        $usage = getrusage();
        self::assertIsArray($usage);

        return $usage['ru_utime.tv_sec'] + $usage['ru_utime.tv_usec'] / 1e6 + $usage['ru_stime.tv_sec'] + $usage['ru_stime.tv_usec'] / 1e6;
    }
}
