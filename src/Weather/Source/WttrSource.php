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

final readonly class WttrSource implements WeatherSource
{
    private const int CLOCK_SKEW_MINUTES = 15;

    public function __construct(
        #[Autowire(service: 'wttr.client')]
        private HttpClientInterface $client,
        private ClockInterface $clock,
    ) {
    }

    public function getKey(): string
    {
        return 'wttr';
    }

    public function getLabel(): string
    {
        return 'wttr.in';
    }

    public function request(City $city, ?float $maxDuration = null): ResponseInterface
    {
        $url = sprintf(
            '/%s,%s?format=j1',
            Payload::coordinate($city->latitude),
            Payload::coordinate($city->longitude),
        );
        $tag = CacheTag::for($this->getKey(), $city);

        // La durée de garde vient de l'en-tête Cache-Control de wttr.in : on pose seulement l'étiquette.
        return $this->client->request('GET', $url, Payload::maxDuration($maxDuration) + ['extra' => ['cache_policy' => static function (CachePolicy $policy) use ($tag): void {
            $policy->tag($tag);
        }]]);
    }

    public function parse(string $body): Reading
    {
        $current = Payload::object($body)['current_condition'][0] ?? null;
        if (!is_array($current)) {
            throw new UnreadableResponse('wttr.in : « current_condition » manque.');
        }

        // temp_C, humidity et windspeedKmph sont des chaînes.
        $temperature = Payload::temperature($current['temp_C'] ?? null);
        if (null === $temperature) {
            throw new UnreadableResponse('wttr.in : la température manque ou est illisible.');
        }

        return new Reading(
            $temperature,
            Payload::humidity($current['humidity'] ?? null),
            Payload::wind(Payload::number($current['windspeedKmph'] ?? null)),
            $this->observedAt($current['observation_time'] ?? null),
        );
    }

    /**
     * « 11:29 PM » est en UTC et sans date : si l'heure obtenue aujourd'hui est dans le futur, le relevé date de la veille.
     * Une avance de 15 minutes au plus est un simple décalage d'horloge : le relevé reste du jour même.
     */
    private function observedAt(mixed $time): \DateTimeImmutable
    {
        $utc = new \DateTimeZone('UTC');
        $parsed = is_string($time) ? \DateTimeImmutable::createFromFormat('!g:i A', trim($time), $utc) : false;
        if (false === $parsed || false !== \DateTimeImmutable::getLastErrors()) {
            throw new UnreadableResponse('wttr.in : l\'heure du relevé manque ou est illisible.');
        }

        $now = $this->clock->now()->setTimezone($utc);
        $observedAt = $now->setTime((int) $parsed->format('H'), (int) $parsed->format('i'));

        return $observedAt > $now->modify('+'.self::CLOCK_SKEW_MINUTES.' minutes') ? $observedAt->modify('-1 day') : $observedAt;
    }
}
