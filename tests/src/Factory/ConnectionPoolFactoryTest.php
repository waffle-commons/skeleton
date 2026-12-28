<?php

declare(strict_types=1);

namespace AppTests\Factory;

use App\Factory\ConnectionPoolFactory;
use AppTests\AbstractTestCase;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Waffle\Commons\Config\Config;
use Waffle\Commons\Contracts\Constant\Constant;
use Waffle\Commons\Data\Connection\PDOConnectionPool;
use Waffle\Commons\Data\Exception\DatabaseException;

/**
 * BENCH-04 : la taille du pool PDO est pilotée par DB_POOL_SIZE, qui suit le
 * même flux que DB_HOST & co (`waffle.database.pool_size` interpolée depuis le
 * registre d'env injecté dans Config).
 *
 * Le registre est fourni ici directement au constructeur de Config — aucune
 * base de données requise : seul le parsing est verrouillé (défaut 8, entier
 * valide >= 1, repli sur le défaut si invalide). La construction du pool
 * elle-même est paresseuse (la fabrique n'ouvre une connexion que lorsque le
 * pool en a besoin), elle n'est donc pas exercée ici.
 */
final class ConnectionPoolFactoryTest extends AbstractTestCase
{
    /**
     * @param array<string, string> $env
     */
    private static function configWithEnv(array $env): Config
    {
        return new Config(configDir: APP_ROOT . '/' . APP_CONFIG, environment: Constant::ENV_DEV, env: $env);
    }

    #[Test]
    public function pool_size_defaults_to_eight_when_db_pool_size_is_absent(): void
    {
        self::assertSame(8, ConnectionPoolFactory::resolvePoolSize(self::configWithEnv([])));
    }

    #[Test]
    public function pool_size_reads_a_valid_db_pool_size_from_the_environment(): void
    {
        self::assertSame(32, ConnectionPoolFactory::resolvePoolSize(self::configWithEnv(['DB_POOL_SIZE' => '32'])));
        self::assertSame(1, ConnectionPoolFactory::resolvePoolSize(self::configWithEnv(['DB_POOL_SIZE' => '1'])));
    }

    #[Test]
    public function pool_size_falls_back_to_eight_when_db_pool_size_is_invalid(): void
    {
        // Zéro et négatif violeraient l'invariant du pool (>= 1) ; une valeur
        // non numérique est un défaut de configuration — jamais bloquant pour
        // le boot, on retombe sur le plafond historique.
        self::assertSame(8, ConnectionPoolFactory::resolvePoolSize(self::configWithEnv(['DB_POOL_SIZE' => '0'])));
        self::assertSame(8, ConnectionPoolFactory::resolvePoolSize(self::configWithEnv(['DB_POOL_SIZE' => '-4'])));
        self::assertSame(8, ConnectionPoolFactory::resolvePoolSize(self::configWithEnv(['DB_POOL_SIZE' => 'huit'])));
        self::assertSame(8, ConnectionPoolFactory::resolvePoolSize(self::configWithEnv(['DB_POOL_SIZE' => ''])));
    }

    #[Test]
    public function ping_freshness_defaults_to_500_ms_when_db_ping_freshness_ms_is_absent(): void
    {
        self::assertSame(500, ConnectionPoolFactory::resolvePingFreshness(self::configWithEnv([])));
    }

    #[Test]
    public function ping_freshness_reads_a_valid_window_zero_included(): void
    {
        self::assertSame(
            250,
            ConnectionPoolFactory::resolvePingFreshness(self::configWithEnv([
                'DB_PING_FRESHNESS_MS' => '250',
            ])),
        );
        // 0 est légitime (CARRY-01) : il rétablit le ping à chaque emprunt.
        self::assertSame(
            0,
            ConnectionPoolFactory::resolvePingFreshness(self::configWithEnv([
                'DB_PING_FRESHNESS_MS' => '0',
            ])),
        );
    }

    #[Test]
    public function ping_freshness_falls_back_to_500_ms_when_invalid(): void
    {
        foreach (['-1', 'cinq-cents', ''] as $invalid) {
            self::assertSame(
                500,
                ConnectionPoolFactory::resolvePingFreshness(self::configWithEnv([
                    'DB_PING_FRESHNESS_MS' => $invalid,
                ])),
            );
        }
    }

    #[Test]
    public function connect_timeout_defaults_to_two_seconds_and_reads_a_valid_value(): void
    {
        self::assertSame(2, ConnectionPoolFactory::resolveConnectTimeout(self::configWithEnv([])));
        self::assertSame(
            5,
            ConnectionPoolFactory::resolveConnectTimeout(self::configWithEnv(['DB_CONNECT_TIMEOUT' => '5'])),
        );
        // Zéro supprimerait le délai (attente illimitée) : refusé, comme une valeur non numérique.
        foreach (['0', '-3', 'deux', ''] as $invalid) {
            self::assertSame(
                2,
                ConnectionPoolFactory::resolveConnectTimeout(self::configWithEnv(['DB_CONNECT_TIMEOUT' => $invalid])),
            );
        }
    }

    /** S-A10-07 : la durée maximale d'une requête SQL, 5 s par défaut, 0 la coupe. */
    #[Test]
    public function statement_timeout_defaults_to_five_seconds_and_reads_a_valid_value(): void
    {
        self::assertSame(5000, ConnectionPoolFactory::resolveStatementTimeout(self::configWithEnv([])));
        self::assertSame(
            0,
            ConnectionPoolFactory::resolveStatementTimeout(self::configWithEnv(['DB_STATEMENT_TIMEOUT_MS' => '0'])),
        );
        self::assertSame(
            5000,
            ConnectionPoolFactory::resolveStatementTimeout(self::configWithEnv(['DB_STATEMENT_TIMEOUT_MS' => '-1'])),
        );
    }

    /**
     * Le réglage de session posé sur chaque connexion neuve : PostgreSQL et MySQL en
     * millisecondes, MariaDB en secondes ; aucun pour SQLite ni quand il est coupé.
     */
    #[Test]
    public function the_statement_timeout_is_set_in_each_engine_dialect(): void
    {
        self::assertSame('SET statement_timeout = 2500', ConnectionPoolFactory::statementTimeoutSql('pgsql', 2500));
        self::assertSame('SET SESSION max_execution_time = 2500', ConnectionPoolFactory::statementTimeoutSql(
            'mysql',
            2500,
        ));
        self::assertSame('SET SESSION max_statement_time = 2.5', ConnectionPoolFactory::statementTimeoutSql(
            'mariadb',
            2500,
        ));
        self::assertNull(ConnectionPoolFactory::statementTimeoutSql('sqlite', 2500));
        self::assertNull(ConnectionPoolFactory::statementTimeoutSql('pgsql', 0));
    }

    /**
     * RFC-023 §3.2 : une base qui ne répond jamais (10.255.255.1 ne répond à aucun
     * SYN) fait échouer l'emprunt dans le délai de connexion, au lieu de bloquer le
     * worker — et la sonde /readyz — pendant les minutes du délai TCP du système.
     */
    #[Test]
    public function a_database_that_never_answers_fails_within_the_connect_timeout(): void
    {
        $pool = ConnectionPoolFactory::create(self::configWithFixture([
            'DB_DRIVER' => 'pgsql',
            'DB_HOST' => '10.255.255.1',
            'DB_PORT' => '5432',
            'DB_DATABASE' => 'waffle_test',
            'DB_USERNAME' => 'waffle',
            'DB_CONNECT_TIMEOUT' => '2',
        ]));
        $start = hrtime(true);

        try {
            $pool->acquire();
            self::fail('A database that never answers cannot lend a connection.');
        } catch (DatabaseException) {
            self::assertLessThan(5.0, (hrtime(true) - $start) / 1e9);
        }
    }

    /**
     * Configuration de fixture dont chaque valeur `waffle.database.*` est
     * interpolée depuis le registre d'environnement : un seul fichier suffit
     * pour couvrir la grammaire de DSN de tous les moteurs.
     *
     * @param array<string, string> $env
     */
    private static function configWithFixture(array $env): Config
    {
        return new Config(configDir: __DIR__ . '/../Fixture/config', environment: Constant::ENV_DEV, env: $env);
    }

    /**
     * Chaque moteur a sa propre grammaire de DSN (RFC-022). Un moteur inconnu ne
     * doit PLUS retomber sur la forme MySQL — c'est le correctif beta6 : une
     * faute de frappe comme « postgres » produisait silencieusement une tentative
     * de connexion MySQL, qui échouait loin de la cause.
     *
     * @return iterable<string, array{string}>
     */
    public static function drivers(): iterable
    {
        yield 'postgresql' => ['pgsql'];
        yield 'mysql' => ['mysql'];
        yield 'mariadb' => ['mariadb'];
        yield 'sqlserver' => ['sqlsrv'];
        yield 'oracle' => ['oci'];
        yield 'moteur inconnu' => ['postgres'];
    }

    #[Test]
    #[DataProvider('drivers')]
    public function the_pool_is_built_lazily_for_every_engine(string $driver): void
    {
        $pool = ConnectionPoolFactory::create(self::configWithFixture([
            'DB_DRIVER' => $driver,
            'DB_HOST' => 'db.internal',
            'DB_PORT' => '5432',
            'DB_DATABASE' => 'waffle_test',
            'DB_USERNAME' => 'waffle',
            'DB_CHARSET' => 'utf8',
        ]));

        // Paresseux par construction : le DSN est assemblé, mais AUCUNE socket
        // n'est ouverte tant que le pool ne distribue pas de connexion.
        self::assertInstanceOf(PDOConnectionPool::class, $pool);
        self::assertSame(0, $pool->idleCount());
        self::assertSame(0, $pool->activeCount());
    }

    #[Test]
    public function the_sqlite_dsn_actually_opens_a_connection(): void
    {
        // SQLite en mémoire prouve la grammaire de bout en bout : si le DSN était
        // faux, `acquire()` lèverait au lieu de rendre un PDO utilisable.
        $pool = ConnectionPoolFactory::create(self::configWithFixture([
            'DB_DRIVER' => 'sqlite',
            'DB_DATABASE' => ':memory:',
        ]));

        $pdo = $pool->acquire()->pdo();

        self::assertSame('sqlite', $pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        self::assertSame(1, $pool->activeCount());

        $pool->reset();
    }

    /**
     * S-A10-07 : le DSN PostgreSQL porte les délais réseau de libpq. PDO pgsql passe
     * le DSN tel quel à libpq (ses `;` deviennent des espaces) : les keepalives TCP
     * détectent une connexion inactive dont le pair a disparu, `tcp_user_timeout`
     * borne une requête envoyée qui ne reçoit plus aucun acquittement.
     */
    #[Test]
    public function the_pgsql_dsn_carries_the_libpq_network_timeouts_by_default(): void
    {
        self::assertSame(
            'pgsql:host=127.0.0.1;port=1;dbname=waffle_test;keepalives=1;keepalives_idle=5;'
            . 'keepalives_interval=2;keepalives_count=3;tcp_user_timeout=5000',
            ConnectionPoolFactory::dsn(self::configWithEnv([])),
        );
    }

    #[Test]
    public function the_libpq_network_timeouts_follow_the_environment(): void
    {
        self::assertStringEndsWith(
            ';keepalives=1;keepalives_idle=30;keepalives_interval=10;keepalives_count=6;tcp_user_timeout=12000',
            ConnectionPoolFactory::dsn(self::configWithEnv([
                'DB_KEEPALIVES_IDLE' => '30',
                'DB_KEEPALIVES_INTERVAL' => '10',
                'DB_KEEPALIVES_COUNT' => '6',
                'DB_TCP_USER_TIMEOUT_MS' => '12000',
            ])),
        );
        // 0 coupe tcp_user_timeout ; une valeur invalide retombe sur le défaut.
        $dsn = ConnectionPoolFactory::dsn(self::configWithEnv([
            'DB_TCP_USER_TIMEOUT_MS' => '0',
            'DB_KEEPALIVES_IDLE' => 'zéro',
            'DB_KEEPALIVES_COUNT' => '0',
        ]));
        self::assertStringEndsWith(';keepalives=1;keepalives_idle=5;keepalives_interval=2;keepalives_count=3', $dsn);
    }

    /**
     * libpq reconnaît chacun de ces mots-clés : une option inconnue échouerait sur
     * « invalid connection option » avant toute tentative réseau. Ici, la tentative a
     * lieu (le port 1 refuse la connexion), donc le DSN est accepté tel quel.
     */
    #[Test]
    public function libpq_accepts_the_network_timeout_keywords(): void
    {
        try {
            new PDO(ConnectionPoolFactory::dsn(self::configWithEnv([])), 'waffle', '', [PDO::ATTR_TIMEOUT => 1]);
            self::fail('Le port 1 ne doit rien accepter.');
        } catch (PDOException $e) {
            self::assertStringNotContainsString('invalid connection option', $e->getMessage());
            self::assertStringContainsString('port 1 failed', $e->getMessage());
        }
    }

    /** Les autres moteurs ne reçoivent aucun de ces mots-clés propres à libpq. */
    #[Test]
    public function only_pgsql_receives_the_libpq_network_timeouts(): void
    {
        $dsn = ConnectionPoolFactory::dsn(new Config(
            configDir: APP_ROOT . '/' . APP_CONFIG,
            environment: 'webauthn',
            env: [],
        ));

        self::assertSame('sqlite::memory:', $dsn);
    }
}
