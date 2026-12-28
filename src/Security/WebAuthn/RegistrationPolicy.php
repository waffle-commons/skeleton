<?php

declare(strict_types=1);

namespace App\Security\WebAuthn;

use Psr\Http\Message\ServerRequestInterface;
use Waffle\Commons\Auth\Exception\AuthenticationException;
use Waffle\Commons\Auth\WebAuthn\WebAuthnUser;
use Waffle\Commons\Contracts\Auth\Constant as AuthConstant;
use Waffle\Commons\Contracts\Auth\UserIdentityInterface;

/**
 * Pour qui une passkey est enregistrée, selon le {@see RegistrationMode} :
 *
 * - `open` : un utilisateur neuf à chaque enrôlement ;
 * - `authenticated` : l'utilisateur que le pont d'authentification a vérifié pour cette
 *   requête, 401 sans lui. La cérémonie lui appartient : un autre compte qui en
 *   connaîtrait l'identifiant ne peut pas la finir.
 *
 * Une vraie application qui ouvre l'enrôlement à ses comptes demande en plus une
 * authentification récente : une passkey survit au jeton qui a servi à l'ajouter.
 */
final readonly class RegistrationPolicy
{
    /** Longueur d'un identifiant de cérémonie ({@see PendingOptions::isCeremonyId()}). */
    private const int CEREMONY_ID_LENGTH = 32;

    public function __construct(
        private RegistrationMode $mode,
    ) {}

    /**
     * L'utilisateur à enrôler. Son `id` devient le sujet de l'identité à la connexion.
     *
     * @throws AuthenticationException Mode `authenticated`, requête anonyme (401).
     */
    public function user(ServerRequestInterface $request): WebAuthnUser
    {
        if ($this->mode === RegistrationMode::Open) {
            // Handle opaque et stable (jamais une PII / un email).
            return new WebAuthnUser(id: bin2hex(random_bytes(16)), name: 'demo@waffle.dev', displayName: 'Démo Waffle');
        }

        $identity = self::identity($request);
        $name = $identity->email ?? $identity->subject;

        return new WebAuthnUser(id: $identity->subject, name: $name, displayName: $name);
    }

    /**
     * L'identifiant sous lequel les options d'une cérémonie sont gardées. En mode
     * `authenticated`, il mêle le sujet à l'identifiant que reçoit le client : un autre
     * compte tombe sur une cérémonie inconnue.
     *
     * @throws AuthenticationException Mode `authenticated`, requête anonyme (401).
     */
    public function storedCeremony(ServerRequestInterface $request, string $ceremonyId): string
    {
        if ($this->mode === RegistrationMode::Open) {
            return $ceremonyId;
        }

        return substr(
            hash('sha256', $ceremonyId . "\0" . self::identity($request)->subject),
            0,
            self::CEREMONY_ID_LENGTH,
        );
    }

    /** @throws AuthenticationException Requête anonyme (401). */
    private static function identity(ServerRequestInterface $request): UserIdentityInterface
    {
        $identity = $request->getAttribute(AuthConstant::REQUEST_ATTRIBUTE);
        if (!$identity instanceof UserIdentityInterface) {
            throw new AuthenticationException(
                'Authentification requise : connectez-vous avant d\'ajouter une passkey.',
            );
        }

        return $identity;
    }
}
