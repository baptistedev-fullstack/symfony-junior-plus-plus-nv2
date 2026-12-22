<?php

namespace App\City;

final readonly class City
{
    public function __construct(
        public int $id,
        public string $name,
        public ?string $region,
        public ?string $country,
        public float $latitude,
        public float $longitude,
        public string $timezone,
    ) {
    }
}
