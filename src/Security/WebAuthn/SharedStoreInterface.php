<?php

declare(strict_types=1);

namespace App\Security\WebAuthn;

/**
 * Stockage partagé par tous les workers des parties avec état de WebAuthn : les
 * défis à usage unique et les passkeys enregistrées. Jamais la mémoire du worker :
 * une cérémonie commence sur un worker et finit sur un autre, et le reset de fin de
 * requête n'efface rien.
 *
 * Les valeurs sont des chaînes ; `$ttl` en secondes, null pour une entrée sans
 * expiration. {@see RedisSharedStore} tient chaque opération en une commande
 * atomique ; {@see CacheSharedStore}, sur le cache PSR-16, ne le peut pas.
 */
interface SharedStoreInterface
{
    public function get(string $key): ?string;

    public function put(string $key, string $value, ?int $ttl = null): void;

    /** Écrit `$value` seulement si `$key` n'existe pas : faux si elle existait déjà. */
    public function putIfAbsent(string $key, string $value, ?int $ttl = null): bool;

    /**
     * Lit puis efface `$key` en une seule opération : une valeur n'est rendue qu'une
     * fois. Null quand la clé manque, ou quand l'effacement n'a pas eu lieu.
     */
    public function take(string $key): ?string;

    /**
     * Remplace la valeur de `$key` seulement si elle vaut encore `$expected`. Redis garde
     * l'expiration de l'entrée ; le cache PSR-16, qui ne sait pas la lire, la retire.
     */
    public function compareAndSwap(string $key, string $expected, string $value): bool;
}
