<?php

declare(strict_types=1);

namespace App\Security\WebAuthn;

use Waffle\Commons\Auth\WebAuthn\AssertionOptions;
use Waffle\Commons\Auth\WebAuthn\WebAuthnChallengeStoreInterface;
use Waffle\Commons\Contracts\Auth\WebAuthn\AssertionOptionsInterface;
use Waffle\Commons\Contracts\Cache\CacheInterface;

/**
 * Magasin à usage unique des options d'assertion émises au début d'une cérémonie
 * de connexion WebAuthn — vitrine (AXE6 / AUTH-01).
 *
 * Le défi minté par `/webauthn/assert-start` est conservé dans le cache PSR-16
 * partagé contre un identifiant de cérémonie opaque, avec une durée de vie
 * bornée, puis rejoué — et consommé — quand le navigateur renvoie son assertion,
 * à la requête suivante et peut-être sur un autre worker. Le magasin ne garde rien
 * en mémoire : le reset de fin de requête ne l'efface donc pas. Il faut un cache
 * partagé entre les workers (`waffle.cache.adapter` : redis ou file) ; le cache
 * `array`, propre au processus et vidé à chaque requête, ne mène aucune cérémonie
 * à son terme.
 *
 * Usage unique : lecture puis suppression, en deux commandes. Une application qui
 * doit exclure deux lectures concurrentes du même défi l'adosse à une commande
 * atomique (GETDEL de Redis, par exemple).
 */
final readonly class CacheChallengeStore implements WebAuthnChallengeStoreInterface
{
    /** Préfixe des entrées dans le cache (avant le préfixe propre à l'adaptateur). */
    public const string KEY_PREFIX = 'webauthn_challenge_';

    /** Durée de vie d'une cérémonie, en secondes : le délai d'une connexion humaine. */
    public const int DEFAULT_TTL = 300;

    /** Forme de l'identifiant émis par le contrôleur : 16 octets aléatoires en hexadécimal. */
    private const string CEREMONY_ID_PATTERN = '/^[0-9a-f]{32}$/';

    public function __construct(
        private CacheInterface $cache,
        private int $ttl = self::DEFAULT_TTL,
    ) {}

    /**
     * Mémorise les options émises contre un identifiant de cérémonie. Étape
     * d'émission, côté application (le contrat n'expose que la consommation).
     */
    public function remember(string $ceremonyId, AssertionOptionsInterface $options): void
    {
        $this->cache->set(
            self::KEY_PREFIX . $ceremonyId,
            [
                'challenge' => $options->challenge(),
                'json' => $options->toJson(),
            ],
            $this->ttl,
        );
    }

    #[\Override]
    public function take(string $ceremonyId): ?AssertionOptionsInterface
    {
        // L'identifiant vient d'un en-tête : tout ce qui n'a pas la forme émise est
        // inconnu, sans jamais atteindre le cache (une clé PSR-16 invalide lèverait).
        if (preg_match(self::CEREMONY_ID_PATTERN, $ceremonyId) !== 1) {
            return null;
        }

        $key = self::KEY_PREFIX . $ceremonyId;
        $entry = $this->cache->get($key);
        // Usage unique : l'entrée est consommée avant d'être rendue, qu'elle soit valide ou non.
        $this->cache->delete($key);

        if (!is_array($entry)) {
            return null;
        }

        $challenge = $entry['challenge'] ?? null;
        $json = $entry['json'] ?? null;
        if (!is_string($challenge) || $challenge === '' || !is_string($json) || $json === '') {
            return null;
        }

        return new AssertionOptions($challenge, $json);
    }
}
