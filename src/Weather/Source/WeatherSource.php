<?php

namespace App\Weather\Source;

use App\City\City;
use App\Weather\Reading;
use App\Weather\UnreadableResponse;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[AutoconfigureTag('app.weather_source')]
interface WeatherSource
{
    /** Identifiant stable : 'open-meteo', 'met-norway' ou 'wttr'. */
    public function getKey(): string;

    /** Nom affiché : 'Open-Meteo', 'MET Norway' ou 'wttr.in'. */
    public function getLabel(): string;

    /**
     * Lance l'appel sans lire la réponse, pour que plusieurs sources répondent en parallèle.
     * La réponse porte l'étiquette de cache « weather-{clé}-{id de la ville} ».
     *
     * @param float|null $maxDuration durée maximale de l'appel en secondes ; null garde celle de la configuration
     */
    public function request(City $city, ?float $maxDuration = null): ResponseInterface;

    /**
     * @throws UnreadableResponse seule exception de cette méthode, quel que soit le corps
     */
    public function parse(string $body): Reading;
}
