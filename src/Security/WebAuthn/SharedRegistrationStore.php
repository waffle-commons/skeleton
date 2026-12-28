<?php

declare(strict_types=1);

namespace App\Security\WebAuthn;

use JsonException;
use Waffle\Commons\Auth\WebAuthn\RegistrationOptions;
use Waffle\Commons\Contracts\Auth\WebAuthn\RegistrationOptionsInterface;
use Waffle\Commons\Contracts\Auth\WebAuthn\WebAuthnRegistrationStoreInterface;

/**
 * Magasin à usage unique des options d'enrôlement émises par
 * `/webauthn/register-start` (S-WA-02) : le jumeau d'enregistrement de
 * {@see SharedChallengeStore}. Le défi, le handle utilisateur et l'exigence de
 * vérification restent côté serveur ; `WebAuthnCeremony::completeRegistration()`
 * les rejoue par l'identifiant de cérémonie, une seule fois.
 */
final readonly class SharedRegistrationStore implements WebAuthnRegistrationStoreInterface
{
    private const string KEY_PREFIX = 'registration_';

    public function __construct(
        private SharedStoreInterface $store,
        private int $ttl = PendingOptions::DEFAULT_TTL,
    ) {}

    /** @throws JsonException */
    public function remember(string $ceremonyId, RegistrationOptionsInterface $options): void
    {
        $this->store->put(
            self::KEY_PREFIX . $ceremonyId,
            PendingOptions::encode($options->challenge(), $options->toJson()),
            $this->ttl,
        );
    }

    #[\Override]
    public function take(string $ceremonyId): ?RegistrationOptionsInterface
    {
        if (!PendingOptions::isCeremonyId($ceremonyId)) {
            return null;
        }

        $pending = PendingOptions::decode($this->store->take(self::KEY_PREFIX . $ceremonyId));

        return $pending === null ? null : new RegistrationOptions($pending[0], $pending[1]);
    }
}
