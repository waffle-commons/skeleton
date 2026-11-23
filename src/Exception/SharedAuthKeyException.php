<?php

declare(strict_types=1);

namespace App\Exception;

use RuntimeException;

/**
 * S-A04-03 : en production, deux clés du pont égales, ou une clé égale au secret
 * racine WAFFLE_AUTH_SECRET, arrêtent le démarrage. Chaque usage veut sa propre clé :
 * une clé partagée ferait d'une signature d'un usage une signature valable d'un autre.
 * Le message nomme les variables, jamais la valeur.
 */
final class SharedAuthKeyException extends RuntimeException
{
    /**
     * @param list<string> $collisions Chaque entrée nomme deux variables de même valeur.
     */
    public static function forCollisions(array $collisions, string $legacyFlag): self
    {
        return new self(sprintf(
            'Clés du pont d\'authentification partagées en production : %s. Chaque usage veut sa propre '
            . 'clé : videz la surcharge pour que sa clé dérive de WAFFLE_AUTH_SECRET, ou générez-en une '
            . '(openssl rand -hex 32). Pour un pair qui signe encore ses assertions avec le secret brut, '
            . 'seule la clé d\'assertion peut valoir WAFFLE_AUTH_SECRET, derrière « %s: true ».',
            implode(' ; ', $collisions),
            $legacyFlag,
        ));
    }
}
