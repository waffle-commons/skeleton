<?php

declare(strict_types=1);

namespace App\Controller;

use App\Security\WebAuthn\SharedChallengeStore;
use App\Security\WebAuthn\SharedRegistrationStore;
use JsonException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Waffle\Commons\Auth\WebAuthn\WebAuthnAuthenticator;
use Waffle\Commons\Auth\WebAuthn\WebAuthnCeremony;
use Waffle\Commons\Auth\WebAuthn\WebAuthnUser;
use Waffle\Commons\Contracts\Auth\Constant as AuthConstant;
use Waffle\Commons\Contracts\Auth\WebAuthn\Exception\InvalidWebAuthnRegistrationExceptionInterface;
use Waffle\Commons\Contracts\Routing\Attribute\Route;
use Waffle\Commons\Contracts\Routing\Constant as Routing;
use Waffle\Commons\Contracts\Security\Attribute\PublicAccess;
use Waffle\Core\BaseController;
use Waffle\Exception\RenderingException;

use function bin2hex;
use function random_bytes;

/**
 * Vitrine WebAuthn / passkeys (AXE6 / AUTH-01).
 *
 * Les deux cérémonies, leurs options gardées côté serveur contre un identifiant de
 * cérémonie opaque, à usage unique, jamais renvoyées par le client :
 *   - `POST /webauthn/register-start`  : options d'attestation (enrôlement) ;
 *   - `POST /webauthn/register-finish` : la réponse de `navigator.credentials.create()`,
 *     vérifiée contre les options gardées (`WebAuthnCeremony::completeRegistration()`),
 *     puis la passkey enregistrée ;
 *   - `POST /webauthn/assert-start`    : options d'assertion (connexion), vérifiées
 *     ensuite par le {@see WebAuthnAuthenticator} du pont d'authentification.
 *
 * Chaque cérémonie a son propre en-tête : l'enrôlement voyage dans
 * {@see self::REGISTRATION_HEADER}, la connexion dans
 * {@see AuthConstant::WEBAUTHN_CEREMONY_HEADER}. Le pont d'authentification passe
 * avant le routage et prend toute requête qui porte l'en-tête de connexion : la fin
 * d'enrôlement ne doit donc jamais le porter, sans quoi elle n'atteindrait pas ce
 * contrôleur.
 * `#[PublicAccess]` : ces cérémonies précèdent toute identité (opt-out ABAC).
 */
#[Route(path: '/', name: 'webauthn_')]
final class WebAuthnController extends BaseController
{
    /** En-tête qui nomme la cérémonie d'enrôlement en cours (`ceremony_id` de register-start). */
    public const string REGISTRATION_HEADER = 'X-Wfl-Webauthn-Registration';

    /**
     * Options d'enrôlement d'une nouvelle passkey, gardées côté serveur.
     *
     * @throws RenderingException
     * @throws JsonException
     */
    #[Route(path: 'webauthn/register-start', methods: [Routing::METHOD_POST], name: 'register_start')]
    #[PublicAccess]
    public function registerStart(WebAuthnCeremony $ceremony, SharedRegistrationStore $registrations): ResponseInterface
    {
        // Handle utilisateur opaque et stable (jamais une PII / un email).
        $user = new WebAuthnUser(id: bin2hex(random_bytes(16)), name: 'demo@waffle.dev', displayName: 'Démo Waffle');

        $options = $ceremony->startRegistration($user);
        $ceremonyId = bin2hex(random_bytes(16));
        $registrations->remember($ceremonyId, $options);

        return $this->jsonResponse(data: [
            'ceremony_id' => $ceremonyId,
            'user_handle' => $user->id(),
            'challenge' => $options->challenge(),
            'publicKey' => $options->toArray(),
            'note' =>
                'À passer à navigator.credentials.create() ; renvoyez la réponse à /webauthn/register-finish '
                    . 'avec l\'en-tête '
                    . self::REGISTRATION_HEADER
                    . '.',
        ]);
    }

    /**
     * Vérifie la réponse d'attestation contre les options gardées pour la cérémonie,
     * une seule fois, puis enregistre la passkey.
     *
     * @throws RenderingException
     * @throws InvalidWebAuthnRegistrationExceptionInterface Cérémonie inconnue, consommée
     *         ou expirée, attestation refusée, ou identifiant déjà enregistré.
     */
    #[Route(path: 'webauthn/register-finish', methods: [Routing::METHOD_POST], name: 'register_finish')]
    #[PublicAccess]
    public function registerFinish(ServerRequestInterface $request, WebAuthnCeremony $ceremony): ResponseInterface
    {
        $credential = $ceremony->completeRegistration(
            $request->getHeaderLine(self::REGISTRATION_HEADER),
            (string) $request->getBody(),
        );

        return $this->jsonResponse(data: [
            'credential_id' => $credential->credentialId(),
            'user_handle' => $credential->userHandle(),
        ], status: 201);
    }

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
