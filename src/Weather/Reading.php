<?php

namespace App\Weather;

/**
 * Un relevé météo, dans les unités internes : °C, %, km/h, heure en UTC.
 */
final readonly class Reading
{
    public \DateTimeImmutable $observedAt;

    public function __construct(
        public float $temperatureCelsius,
        public ?int $humidityPercent,
        public ?float $windKmh,
        \DateTimeImmutable $observedAt,
    ) {
        $this->observedAt = $observedAt->setTimezone(new \DateTimeZone('UTC'));
    }
}
