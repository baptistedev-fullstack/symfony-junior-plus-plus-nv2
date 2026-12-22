<?php

namespace App\Tests\Weather;

use App\City\City;
use App\Tests\Support\BrokenCachePool;
use App\Weather\LastReadingStore;
use App\Weather\Reading;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

final class LastReadingStoreTest extends TestCase
{
    public function testASavedReadingIsFound(): void
    {
        $store = $this->store(new MockClock('2026-12-22 12:00:00 UTC'));
        $store->save('wttr', $this->paris(), new Reading(7.5, 82, 14.0, new \DateTimeImmutable('2026-12-22 11:30:00 UTC')));

        $found = $store->find('wttr', $this->paris());

        self::assertNotNull($found);
        self::assertSame(7.5, $found->temperatureCelsius);
        self::assertSame(82, $found->humidityPercent);
        self::assertSame(14.0, $found->windKmh);
        self::assertSame('2026-12-22T11:30:00+00:00', $found->observedAt->format('c'));
    }

    public function testMissingHumidityAndWindStayNull(): void
    {
        $store = $this->store(new MockClock('2026-12-22 12:00:00 UTC'));
        $store->save('wttr', $this->paris(), new Reading(-3.0, null, null, new \DateTimeImmutable('2026-12-22 12:00:00 UTC')));

        $found = $store->find('wttr', $this->paris());

        self::assertNotNull($found);
        self::assertNull($found->humidityPercent);
        self::assertNull($found->windKmh);
    }

    public function testEachSourceAndEachCityHasItsOwnReading(): void
    {
        $store = $this->store(new MockClock('2026-12-22 12:00:00 UTC'));
        $store->save('wttr', $this->paris(), new Reading(7.5, 82, 14.0, new \DateTimeImmutable('2026-12-22 12:00:00 UTC')));

        self::assertNull($store->find('open-meteo', $this->paris()));
        self::assertNull($store->find('wttr', new City(1, 'Autre', null, null, 0.0, 0.0, 'UTC')));
    }

    public function testAReadingOlderThanSixHoursIsForgotten(): void
    {
        $clock = new MockClock('2026-12-22 12:00:00 UTC');
        $store = $this->store($clock);
        $store->save('wttr', $this->paris(), new Reading(7.5, 82, 14.0, new \DateTimeImmutable('2026-12-22 12:00:00 UTC')));

        $clock->modify('2026-12-22 17:59:00 UTC'); // 5 h 59
        self::assertNotNull($store->find('wttr', $this->paris()));

        $clock->modify('2026-12-22 18:01:00 UTC'); // 6 h 01
        self::assertNull($store->find('wttr', $this->paris()));
    }

    public function testReadingTheCacheDoesNotRejuvenateAReading(): void
    {
        $clock = new MockClock('2026-12-22 12:00:00 UTC');
        $store = $this->store($clock);

        // Enregistré à 12 h, mais relevé à 7 h : à 12 h il a 5 h, à 14 h il a 7 h, même si l'enregistrement n'a que 2 h.
        $store->save('wttr', $this->paris(), new Reading(7.5, 82, 14.0, new \DateTimeImmutable('2026-12-22 07:00:00 UTC')));
        self::assertNotNull($store->find('wttr', $this->paris()));

        $clock->modify('2026-12-22 14:00:00 UTC');
        self::assertNull($store->find('wttr', $this->paris()));
    }

    public function testAReadingSlightlyAheadOfTheClockIsValid(): void
    {
        // MET Norway (prévision) et wttr.in (jusqu'à 15 min d'avance) donnent un âge négatif.
        $store = $this->store(new MockClock('2026-12-22 12:00:00 UTC'));
        $store->save('met-norway', $this->paris(), new Reading(7.5, 82, 14.0, new \DateTimeImmutable('2026-12-22 12:15:00 UTC')));

        $found = $store->find('met-norway', $this->paris());

        self::assertNotNull($found);
        self::assertSame('2026-12-22T12:15:00+00:00', $found->observedAt->format('c'));
    }

    /**
     * @param array<mixed>|string|int|null $value
     */
    #[DataProvider('corruptedValues')]
    public function testACorruptedValueGivesNull(mixed $value): void
    {
        $pool = new ArrayAdapter();
        $item = $pool->getItem('last.wttr.2988507');
        $item->set($value);
        $pool->save($item);

        self::assertNull($this->store(new MockClock('2026-12-22 12:00:00 UTC'), $pool)->find('wttr', $this->paris()));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function corruptedValues(): iterable
    {
        $now = (new \DateTimeImmutable('2026-12-22 12:00:00 UTC'))->getTimestamp();
        $good = ['temperature' => 7.5, 'humidity' => 82, 'wind' => 14.0, 'observedAt' => $now];

        yield 'texte' => ['n\'importe quoi'];
        yield 'entier' => [42];
        yield 'liste vide' => [[]];
        yield 'objet' => [new \stdClass()];
        yield 'température absente' => [array_diff_key($good, ['temperature' => 1])];
        yield 'température texte' => [['temperature' => 'chaud'] + $good];
        yield 'température infinie' => [['temperature' => INF] + $good];
        yield 'température NAN' => [['temperature' => NAN] + $good];
        yield 'humidité texte' => [['humidity' => '80'] + $good];
        yield 'vent texte' => [['wind' => 'fort'] + $good];
        yield 'heure absente' => [array_diff_key($good, ['observedAt' => 1])];
        yield 'heure texte' => [['observedAt' => 'hier'] + $good];
        yield 'heure décimale' => [['observedAt' => 1.5] + $good];
    }

    public function testABrokenCacheNeverThrows(): void
    {
        $store = $this->store(new MockClock('2026-12-22 12:00:00 UTC'), new BrokenCachePool());

        $store->save('wttr', $this->paris(), new Reading(7.5, 82, 14.0, new \DateTimeImmutable('2026-12-22 12:00:00 UTC')));

        self::assertNull($store->find('wttr', $this->paris()));
    }

    private function store(MockClock $clock, ?CacheItemPoolInterface $pool = null): LastReadingStore
    {
        return new LastReadingStore($pool ?? new ArrayAdapter(), $clock, new NullLogger());
    }

    private function paris(): City
    {
        return new City(2988507, 'Paris', 'Île-de-France', 'France', 48.85, 2.35, 'Europe/Paris');
    }
}
