<?php

namespace App\Controller;

use App\City\CityDirectory;
use App\City\CityDirectoryUnavailable;
use App\Weather\WeatherComparator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\RateLimit;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class WeatherController extends AbstractController
{
    private const int MAX_CITY_ID = 2147483647;
    private const int MAX_NAME_LENGTH = 100;

    public function __construct(
        private readonly CityDirectory $cities,
        private readonly WeatherComparator $comparator,
    ) {
    }

    /**
     * La clé du limiteur : l'adresse IP seule (le réseau /64 pour IPv6), jamais le chemin.
     * Sans elle, chaque /ville/{id} aurait son propre quota.
     *
     * @param array<string, mixed> $args
     */
    public static function clientKey(array $args, Request $request): string
    {
        $ip = $request->getClientIp() ?? 'unknown';

        return filter_var($ip, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6) ? IpUtils::anonymize($ip, 0, 8) : $ip;
    }

    /**
     * @param array<string, mixed> $args
     */
    public static function hasSearch(array $args, Request $request): bool
    {
        return '' !== trim((string) $request->query->get('ville'));
    }

    /**
     * Le formulaire vide ne coûte rien : seule une recherche (« ville » rempli) consomme le quota.
     */
    #[Route('/', name: 'app_home', methods: ['GET', 'HEAD'])]
    #[RateLimit('weather', key: self::clientKey(...), exposeHeaders: true, if: self::hasSearch(...))]
    public function index(Request $request): Response
    {
        // Un tableau (?ville[]=x) lève une BadRequestException : réponse 400.
        $name = $request->query->get('ville');
        $name = null === $name ? '' : mb_substr(trim((string) $name), 0, self::MAX_NAME_LENGTH);

        $results = [];
        $unavailable = false;
        if ('' !== $name) {
            try {
                $results = $this->cities->search($name);
            } catch (CityDirectoryUnavailable) {
                $unavailable = true;
            }
        }

        return $this->render('weather/index.html.twig', [
            'name' => $name,
            'results' => $results,
            'unavailable' => $unavailable,
        ], new Response(status: $unavailable ? Response::HTTP_SERVICE_UNAVAILABLE : Response::HTTP_OK));
    }

    #[Route('/ville/{id}', name: 'app_city', requirements: ['id' => '[1-9]\d{0,9}'], methods: ['GET', 'HEAD'])]
    #[RateLimit('weather', key: self::clientKey(...), exposeHeaders: true)]
    public function city(int $id): Response
    {
        // Un identifiant impossible (au-delà d'un Int32) ne mérite pas un appel réseau.
        if ($id > self::MAX_CITY_ID) {
            throw new NotFoundHttpException();
        }

        try {
            $city = $this->cities->get($id);
        } catch (CityDirectoryUnavailable) {
            return $this->render('weather/unavailable.html.twig', [], new Response(status: Response::HTTP_SERVICE_UNAVAILABLE));
        }
        if (null === $city) {
            throw new NotFoundHttpException();
        }

        $comparison = $this->comparator->compare($city);

        return $this->render('weather/city.html.twig', [
            'city' => $city,
            'comparison' => $comparison,
            'anyAnswer' => array_any($comparison->results, static fn ($r) => 'unavailable' !== $r->status->value),
        ]);
    }
}
