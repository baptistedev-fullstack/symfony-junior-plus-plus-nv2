<?php

namespace App\Tests\Cache;

use Predis\Client;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Un Redis muet (réseau coupé, processus figé) ne doit pas bloquer le site : sans délai, Symfony attend 30 s la
 * connexion et ne limite pas la lecture. Les délais vivent dans la configuration, donc sous n'importe quel REDIS_URL
 * (celui de .env, de Compose ou de la Symfony CLI).
 */
final class RedisTimeoutTest extends KernelTestCase
{
    public function testRedisConnectionHasShortConnectAndReadTimeouts(): void
    {
        $redis = self::getContainer()->get('test.redis');

        // Toujours Predis : avec l'extension PHP « redis » chargée (la CI GitHub, la plupart des serveurs), createConnection()
        // choisirait \Redis, qui se connecte dès sa création : Redis coupé, la page donnerait une 500.
        self::assertInstanceOf(Client::class, $redis);
        self::assertFalse($redis->getConnection()->isConnected(), 'La connexion ne doit pas s\'ouvrir à la création du service.');
        $parameters = $redis->getConnection()->getParameters();
        // « timeout » : la connexion ; « read_write_timeout » : chaque lecture et chaque écriture (options « timeout » et
        // « read_timeout » de RedisAdapter::createConnection(), traduites par RedisTrait pour Predis).
        self::assertEqualsWithDelta(0.1, (float) $parameters->timeout, 0.0001);
        self::assertEqualsWithDelta(0.1, (float) $parameters->read_write_timeout, 0.0001);
    }

    public function testTheTimeoutsSurviveAnotherRedisUrl(): void
    {
        // Compose et la Symfony CLI fournissent leur propre REDIS_URL, sans délai.
        $_SERVER['REDIS_URL'] = $_ENV['REDIS_URL'] = 'redis://redis.example:6379';
        putenv('REDIS_URL=redis://redis.example:6379');
        try {
            self::bootKernel();
            $parameters = self::getContainer()->get('test.redis')->getConnection()->getParameters();

            self::assertSame('redis.example', $parameters->host);
            self::assertEqualsWithDelta(0.1, (float) $parameters->timeout, 0.0001);
            self::assertEqualsWithDelta(0.1, (float) $parameters->read_write_timeout, 0.0001);
        } finally {
            unset($_SERVER['REDIS_URL'], $_ENV['REDIS_URL']);
            putenv('REDIS_URL');
        }
    }
}
