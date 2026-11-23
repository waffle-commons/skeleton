<?php

declare(strict_types=1);

namespace App\Exception;

use RuntimeException;

/**
 * S-WA-03 : en production, WebAuthn exige un stockage partagé atomique. Le cache
 * PSR-16 (`array`, `file`) lit puis écrit en deux commandes : deux assertions
 * concurrentes d'un authentificateur cloné y passeraient toutes les deux et le
 * compteur de signatures pourrait reculer. Le démarrage est refusé (fail-closed).
 */
final class NonAtomicWebAuthnStoreException extends RuntimeException
{
    public static function forAdapter(string $adapter): self
    {
        return new self(sprintf(
            'WebAuthn exige un stockage atomique en production : le cache « %s » lit puis écrit en '
            . 'deux commandes, et deux assertions concurrentes pourraient faire reculer le compteur '
            . 'de signatures. Utilisez l\'adaptateur redis (waffle.cache.adapter: redis). Seuls '
            . 'les environnements dev et test acceptent un autre cache.',
            $adapter,
        ));
    }
}
