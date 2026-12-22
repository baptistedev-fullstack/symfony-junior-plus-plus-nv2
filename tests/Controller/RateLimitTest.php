<?php

namespace App\Tests\Controller;

use App\Tests\Support\FakeWorld;
use App\Tests\Support\WeatherWebTestCase;

final class RateLimitTest extends WeatherWebTestCase
{
    use FakeWorld;

    public function testHeadersAreExposed(): void
    {
        $this->geocodingSearchReturns([]);
        $client = static::createClient();

        $client->request('GET', '/', ['ville' => 'Paris']);

        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('X-RateLimit-Limit', '30');
        $this->assertResponseHeaderSame('X-RateLimit-Remaining', '29');
        $this->assertResponseHasHeader('X-RateLimit-Reset');
    }

    public function testTheLimitIsSharedAcrossCities(): void
    {
        $this->geocodingKnowsNoCity();
        $client = static::createClient();
        // Le quota doit survivre d'une requête à l'autre : on garde le même noyau.
        $client->disableReboot();

        // Chaque chemin est différent : avec la clé par défaut (IP + chemin), aucun ne serait limité.
        for ($id = 1; $id <= 30; ++$id) {
            $client->request('GET', '/ville/'.$id);
            $this->assertResponseStatusCodeSame(404, 'Requête '.$id);
            $this->assertResponseHeaderSame('X-RateLimit-Remaining', (string) (30 - $id));
        }

        $client->request('GET', '/ville/31');

        $this->assertResponseStatusCodeSame(429);
        $this->assertResponseHasHeader('Retry-After');
        $this->assertSelectorTextSame('h1', 'Trop de recherches.');
        $this->assertSelectorTextContains('.notice', 'Trop de recherches. Réessayez dans quelques instants.');
    }

    public function testTheSearchAndTheCitiesShareTheSameQuota(): void
    {
        $this->geocodingSearchReturns([]);
        $client = static::createClient();
        $client->disableReboot();

        for ($i = 1; $i <= 29; ++$i) {
            $client->request('GET', '/ville/'.$i);
        }
        $client->request('GET', '/', ['ville' => 'Paris']);
        $this->assertResponseHeaderSame('X-RateLimit-Remaining', '0');

        $client->request('GET', '/', ['ville' => 'Lyon']);

        $this->assertResponseStatusCodeSame(429);
    }

    public function testHeadAndUrlVariantsCountInTheSameQuota(): void
    {
        $this->geocodingKnowsNoCity();
        $client = static::createClient();
        $client->disableReboot();

        for ($i = 0; $i < 10; ++$i) {
            $client->request('GET', '/ville/5');
            $client->request('HEAD', '/ville/6');
            $client->request('GET', '/ville/7?x='.$i);
        }
        $this->assertResponseStatusCodeSame(404);

        $client->request('GET', '/?ville=a&x=1');

        $this->assertResponseStatusCodeSame(429);
    }

    public function testTheEmptyFormIsNotLimited(): void
    {
        $client = static::createClient();
        $client->disableReboot();

        for ($i = 0; $i < 35; ++$i) {
            $client->request('GET', '/');
            $this->assertResponseIsSuccessful();
        }

        self::assertFalse($client->getResponse()->headers->has('X-RateLimit-Limit'));
        self::assertFalse($client->getResponse()->headers->has('X-RateLimit-Remaining'));
    }

    public function testAnotherAddressHasItsOwnQuota(): void
    {
        $this->geocodingKnowsNoCity();
        $client = static::createClient();
        $client->disableReboot();

        for ($i = 1; $i <= 31; ++$i) {
            $client->request('GET', '/ville/'.$i);
        }
        $this->assertResponseStatusCodeSame(429);

        $client->request('GET', '/ville/1', server: ['REMOTE_ADDR' => '203.0.113.9']);

        $this->assertResponseStatusCodeSame(404);
    }

    public function testAnIpv6NetworkSharesItsQuota(): void
    {
        $this->geocodingKnowsNoCity();
        $client = static::createClient();
        $client->disableReboot();

        // Même réseau /64, adresses différentes.
        for ($i = 1; $i <= 30; ++$i) {
            $client->request('GET', '/ville/'.$i, server: ['REMOTE_ADDR' => '2001:db8:1:2::'.dechex($i)]);
        }

        $client->request('GET', '/ville/31', server: ['REMOTE_ADDR' => '2001:db8:1:2:ffff::1']);

        $this->assertResponseStatusCodeSame(429);
    }
}
