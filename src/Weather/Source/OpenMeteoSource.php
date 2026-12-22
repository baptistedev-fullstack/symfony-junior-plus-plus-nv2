<?php

namespace App\Weather\Source;

use App\City\City;
use App\Weather\CacheTag;
use App\Weather\Reading;
use App\Weather\UnreadableResponse;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpClient\CachePolicy;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final readonly class OpenMeteoSource implements WeatherSource
{
    private const int TTL = 600;

    public function __construct(
        #[Autowire(service: 'open_meteo.client')]
        private HttpClientInterface $client,
    ) {
    }

    public function getKey(): string
    {
        return 'open-meteo';
    }

    public function getLabel(): string
    {
        return 'Open-Meteo';
    }

    public function request(City $city, ?float $maxDuration = null): ResponseInterface
    {
        $url = sprintf(
            '/v1/forecast?latitude=%s&longitude=%s&current=temperature_2m,relative_humidity_2m,wind_speed_10m&wind_speed_unit=kmh',
            Payload::coordinate($city->latitude),
            Payload::coordinate($city->longitude),
        );
        $tag = CacheTag::for($this->getKey(), $city);

        return $this->client->request('GET', $url, Payload::maxDuration($maxDuration) + ['extra' => ['cache_policy' => static function (CachePolicy $policy, int $statusCode) use ($tag): void {
            $policy->tag($tag);
            // Open-Meteo n'envoie aucun en-tête de cache. expiresAfter() force le cache quel que soit le code :
            // une erreur serait resservie une fois la source rétablie. Seul un 200 est gardé.
            if (200 === $statusCode) {
                $policy->expiresAfter(self::TTL);
            }
        }]]);
    }

    public function parse(string $body): Reading
    {
        $current = Payload::object($body)['current'] ?? null;
        if (!is_array($current)) {
            throw new UnreadableResponse('Open-Meteo : « current » manque.');
        }

        $temperature = Payload::temperature($current['temperature_2m'] ?? null);
        if (null === $temperature) {
            throw new UnreadableResponse('Open-Meteo : la température manque ou est illisible.');
        }

        // « current.time » est en UTC, sans décalage écrit.
        $observedAt = Payload::time($current['time'] ?? null);
        if (null === $observedAt) {
            throw new UnreadableResponse('Open-Meteo : l\'heure du relevé manque ou est illisible.');
        }

        return new Reading(
            $temperature,
            Payload::humidity($current['relative_humidity_2m'] ?? null),
            Payload::wind(Payload::number($current['wind_speed_10m'] ?? null)),
            $observedAt,
        );
    }
}
