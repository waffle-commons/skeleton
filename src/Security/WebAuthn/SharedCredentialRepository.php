<?php

declare(strict_types=1);

namespace App\Security\WebAuthn;

use JsonException;
use Waffle\Commons\Auth\WebAuthn\Exception\InvalidWebAuthnRegistrationException;
use Waffle\Commons\Auth\WebAuthn\RegisteredCredential;
use Waffle\Commons\Contracts\Auth\WebAuthn\CredentialRepositoryInterface;
use Waffle\Commons\Contracts\Auth\WebAuthn\RegisteredCredentialInterface;
use Waffle\Commons\Contracts\Auth\WebAuthn\SignCountCompareAndSetInterface;

/**
 * Dépôt de passkeys de référence — vitrine WebAuthn (AXE6 / AUTH-01).
 *
 * Le contrat {@see CredentialRepositoryInterface} appartient à l'application : une
 * vraie application le branche sur sa base. Celui-ci vit dans le stockage partagé
 * des défis ({@see SharedStoreInterface}), jamais dans la mémoire du worker : une
 * passkey enregistrée sur un worker sert à la requête suivante, sur n'importe quel
 * worker, et le reset de fin de requête ne l'efface pas (S-W1-03).
 *
 * - `save()` n'écrit un identifiant qu'une fois (SET NX sur Redis) : un second
 *   enregistrement du même identifiant est refusé, même concurrent.
 * - `$ttl` borne la vie d'une passkey et de l'index de son utilisateur : celles qu'un
 *   enrôlement ouvert à tous crée expirent ({@see self::DEMO_TTL}).
 * - {@see SignCountCompareAndSetInterface} : le compteur de signatures avance par
 *   comparaison et remplacement, si bien que deux assertions concurrentes d'un
 *   authentificateur cloné ne passent pas toutes les deux.
 * - Chaque écriture refuse un compteur qui n'avance pas sur la valeur lue, sauf 0
 *   sur un 0 stocké (S-WA-03) : `updateSignCount()` lève
 *   {@see SignCountRegressionException}, `compareAndSetSignCount()` rend faux. Sur
 *   Redis ({@see RedisSharedStore}, comparaison atomique), le compteur stocké ne
 *   recule donc jamais. Sur le cache PSR-16 ({@see CacheSharedStore}, dev et test
 *   seulement), la comparaison est une lecture puis une écriture : une écriture
 *   concurrente glissée entre les deux peut encore le faire reculer.
 */
final readonly class SharedCredentialRepository implements
    CredentialRepositoryInterface,
    SignCountCompareAndSetInterface
{
    /** Vie d'une passkey de démonstration, en secondes : un jour. */
    public const int DEMO_TTL = 86_400;

    private const string CREDENTIAL_PREFIX = 'cred_';

    private const string USER_PREFIX = 'user_';

    /**
     * Les clés portent une empreinte SHA-256 tronquée à 160 bits (40 caractères
     * hexadécimaux) de l'identifiant : un identifiant choisi par le client n'atteint
     * jamais la limite de longueur des clés PSR-16 ni leurs caractères réservés.
     */
    private const int DIGEST_LENGTH = 40;

    /**
     * Tentatives de comparaison et remplacement (index d'un utilisateur, compteur)
     * quand une écriture concurrente a changé l'entrée.
     */
    private const int CAS_ATTEMPTS = 8;

    /** @param int|null $ttl Vie d'une passkey, en secondes ; null : jusqu'à son effacement. */
    public function __construct(
        private SharedStoreInterface $store,
        private ?int $ttl = null,
    ) {}

    #[\Override]
    public function findByCredentialId(string $credentialId): ?RegisteredCredentialInterface
    {
        $credential = self::decode($this->store->get(self::credentialKey($credentialId)));

        // Deux identifiants qui partageraient une empreinte ne se confondent jamais.
        return $credential !== null && $credential->credentialId() === $credentialId ? $credential : null;
    }

    /**
     * @return list<RegisteredCredentialInterface>
     */
    #[\Override]
    public function findByUserHandle(string $userHandle): array
    {
        $matches = [];
        foreach (self::ids($this->store->get(self::userKey($userHandle))) as $credentialId) {
            $credential = $this->findByCredentialId($credentialId);
            if ($credential === null || $credential->userHandle() !== $userHandle) {
                continue;
            }

            $matches[] = $credential;
        }

        return $matches;
    }

    /**
     * L'index de l'utilisateur d'abord, la passkey ensuite : un enregistrement refusé ou
     * interrompu n'en laisse jamais une utilisable. Au pire, l'index garde un identifiant
     * sans passkey, que {@see self::findByUserHandle()} ignore (M-app-06).
     *
     * @throws InvalidWebAuthnRegistrationException L'identifiant est déjà enregistré, ou
     *                                              l'index a changé sans cesse.
     * @throws JsonException
     */
    #[\Override]
    public function save(RegisteredCredentialInterface $credential): void
    {
        $this->index($credential->userHandle(), $credential->credentialId());

        $key = self::credentialKey($credential->credentialId());
        if (!$this->store->putIfAbsent($key, self::encode($credential), $this->ttl)) {
            throw new InvalidWebAuthnRegistrationException('Cet identifiant WebAuthn est déjà enregistré.');
        }
    }

    /**
     * Avance le compteur, par comparaison et remplacement contre l'entrée lue : sur
     * un stockage atomique (Redis), une écriture concurrente entre la lecture et
     * l'écriture est relue, puis jugée à nouveau, si bien que le compteur stocké ne
     * recule jamais (S-WA-03). Sur le cache PSR-16, le remplacement n'est pas atomique
     * et cette garantie ne tient pas.
     *
     * @throws SignCountRegressionException Le compteur n'avance pas (contrat), ou
     *                                      l'entrée a changé sans cesse.
     * @throws JsonException
     */
    #[\Override]
    public function updateSignCount(string $credentialId, int $signCount): void
    {
        $key = self::credentialKey($credentialId);
        for ($attempt = 0; $attempt < self::CAS_ATTEMPTS; $attempt++) {
            $raw = $this->store->get($key);
            $existing = self::decode($raw);
            if ($raw === null || $existing === null || $existing->credentialId() !== $credentialId) {
                // Sans effet pour un identifiant inconnu (contrat).
                return;
            }

            if (!self::advances($existing->signCount(), $signCount)) {
                throw new SignCountRegressionException(sprintf(
                    'Le compteur de signatures WebAuthn doit avancer : %d ne remplace pas %d.',
                    $signCount,
                    $existing->signCount(),
                ));
            }

            if ($this->store->compareAndSwap($key, $raw, self::encode(self::withCount($existing, $signCount)))) {
                return;
            }
        }

        throw new SignCountRegressionException(
            'Le compteur de signatures WebAuthn a changé sans cesse pendant la mise à jour ; réessayez.',
        );
    }

    /**
     * Refuse lui-même un compteur qui n'avance pas, sans compter sur la vérification
     * de la bibliothèque (S-WA-03) ; le remplacement reste une seule opération
     * atomique du stockage (script Lua sur Redis).
     *
     * @throws JsonException
     */
    #[\Override]
    public function compareAndSetSignCount(string $credentialId, int $expectedSignCount, int $signCount): bool
    {
        if (!self::advances($expectedSignCount, $signCount)) {
            return false;
        }

        $raw = $this->store->get(self::credentialKey($credentialId));
        $existing = self::decode($raw);
        if (
            $raw === null
            || $existing === null
            || $existing->credentialId() !== $credentialId
            || $existing->signCount() !== $expectedSignCount
        ) {
            return false;
        }

        return $this->store->compareAndSwap(
            self::credentialKey($credentialId),
            $raw,
            self::encode(self::withCount($existing, $signCount)),
        );
    }

    /**
     * Ajoute l'identifiant à l'index de l'utilisateur, par comparaison et remplacement.
     *
     * @throws JsonException
     */
    private function index(string $userHandle, string $credentialId): void
    {
        $key = self::userKey($userHandle);
        for ($attempt = 0; $attempt < self::CAS_ATTEMPTS; $attempt++) {
            $raw = $this->store->get($key);
            $ids = self::ids($raw);
            $ids[] = $credentialId;
            $next = json_encode(array_values(array_unique($ids)), JSON_THROW_ON_ERROR);

            if (
                $raw === null
                    ? $this->store->putIfAbsent($key, $next, $this->ttl)
                    : $this->store->compareAndSwap($key, $raw, $next)
            ) {
                return;
            }
        }

        throw new InvalidWebAuthnRegistrationException(
            'L\'index des identifiants WebAuthn a changé sans cesse ; réessayez.',
        );
    }

    /**
     * Le compteur avance strictement, sauf 0 sur un 0 stocké : un authentificateur
     * sans compteur rend 0 à chaque assertion. 0 sur une valeur non nulle n'est
     * jamais valide (contrat).
     */
    private static function advances(int $stored, int $next): bool
    {
        return $next > $stored || $next === 0 && $stored === 0;
    }

    private static function credentialKey(string $credentialId): string
    {
        return self::CREDENTIAL_PREFIX . substr(hash('sha256', $credentialId), 0, self::DIGEST_LENGTH);
    }

    private static function userKey(string $userHandle): string
    {
        return self::USER_PREFIX . substr(hash('sha256', $userHandle), 0, self::DIGEST_LENGTH);
    }

    private static function withCount(RegisteredCredentialInterface $credential, int $signCount): RegisteredCredential
    {
        return new RegisteredCredential(
            credentialId: $credential->credentialId(),
            publicKey: $credential->publicKey(),
            userHandle: $credential->userHandle(),
            signCount: $signCount,
            transports: array_values($credential->transports()),
        );
    }

    /** @throws JsonException */
    private static function encode(RegisteredCredentialInterface $credential): string
    {
        return json_encode(
            [
                'id' => $credential->credentialId(),
                // La clé publique COSE est binaire : elle voyage en base64.
                'key' => base64_encode($credential->publicKey()),
                'user' => $credential->userHandle(),
                'count' => $credential->signCount(),
                'transports' => array_values($credential->transports()),
            ],
            JSON_THROW_ON_ERROR,
        );
    }

    /** Une entrée absente ou abîmée n'est jamais crue. */
    private static function decode(?string $raw): ?RegisteredCredential
    {
        if ($raw === null) {
            return null;
        }

        try {
            $entry = json_decode($raw, true, 3, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (
            !is_array($entry)
            || !is_string($entry['id'] ?? null)
            || !is_string($entry['key'] ?? null)
            || !is_string($entry['user'] ?? null)
            || !is_int($entry['count'] ?? null)
            || !is_array($entry['transports'] ?? null)
        ) {
            return null;
        }

        $publicKey = base64_decode($entry['key'], true);
        if ($publicKey === false) {
            return null;
        }

        return new RegisteredCredential(
            credentialId: $entry['id'],
            publicKey: $publicKey,
            userHandle: $entry['user'],
            signCount: $entry['count'],
            transports: array_values(array_filter($entry['transports'], is_string(...))),
        );
    }

    /** @return list<string> */
    private static function ids(?string $raw): array
    {
        if ($raw === null) {
            return [];
        }

        try {
            $ids = json_decode($raw, true, 2, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        return is_array($ids) ? array_values(array_filter($ids, is_string(...))) : [];
    }
}
