<?php

declare(strict_types=1);

namespace AppTests\Factory;

use App\Exception\WeakSecretException;
use App\Factory\MetricsFactory;
use AppTests\AbstractTestCase;
use AppTests\Fixture\ArrayConfig;
use AppTests\Fixture\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Waffle\Commons\Contracts\Constant\Constant;
use Waffle\Commons\Contracts\Telemetry\Metrics\NullMetricsRegistry;
use Waffle\Commons\Http\Factory\ResponseFactory;
use Waffle\Commons\Http\Factory\ServerRequestFactory;
use Waffle\Commons\Http\Factory\StreamFactory;
use Waffle\Commons\Telemetry\Metric\ApcuMetricStore;
use Waffle\Commons\Telemetry\Metric\MetricsRegistry;

/**
 * L'accès à /waffle-metrics et au rapport de /readyz (S-A01-08) : piloté par la
 * configuration, sans liste d'adresses par défaut. Sans jeton ni adresse
 * configurés, l'endpoint n'existe pour personne, boucle locale comprise : l'application
 * reçoit la requête, comme pour tout autre chemin (ici, elle répond 418).
 */
final class MetricsFactoryTest extends AbstractTestCase
{
    private const string KEY = 'waffle.telemetry.metrics.';

    #[Test]
    public function without_configuration_nobody_may_scrape_not_even_loopback(): void
    {
        $config = new ArrayConfig([]);

        self::assertNull(MetricsFactory::token($config));
        self::assertSame([], MetricsFactory::allowedIps($config));
        self::assertSame(418, $this->scrape(new ArrayConfig([]), '127.0.0.1')->getStatusCode());
    }

    #[Test]
    public function an_empty_token_counts_as_none(): void
    {
        self::assertNull(MetricsFactory::token(new ArrayConfig([self::KEY . 'token' => ''])));
    }

    #[Test]
    public function the_configured_token_and_addresses_open_the_endpoint(): void
    {
        $token = bin2hex(random_bytes(32));
        $config = new ArrayConfig([self::KEY . 'token' => $token, self::KEY . 'allowed_ips' => ['10.0.0.5', 42]]);

        self::assertSame(['10.0.0.5'], MetricsFactory::allowedIps($config));
        self::assertSame(200, $this->scrape($config, '10.0.0.5')->getStatusCode());
        self::assertSame(200, $this->scrape($config, '203.0.113.9', 'Bearer ' . $token)->getStatusCode());
        self::assertSame(418, $this->scrape($config, '203.0.113.9')->getStatusCode());
    }

    /**
     * Des jetons que la règle complète des secrets (KeyMaterial d'utils) refuse : celle
     * que l'application applique à METRICS_TOKEN avant les middlewares de pipeline et
     * de telemetry, qui l'appliquent aussi.
     *
     * @return iterable<string, array{string}>
     */
    public static function weakTokens(): iterable
    {
        yield 'trop court' => ['trop-court'];
        yield '16 octets en hexadécimal' => [bin2hex(random_bytes(16))];
        yield 'un octet répété' => [str_repeat('m', 64)];
        yield 'le marqueur public' => ['ChangeMeInProduction-placeholder-32B'];
    }

    /** S-A04-07 : en production, un METRICS_TOKEN faible arrête le démarrage, en français, sans la valeur. */
    #[Test]
    #[DataProvider('weakTokens')]
    public function production_refuses_a_weak_token(#[\SensitiveParameter] string $token): void
    {
        try {
            MetricsFactory::token(new ArrayConfig([self::KEY . 'token' => $token]), Constant::ENV_PROD);
        } catch (WeakSecretException $exception) {
            self::assertStringContainsString(
                'METRICS_TOKEN est trop faible pour la production',
                $exception->getMessage(),
            );
            self::assertStringNotContainsString($token, $exception->getMessage());

            return;
        }

        self::fail('Un METRICS_TOKEN faible a démarré en production.');
    }

    /** Sans environnement donné, la configuration le dit (`waffle.env`), et rien vaut la production. */
    #[Test]
    public function the_environment_defaults_to_the_configuration_then_to_production(): void
    {
        $weak = [self::KEY . 'token' => 'trop-court'];

        self::assertNull(MetricsFactory::token(new ArrayConfig([
            ...$weak,
            'waffle.env' => Constant::ENV_TEST,
        ]), logger: new RecordingLogger()));

        $this->expectException(WeakSecretException::class);
        $this->scrape(new ArrayConfig($weak), '127.0.0.1');
    }

    /** Hors production, un jeton faible est ignoré (aucun accès par jeton), et le journal le dit. */
    #[Test]
    #[DataProvider('weakTokens')]
    public function outside_production_a_weak_token_grants_nothing_and_is_logged(
        #[\SensitiveParameter]
        string $token,
    ): void {
        foreach ([Constant::ENV_DEV, Constant::ENV_TEST] as $env) {
            $logger = new RecordingLogger();

            self::assertNull(MetricsFactory::token(new ArrayConfig([self::KEY . 'token' => $token]), $env, $logger));
            self::assertSame(['warning'], $logger->levels, $env);
            $message = implode("\n", $logger->messages);
            self::assertStringContainsString('METRICS_TOKEN', $message);
            self::assertStringNotContainsString($token, $message);
        }

        $config = new ArrayConfig([self::KEY . 'token' => $token, 'waffle.env' => Constant::ENV_DEV]);
        self::assertSame(418, $this->scrape($config, '203.0.113.9', 'Bearer ' . $token)->getStatusCode());
    }

    #[Test]
    public function a_strong_token_is_kept_in_every_environment(): void
    {
        $token = bin2hex(random_bytes(32));
        $config = new ArrayConfig([self::KEY . 'token' => $token]);

        self::assertSame($token, MetricsFactory::token($config, Constant::ENV_PROD));
        self::assertSame($token, MetricsFactory::token($config, Constant::ENV_DEV));
    }

    /** Le magasin APCu est lui-même un collecteur : son compteur de séries perdues est exporté. */
    #[Test]
    public function the_apcu_store_is_exported_as_a_collector(): void
    {
        $store = new ApcuMetricStore();
        $registry = new MetricsRegistry($store);

        $collectors = MetricsFactory::collectors($registry, $store);

        self::assertContains($store, $collectors);
        self::assertContains($registry, $collectors);
        foreach (MetricsFactory::collectors(new NullMetricsRegistry(), null) as $collector) {
            self::assertNotInstanceOf(ApcuMetricStore::class, $collector);
        }
    }

    private function scrape(
        ArrayConfig $config,
        string $remoteAddress,
        ?string $authorization = null,
    ): ResponseInterface {
        $middleware = MetricsFactory::middleware(
            $config,
            new NullMetricsRegistry(),
            null,
            new ResponseFactory(),
            new StreamFactory(),
        );
        $request = new ServerRequestFactory()->createServerRequest('GET', 'http://localhost/waffle-metrics', [
            'REMOTE_ADDR' => $remoteAddress,
        ]);
        if ($authorization !== null) {
            $request = $request->withHeader('Authorization', $authorization);
        }

        return $middleware->process($request, new class implements RequestHandlerInterface {
            #[\Override]
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new ResponseFactory()->createResponse(418);
            }
        });
    }
}
