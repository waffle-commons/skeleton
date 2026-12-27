<?php

declare(strict_types=1);

namespace AppTests\Fixture;

use App\Factory\RedisPoolFactory;
use PHPUnit\Framework\Assert;
use Redis;
use Throwable;

/**
 * Le Redis des tests qui en exigent un vivant : son DSN vient de la variable
 * d'environnement REDIS_DSN (défaut non forcé dans phpunit.xml), jamais d'un hôte
 * écrit en dur dans un test. Injoignable, le test est ignoré avec un message clair.
 *
 * Chaque test écrit sous son propre préfixe aléatoire `waffle:test:<hasard>:`,
 * jamais sous les préfixes fixes de l'application, et l'efface ensuite
 * ({@see self::purge()}) : la suite ne laisse aucune clé dans le Redis partagé.
 */
final class TestRedis
{
    /** Racine de tous les préfixes de test : rien d'autre n'est jamais écrit. */
    public const string ROOT = 'waffle:test:';

    /** Le DSN de REDIS_DSN, ou le test est ignoré quand il manque ou ne répond pas. */
    public static function dsn(): string
    {
        $dsn = getenv('REDIS_DSN');
        if (!is_string($dsn) || $dsn === '') {
            Assert::markTestSkipped('REDIS_DSN est vide : ce test exige un Redis vivant.');
        }

        try {
            $pool = RedisPoolFactory::create($dsn);
            $lease = $pool->acquire();
            $pool->release($lease);
        } catch (Throwable) {
            Assert::markTestSkipped('Le Redis de REDIS_DSN est injoignable : ce test exige un Redis vivant.');
        }

        return $dsn;
    }

    /** L'hôte et le port de REDIS_DSN (`hôte:port`), pour composer des DSN dérivés. */
    public static function authority(): string
    {
        $parts = parse_url(self::dsn());

        return (
            (is_array($parts) ? $parts['host'] ?? '127.0.0.1' : '127.0.0.1')
            . ':'
            . (string) (is_array($parts) ? $parts['port'] ?? 6379 : 6379)
        );
    }

    /** Un préfixe neuf, propre à un test : `waffle:test:<hasard>:`. */
    public static function prefix(): string
    {
        return self::ROOT . bin2hex(random_bytes(8)) . ':';
    }

    /**
     * Efface toutes les clés sous `$prefix`, qui doit être un préfixe de test.
     *
     * @return int Le nombre de clés effacées.
     */
    public static function purge(string $prefix): int
    {
        Assert::assertStringStartsWith(self::ROOT, $prefix);

        return self::run(static function (Redis $redis) use ($prefix): int {
            $keys = self::keys($redis, $prefix);
            if ($keys === []) {
                return 0;
            }

            $deleted = $redis->del($keys);

            return is_int($deleted) ? $deleted : 0;
        });
    }

    /** Le nombre de clés sous `$prefix`. */
    public static function count(string $prefix): int
    {
        return self::run(static fn(Redis $redis): int => count(self::keys($redis, $prefix)));
    }

    /** Le nombre de clés sous `$prefix` qui ne s'effacent jamais d'elles-mêmes. */
    public static function persistent(string $prefix): int
    {
        return self::run(static function (Redis $redis) use ($prefix): int {
            $persistent = 0;
            foreach (self::keys($redis, $prefix) as $key) {
                $persistent += $redis->ttl($key) === -1 ? 1 : 0;
            }

            return $persistent;
        });
    }

    /** @return list<string> */
    private static function keys(Redis $redis, string $prefix): array
    {
        // KEYS suffit ici : un préfixe de test ne couvre qu'une poignée de clés.
        $keys = $redis->keys($prefix . '*');

        return is_array($keys) ? array_values(array_filter($keys, is_string(...))) : [];
    }

    /** @param callable(Redis): int $command */
    private static function run(callable $command): int
    {
        $pool = RedisPoolFactory::create(self::dsn());
        $lease = $pool->acquire();
        try {
            $client = $lease->client();
            Assert::assertInstanceOf(Redis::class, $client);

            return $command($client);
        } finally {
            $pool->release($lease);
        }
    }
}
