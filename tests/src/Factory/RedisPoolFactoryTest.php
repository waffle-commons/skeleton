<?php

declare(strict_types=1);

namespace AppTests\Factory;

use App\Factory\RedisPoolFactory;
use AppTests\AbstractTestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Redis;
use RedisException;
use Waffle\Commons\Data\Exception\DatabaseException;

/**
 * Le pool Redis de l'état partagé (NET-01/03) : construit sans connexion, il prête
 * ensuite un client phpredis vivant sur le Redis du DSN — le service compose
 * `waffle-redis` (docker-compose.yml du squelette, ou celui du monorepo).
 */
final class RedisPoolFactoryTest extends AbstractTestCase
{
    private const string REDIS = 'redis://waffle-redis:6379';

    #[Test]
    public function an_unreadable_dsn_is_refused_without_repeating_it(): void
    {
        try {
            // Port hors plage : parse_url() refuse le DSN.
            RedisPoolFactory::create('redis://:dsn-secret@waffle-redis:99999');
            self::fail('Un DSN illisible doit être refusé.');
        } catch (InvalidArgumentException $refus) {
            self::assertStringNotContainsString('dsn-secret', $refus->getMessage());
        }
    }

    #[Test]
    public function the_pool_opens_no_connection_before_its_first_lease(): void
    {
        $pool = RedisPoolFactory::create(self::REDIS);

        self::assertSame(0, $pool->idleCount());
        self::assertSame(0, $pool->activeCount());
    }

    #[Test]
    public function a_lease_is_a_live_client_and_a_reused_one_is_probed_first(): void
    {
        $pool = RedisPoolFactory::create(self::REDIS);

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
        $pool = RedisPoolFactory::create(self::REDIS);
        $lease = $pool->acquire();
        $client = $lease->client();
        self::assertInstanceOf(Redis::class, $client);
        self::assertSame(RedisPoolFactory::READ_TIMEOUT, $client->getOption(Redis::OPT_READ_TIMEOUT));
        $pool->release($lease);

        $blocking = RedisPoolFactory::create(self::REDIS, null);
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
        $pool = RedisPoolFactory::create('redis://:pas-le-bon@waffle-redis:6379');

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

        RedisPoolFactory::create('http://waffle-redis:6379');
    }

    /**
     * `rediss://` exige TLS : le Redis de développement parle en clair, la poignée de
     * main échoue donc. Une connexion qui aboutit trahirait un repli silencieux en clair.
     */
    #[Test]
    public function a_rediss_dsn_never_falls_back_to_clear_text(): void
    {
        $pool = RedisPoolFactory::create('rediss://waffle-redis:6379');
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
        $pool = RedisPoolFactory::create('redis://inconnu:pas-le-bon@waffle-redis:6379');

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
