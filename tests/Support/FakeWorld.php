<?php

namespace App\Tests\Support;

use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Le géocodage et les trois sources, rejoués par OutageHttpClient : aucun appel réseau.
 * À remettre à zéro dans tearDown() avec OutageHttpClient::forgetCuts().
 */
trait FakeWorld
{
    private const string GEOCODING = 'geocoding-api.open-meteo.com';
    private const string OPEN_METEO = 'api.open-meteo.com';
    private const string MET_NORWAY = 'api.met.no';
    private const string WTTR = 'wttr.in';

    /**
     * @return array<string, mixed>
     */
    private static function cityRow(int $id, string $name, ?string $region, ?string $country, string $timezone): array
    {
        return array_filter([
            'id' => $id, 'name' => $name, 'latitude' => 48.85, 'longitude' => 2.35, 'timezone' => $timezone,
            'admin1' => $region, 'country' => $country,
        ], static fn (mixed $v): bool => null !== $v);
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function geocodingSearchReturns(array $rows): void
    {
        OutageHttpClient::cut(self::GEOCODING, static fn (): MockResponse => new MockResponse(
            json_encode([] === $rows ? ['generationtime_ms' => 0.1] : ['results' => $rows], JSON_THROW_ON_ERROR),
        ));
    }

    /**
     * @param array<string, mixed> $row
     */
    private function geocodingGetReturns(array $row): void
    {
        OutageHttpClient::cut(self::GEOCODING, static fn (): MockResponse => new MockResponse(json_encode($row, JSON_THROW_ON_ERROR)));
    }

    private function geocodingKnowsNoCity(): void
    {
        OutageHttpClient::cut(self::GEOCODING, static fn (): MockResponse => new MockResponse(
            json_encode(['error' => true, 'reason' => 'Location ID not found.'], JSON_THROW_ON_ERROR),
            ['http_code' => 400],
        ));
    }

    private function geocodingIsDown(): void
    {
        OutageHttpClient::cut(self::GEOCODING, static fn (): MockResponse => new MockResponse('', ['error' => 'Connection refused']));
    }

    /**
     * Les trois sources donnent un relevé daté de $at, avec ces températures.
     */
    private function sourcesAnswer(\DateTimeImmutable $at, float $openMeteo, float $metNorway, float $wttr, ?int $humidity = 50, ?float $wind = 10.0): void
    {
        $utc = $at->setTimezone(new \DateTimeZone('UTC'));
        OutageHttpClient::cut(self::OPEN_METEO, static fn (): MockResponse => new MockResponse(json_encode(['current' => [
            'time' => $utc->format('Y-m-d\TH:i'),
            'temperature_2m' => $openMeteo,
            'relative_humidity_2m' => $humidity,
            'wind_speed_10m' => $wind,
        ]], JSON_THROW_ON_ERROR)));
        OutageHttpClient::cut(self::MET_NORWAY, static fn (): MockResponse => new MockResponse(json_encode(['properties' => ['timeseries' => [[
            'time' => $utc->format('Y-m-d\TH:i:s\Z'),
            'data' => ['instant' => ['details' => ['air_temperature' => $metNorway, 'relative_humidity' => 50, 'wind_speed' => 3]]],
        ]]]], JSON_THROW_ON_ERROR)));
        OutageHttpClient::cut(self::WTTR, static fn (): MockResponse => new MockResponse(json_encode(['current_condition' => [[
            'temp_C' => (string) $wttr,
            'humidity' => '50',
            'windspeedKmph' => '10',
            'observation_time' => $utc->format('h:i A'),
        ]]], JSON_THROW_ON_ERROR)));
    }

    private function sourceIsDown(string $host): void
    {
        OutageHttpClient::cut($host, static fn (): MockResponse => new MockResponse('', ['error' => 'Connection refused']));
    }

    /** Un instant récent et rond à la minute, pour que l'heure affichée soit prévisible. */
    private static function recentMinute(): \DateTimeImmutable
    {
        $time = new \DateTimeImmutable('-5 minutes', new \DateTimeZone('UTC'));

        return $time->setTime((int) $time->format('G'), (int) $time->format('i'));
    }
}
