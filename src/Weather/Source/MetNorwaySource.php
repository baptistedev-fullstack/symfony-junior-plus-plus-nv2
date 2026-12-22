<?php

namespace App\Weather\Source;

use App\City\City;
use App\Weather\CacheTag;
use App\Weather\Reading;
use App\Weather\UnreadableResponse;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpClient\CachePolicy;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final readonly class MetNorwaySource implements WeatherSource
{
    private const float KMH_PER_METER_PER_SECOND = 3.6;
    private const int MAX_GAP_SECONDS = 7200;

    public function __construct(
        #[Autowire(service: 'metno.client')]
        private HttpClientInterface $client,
        private ClockInterface $clock,
    ) {
    }

    public function getKey(): string
    {
        return 'met-norway';
    }

    public function getLabel(): string
    {
        return 'MET Norway';
    }

    public function request(City $city, ?float $maxDuration = null): ResponseInterface
    {
        $url = sprintf(
            '/weatherapi/locationforecast/2.0/compact?lat=%s&lon=%s',
            Payload::coordinate($city->latitude),
            Payload::coordinate($city->longitude),
        );
        $tag = CacheTag::for($this->getKey(), $city);

        // La durée de garde vient des en-têtes Expires et Last-Modified de MET Norway : on pose seulement l'étiquette.
        return $this->client->request('GET', $url, Payload::maxDuration($maxDuration) + ['extra' => ['cache_policy' => static function (CachePolicy $policy) use ($tag): void {
            $policy->tag($tag);
        }]]);
    }

    public function parse(string $body): Reading
    {
        $series = Payload::object($body)['properties']['timeseries'] ?? null;
        if (!is_array($series)) {
            throw new UnreadableResponse('MET Norway : « timeseries » manque.');
        }

        // La première entrée peut dater de plus d'une heure : on prend celle qui est la plus proche de maintenant.
        $now = $this->clock->now()->getTimestamp();
        $closest = null;
        $closestGap = null;
        foreach ($series as $entry) {
            $at = is_array($entry) ? Payload::time($entry['time'] ?? null) : null;
            if (null === $at) {
                continue;
            }

            $gap = abs($at->getTimestamp() - $now);
            if (null === $closestGap || $gap < $closestGap) {
                $closest = [$entry, $at];
                $closestGap = $gap;
            }
        }
        if (null === $closest) {
            throw new UnreadableResponse('MET Norway : aucune entrée datée.');
        }
        if ($closestGap > self::MAX_GAP_SECONDS) {
            throw new UnreadableResponse('MET Norway : l\'entrée la plus proche est à plus de 2 h.');
        }

        [$entry, $observedAt] = $closest;
        $details = $entry['data']['instant']['details'] ?? null;
        $temperature = is_array($details) ? Payload::temperature($details['air_temperature'] ?? null) : null;
        if (null === $temperature) {
            throw new UnreadableResponse('MET Norway : la température manque ou est illisible.');
        }

        $wind = Payload::number($details['wind_speed'] ?? null);

        return new Reading(
            $temperature,
            Payload::humidity($details['relative_humidity'] ?? null),
            Payload::wind(null === $wind ? null : round($wind * self::KMH_PER_METER_PER_SECOND, 1)),
            $observedAt,
        );
    }
}
