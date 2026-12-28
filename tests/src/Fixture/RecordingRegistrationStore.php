<?php

declare(strict_types=1);

namespace AppTests\Fixture;

use Waffle\Commons\Contracts\Auth\WebAuthn\RegistrationOptionsInterface;
use Waffle\Commons\Contracts\Auth\WebAuthn\WebAuthnRegistrationStoreInterface;

/**
 * Magasin d'enrôlement espion des tests : délègue au vrai magasin et retient, pour
 * chaque `take()`, si les options gardées ont été retrouvées. Les gabarits de
 * production masquent le détail des erreurs dans la réponse : ce relevé prouve, lui,
 * quelle branche de la cérémonie a refusé la requête.
 */
final class RecordingRegistrationStore implements WebAuthnRegistrationStoreInterface
{
    /** @var list<bool> Vrai quand les options ont été retrouvées (et consommées). */
    public private(set) array $found = [];

    public function __construct(
        private readonly WebAuthnRegistrationStoreInterface $inner,
    ) {}

    #[\Override]
    public function take(string $ceremonyId): ?RegistrationOptionsInterface
    {
        $options = $this->inner->take($ceremonyId);
        $this->found[] = $options !== null;

        return $options;
    }
}
