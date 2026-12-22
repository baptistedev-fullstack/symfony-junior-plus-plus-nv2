<?php

namespace App\Tests\Support;

use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

/**
 * Un cache dont chaque appel échoue : Redis coupé, vu depuis le code qui s'en sert.
 */
final class BrokenCachePool implements CacheItemPoolInterface, TagAwareCacheInterface
{
    public function getItem(string $key): CacheItemInterface
    {
        throw $this->down();
    }

    /** @return iterable<string, CacheItemInterface> */
    public function getItems(array $keys = []): iterable
    {
        throw $this->down();
    }

    public function hasItem(string $key): bool
    {
        throw $this->down();
    }

    public function clear(string $prefix = ''): bool
    {
        throw $this->down();
    }

    public function deleteItem(string $key): bool
    {
        throw $this->down();
    }

    public function deleteItems(array $keys): bool
    {
        throw $this->down();
    }

    public function save(CacheItemInterface $item): bool
    {
        throw $this->down();
    }

    public function saveDeferred(CacheItemInterface $item): bool
    {
        throw $this->down();
    }

    public function commit(): bool
    {
        throw $this->down();
    }

    /** @param array<string, mixed>|null $metadata */
    public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed
    {
        throw $this->down();
    }

    public function delete(string $key): bool
    {
        throw $this->down();
    }

    public function invalidateTags(array|string $tags): bool
    {
        throw $this->down();
    }

    private function down(): \RuntimeException
    {
        return new \RuntimeException('Connection refused (Redis)');
    }
}
