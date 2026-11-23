<?php

declare(strict_types=1);

namespace App\Security\WebAuthn;

use Redis;
use Waffle\Commons\Contracts\Data\Connection\RedisConnectionInterface;
use Waffle\Commons\Data\Connection\RedisConnectionPool;
use Waffle\Commons\Data\Exception\DatabaseException;

/**
 * {@see SharedStoreInterface} sur Redis : chaque opération est une commande atomique
 * (GETDEL, SET NX, un script Lua pour la comparaison), si bien que deux workers ne
 * consomment jamais le même défi et qu'une passkey n'est enregistrée qu'une fois.
 *
 * Toutes les clés vivent sous `$prefix`. Le client est emprunté au pool phpredis le
 * temps d'une commande, puis rendu.
 */
final readonly class RedisSharedStore implements SharedStoreInterface
{
    public const string DEFAULT_PREFIX = 'waffle:webauthn:';

    /** Remplace la valeur si elle vaut encore ARGV[1], en gardant son expiration. */
    private const string COMPARE_AND_SWAP = <<<'LUA'
        if redis.call('GET', KEYS[1]) == ARGV[1] then
            redis.call('SET', KEYS[1], ARGV[2], 'KEEPTTL')
            return 1
        end
        return 0
        LUA;

    public function __construct(
        private RedisConnectionPool $pool,
        private string $prefix = self::DEFAULT_PREFIX,
    ) {}

    #[\Override]
    public function get(string $key): ?string
    {
        $lease = $this->pool->acquire();
        try {
            $reply = self::redis($lease)->get($this->prefix . $key);
        } finally {
            $this->pool->release($lease);
        }

        return is_string($reply) ? $reply : null;
    }

    #[\Override]
    public function put(string $key, string $value, ?int $ttl = null): void
    {
        $lease = $this->pool->acquire();
        try {
            self::redis($lease)->set($this->prefix . $key, $value, $ttl === null ? [] : ['ex' => $ttl]);
        } finally {
            $this->pool->release($lease);
        }
    }

    #[\Override]
    public function putIfAbsent(string $key, string $value, ?int $ttl = null): bool
    {
        $options = $ttl === null ? ['nx'] : ['nx', 'ex' => $ttl];
        $lease = $this->pool->acquire();
        try {
            return self::redis($lease)->set($this->prefix . $key, $value, $options) === true;
        } finally {
            $this->pool->release($lease);
        }
    }

    #[\Override]
    public function take(string $key): ?string
    {
        $lease = $this->pool->acquire();
        try {
            $reply = self::redis($lease)->getDel($this->prefix . $key);
        } finally {
            $this->pool->release($lease);
        }

        return is_string($reply) ? $reply : null;
    }

    #[\Override]
    public function compareAndSwap(string $key, string $expected, string $value): bool
    {
        $lease = $this->pool->acquire();
        try {
            return self::redis($lease)->eval(self::COMPARE_AND_SWAP, [$this->prefix . $key, $expected, $value], 1)
            === 1;
        } finally {
            $this->pool->release($lease);
        }
    }

    /** @throws DatabaseException Le pool n'a pas prêté de client phpredis. */
    private static function redis(RedisConnectionInterface $lease): Redis
    {
        $client = $lease->client();
        if (!$client instanceof Redis) {
            throw new DatabaseException('Le magasin WebAuthn exige un client phpredis.');
        }

        return $client;
    }
}
