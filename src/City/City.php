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

    /**
     * « Région, pays », ou la région seule quand le pays manque (La Réunion) ; vide si aucun des deux.
     */
    public function location(): string
    {
        return implode(', ', array_filter([$this->region, $this->country], static fn (?string $part): bool => null !== $part && '' !== $part));
    }
}
