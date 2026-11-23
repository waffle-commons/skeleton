<?php

declare(strict_types=1);

namespace AppTests\Security\WebAuthn;

use App\Factory\RedisPoolFactory;
use App\Security\WebAuthn\RedisSharedStore;
use App\Security\WebAuthn\SharedStoreInterface;
use AppTests\Fixture\TestRedis;
use PHPUnit\Framework\Attributes\Test;

/**
 * Le stockage partagé sur Redis (GETDEL, SET NX, script de comparaison), sous un
 * préfixe `waffle:test:<hasard>:` propre au test et effacé ensuite.
 */
final class RedisSharedStoreTest extends SharedStoreContractTestCase
{
    private ?string $prefix = null;

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->prefix !== null) {
            TestRedis::purge($this->prefix);
            $this->prefix = null;
        }
    }

    #[\Override]
    protected function store(): SharedStoreInterface
    {
        $this->prefix ??= TestRedis::prefix();

        return new RedisSharedStore(RedisPoolFactory::create(TestRedis::dsn()), $this->prefix);
    }

    #[Test]
    public function every_key_lives_under_the_prefix(): void
    {
        $store = $this->store();
        $prefix = $this->prefix;
        self::assertIsString($prefix);

        $store->put('defi', 'x', 60);
        $store->putIfAbsent('passkey', 'y');

        self::assertSame(2, TestRedis::count($prefix));
    }

    /** Deux workers sur un même Redis : la valeur n'est consommée qu'une fois. */
    #[Test]
    public function two_stores_on_one_redis_consume_a_value_once(): void
    {
        $first = $this->store();
        $second = $this->store();
        $first->put('defi', 'valeur', 60);

        self::assertSame('valeur', $second->take('defi'));
        self::assertNull($first->take('defi'));
    }
}
