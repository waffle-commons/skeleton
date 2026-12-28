<?php

declare(strict_types=1);

namespace AppTests\Security\WebAuthn;

use App\Security\WebAuthn\CacheSharedStore;
use App\Security\WebAuthn\PendingOptions;
use App\Security\WebAuthn\SharedChallengeStore;
use App\Security\WebAuthn\SharedRegistrationStore;
use AppTests\AbstractTestCase;
use PHPUnit\Framework\Attributes\Test;
use Waffle\Commons\Auth\WebAuthn\AssertionOptions;
use Waffle\Commons\Auth\WebAuthn\RegistrationOptions;
use Waffle\Commons\Cache\Adapter\ArrayCache;

/**
 * Les magasins de cérémonie (S-W1-03, S-WA-02) : les options émises sont gardées
 * côté serveur, rendues une fois, et une entrée abîmée ou un identifiant d'une autre
 * forme ne rend rien.
 */
final class SharedCeremonyStoresTest extends AbstractTestCase
{
    private const string CEREMONY = '0123456789abcdef0123456789abcdef';

    #[Test]
    public function assertion_options_are_returned_once(): void
    {
        $store = new SharedChallengeStore(new CacheSharedStore(new ArrayCache()));
        $store->remember(self::CEREMONY, new AssertionOptions('defi', '{"challenge":"defi"}'));

        $taken = $store->take(self::CEREMONY);

        self::assertNotNull($taken);
        self::assertSame('defi', $taken->challenge());
        self::assertSame('{"challenge":"defi"}', $taken->toJson());
        self::assertNull($store->take(self::CEREMONY));
    }

    #[Test]
    public function registration_options_are_returned_once(): void
    {
        $store = new SharedRegistrationStore(new CacheSharedStore(new ArrayCache()));
        $store->remember(self::CEREMONY, new RegistrationOptions('defi', '{"challenge":"defi"}'));

        self::assertSame('defi', $store->take(self::CEREMONY)?->challenge());
        self::assertNull($store->take(self::CEREMONY));
    }

    #[Test]
    public function an_identifier_of_another_shape_is_never_looked_up(): void
    {
        $challenges = new SharedChallengeStore(new CacheSharedStore(new ArrayCache()));
        $registrations = new SharedRegistrationStore(new CacheSharedStore(new ArrayCache()));

        foreach (['', 'ABC', str_repeat('g', 32), '../' . self::CEREMONY] as $invalid) {
            self::assertNull($challenges->take($invalid));
            self::assertNull($registrations->take($invalid));
        }
    }

    #[Test]
    public function a_corrupt_entry_is_dropped_rather_than_trusted(): void
    {
        $shared = new CacheSharedStore(new ArrayCache());
        $store = new SharedChallengeStore($shared);

        foreach (['pas du json', '{"challenge":42,"json":"x"}', '{"challenge":"","json":"x"}', '"chaine"'] as $raw) {
            $shared->put('challenge_' . self::CEREMONY, $raw);
            self::assertNull($store->take(self::CEREMONY));
            self::assertNull($shared->get('challenge_' . self::CEREMONY));
        }
    }

    /** Une cérémonie ne dure pas plus longtemps qu'un plafond raisonnable (cinq minutes). */
    #[Test]
    public function a_ceremony_lives_five_minutes_at_most(): void
    {
        self::assertLessThanOrEqual(300, PendingOptions::DEFAULT_TTL);
        self::assertNull(PendingOptions::decode(null));
    }
}
