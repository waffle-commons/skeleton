<?php

declare(strict_types=1);

namespace AppTests\Security\WebAuthn;

use App\Security\WebAuthn\CacheSharedStore;
use App\Security\WebAuthn\SharedCredentialRepository;
use App\Security\WebAuthn\SharedStoreInterface;
use App\Security\WebAuthn\SignCountRegressionException;
use AppTests\AbstractTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Waffle\Commons\Auth\WebAuthn\Exception\InvalidWebAuthnRegistrationException;
use Waffle\Commons\Auth\WebAuthn\RegisteredCredential;
use Waffle\Commons\Cache\Adapter\ArrayCache;
use Waffle\Commons\Contracts\Auth\WebAuthn\Exception\InvalidWebAuthnAssertionExceptionInterface;
use Waffle\Commons\Contracts\Auth\WebAuthn\SignCountCompareAndSetInterface;
use Waffle\Commons\Contracts\Service\ResettableInterface;

/**
 * Le dépôt de passkeys de référence (S-W1-03, S-WA-03) : dans le stockage partagé,
 * il survit au reset de fin de requête et à un changement de worker, n'enregistre un
 * identifiant qu'une fois et avance le compteur par comparaison et remplacement.
 */
final class SharedCredentialRepositoryTest extends AbstractTestCase
{
    #[Test]
    public function a_passkey_registered_by_one_worker_is_found_by_another(): void
    {
        $store = new CacheSharedStore(new ArrayCache());
        // Clé binaire (COSE) : elle doit revenir à l'octet près.
        $key = random_bytes(77);

        new SharedCredentialRepository($store)->save(
            new RegisteredCredential(
                'id-1',
                $key,
                'user-a',
                3,
                [
                    'internal',
                ],
            ),
        );
        $other = new SharedCredentialRepository($store);
        $found = $other->findByCredentialId('id-1');

        self::assertNotNull($found);
        self::assertSame($key, $found->publicKey());
        self::assertSame('user-a', $found->userHandle());
        self::assertSame(3, $found->signCount());
        self::assertSame(['internal'], $found->transports());
        self::assertNotInstanceOf(ResettableInterface::class, $other);
    }

    #[Test]
    public function the_passkeys_of_a_user_are_listed(): void
    {
        $repository = new SharedCredentialRepository(new CacheSharedStore(new ArrayCache()));
        $repository->save(new RegisteredCredential('id-1', 'k1', 'user-a', 0));
        $repository->save(new RegisteredCredential('id-2', 'k2', 'user-a', 0));
        $repository->save(new RegisteredCredential('id-3', 'k3', 'user-b', 0));

        $ids = array_map(
            static fn(
                \Waffle\Commons\Contracts\Auth\WebAuthn\RegisteredCredentialInterface $c,
            ): string => $c->credentialId(),
            $repository->findByUserHandle('user-a'),
        );

        self::assertSame(['id-1', 'id-2'], $ids);
        self::assertSame([], $repository->findByUserHandle('inconnu'));
    }

    #[Test]
    public function a_credential_id_is_registered_once(): void
    {
        $repository = new SharedCredentialRepository(new CacheSharedStore(new ArrayCache()));
        $repository->save(new RegisteredCredential('id-1', 'k1', 'user-a', 0));

        $this->expectException(InvalidWebAuthnRegistrationException::class);
        $this->expectExceptionMessage('Cet identifiant WebAuthn est déjà enregistré.');

        try {
            $repository->save(new RegisteredCredential('id-1', 'k2', 'user-b', 0));
        } finally {
            // Le refus ne donne rien au second utilisateur, et ne retire rien au premier.
            self::assertSame([], $repository->findByUserHandle('user-b'));
            self::assertCount(1, $repository->findByUserHandle('user-a'));
        }
    }

    #[Test]
    public function the_sign_count_advances_only_from_the_expected_value(): void
    {
        $repository = new SharedCredentialRepository(new CacheSharedStore(new ArrayCache()));
        self::assertInstanceOf(SignCountCompareAndSetInterface::class, $repository);
        $repository->save(new RegisteredCredential('id-1', 'k1', 'user-a', 5));

        self::assertTrue($repository->compareAndSetSignCount('id-1', 5, 6));
        // Une seconde assertion qui a lu 5 en même temps perd la course.
        self::assertFalse($repository->compareAndSetSignCount('id-1', 5, 6));
        self::assertFalse($repository->compareAndSetSignCount('inconnu', 0, 1));
        self::assertSame(6, $repository->findByCredentialId('id-1')?->signCount());

        $repository->updateSignCount('id-1', 9);
        $repository->updateSignCount('inconnu', 9);
        self::assertSame(9, $repository->findByCredentialId('id-1')?->signCount());
        self::assertNull($repository->findByCredentialId('inconnu'));
    }

    /**
     * S-WA-03 : le compteur ne recule jamais et ne reste jamais sur place, sauf 0 sur
     * un 0 stocké (authentificateur sans compteur) ; 0 sur une valeur non nulle n'est
     * jamais valide.
     *
     * @return iterable<string, array{int, int}>
     */
    public static function nonIncreasingSignCounts(): iterable
    {
        yield 'valeur inférieure' => [6, 5];
        yield 'valeur égale' => [6, 6];
        yield '0 sur une valeur non nulle' => [6, 0];
        yield 'valeur négative sur 0' => [0, -1];
    }

    #[Test]
    #[DataProvider('nonIncreasingSignCounts')]
    public function update_sign_count_refuses_a_counter_that_does_not_advance(int $stored, int $next): void
    {
        $repository = new SharedCredentialRepository(new CacheSharedStore(new ArrayCache()));
        $repository->save(new RegisteredCredential('id-1', 'k1', 'user-a', $stored));

        try {
            $repository->updateSignCount('id-1', $next);
            self::fail('Un compteur qui n\'avance pas doit être refusé.');
        } catch (SignCountRegressionException $exception) {
            self::assertInstanceOf(InvalidWebAuthnAssertionExceptionInterface::class, $exception);
            self::assertSame(401, $exception->getCode());
            self::assertStringContainsString('compteur de signatures', $exception->getMessage());
        }

        self::assertSame($stored, $repository->findByCredentialId('id-1')?->signCount());
    }

    #[Test]
    #[DataProvider('nonIncreasingSignCounts')]
    public function compare_and_set_refuses_a_counter_that_does_not_advance(int $stored, int $next): void
    {
        $repository = new SharedCredentialRepository(new CacheSharedStore(new ArrayCache()));
        $repository->save(new RegisteredCredential('id-1', 'k1', 'user-a', $stored));

        self::assertFalse($repository->compareAndSetSignCount('id-1', $stored, $next));
        self::assertSame($stored, $repository->findByCredentialId('id-1')?->signCount());
    }

    #[Test]
    public function a_counterless_authenticator_keeps_its_zero(): void
    {
        $repository = new SharedCredentialRepository(new CacheSharedStore(new ArrayCache()));
        $repository->save(new RegisteredCredential('id-1', 'k1', 'user-a', 0));

        $repository->updateSignCount('id-1', 0);
        self::assertTrue($repository->compareAndSetSignCount('id-1', 0, 0));
        self::assertSame(0, $repository->findByCredentialId('id-1')?->signCount());

        $repository->updateSignCount('id-1', 1);
        self::assertSame(1, $repository->findByCredentialId('id-1')?->signCount());
    }

    /** Une écriture concurrente entre la lecture et l'écriture est relue, puis jugée à nouveau. */
    #[Test]
    public function update_sign_count_rechecks_after_a_concurrent_write(): void
    {
        $store = new CacheSharedStore(new ArrayCache());
        $repository = new SharedCredentialRepository($store);
        $repository->save(new RegisteredCredential('id-1', 'k1', 'user-a', 5));
        $racing = new SharedCredentialRepository($store);

        $flaky = $this->createStub(SharedStoreInterface::class);
        $flaky->method('get')->willReturnCallback($store->get(...));
        $flaky
            ->method('compareAndSwap')
            ->willReturnCallback(static function (string $key, string $expected, string $value) use (
                $store,
                $racing,
            ): bool {
                // Une assertion concurrente avance le compteur à 7 juste avant l'écriture.
                if ($racing->findByCredentialId('id-1')?->signCount() === 5) {
                    $racing->updateSignCount('id-1', 7);
                }

                return $store->compareAndSwap($key, $expected, $value);
            });

        $this->expectException(SignCountRegressionException::class);

        try {
            new SharedCredentialRepository($flaky)->updateSignCount('id-1', 6);
        } finally {
            self::assertSame(7, $repository->findByCredentialId('id-1')?->signCount());
        }
    }

    /** Une écriture concurrente qui change sans cesse le compteur fait échouer la mise à jour. */
    #[Test]
    public function a_sign_count_that_keeps_changing_refuses_the_update(): void
    {
        $store = new CacheSharedStore(new ArrayCache());
        new SharedCredentialRepository($store)->save(new RegisteredCredential('id-1', 'k1', 'user-a', 5));

        $flaky = $this->createStub(SharedStoreInterface::class);
        $flaky->method('get')->willReturnCallback($store->get(...));
        $flaky->method('compareAndSwap')->willReturn(false);

        $this->expectException(SignCountRegressionException::class);
        $this->expectExceptionMessageMatches('/a changé sans cesse/');

        new SharedCredentialRepository($flaky)->updateSignCount('id-1', 6);
    }

    /** Une entrée abîmée n'est jamais crue. */
    #[Test]
    public function a_corrupt_entry_is_not_a_passkey(): void
    {
        $store = new CacheSharedStore(new ArrayCache());
        $repository = new SharedCredentialRepository($store);
        $repository->save(new RegisteredCredential('id-1', 'k1', 'user-a', 0));

        foreach ([
            'pas du json',
            '{"id":"id-1"}',
            '{"id":"id-1","key":"%%%","user":"u","count":0,"transports":[]}',
        ] as $raw) {
            self::overwriteAll($store, $raw);
            self::assertNull($repository->findByCredentialId('id-1'));
            self::assertSame([], $repository->findByUserHandle('user-a'));
            self::assertFalse($repository->compareAndSetSignCount('id-1', 0, 1));
        }
    }

    /**
     * Une écriture concurrente qui change sans cesse l'index fait échouer l'enregistrement,
     * et la passkey refusée n'est écrite nulle part (M-app-06).
     */
    #[Test]
    public function a_user_index_that_keeps_changing_refuses_the_save(): void
    {
        $written = [];
        $store = $this->createStub(SharedStoreInterface::class);
        $store
            ->method('putIfAbsent')
            ->willReturnCallback(static function (string $key) use (&$written): bool {
                $written[] = $key;

                return true;
            });
        $store->method('get')->willReturn('[]');
        $store->method('compareAndSwap')->willReturn(false);

        $this->expectException(InvalidWebAuthnRegistrationException::class);
        $this->expectExceptionMessageMatches('/a changé sans cesse/');

        try {
            new SharedCredentialRepository($store)->save(new RegisteredCredential('id-1', 'k1', 'user-a', 0));
        } finally {
            self::assertSame([], $written);
        }
    }

    /** La durée de vie du dépôt porte sur la passkey et sur l'index de son utilisateur. */
    #[Test]
    public function a_lifetime_covers_the_passkey_and_its_index(): void
    {
        foreach ([SharedCredentialRepository::DEMO_TTL, null] as $lifetime) {
            $lifetimes = [];
            $store = $this->createStub(SharedStoreInterface::class);
            $store
                ->method('putIfAbsent')
                ->willReturnCallback(static function (string $key, string $value, ?int $ttl = null) use (
                    &$lifetimes,
                ): bool {
                    $lifetimes[substr($key, 0, 5)] = $ttl;

                    return $value !== '';
                });

            new SharedCredentialRepository($store, $lifetime)->save(
                new RegisteredCredential('id-1', 'k1', 'user-a', 0),
            );

            self::assertSame(['user_' => $lifetime, 'cred_' => $lifetime], $lifetimes);
        }
    }

    private static function overwriteAll(CacheSharedStore $store, string $raw): void
    {
        $store->put('cred_' . substr(hash('sha256', 'id-1'), 0, 40), $raw);
        $store->put('user_' . substr(hash('sha256', 'user-a'), 0, 40), $raw === 'pas du json' ? $raw : '["id-1"]');
    }
}
