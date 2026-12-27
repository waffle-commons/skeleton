<?php

declare(strict_types=1);

namespace App\Security\WebAuthn;

use App\Factory\SecretFactory;
use Waffle\Commons\Config\Exception\InvalidConfigurationException;
use Waffle\Commons\Contracts\Config\ConfigInterface;

/**
 * Qui peut enregistrer une passkey : `waffle.auth.webauthn.registration`.
 *
 * Une passkey enregistrée est une identité : elle ouvre tout ce qui demande seulement un
 * client authentifié. Ouvert à tous en `dev` et en `test`, pour la démonstration,
 * l'enrôlement reste donc fermé ailleurs tant que l'application ne choisit pas.
 */
enum RegistrationMode: string
{
    /** La clé de configuration. */
    public const string KEY = 'waffle.auth.webauthn.registration';

    /** Tout client, sans compte : chaque enrôlement crée un utilisateur neuf. */
    case Open = 'open';

    /** Un utilisateur déjà authentifié, qui ajoute une passkey à son compte. */
    case Authenticated = 'authenticated';

    /** Personne : les routes d'enrôlement n'existent pas. */
    case Disabled = 'disabled';

    /**
     * Le mode configuré ; clé absente ou vide, `open` en `dev` et en `test`, `disabled` ailleurs.
     *
     * @throws InvalidConfigurationException Une valeur inconnue refuse le démarrage.
     */
    public static function of(ConfigInterface $config, string $env): self
    {
        $configured = $config->getString(self::KEY) ?? '';
        if ($configured === '') {
            return SecretFactory::isProduction($env) ? self::Disabled : self::Open;
        }

        return (
            self::tryFrom($configured) ?? throw new InvalidConfigurationException(sprintf(
                '%s vaut « %s » : choisissez open, authenticated ou disabled.',
                self::KEY,
                $configured,
            ))
        );
    }
}
