<?php

declare(strict_types=1);

namespace AppTests\Factory;

use App\Factory\RedisPoolFactory;
use AppTests\AbstractTestCase;
use AppTests\Fixture\TestRedis;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Redis;
use RedisException;
use Waffle\Commons\Data\Exception\DatabaseException;

/**
 * Le pool Redis de l'état partagé (NET-01/03) : construit sans connexion, il prête
 * ensuite un client phpredis vivant sur le Redis de REDIS_DSN. Ces tests n'écrivent
 * rien : PING, AUTH et options du client seulement.
 */
final class RedisPoolFactoryTest extends AbstractTestCase
{
    #[Test]
    public function an_unreadable_dsn_is_refused_without_repeating_it(): void
    {
        try {
            // Port hors plage : parse_url() refuse le DSN.
            RedisPoolFactory::create('redis://:dsn-secret@127.0.0.1:99999');
            self::fail('Un DSN illisible doit être refusé.');
        } catch (InvalidArgumentException $refus) {
            self::assertStringNotContainsString('dsn-secret', $refus->getMessage());
        }
    }

    #[Test]
    public function the_pool_opens_no_connection_before_its_first_lease(): void
    {
        $pool = RedisPoolFactory::create('redis://127.0.0.1:1');

        self::assertSame(0, $pool->idleCount());
        self::assertSame(0, $pool->activeCount());
    }

    #[Test]
    public function a_lease_is_a_live_client_and_a_reused_one_is_probed_first(): void
    {
        $pool = RedisPoolFactory::create(TestRedis::dsn());

        $first = $pool->acquire();
        $client = $first->client();
        self::assertInstanceOf(Redis::class, $client);
        self::assertTrue($client->ping());
        $pool->release($first);

        // La connexion inactive repasse par la sonde PING avant d'être prêtée à nouveau.
        $second = $pool->acquire();
        self::assertSame($client, $second->client());
        $pool->release($second);
        self::assertSame(1, $pool->idleCount());
    }

    /**
     * RFC-023 §3.2 : chaque lecture attend au plus une seconde par défaut ; `null`
     * laisse le délai de PHP à un client qui bloque plus longtemps (un `queue:work`).
     */
    #[Test]
    public function a_lease_reads_with_a_one_second_timeout_unless_told_otherwise(): void
    {
        $pool = RedisPoolFactory::create(TestRedis::dsn());
        $lease = $pool->acquire();
        $client = $lease->client();
        self::assertInstanceOf(Redis::class, $client);
        self::assertSame(RedisPoolFactory::READ_TIMEOUT, $client->getOption(Redis::OPT_READ_TIMEOUT));
        $pool->release($lease);

        $blocking = RedisPoolFactory::create(TestRedis::dsn(), null);
        $lease = $blocking->acquire();
        $client = $lease->client();
        self::assertInstanceOf(Redis::class, $client);
        self::assertNotSame(RedisPoolFactory::READ_TIMEOUT, $client->getOption(Redis::OPT_READ_TIMEOUT));
        $blocking->release($lease);
    }

    #[Test]
    public function the_dsn_password_is_sent_with_auth(): void
    {
        // Le Redis de développement n'a pas de mot de passe : c'est AUTH qui répond.
        $pool = RedisPoolFactory::create('redis://:pas-le-bon@' . TestRedis::authority());

        try {
            $pool->acquire();
            self::fail('Un mot de passe refusé doit faire échouer l\'emprunt.');
        } catch (DatabaseException $refus) {
            // Le pool enveloppe l'erreur du client : l'AUTH refusé reste la cause.
            $cause = $refus->getPrevious();
            self::assertInstanceOf(RedisException::class, $cause);
            self::assertMatchesRegularExpression('/AUTH/', $cause->getMessage());
        }
    }

    #[Test]
    public function a_dsn_with_an_unknown_scheme_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/schéma/');

        RedisPoolFactory::create('http://127.0.0.1:6379');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function dsnsWithAnUnreadEnd(): iterable
    {
        yield 'un index de base' => ['redis://:dsn-secret@127.0.0.1:6379/2'];
        yield 'un paramètre' => ['redis://:dsn-secret@127.0.0.1:6379?database=2'];
        yield 'un paramètre après un délai' => ['redis://:dsn-secret@127.0.0.1:6379?timeout=2&database=2'];
        yield 'un fragment' => ['redis://:dsn-secret@127.0.0.1:6379#2'];
    }

    /**
     * Un autre client lirait la base 2 ; ce pool, lui, ne sert que la base 0. Le DSN est
     * refusé au lieu de mélanger en silence les données de deux applications.
     */
    #[Test]
    #[DataProvider('dsnsWithAnUnreadEnd')]
    public function a_dsn_with_an_end_nobody_reads_is_refused_without_repeating_it(string $dsn): void
    {
        try {
            RedisPoolFactory::create($dsn);
            self::fail('Un DSN dont la fin ne serait pas lue doit être refusé.');
        } catch (InvalidArgumentException $refus) {
            self::assertStringContainsString('toujours la 0', $refus->getMessage());
            self::assertStringNotContainsString('dsn-secret', $refus->getMessage());
        }
    }

    /**
     * REDIS_DSN sert aussi au cache, dont le client y lit ses deux délais : les porter
     * n'empêche pas ce pool, qui a les siens, de se construire.
     */
    #[Test]
    public function the_time_limits_of_the_cache_and_a_bare_slash_are_accepted(): void
    {
        $pool = RedisPoolFactory::create('redis://' . TestRedis::authority() . '/?timeout=2&read_write_timeout=3');
        $lease = $pool->acquire();
        $client = $lease->client();
        self::assertInstanceOf(Redis::class, $client);
        self::assertSame(RedisPoolFactory::READ_TIMEOUT, $client->getOption(Redis::OPT_READ_TIMEOUT));
        $pool->release($lease);
    }

    /**
     * `rediss://` exige TLS : le Redis de développement parle en clair, la poignée de
     * main échoue donc. Une connexion qui aboutit trahirait un repli silencieux en clair.
     */
    #[Test]
    public function a_rediss_dsn_never_falls_back_to_clear_text(): void
    {
        $pool = RedisPoolFactory::create('rediss://' . TestRedis::authority());
        // phpredis signale l'échec de la négociation TLS par un avertissement avant
        // de lever son exception : il est capté ici, et prouve que TLS a été tenté.
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        }, E_WARNING);

        try {
            $pool->acquire();
            self::fail('Un serveur qui ne parle pas TLS doit faire échouer l\'emprunt.');
        } catch (DatabaseException) {
            self::assertNotSame([], preg_grep('/crypto/', $warnings));
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Un utilisateur ACL du DSN part avec son mot de passe (`AUTH utilisateur mot-de-passe`) :
     * le Redis de développement n'a pas cet utilisateur et répond WRONGPASS.
     */
    #[Test]
    public function the_dsn_user_is_sent_with_its_password(): void
    {
        $pool = RedisPoolFactory::create('redis://inconnu:pas-le-bon@' . TestRedis::authority());

        try {
            $pool->acquire();
            self::fail('Un utilisateur inconnu doit faire échouer l\'emprunt.');
        } catch (DatabaseException $refus) {
            $cause = $refus->getPrevious();
            self::assertInstanceOf(RedisException::class, $cause);
            self::assertMatchesRegularExpression('/WRONGPASS/', $cause->getMessage());
        }
    }

    #[Test]
    public function the_dsn_is_kept_out_of_stack_traces(): void
    {
        $parameter = new \ReflectionParameter([RedisPoolFactory::class, 'create'], 'dsn');

        self::assertNotSame([], $parameter->getAttributes(\SensitiveParameter::class));
    }
}
