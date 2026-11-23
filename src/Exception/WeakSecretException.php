<?php

declare(strict_types=1);

namespace App\Exception;

use RuntimeException;
use Waffle\Commons\Utils\Security\KeyMaterial;

/**
 * S-A04-07 : en production, un secret que la règle unique (KeyMaterial d'utils, celle
 * d'auth et de security) refuse arrête le démarrage ici, en français, avant que
 * l'exception anglaise d'un composant ne l'arrête plus loin. Le message nomme la
 * variable et la règle, jamais la valeur.
 */
final class WeakSecretException extends RuntimeException
{
    public static function forVariable(string $envKey): self
    {
        return new self(sprintf(
            '%s est trop faible pour la production : il faut au moins %d octets de matière de clé '
            . '(l\'hexadécimal et le base64 sont décodés d\'abord), dont %d distincts, sans séquence de '
            . '%d octets répétée ni valeur d\'exemple (« changeme »). Générez-le au hasard : '
            . 'openssl rand -hex 32.',
            $envKey,
            KeyMaterial::MIN_BYTES,
            KeyMaterial::MIN_DISTINCT_BYTES,
            KeyMaterial::REPEAT_WINDOW,
        ));
    }
}
