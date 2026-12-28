<?php

declare(strict_types=1);

namespace App\Controller;

use App\Security\WebAuthn\RegistrationPolicy;
use App\Security\WebAuthn\SharedRegistrationStore;
use JsonException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Waffle\Commons\Auth\Exception\AuthenticationException;
use Waffle\Commons\Auth\WebAuthn\WebAuthnCeremony;
use Waffle\Commons\Contracts\Auth\WebAuthn\Exception\InvalidWebAuthnRegistrationExceptionInterface;
use Waffle\Commons\Contracts\Routing\Attribute\Route;
use Waffle\Commons\Contracts\Routing\Constant as Routing;
use Waffle\Commons\Contracts\Security\Attribute\PublicAccess;
use Waffle\Core\BaseController;
use Waffle\Exception\RenderingException;

/**
 * Enrôlement d'une passkey — vitrine WebAuthn (AXE6 / AUTH-01).
 *
 *   - `POST /webauthn/register-start`  : options d'attestation ;
 *   - `POST /webauthn/register-finish` : la réponse de `navigator.credentials.create()`,
 *     vérifiée contre les options gardées, puis la passkey enregistrée.
 *
 * Les options restent côté serveur, contre un identifiant de cérémonie opaque à usage
 * unique, qui voyage dans {@see self::HEADER} (S-WA-02). La connexion a son propre
 * contrôleur ({@see WebAuthnController}) et son propre en-tête : le pont
 * d'authentification prend, avant le routage, toute requête qui porte celui-là.
 *
 * `waffle.auth.webauthn.registration` dit qui peut s'en servir
 * ({@see \App\Security\WebAuthn\RegistrationMode}). En mode `disabled`, le défaut hors
 * `dev` et `test`, {@see \App\Factory\WebAuthnFactory::router()} retire ces deux routes.
 *
 * `#[PublicAccess]` lève la garde d'AUTORISATION (aucun #[Voter] à évaluer) ; c'est
 * {@see RegistrationPolicy} qui exige une identité en mode `authenticated`.
 */
#[Route(path: '/', name: 'webauthn_')]
final class WebAuthnRegistrationController extends BaseController
{
    /** En-tête qui nomme la cérémonie d'enrôlement en cours (`ceremony_id` de register-start). */
    public const string HEADER = 'X-Wfl-Webauthn-Registration';

    /**
     * Options d'enrôlement d'une nouvelle passkey, gardées côté serveur.
     *
     * @throws AuthenticationException Mode `authenticated`, requête anonyme (401).
     * @throws RenderingException
     * @throws JsonException
     */
    #[Route(path: 'webauthn/register-start', methods: [Routing::METHOD_POST], name: 'register_start')]
    #[PublicAccess]
    public function start(
        ServerRequestInterface $request,
        WebAuthnCeremony $ceremony,
        SharedRegistrationStore $registrations,
        RegistrationPolicy $policy,
    ): ResponseInterface {
        $user = $policy->user($request);

        $options = $ceremony->startRegistration($user);
        $ceremonyId = bin2hex(random_bytes(16));
        $registrations->remember($policy->storedCeremony($request, $ceremonyId), $options);

        return $this->jsonResponse(data: [
            'ceremony_id' => $ceremonyId,
            'user_handle' => $user->id(),
            'challenge' => $options->challenge(),
            'publicKey' => $options->toArray(),
            'note' =>
                'À passer à navigator.credentials.create() ; renvoyez la réponse à /webauthn/register-finish '
                    . 'avec l\'en-tête '
                    . self::HEADER
                    . '.',
        ]);
    }

    /**
     * Vérifie la réponse d'attestation contre les options gardées pour la cérémonie,
     * une seule fois, puis enregistre la passkey.
     *
     * @throws AuthenticationException Mode `authenticated`, requête anonyme (401).
     * @throws RenderingException
     * @throws InvalidWebAuthnRegistrationExceptionInterface Cérémonie inconnue, consommée
     *         ou expirée, commencée par un autre compte, attestation refusée, ou
     *         identifiant déjà enregistré.
     */
    #[Route(path: 'webauthn/register-finish', methods: [Routing::METHOD_POST], name: 'register_finish')]
    #[PublicAccess]
    public function finish(
        ServerRequestInterface $request,
        WebAuthnCeremony $ceremony,
        RegistrationPolicy $policy,
    ): ResponseInterface {
        $credential = $ceremony->completeRegistration(
            $policy->storedCeremony($request, $request->getHeaderLine(self::HEADER)),
            (string) $request->getBody(),
        );

        return $this->jsonResponse(data: [
            'credential_id' => $credential->credentialId(),
            'user_handle' => $credential->userHandle(),
        ], status: 201);
    }
}
