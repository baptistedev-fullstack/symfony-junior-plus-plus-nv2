<?php

namespace App\Tests\Support;

use Symfony\Component\HttpClient\DecoratorTrait;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Refuse tout appel réseau en test. Seul l'enregistrement des réponses (SYMFONY_HTTP_RECORDER=record|missing) le laisse passer.
 *
 * Sans lui, un test sans #[UseRecord] appellerait le vrai réseau sans rien dire.
 */
final class NetworkGuardHttpClient implements HttpClientInterface
{
    use DecoratorTrait;

    /**
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $recorder = $_SERVER['SYMFONY_HTTP_RECORDER'] ?? getenv('SYMFONY_HTTP_RECORDER');

        if (!in_array($recorder, ['record', 'missing'], true)) {
            throw new \LogicException(sprintf('Appel réseau interdit en test : %s %s', $method, $url));
        }

        return $this->client->request($method, $url, $options);
    }
}
