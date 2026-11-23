<?php

declare(strict_types=1);

namespace AppTests\Security\WebAuthn;

use App\Security\WebAuthn\CacheSharedStore;
use App\Security\WebAuthn\SharedCredentialRepository;
use App\Security\WebAuthn\SharedStoreInterface;
use AppTests\AbstractTestCase;
use PHPUnit\Framework\Attributes\Test;
use Waffle\Commons\Auth\WebAuthn\Exception\InvalidWebAuthnRegistrationException;
use Waffle\Commons\Auth\WebAuthn\RegisteredCredential;
use Waffle\Commons\Auth\WebAuthn\SignCountCompareAndSetInterface;
use Waffle\Commons\Cache\Adapter\ArrayCache;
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
            static fn(\Waffle\Commons\Contracts\Auth\WebAuthn\RegisteredCredentialInterface $c): string => $c->credentialId(),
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

        $repository->save(new RegisteredCredential('id-1', 'k2', 'user-b', 0));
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

    /** Une écriture concurrente qui change sans cesse l'index fait échouer l'enregistrement. */
    #[Test]
    public function a_user_index_that_keeps_changing_refuses_the_save(): void
    {
        $store = $this->createStub(SharedStoreInterface::class);
        $store
            ->method('putIfAbsent')
            ->willReturnCallback(static fn(string $key): bool => str_starts_with($key, 'cred_'));
        $store->method('get')->willReturn('[]');
        $store->method('compareAndSwap')->willReturn(false);

        $this->expectException(InvalidWebAuthnRegistrationException::class);
        $this->expectExceptionMessageMatches('/a changé sans cesse/');

        new SharedCredentialRepository($store)->save(new RegisteredCredential('id-1', 'k1', 'user-a', 0));
    }

    private static function overwriteAll(CacheSharedStore $store, string $raw): void
    {
        $store->put('cred_' . substr(hash('sha256', 'id-1'), 0, 40), $raw);
        $store->put('user_' . substr(hash('sha256', 'user-a'), 0, 40), $raw === 'pas du json' ? $raw : '["id-1"]');
    }
}
