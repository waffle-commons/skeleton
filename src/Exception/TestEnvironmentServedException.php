<?php

declare(strict_types=1);

namespace App\Exception;

use RuntimeException;

/**
 * GW-06 : le contrôleur frontal ne sert jamais une application réglée sur APP_ENV=test.
 * Cet environnement est réservé à la suite de tests ; servi, il assouplirait les
 * garde-fous de production comme le développement (debug accepté, liste d'hôtes de
 * confiance vide acceptée). Le démarrage est refusé (fail-closed).
 */
final class TestEnvironmentServedException extends RuntimeException
{
    public static function create(): self
    {
        return new self(
            'APP_ENV=test est réservé à la suite de tests : public/index.php refuse de servir '
            . 'l\'application dans cet environnement, qui accepte le debug et une liste d\'hôtes de '
            . 'confiance vide. Positionnez APP_ENV=dev pour développer, prod pour servir en production.',
        );
    }
}
