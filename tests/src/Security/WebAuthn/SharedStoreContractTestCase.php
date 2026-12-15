<?php

declare(strict_types=1);

namespace AppTests\Security\WebAuthn;

use App\Security\WebAuthn\SharedStoreInterface;
use AppTests\AbstractTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * Le contrat de {@see SharedStoreInterface}, joué sur chaque implémentation.
 */
abstract class SharedStoreContractTestCase extends AbstractTestCase
{
    abstract protected function store(): SharedStoreInterface;

    #[Test]
    public function a_value_is_read_back_until_it_is_taken_then_only_once(): void
    {
        $store = $this->store();
        $store->put('cle_a', 'valeur', 60);

        self::assertSame('valeur', $store->get('cle_a'));
        self::assertSame('valeur', $store->take('cle_a'));
        self::assertNull($store->take('cle_a'));
        self::assertNull($store->get('cle_a'));
    }

    #[Test]
    public function an_existing_key_is_never_overwritten_by_put_if_absent(): void
    {
        $store = $this->store();

        self::assertTrue($store->putIfAbsent('cle_b', 'premier'));
        self::assertFalse($store->putIfAbsent('cle_b', 'second', 60));
        self::assertSame('premier', $store->get('cle_b'));
    }

    #[Test]
    public function compare_and_swap_replaces_only_the_expected_value(): void
    {
        $store = $this->store();
        $store->put('cle_c', 'v1');

        self::assertFalse($store->compareAndSwap('cle_c', 'autre', 'v2'));
        self::assertTrue($store->compareAndSwap('cle_c', 'v1', 'v2'));
        self::assertFalse($store->compareAndSwap('cle_c', 'v1', 'v3'));
        self::assertFalse($store->compareAndSwap('cle_absente', 'v1', 'v2'));
        self::assertSame('v2', $store->get('cle_c'));
    }
}
