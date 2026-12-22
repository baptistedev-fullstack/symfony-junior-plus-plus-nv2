<?php

namespace App\Tests\Weather\Source;

use App\Weather\Source\MetNorwaySource;
use App\Weather\Source\WeatherSource;
use App\Weather\UnreadableResponse;
use Symfony\Bridge\PhpUnit\Attribute\UseRecord;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

final class MetNorwaySourceTest extends WeatherSourceTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadableBodies(): iterable
    {
        yield 'vide' => [''];
        yield 'page HTML' => ['<html><body>Bad gateway</body></html>'];
        yield 'objet vide' => ['{}'];
        yield 'liste' => ['[]'];
        yield 'null' => ['null'];
        yield 'properties vide' => ['{"properties":{}}'];
        yield 'timeseries vide' => ['{"properties":{"timeseries":[]}}'];
        yield 'timeseries n\'est pas une liste' => ['{"properties":{"timeseries":"oups"}}'];
        yield 'entrée sans heure' => ['{"properties":{"timeseries":[{"data":{"instant":{"details":{"air_temperature":5}}}}]}}'];
        yield 'entrée sans détails' => ['{"properties":{"timeseries":[{"time":"2026-12-22T01:00:00Z","data":{}}]}}'];
        yield 'température null' => ['{"properties":{"timeseries":[{"time":"2026-12-22T01:00:00Z","data":{"instant":{"details":{"air_temperature":null}}}}]}}'];
        yield 'température texte' => ['{"properties":{"timeseries":[{"time":"2026-12-22T01:00:00Z","data":{"instant":{"details":{"air_temperature":"froid"}}}}]}}'];
    }

    #[UseRecord]
    public function testParsesARealResponse(): void
    {
        $source = $this->source(new MockClock('2026-12-22 01:37:22 UTC')); // l'heure de l'enregistrement

        $reading = $source->parse($source->request($this->paris())->getContent());

        // Valeurs de l'enregistrement.
        // 01:37 : l'entrée de 02:00 (à 23 minutes) est plus proche que celle de 01:00 (à 37 minutes).
        self::assertSame(7.2, $reading->temperatureCelsius);
        self::assertSame(97, $reading->humidityPercent);
        self::assertSame(8.6, $reading->windKmh);
        self::assertSame('2026-12-22T02:00:00+00:00', $reading->observedAt->format('c'));
        self::assertSame('UTC', $reading->observedAt->getTimezone()->getName());
    }

    public function testWindIsConvertedToKmh(): void
    {
        $reading = $this->source()->parse($this->bodyWithEntries([['2026-12-22T01:00:00Z', 5, 80, 3.5]]));

        self::assertSame(12.6, $reading->windKmh);
    }

    public function testTheClosestHourIsUsed(): void
    {
        $body = $this->bodyWithEntries([['2026-12-22T00:00:00Z', 1, 80, 1.0], ['2026-12-22T01:00:00Z', 2, 70, 2.0]]);

        $reading = $this->source(new MockClock('2026-12-22 01:16:00 UTC'))->parse($body);

        self::assertSame(2.0, $reading->temperatureCelsius);
        self::assertSame('2026-12-22T01:00:00+00:00', $reading->observedAt->format('c'));
        self::assertSame('UTC', $reading->observedAt->getTimezone()->getName());
    }

    public function testTheClosestHourIsUsedWhateverTheOrder(): void
    {
        $body = $this->bodyWithEntries([['2026-12-22T02:00:00Z', 3, 60, 3.0], ['2026-12-22T00:00:00Z', 1, 80, 1.0], ['2026-12-22T01:00:00Z', 2, 70, 2.0]]);

        self::assertSame(2.0, $this->source(new MockClock('2026-12-22 01:16:00 UTC'))->parse($body)->temperatureCelsius);
        self::assertSame(1.0, $this->source(new MockClock('2026-12-22 00:20:00 UTC'))->parse($body)->temperatureCelsius);
    }

    public function testAnEntryMoreThanTwoHoursAwayIsRefused(): void
    {
        $clock = new MockClock('2026-12-22 01:16:00 UTC');

        // Exactement 2 h : gardée.
        $reading = $this->source($clock)->parse($this->bodyWithEntries([['2026-12-22T03:16:00Z', 4, 80, 1.0]]));
        self::assertSame(4.0, $reading->temperatureCelsius);

        // Une seconde de plus, ou de moins dans le passé : refusée, même si une seule entrée existe.
        foreach (['2026-12-22T03:16:01Z', '2026-12-21T23:15:59Z'] as $time) {
            try {
                $this->source($clock)->parse($this->bodyWithEntries([[$time, 4, 80, 1.0]]));
                self::fail('Une entrée à plus de 2 h doit être refusée : '.$time);
            } catch (UnreadableResponse) {
            }
        }
    }

    public function testMissingHumidityOrWindIsNull(): void
    {
        $reading = $this->source()->parse('{"properties":{"timeseries":[{"time":"2026-12-22T01:00:00Z","data":{"instant":{"details":{"air_temperature":5.5,"relative_humidity":null}}}}]}}');

        self::assertSame(5.5, $reading->temperatureCelsius);
        self::assertNull($reading->humidityPercent);
        self::assertNull($reading->windKmh);
    }

    protected function source(?ClockInterface $clock = null): WeatherSource
    {
        return new MetNorwaySource($this->client('test.metno.client'), $clock ?? new MockClock('2026-12-22 01:16:00 UTC'));
    }

    protected function host(): string
    {
        return 'api.met.no';
    }

    protected function parisUrl(): string
    {
        return 'https://api.met.no/weatherapi/locationforecast/2.0/compact?lat=48.85&lon=2.35';
    }

    protected function validBody(): string
    {
        return $this->bodyWithEntries([['2026-12-22T01:00:00Z', 5, 80, 3.5]]);
    }

    protected function bodyWithValues(mixed $temperature, mixed $humidity, mixed $wind): string
    {
        return json_encode(['properties' => ['timeseries' => [
            ['time' => '2026-12-22T01:00:00Z', 'data' => ['instant' => ['details' => [
                'air_temperature' => $temperature,
                'relative_humidity' => $humidity,
                'wind_speed' => $wind,
            ]]]],
        ]]], JSON_THROW_ON_ERROR);
    }

    protected function windInput(float $kmh): float
    {
        return $kmh / 3.6;
    }

    /**
     * @param list<array{string, float|int, float|int, float|int}> $entries heure, température, humidité, vent (m/s)
     */
    private function bodyWithEntries(array $entries): string
    {
        $timeseries = [];
        foreach ($entries as [$time, $temperature, $humidity, $wind]) {
            $timeseries[] = ['time' => $time, 'data' => ['instant' => ['details' => [
                'air_temperature' => $temperature,
                'relative_humidity' => $humidity,
                'wind_speed' => $wind,
            ]]]];
        }

        return json_encode(['properties' => ['timeseries' => $timeseries]], JSON_THROW_ON_ERROR);
    }
}
