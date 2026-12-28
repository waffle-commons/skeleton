<?php

declare(strict_types=1);

namespace AppTests\Security\WebAuthn;

use App\Security\WebAuthn\CacheSharedStore;
use App\Security\WebAuthn\SharedStoreInterface;
use PHPUnit\Framework\Attributes\Test;
use Waffle\Commons\Cache\Adapter\ArrayCache;
use Waffle\Commons\Contracts\Cache\CacheInterface;

/**
 * Le stockage partagé sur le cache PSR-16 : une valeur dont l'effacement échoue
 * n'est jamais rendue (usage unique, S-W1-03).
 */
final class CacheSharedStoreTest extends SharedStoreContractTestCase
{
    #[\Override]
    protected function store(): SharedStoreInterface
    {
        return new CacheSharedStore(new ArrayCache());
    }

    #[Test]
    public function a_value_whose_delete_failed_is_refused(): void
    {
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('get')->willReturn('defi');
        $cache->method('delete')->willReturn(false);

        self::assertNull(new CacheSharedStore($cache)->take('cle'));
    }

    #[Test]
    public function a_non_string_entry_is_not_a_value(): void
    {
        $cache = new ArrayCache();
        $cache->set(CacheSharedStore::KEY_PREFIX . 'cle', ['pas' => 'une chaîne']);

        self::assertNull(new CacheSharedStore($cache)->get('cle'));
        self::assertNull(new CacheSharedStore($cache)->take('cle'));
        self::assertFalse($cache->has(CacheSharedStore::KEY_PREFIX . 'cle'));
    }
}
