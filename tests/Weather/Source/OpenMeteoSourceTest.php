<?php

namespace App\Tests\Weather\Source;

use App\Tests\Support\OutageHttpClient;
use App\Weather\Source\OpenMeteoSource;
use App\Weather\Source\WeatherSource;
use Symfony\Bridge\PhpUnit\Attribute\UseRecord;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpClient\Response\MockResponse;

final class OpenMeteoSourceTest extends WeatherSourceTestCase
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
        yield 'current vide' => ['{"current":{}}'];
        yield 'current n\'est pas un objet' => ['{"current":"oups"}'];
        yield 'température null' => ['{"current":{"time":"2026-12-22T01:15","temperature_2m":null}}'];
        yield 'température texte' => ['{"current":{"time":"2026-12-22T01:15","temperature_2m":"chaud"}}'];
        yield 'heure absente' => ['{"current":{"temperature_2m":8.5}}'];
        yield 'heure illisible' => ['{"current":{"time":"demain","temperature_2m":8.5}}'];
        yield 'heure impossible' => ['{"current":{"time":"2026-02-31T01:15","temperature_2m":8.5}}'];
    }

    #[UseRecord]
    public function testParsesARealResponse(): void
    {
        $source = $this->source();

        $reading = $source->parse($source->request($this->paris())->getContent());

        // Valeurs de l'enregistrement.
        self::assertSame(7.6, $reading->temperatureCelsius);
        self::assertSame(93, $reading->humidityPercent);
        self::assertSame(2.2, $reading->windKmh);
        self::assertSame('2026-12-22T01:30:00+00:00', $reading->observedAt->format('c'));
        self::assertSame('UTC', $reading->observedAt->getTimezone()->getName());
    }

    public function testObservedAtIsReadAsUtc(): void
    {
        $reading = $this->source()->parse($this->validBody());

        self::assertSame('UTC', $reading->observedAt->getTimezone()->getName());
        self::assertSame('2026-12-22T01:15:00+00:00', $reading->observedAt->format('c'));
    }

    public function testMissingHumidityOrWindIsNull(): void
    {
        $reading = $this->source()->parse('{"current":{"time":"2026-12-22T01:15","temperature_2m":8.5,"relative_humidity_2m":null}}');

        self::assertSame(8.5, $reading->temperatureCelsius);
        self::assertNull($reading->humidityPercent);
        self::assertNull($reading->windKmh);
    }

    #[UseRecord('OpenMeteoSourceTest/testParsesARealResponse.har')]
    public function testASuccessIsCachedTenMinutes(): void
    {
        $source = $this->source();

        $source->request($this->paris())->getContent();
        $source->request($this->paris())->getContent();

        self::assertCount(1, OutageHttpClient::requests());
    }

    #[UseRecord('OpenMeteoSourceTest/testParsesARealResponse.har')]
    public function testAnErrorIsNeverCached(): void
    {
        $this->cut(new MockResponse('{"error":true}', ['http_code' => 500]));
        $failure = $this->source()->request($this->paris());
        self::assertSame(500, $failure->getStatusCode());
        $failure->getContent(false);

        // La source est rétablie : la seconde requête voit le 200, pas la 500 gardée.
        OutageHttpClient::forgetCuts();
        $response = $this->source()->request($this->paris());

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(7.6, $this->source()->parse($response->getContent())->temperatureCelsius);
    }

    protected function source(?ClockInterface $clock = null): WeatherSource
    {
        return new OpenMeteoSource($this->client('test.open_meteo.client'));
    }

    protected function host(): string
    {
        return 'api.open-meteo.com';
    }

    protected function parisUrl(): string
    {
        return 'https://api.open-meteo.com/v1/forecast?latitude=48.85&longitude=2.35&current=temperature_2m,relative_humidity_2m,wind_speed_10m&wind_speed_unit=kmh';
    }

    protected function validBody(): string
    {
        return '{"current":{"time":"2026-12-22T01:15","temperature_2m":8.5,"relative_humidity_2m":81,"wind_speed_10m":12.3}}';
    }

    protected function bodyWithValues(mixed $temperature, mixed $humidity, mixed $wind): string
    {
        return json_encode(['current' => [
            'time' => '2026-12-22T01:15',
            'temperature_2m' => $temperature,
            'relative_humidity_2m' => $humidity,
            'wind_speed_10m' => $wind,
        ]], JSON_THROW_ON_ERROR);
    }

    protected function windInput(float $kmh): float
    {
        return $kmh;
    }
}
