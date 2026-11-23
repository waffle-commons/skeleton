<?php

declare(strict_types=1);

namespace App\Security\WebAuthn;

use Waffle\Commons\Contracts\Cache\CacheInterface;

/**
 * {@see SharedStoreInterface} sur le cache PSR-16 : pour le cache `file`, ou les
 * tests. PSR-16 n'a pas de commande atomique : la lecture et l'effacement de
 * {@see self::take()} sont deux commandes, et une valeur dont l'effacement échoue
 * n'est pas rendue. Deux workers qui lisent le même défi au même instant pourraient
 * encore le consommer tous les deux, et {@see self::compareAndSwap()} (une lecture,
 * puis une écriture) laisser passer une écriture concurrente. Ce stockage ne sert
 * qu'en dev et en test : en production, WebAuthnFactory exige Redis
 * ({@see RedisSharedStore}, `waffle.cache.adapter: redis`) et refuse sinon de démarrer.
 */
final readonly class CacheSharedStore implements SharedStoreInterface
{
    /** Préfixe des entrées dans le cache (avant le préfixe propre à l'adaptateur). */
    public const string KEY_PREFIX = 'webauthn_';

    public function __construct(
        private CacheInterface $cache,
    ) {}

    #[\Override]
    public function get(string $key): ?string
    {
        $value = $this->cache->get(self::KEY_PREFIX . $key);

        return is_string($value) ? $value : null;
    }

    #[\Override]
    public function put(string $key, string $value, ?int $ttl = null): void
    {
        $this->cache->set(self::KEY_PREFIX . $key, $value, $ttl);
    }

    #[\Override]
    public function putIfAbsent(string $key, string $value, ?int $ttl = null): bool
    {
        if ($this->cache->has(self::KEY_PREFIX . $key)) {
            return false;
        }

        return $this->cache->set(self::KEY_PREFIX . $key, $value, $ttl);
    }

    #[\Override]
    public function take(string $key): ?string
    {
        $value = $this->cache->get(self::KEY_PREFIX . $key);
        // Usage unique : la valeur n'est rendue que si l'effacement a eu lieu.
        if (!$this->cache->delete(self::KEY_PREFIX . $key)) {
            return null;
        }

        return is_string($value) ? $value : null;
    }

    #[\Override]
    public function compareAndSwap(string $key, string $expected, string $value): bool
    {
        if ($this->get($key) !== $expected) {
            return false;
        }

        return $this->cache->set(self::KEY_PREFIX . $key, $value);
    }
}
