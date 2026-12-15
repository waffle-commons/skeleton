<?php

declare(strict_types=1);

namespace App\Security\WebAuthn;

use JsonException;
use Waffle\Commons\Auth\WebAuthn\AssertionOptions;
use Waffle\Commons\Contracts\Auth\WebAuthn\AssertionOptionsInterface;
use Waffle\Commons\Contracts\Auth\WebAuthn\WebAuthnChallengeStoreInterface;

/**
 * Magasin à usage unique des options d'assertion émises au début d'une connexion
 * WebAuthn — vitrine (AXE6 / AUTH-01).
 *
 * Le défi minté par `/webauthn/assert-start` est gardé dans le stockage partagé
 * contre un identifiant de cérémonie opaque, pour {@see PendingOptions::DEFAULT_TTL}
 * secondes au plus, puis consommé quand le navigateur renvoie son assertion, à la
 * requête suivante et peut-être sur un autre worker. La consommation lit et efface
 * en une opération ({@see SharedStoreInterface::take()}) : sur Redis, deux requêtes
 * concurrentes ne rejouent jamais le même défi.
 */
final readonly class SharedChallengeStore implements WebAuthnChallengeStoreInterface
{
    private const string KEY_PREFIX = 'challenge_';

    public function __construct(
        private SharedStoreInterface $store,
        private int $ttl = PendingOptions::DEFAULT_TTL,
    ) {}

    /**
     * Mémorise les options émises contre un identifiant de cérémonie (étape
     * d'émission, côté application : le contrat n'expose que la consommation).
     *
     * @throws JsonException
     */
    public function remember(string $ceremonyId, AssertionOptionsInterface $options): void
    {
        $this->store->put(
            self::KEY_PREFIX . $ceremonyId,
            PendingOptions::encode($options->challenge(), $options->toJson()),
            $this->ttl,
        );
    }

    #[\Override]
    public function take(string $ceremonyId): ?AssertionOptionsInterface
    {
        // L'identifiant vient d'un en-tête : une autre forme est inconnue, sans lecture.
        if (!PendingOptions::isCeremonyId($ceremonyId)) {
            return null;
        }

        $pending = PendingOptions::decode($this->store->take(self::KEY_PREFIX . $ceremonyId));

        return $pending === null ? null : new AssertionOptions($pending[0], $pending[1]);
    }
}
