<?php

declare(strict_types=1);

namespace App\Security\WebAuthn;

use JsonException;
use Waffle\Commons\Contracts\Auth\WebAuthn\CredentialRepositoryInterface;
use Waffle\Commons\Contracts\Auth\WebAuthn\RegisteredCredentialInterface;

/**
 * Le dépôt de passkeys de référence sur un stockage sans comparaison atomique
 * (S-WA-03) : le cache PSR-16 de {@see CacheSharedStore} lit puis écrit en deux
 * commandes, si bien qu'une comparaison et un remplacement concurrents pourraient
 * passer tous les deux et faire reculer le compteur.
 *
 * Ce dépôt délègue tout à {@see SharedCredentialRepository}, mais n'implémente pas
 * `SignCountCompareAndSetInterface` : il ne promet pas une atomicité qu'il n'a pas.
 * L'authenticator le voit, l'écrit dans le journal au démarrage du worker, puis
 * avance le compteur par `updateSignCount()`, qui refuse un compteur qui n'avance pas
 * sur la valeur lue, sans empêcher une écriture concurrente de le faire reculer. Il ne
 * sert donc qu'en dev et en test : la production exige Redis
 * (`waffle.cache.adapter: redis`, sinon le démarrage est refusé), où le dépôt complet sert.
 */
final readonly class PlainWriteCredentialRepository implements CredentialRepositoryInterface
{
    public function __construct(
        private SharedCredentialRepository $inner,
    ) {}

    #[\Override]
    public function findByCredentialId(string $credentialId): ?RegisteredCredentialInterface
    {
        return $this->inner->findByCredentialId($credentialId);
    }

    /**
     * @return list<RegisteredCredentialInterface>
     */
    #[\Override]
    public function findByUserHandle(string $userHandle): array
    {
        return $this->inner->findByUserHandle($userHandle);
    }

    /** @throws JsonException */
    #[\Override]
    public function save(RegisteredCredentialInterface $credential): void
    {
        $this->inner->save($credential);
    }

    /**
     * @throws SignCountRegressionException Le compteur n'avance pas.
     * @throws JsonException
     */
    #[\Override]
    public function updateSignCount(string $credentialId, int $signCount): void
    {
        $this->inner->updateSignCount($credentialId, $signCount);
    }
}
