<?php

namespace App\City;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Recherche de villes par le géocodage d'Open-Meteo.
 */
final readonly class CityDirectory
{
    private const int MIN_LENGTH = 2;
    private const int RESULT_COUNT = 5;
    private const int FOUND_TTL = 86400;
    private const int NOT_FOUND_TTL = 300;
    private const string NOT_FOUND_REASON = 'Location ID not found.';

    public function __construct(
        #[Autowire(service: 'geocoding.client')]
        private HttpClientInterface $client,
        #[Autowire(service: 'city.cache')]
        private TagAwareCacheInterface $cache,
    ) {
    }

    /**
     * Lance CityDirectoryUnavailable si le géocodage ne répond pas correctement : une panne n'est jamais mise en cache.
     *
     * @return list<City>
     */
    public function search(string $name): array
    {
        // « Lyon », « LYON  » et « Saint  Denis » (espace insécable) désignent la même recherche que « lyon » et « saint denis » :
        // même requête, même entrée de cache. Toute suite d'espaces (insécables compris) devient un seul espace.
        $normalized = mb_strtolower(trim(preg_replace('/[\s\p{Z}]+/u', ' ', $name) ?? ''));
        if (mb_strlen($normalized) < self::MIN_LENGTH) {
            return [];
        }

        return $this->cache->get('search.'.hash('sha256', $normalized), function (ItemInterface $item) use ($normalized): array {
            $data = $this->fetch('/v1/search', ['name' => $normalized, 'count' => self::RESULT_COUNT, 'language' => 'fr']) ?? [];
            $rows = $data['results'] ?? [];
            if (!is_array($rows)) {
                throw new CityDirectoryUnavailable('Le géocodage a renvoyé une liste illisible.');
            }
            $cities = array_values(array_map($this->toCity(...), $rows));

            $item->tag('city')->expiresAfter([] === $cities ? self::NOT_FOUND_TTL : self::FOUND_TTL);

            return $cities;
        });
    }

    /**
     * Lance CityDirectoryUnavailable si le géocodage ne répond pas correctement : une panne n'est jamais mise en cache.
     */
    public function get(int $id): ?City
    {
        return $this->cache->get('city.'.$id, function (ItemInterface $item) use ($id): ?City {
            $data = $this->fetch('/v1/get', ['id' => $id, 'language' => 'fr'], notFoundStatus: 400);
            $city = null === $data ? null : $this->toCity($data);

            $item->tag('city')->expiresAfter(null === $city ? self::NOT_FOUND_TTL : self::FOUND_TTL);

            return $city;
        });
    }

    /**
     * @param array<string, scalar> $query
     *
     * @return array<mixed>|null null quand le statut vaut $notFoundStatus
     */
    private function fetch(string $path, array $query, ?int $notFoundStatus = null): ?array
    {
        try {
            $response = $this->client->request('GET', $path, ['query' => $query]);
            $status = $response->getStatusCode();
            // Lit le corps même en cas d'erreur : la connexion est libérée, et l'enregistreur de test garde la réponse.
            $body = $response->getContent(false);

            // Un 400 ne veut dire « inconnue » que si la source le dit : sinon c'est une panne (paramètre refusé…).
            if (null !== $notFoundStatus && $status === $notFoundStatus && self::NOT_FOUND_REASON === self::reasonOf($body)) {
                return null;
            }

            if (200 !== $status) {
                throw new CityDirectoryUnavailable(sprintf('Le géocodage a répondu %d.', $status));
            }

            return $response->toArray(false);
        } catch (ExceptionInterface $e) {
            throw new CityDirectoryUnavailable('Le géocodage ne répond pas : '.$e->getMessage(), previous: $e);
        }
    }

    private static function reasonOf(string $body): ?string
    {
        $data = json_decode($body, true);

        return is_array($data) && is_string($data['reason'] ?? null) ? $data['reason'] : null;
    }

    private function toCity(mixed $row): City
    {
        if (!is_array($row)
            || !is_int($row['id'] ?? null)
            || !is_string($row['name'] ?? null)
            || !is_numeric($row['latitude'] ?? null)
            || !is_numeric($row['longitude'] ?? null)
            || !is_string($row['timezone'] ?? null)
        ) {
            throw new CityDirectoryUnavailable('Le géocodage a renvoyé une ville illisible.');
        }

        return new City(
            $row['id'],
            $row['name'],
            is_string($row['admin1'] ?? null) ? $row['admin1'] : null,
            is_string($row['country'] ?? null) ? $row['country'] : null,
            (float) $row['latitude'],
            (float) $row['longitude'],
            $row['timezone'],
        );
    }
}
