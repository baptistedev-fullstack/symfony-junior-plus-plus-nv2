<?php

namespace App\Tests\Support;

use Symfony\Component\HttpClient\DecoratorTrait;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Refuse tout appel réseau en test. Seuls l'enregistrement des réponses (SYMFONY_HTTP_RECORDER=record|missing)
 * et la boucle locale 127.0.0.1 (les faux serveurs des tests de durée) le laissent passer.
 *
 * Sans lui, un test sans #[UseRecord] appellerait le vrai réseau sans rien dire.
 */
final class NetworkGuardHttpClient implements HttpClientInterface
{
    use DecoratorTrait;

    private const string LOOPBACK = '127.0.0.1';

    /**
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $recorder = $_SERVER['SYMFONY_HTTP_RECORDER'] ?? getenv('SYMFONY_HTTP_RECORDER');

        if (!in_array($recorder, ['record', 'missing'], true) && self::LOOPBACK !== parse_url($url, PHP_URL_HOST)) {
            throw new \LogicException(sprintf('Appel réseau interdit en test : %s %s', $method, $url));
        }

        return $this->client->request($method, $url, $options);
    }
}
