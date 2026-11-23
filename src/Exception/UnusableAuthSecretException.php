<?php

declare(strict_types=1);

namespace App\Exception;

use RuntimeException;

/**
 * S-A04-07 : en production, un secret du pont qui passe la règle de forme de
 * SecretFactory mais que StaticKeyResolver (auth) refuserait comme clé JWT HS256 :
 * moins de 32 octets une fois décodé, moins de 10 octets distincts, une séquence de
 * 8 octets répétée ou le marqueur « changeme ». Le démarrage est refusé ici, en
 * français, avant que l'exception anglaise d'auth ne l'arrête plus loin. Le message
 * nomme la variable, jamais la valeur.
 */
final class UnusableAuthSecretException extends RuntimeException
{
    public static function forVariable(string $envKey, string $configKey): self
    {
        return new self(sprintf(
            '%s (ou « %s ») est refusé comme clé JWT HS256 en production : une fois décodé (hexadécimal '
            . 'ou base64), il doit porter au moins 32 octets, dont 10 distincts, sans séquence de 8 '
            . 'octets répétée ni valeur d\'exemple (« ChangeMe »). Générez-le au hasard : openssl rand -hex 32.',
            $envKey,
            $configKey,
        ));
    }
}
