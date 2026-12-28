<?php

declare(strict_types=1);

namespace AppTests\Factory;

use App\Factory\AppKernelFactory;
use App\Security\WebAuthn\SharedChallengeStore;
use AppTests\AbstractTestCase;
use PHPUnit\Framework\Attributes\Test;
use Psr\Container\ContainerInterface;
use Waffle\Commons\Auth\WebAuthn\WebAuthnCeremony;
use Waffle\Commons\Contracts\Cache\CacheInterface;
use Waffle\Commons\Contracts\Constant\Constant;
use Waffle\Commons\Contracts\Core\KernelInterface;
use Waffle\Commons\Security\Container\SecureContainer;

/**
 * L'adaptateur `array` (tests/config/app.yaml) vit le temps d'une requête : le reset de
 * fin de requête le vide, derrière le décorateur de métriques aussi. Une cérémonie
 * WebAuthn tient sur deux requêtes : ses magasins ne vivent donc pas dans ce cache.
 */
final class ArrayCacheLifetimeTest extends AbstractTestCase
{
    #[Test]
    public function a_value_cached_in_memory_does_not_reach_the_next_request(): void
    {
        $kernel = self::bootedKernel();
        $cache = self::services($kernel)->get(CacheInterface::class);
        self::assertInstanceOf(CacheInterface::class, $cache);

        $cache->set('requete', 'première');
        self::assertSame('première', $cache->get('requete'));
        $kernel->reset();

        self::assertNull($cache->get('requete'));
    }

    #[Test]
    public function a_passkey_challenge_reaches_the_next_request(): void
    {
        $kernel = self::bootedKernel();
        $challenges = self::services($kernel)->get(SharedChallengeStore::class);
        self::assertInstanceOf(SharedChallengeStore::class, $challenges);
        $ceremony = self::services($kernel)->get(WebAuthnCeremony::class);
        self::assertInstanceOf(WebAuthnCeremony::class, $ceremony);

        $ceremonyId = bin2hex(random_bytes(16));
        $challenges->remember($ceremonyId, $ceremony->startAuthentication(userHandle: ''));
        $kernel->reset();

        self::assertNotNull($challenges->take($ceremonyId));
        self::assertNull($challenges->take($ceremonyId));
    }

    private static function bootedKernel(): KernelInterface
    {
        $kernel = AppKernelFactory::create(env: Constant::ENV_TEST);
        $kernel->boot()->configure();

        return $kernel;
    }

    /** Le conteneur interne, où les contrôleurs prennent leurs services, sans l'échelle de sécurité du SecureContainer. */
    private static function services(KernelInterface $kernel): ContainerInterface
    {
        $services = new \ReflectionProperty(SecureContainer::class, 'inner')->getValue($kernel->container);
        self::assertInstanceOf(ContainerInterface::class, $services);

        return $services;
    }
}
