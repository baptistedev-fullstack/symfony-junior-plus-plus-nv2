<?php

namespace App\Tests\Weather\Source;

use App\Weather\Source\WeatherSource;
use App\Weather\Source\WttrSource;
use Symfony\Bridge\PhpUnit\Attribute\UseRecord;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

final class WttrSourceTest extends WeatherSourceTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadableBodies(): iterable
    {
        yield 'vide' => [''];
        yield 'page HTML' => ['<html><body>Bad gateway</body></html>'];
        yield 'texte brut' => ['Unknown location; please try ~48.85,2.35'];
        yield 'objet vide' => ['{}'];
        yield 'liste' => ['[]'];
        yield 'null' => ['null'];
        yield 'current_condition vide' => ['{"current_condition":[]}'];
        yield 'current_condition n\'est pas une liste' => ['{"current_condition":"oups"}'];
        yield 'température absente' => ['{"current_condition":[{"humidity":"80","observation_time":"01:00 AM"}]}'];
        yield 'température null' => ['{"current_condition":[{"temp_C":null,"observation_time":"01:00 AM"}]}'];
        yield 'température texte' => ['{"current_condition":[{"temp_C":"chaud","observation_time":"01:00 AM"}]}'];
        yield 'heure absente' => ['{"current_condition":[{"temp_C":"5"}]}'];
        yield 'heure illisible' => ['{"current_condition":[{"temp_C":"5","observation_time":"minuit"}]}'];
        yield 'heure impossible' => ['{"current_condition":[{"temp_C":"5","observation_time":"13:75 PM"}]}'];
    }

    #[UseRecord]
    public function testParsesARealResponse(): void
    {
        $source = $this->source(new MockClock('2026-12-22 01:37:22 UTC')); // l'heure de l'enregistrement

        $reading = $source->parse($source->request($this->paris())->getContent());

        // Valeurs de l'enregistrement.
        // Enregistré à 01:37 UTC : « 11:29 PM » est le relevé de la veille.
        self::assertSame(7.0, $reading->temperatureCelsius);
        self::assertSame(95, $reading->humidityPercent);
        self::assertSame(12.0, $reading->windKmh);
        self::assertSame('2026-12-21T23:29:00+00:00', $reading->observedAt->format('c'));
        self::assertSame('UTC', $reading->observedAt->getTimezone()->getName());
    }

    public function testAnObservationFromYesterdayEvening(): void
    {
        $reading = $this->source(new MockClock('2026-12-22 01:16:00 UTC'))->parse($this->bodyAt('11:29 PM'));

        self::assertSame('2026-12-21T23:29:00+00:00', $reading->observedAt->format('c'));
        self::assertSame('UTC', $reading->observedAt->getTimezone()->getName());
    }

    public function testAnObservationFromToday(): void
    {
        $reading = $this->source(new MockClock('2026-12-22 01:16:00 UTC'))->parse($this->bodyAt('01:10 AM'));

        self::assertSame('2026-12-22T01:10:00+00:00', $reading->observedAt->format('c'));
    }

    public function testAnObservationSlightlyAheadOfTheClockIsStillToday(): void
    {
        $clock = new MockClock('2026-12-22 01:16:00 UTC');

        // 10 min d'avance (horloges décalées) : le jour même. 15 min : encore.
        self::assertSame('2026-12-22T01:26:00+00:00', $this->source($clock)->parse($this->bodyAt('01:26 AM'))->observedAt->format('c'));
        self::assertSame('2026-12-22T01:31:00+00:00', $this->source($clock)->parse($this->bodyAt('01:31 AM'))->observedAt->format('c'));
    }

    public function testAnObservationFarAheadOfTheClockIsYesterday(): void
    {
        $clock = new MockClock('2026-12-22 01:16:00 UTC');

        // 20 min d'avance : c'est la veille.
        self::assertSame('2026-12-21T01:36:00+00:00', $this->source($clock)->parse($this->bodyAt('01:36 AM'))->observedAt->format('c'));
        self::assertSame('2026-12-21T01:32:00+00:00', $this->source($clock)->parse($this->bodyAt('01:32 AM'))->observedAt->format('c'));
    }

    public function testValuesAreReadFromStrings(): void
    {
        $reading = $this->source()->parse($this->bodyAt('01:10 AM'));

        self::assertSame(7.0, $reading->temperatureCelsius);
        self::assertSame(82, $reading->humidityPercent);
        self::assertSame(14.0, $reading->windKmh);
    }

    public function testMissingHumidityOrWindIsNull(): void
    {
        $reading = $this->source()->parse('{"current_condition":[{"temp_C":"-3","humidity":"","observation_time":"01:10 AM"}]}');

        self::assertSame(-3.0, $reading->temperatureCelsius);
        self::assertNull($reading->humidityPercent);
        self::assertNull($reading->windKmh);
    }

    protected function source(?ClockInterface $clock = null): WeatherSource
    {
        return new WttrSource($this->client('test.wttr.client'), $clock ?? new MockClock('2026-12-22 01:16:00 UTC'));
    }

    protected function host(): string
    {
        return 'wttr.in';
    }

    protected function parisUrl(): string
    {
        return 'https://wttr.in/48.85,2.35?format=j1';
    }

    protected function validBody(): string
    {
        return $this->bodyAt('01:10 AM');
    }

    protected function bodyWithValues(mixed $temperature, mixed $humidity, mixed $wind): string
    {
        return json_encode(['current_condition' => [[
            'temp_C' => $temperature,
            'humidity' => $humidity,
            'windspeedKmph' => $wind,
            'observation_time' => '01:10 AM',
        ]]], JSON_THROW_ON_ERROR);
    }

    protected function windInput(float $kmh): string
    {
        return (string) $kmh;
    }

    private function bodyAt(string $observationTime): string
    {
        return json_encode(['current_condition' => [[
            'temp_C' => '7',
            'humidity' => '82',
            'windspeedKmph' => '14',
            'observation_time' => $observationTime,
        ]]], JSON_THROW_ON_ERROR);
    }
}
