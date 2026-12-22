<?php

namespace App\Tests\Weather;

use App\City\City;
use App\Tests\Support\FakeSourceServers;
use App\Weather\SourceStatus;
use App\Weather\WeatherComparator;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * La durée de compare() sur de vrais serveurs locaux (php -S) et le vrai client HTTP : aucun appel internet.
 * Les nouvelles tentatives du client ne se font que lorsqu'on lit une réponse : sans échéance commune, elles s'additionnent.
 */
final class WeatherComparatorDurationTest extends KernelTestCase
{
    private const float LIMIT_SECONDS = 4.0;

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
     * @param array{open-meteo: string, met-norway: string, wttr: string} $modes
     */
    #[DataProvider('hardCases')]
    public function testEveryFailureAnswersInUnderFourSeconds(array $modes): void
    {
        $this->servers->start($modes);

        [$comparison, $seconds] = $this->compare();

        self::assertLessThan(self::LIMIT_SECONDS, $seconds, sprintf('compare() a pris %.2f s.', $seconds));
        foreach ($comparison->results as $result) {
            self::assertSame(SourceStatus::Unavailable, $result->status);
        }
    }

    /**
     * @return iterable<string, array{array{open-meteo: string, met-norway: string, wttr: string}}>
     */
    public static function hardCases(): iterable
    {
        yield 'trois sources muettes' => [['open-meteo' => 'silent', 'met-norway' => 'silent', 'wttr' => 'silent']];
        yield '500 après 1,8 s' => [['open-meteo' => 'slow500', 'met-norway' => 'slow500', 'wttr' => 'slow500']];
        yield '500, puis muettes à la nouvelle tentative' => [['open-meteo' => 'slow500-then-silent', 'met-norway' => 'slow500-then-silent', 'wttr' => 'slow500-then-silent']];
        yield '429 avec Retry-After: 8' => [['open-meteo' => 'retry-after', 'met-norway' => 'retry-after', 'wttr' => 'retry-after']];
    }

    /**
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

        yield 'la première est en 429' => [['open-meteo' => 'retry-after', 'met-norway' => 'ok', 'wttr' => 'ok'], [$down, $fresh, $fresh]];
        yield 'la deuxième est muette' => [['open-meteo' => 'ok', 'met-norway' => 'silent', 'wttr' => 'ok'], [$fresh, $down, $fresh]];
        yield 'la dernière est en 500 lent' => [['open-meteo' => 'ok', 'met-norway' => 'ok', 'wttr' => 'slow500'], [$fresh, $fresh, $down]];
        yield 'la première est muette, la dernière en 500 lent' => [['open-meteo' => 'silent', 'met-norway' => 'ok', 'wttr' => 'slow500-then-silent'], [$down, $fresh, $down]];
    }

    public function testWaitingDoesNotBurnTheProcessor(): void
    {
        $this->servers->start(['open-meteo' => 'silent', 'met-norway' => 'silent', 'wttr' => 'silent']);

        $cpuBefore = $this->cpuSeconds();
        [, $seconds] = $this->compare();
        $cpu = $this->cpuSeconds() - $cpuBefore;

        self::assertGreaterThan(1.0, $seconds, 'Le test doit vraiment attendre.');
        self::assertLessThan(0.5, $cpu, sprintf('%.2f s de processeur pour %.2f s d\'attente.', $cpu, $seconds));
    }

    /**
     * @return array{\App\Weather\Comparison, float}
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
