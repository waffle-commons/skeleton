<?php

declare(strict_types=1);

namespace App\Factory;

/**
 * S-A04-03 : les clés du pont d'authentification, une par usage, résolues une fois au
 * démarrage du worker par {@see SecretFactory::authKeys()}. Aucune ne sert à un autre
 * usage : une étiquette d'assertion n'est jamais une signature JWT valable.
 *
 * - `assertion` : signe et vérifie les assertions X-Wfl-Assert-User (AuthBridgeSigner,
 *   AuthBridgeVerifier) ; auth en tire aussi l'empreinte HMAC de l'IP cliente ;
 * - `jwt` : clé HS256 des jetons Bearer (StaticKeyResolver, jeton de démonstration) ;
 * - `oauthTransaction` : clé du cookie de transaction OAuth (OauthTransactionCodec),
 *   pour l'application qui câble le client OAuth2/OIDC d'auth.
 */
final readonly class AuthKeys
{
    public function __construct(
        #[\SensitiveParameter]
        public string $assertion,
        #[\SensitiveParameter]
        public string $jwt,
        #[\SensitiveParameter]
        public string $oauthTransaction,
    ) {}

    /**
     * Jamais les clés dans un var_dump() ou un print_r() : seuls les noms des usages.
     *
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['assertion' => '***', 'jwt' => '***', 'oauthTransaction' => '***'];
    }
}
