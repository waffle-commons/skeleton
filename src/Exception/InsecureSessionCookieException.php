<?php

declare(strict_types=1);

namespace App\Exception;

use RuntimeException;

/**
 * S-A02-08 : en production, le cookie du SID anonyme doit toujours porter l'attribut
 * Secure. Derrière un proxy qui termine TLS, la requête arrive en http : sans
 * `waffle.security.cookie.secure: true`, le cookie partirait sans Secure. Le
 * démarrage est refusé (fail-closed) plutôt que de servir un tel cookie.
 */
final class InsecureSessionCookieException extends RuntimeException
{
    public static function forKey(string $key): self
    {
        return new self(sprintf(
            'Cookie de session non sécurisé en production : renseignez %s: true dans app.yaml. '
            . 'Derrière un proxy qui termine TLS, la requête arrive en http et le cookie '
            . 'WAFFLE_SID partirait sans l\'attribut Secure. Seuls les environnements dev et test '
            . 'acceptent une valeur absente ou false.',
            $key,
        ));
    }
}
