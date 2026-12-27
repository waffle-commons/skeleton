<?php

declare(strict_types=1);

namespace App\Controller;

use App\Security\WebAuthn\SharedChallengeStore;
use JsonException;
use Psr\Http\Message\ResponseInterface;
use Waffle\Commons\Auth\WebAuthn\WebAuthnAuthenticator;
use Waffle\Commons\Auth\WebAuthn\WebAuthnCeremony;
use Waffle\Commons\Contracts\Auth\Constant as AuthConstant;
use Waffle\Commons\Contracts\Routing\Attribute\Route;
use Waffle\Commons\Contracts\Routing\Constant as Routing;
use Waffle\Commons\Contracts\Security\Attribute\PublicAccess;
use Waffle\Core\BaseController;
use Waffle\Exception\RenderingException;

use function bin2hex;
use function random_bytes;

/**
 * Connexion par passkey — vitrine WebAuthn (AXE6 / AUTH-01).
 *
 * `POST /webauthn/assert-start` rend les options d'assertion, gardées côté serveur contre
 * un identifiant de cérémonie opaque, à usage unique. Le navigateur renvoie ensuite son
 * assertion à n'importe quelle route, avec l'en-tête
 * {@see AuthConstant::WEBAUTHN_CEREMONY_HEADER} : le {@see WebAuthnAuthenticator} du pont
 * d'authentification la vérifie avant le routage.
 *
 * L'enrôlement a son propre contrôleur, {@see WebAuthnRegistrationController}, que la
 * configuration peut fermer sans couper la connexion.
 *
 * `#[PublicAccess]` : cette cérémonie précède toute identité (opt-out ABAC).
 */
#[Route(path: '/', name: 'webauthn_')]
final class WebAuthnController extends BaseController
{
    /**
     * Options de connexion (assertion), avec défi gardé pour un seul rejeu.
     *
     * @throws RenderingException
     * @throws JsonException
     */
    #[Route(path: 'webauthn/assert-start', methods: [Routing::METHOD_POST], name: 'assert_start')]
    #[PublicAccess]
    public function assertStart(WebAuthnCeremony $ceremony, SharedChallengeStore $challenges): ResponseInterface
    {
        // Connexion sans nom d'utilisateur (discoverable) : passkeys non restreintes.
        $options = $ceremony->startAuthentication(userHandle: '');

        $ceremonyId = bin2hex(random_bytes(16));
        // Le navigateur renverra l'identifiant dans l'en-tête de connexion,
        // que le WebAuthnAuthenticator consommera (usage unique).
        $challenges->remember($ceremonyId, $options);

        return $this->jsonResponse(data: [
            'ceremony_id' => $ceremonyId,
            'challenge' => $options->challenge(),
            'publicKey' => $options->toArray(),
            'note' =>
                'À passer à navigator.credentials.get() ; renvoyez l\'assertion avec l\'en-tête '
                    . AuthConstant::WEBAUTHN_CEREMONY_HEADER
                    . '.',
        ]);
    }
}
