<?php

declare(strict_types=1);

namespace App\Factory;

use App\Security\WebAuthn\CacheChallengeStore;
use App\Security\WebAuthn\InMemoryCredentialRepository;
use Waffle\Commons\Auth\WebAuthn\WebAuthnAuthenticator;
use Waffle\Commons\Auth\WebAuthn\WebAuthnCeremony;
use Waffle\Commons\Auth\WebAuthn\WebAuthnLibAdapter;
use Waffle\Commons\Contracts\Auth\WebAuthn\CredentialRepositoryInterface;
use Waffle\Commons\Contracts\Cache\CacheInterface;
use Waffle\Commons\Contracts\Config\ConfigInterface;
use Waffle\Commons\Contracts\Container\ContainerInterface;

/**
 * WebAuthn / passkeys du squelette (AXE6 / AUTH-01), hors de l'AppKernelFactory.
 *
 * Le cœur cryptographique (WebAuthnLibAdapter, sans état) enveloppe
 * `web-auth/webauthn-lib`. Les parties avec état sont fournies par l'application :
 * le magasin de défis vit dans le cache partagé (il doit survivre jusqu'à la
 * requête qui porte l'assertion), le dépôt d'identifiants de démonstration en
 * mémoire (une vraie application le branche sur sa base).
 */
final class WebAuthnFactory
{
    /**
     * Vérification de l'utilisateur exigée par défaut : un gabarit de connexion sans
     * mot de passe refuse une assertion sans le drapeau UV (code PIN, biométrie).
     */
    public const string DEFAULT_USER_VERIFICATION = 'required';

    private const string KEY = 'waffle.auth.webauthn.';

    /**
     * Le vérificateur, réglé par `waffle.auth.webauthn.*` : `rp_id`, `rp_name`,
     * `allowed_origins` et `user_verification` (`required` ou `preferred`).
     *
     * @throws \Waffle\Commons\Auth\WebAuthn\Exception\WebAuthnException Sur une
     *         valeur de `user_verification` inconnue : le démarrage est refusé.
     */
    public static function verifier(ConfigInterface $config): WebAuthnLibAdapter
    {
        return new WebAuthnLibAdapter(
            relyingPartyId: $config->getString(self::KEY . 'rp_id') ?? 'localhost',
            relyingPartyName: $config->getString(self::KEY . 'rp_name') ?? 'Waffle Skeleton',
            allowedOrigins: ConfigList::strings($config, self::KEY . 'allowed_origins', ['https://localhost']),
            userVerification: $config->getString(self::KEY . 'user_verification') ?? self::DEFAULT_USER_VERIFICATION,
        );
    }

    /**
     * Enregistre le dépôt d'identifiants, le magasin de défis et la cérémonie, puis
     * rend l'authenticator qui vérifie l'assertion entrante.
     */
    public static function register(
        ContainerInterface $container,
        WebAuthnLibAdapter $verifier,
        CacheInterface $cache,
    ): WebAuthnAuthenticator {
        $credentials = new InMemoryCredentialRepository();
        $challenges = new CacheChallengeStore($cache);
        $container->set(CredentialRepositoryInterface::class, $credentials);
        $container->set(InMemoryCredentialRepository::class, $credentials);
        $container->set(CacheChallengeStore::class, $challenges);
        $container->set(WebAuthnCeremony::class, new WebAuthnCeremony($verifier, $credentials));

        return new WebAuthnAuthenticator($verifier, $challenges, $credentials);
    }
}
