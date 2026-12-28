<?php

declare(strict_types=1);

namespace App\Factory;

use InvalidArgumentException;
use Redis;
use Waffle\Commons\Data\Connection\RedisConnectionPool;

/**
 * Pool de connexions Redis (phpredis) de l'état partagé entre tous les workers :
 * seaux du limiteur de débit (NET-01) et circuits du disjoncteur (NET-03). Le cache
 * PSR-16, lui, passe par Predis (`waffle.cache.*`), hors de ce pool (RFC-024 §5.1).
 */
final class RedisPoolFactory
{
    /**
     * RFC-023 §3.2 : délai de lecture par défaut, en secondes. Un Redis qui accepte
     * la connexion puis ne répond plus fait échouer la commande en une seconde au
     * lieu de bloquer le worker pendant le `default_socket_timeout` de PHP (60 s).
     */
    public const float READ_TIMEOUT = 1.0;

    /**
     * Schémas acceptés, et s'ils exigent TLS. `rediss` et `tls` ne retombent jamais
     * en clair : un serveur qui ne parle pas TLS fait échouer la connexion.
     */
    private const array SCHEMES = ['redis' => false, 'rediss' => true, 'tls' => true];

    /** Les délais que le client du cache (Predis) lit dans son DSN, sans effet ici. */
    private const array CACHE_TIMEOUTS = ['timeout' => true, 'read_write_timeout' => true];

    /**
     * Construit le pool à partir d'un DSN `redis://[[utilisateur]:mot-de-passe@]hôte[:port]`,
     * ou `rediss://…` (`tls://…`) pour une connexion TLS dont le certificat et le nom
     * d'hôte sont vérifiés. Un utilisateur ACL part avec son mot de passe
     * (`AUTH utilisateur mot-de-passe`) ; tout autre schéma est refusé.
     *
     * Le pool sert toujours la base 0. Il refuse un DSN qui porte un index de base (`/2`,
     * que lit pourtant le client du cache), un paramètre ou un fragment, plutôt que de
     * mélanger en silence les données de deux applications. Seuls passent les deux délais
     * du cache (`?timeout=…&read_write_timeout=…`) : les deux clients partagent souvent
     * REDIS_DSN, et ce pool garde les siens.
     *
     * Comme le pool PDO, il n'ouvre une connexion que lorsqu'on lui en emprunte
     * une, et la sonde `PING` écarte une connexion morte avant de la prêter. La
     * connexion s'ouvre en une seconde au plus, et chaque lecture attend au plus
     * `$readTimeout` secondes ; `null` garde le délai de PHP, pour un client qui
     * fait des lectures bloquantes plus longues (un `queue:work`, par exemple).
     *
     * @throws InvalidArgumentException Si le DSN est illisible, que son schéma n'est pas accepté
     *                                  ou qu'il porte un chemin, un fragment ou un paramètre
     *                                  (son contenu n'est pas repris dans le message : il peut
     *                                  porter un mot de passe).
     */
    public static function create(
        #[\SensitiveParameter]
        string $dsn,
        ?float $readTimeout = self::READ_TIMEOUT,
    ): RedisConnectionPool {
        $parts = parse_url($dsn);
        if ($parts === false) {
            throw new InvalidArgumentException('Le DSN Redis est illisible.');
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        if (!array_key_exists($scheme, self::SCHEMES)) {
            throw new InvalidArgumentException('Le schéma du DSN Redis doit être redis://, rediss:// ou tls://.');
        }

        $options = [];
        parse_str($parts['query'] ?? '', $options);
        if (
            ($parts['path'] ?? '/') !== '/'
            || array_key_exists('fragment', $parts)
            || array_diff_key($options, self::CACHE_TIMEOUTS) !== []
        ) {
            throw new InvalidArgumentException(
                'Le DSN Redis du pool ne doit porter ni chemin, ni fragment, ni autre paramètre que timeout et read_write_timeout : la base est toujours la 0.',
            );
        }

        $host = $parts['host'] ?? '127.0.0.1';
        $tls = self::SCHEMES[$scheme];
        $port = $parts['port'] ?? 6379;
        $password = array_key_exists('pass', $parts) ? rawurldecode($parts['pass']) : null;
        $user = array_key_exists('user', $parts) && $parts['user'] !== '' ? rawurldecode($parts['user']) : null;
        $credentials = $user !== null && $password !== null ? [$user, $password] : $password;

        return new RedisConnectionPool(
            factory: static function () use ($host, $tls, $port, $credentials, $readTimeout): Redis {
                $redis = new Redis();
                // En TLS, certificat et nom d'hôte vérifiés, jamais de repli en clair ; le
                // contexte n'est passé qu'à TLS (phpredis tenterait sinon la négociation).
                $redis->connect(
                    $tls ? 'tls://' . $host : $host,
                    $port,
                    1.0,
                    null,
                    0,
                    0,
                    $tls ? ['stream' => ['verify_peer' => true, 'verify_peer_name' => true]] : null,
                );

                if ($readTimeout !== null) {
                    $redis->setOption(Redis::OPT_READ_TIMEOUT, $readTimeout);
                }

                if ($credentials !== null) {
                    $redis->auth($credentials);
                }

                return $redis;
            },
            healthCheck: static fn(object $client): bool => $client instanceof Redis && $client->ping() !== false,
        );
    }
}
