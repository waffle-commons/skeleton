<?php

declare(strict_types=1);

namespace AppTests\Security\WebAuthn;

use App\Security\WebAuthn\CacheChallengeStore;
use AppTests\AbstractTestCase;
use PHPUnit\Framework\Attributes\Test;
use Waffle\Commons\Auth\WebAuthn\AssertionOptions;
use Waffle\Commons\Cache\Adapter\ArrayCache;
use Waffle\Commons\Contracts\Service\ResettableInterface;

/**
 * Magasin de défis WebAuthn adossé au cache partagé (AXE6 / AUTH-01).
 *
 * Le défi émis par `/webauthn/assert-start` doit survivre jusqu'à la requête
 * suivante, celle qui porte l'assertion : le magasin ne garde donc rien en
 * mémoire worker (le reset de fin de requête ne l'efface pas), et l'usage reste
 * UNIQUE (le défi est consommé à la lecture, ce qui interdit le rejeu).
 */
final class CacheChallengeStoreTest extends AbstractTestCase
{
    private const string CEREMONY = '0123456789abcdef0123456789abcdef';

    #[Test]
    public function a_remembered_challenge_is_returned_once_and_then_consumed(): void
    {
        $store = new CacheChallengeStore(new ArrayCache());
        $store->remember(self::CEREMONY, new AssertionOptions('chal-1', '{"challenge":"chal-1"}'));

        $taken = $store->take(self::CEREMONY);
        self::assertNotNull($taken);
        self::assertSame('chal-1', $taken->challenge());
        self::assertSame('{"challenge":"chal-1"}', $taken->toJson());
        // Usage unique : la seconde lecture ne rejoue rien.
        self::assertNull($store->take(self::CEREMONY));
    }

    #[Test]
    public function the_challenge_outlives_the_request_that_issued_it(): void
    {
        $cache = new ArrayCache();
        new CacheChallengeStore($cache)->remember(self::CEREMONY, new AssertionOptions('chal-2', '{"c":"chal-2"}'));

        // La requête suivante (autre instance, autre worker) lit le même cache.
        $store = new CacheChallengeStore($cache);
        self::assertNotInstanceOf(ResettableInterface::class, $store);
        self::assertSame('chal-2', $store->take(self::CEREMONY)?->challenge());
    }

    #[Test]
    public function an_unknown_or_malformed_ceremony_id_yields_nothing(): void
    {
        $store = new CacheChallengeStore(new ArrayCache());

        self::assertNull($store->take(self::CEREMONY));
        // Identifiant venu d'un en-tête : jamais une clé de cache invalide qui lèverait.
        self::assertNull($store->take('{../clé}'));
    }

    #[Test]
    public function a_corrupt_entry_is_dropped_rather_than_trusted(): void
    {
        $cache = new ArrayCache();
        $cache->set(CacheChallengeStore::KEY_PREFIX . self::CEREMONY, ['challenge' => 42]);

        self::assertNull(new CacheChallengeStore($cache)->take(self::CEREMONY));
        self::assertFalse($cache->has(CacheChallengeStore::KEY_PREFIX . self::CEREMONY));
    }
}
