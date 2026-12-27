<?php

declare(strict_types=1);

namespace AppTests\Discovery;

use App\Discovery\EventListenerDiscovery;
use AppTests\AbstractTestCase;
use AppTests\Fixture\Listener\DemoEvent;
use AppTests\Fixture\StatefulListener\CountingListener;
use PHPUnit\Framework\Attributes\Test;
use Waffle\Commons\Container\Container;
use Waffle\Commons\Container\Exception\ComplianceException;
use Waffle\Commons\EventDispatcher\Dispatcher\EventDispatcher;
use Waffle\Commons\EventDispatcher\Provider\ListenerProvider;

/**
 * Découverte des écouteurs (extraite d'AppKernelFactory en Beta-4).
 *
 * Le scan doit être strictement sélectif : seuls les fichiers PHP portant le
 * marqueur ET dont la classe implémente EventListenerInterface sont enregistrés.
 * Tout le reste — extension étrangère, fichier sans marqueur, fichier sans
 * classe, classe qui n'est pas un écouteur — est ignoré sans erreur.
 */
final class EventListenerDiscoveryTest extends AbstractTestCase
{
    private const string FIXTURES = __DIR__ . '/../Fixture/Listener';

    #[Test]
    public function an_absent_directory_is_a_silent_no_op(): void
    {
        $provider = new ListenerProvider();

        EventListenerDiscovery::discover($provider, new Container(), self::FIXTURES . '/inexistant');

        self::assertSame([], [...$provider->getListenersForEvent(new DemoEvent())]);
    }

    #[Test]
    public function only_the_annotated_listener_of_the_directory_is_registered(): void
    {
        $provider = new ListenerProvider();

        // Le répertoire contient aussi : un événement sans marqueur, une classe
        // portant le marqueur sans implémenter l'interface, un fichier PHP sans
        // classe, et un fichier .txt — tous doivent être ignorés.
        EventListenerDiscovery::discover($provider, new Container(), self::FIXTURES);

        $listeners = [...$provider->getListenersForEvent(new DemoEvent())];
        self::assertCount(1, $listeners);
    }

    /**
     * `#[AsEventListener(event: X::class, priority: 5)]` avant la déclaration : le
     * `class` de `X::class` n'est pas une déclaration, l'écouteur est bien trouvé.
     */
    #[Test]
    public function a_class_attribute_naming_its_event_with_class_then_a_named_argument_is_registered(): void
    {
        $provider = new ListenerProvider();

        EventListenerDiscovery::discover($provider, new Container(), __DIR__ . '/../Fixture/NamedArgumentListener');

        self::assertCount(1, [...$provider->getListenersForEvent(new DemoEvent())]);
    }

    #[Test]
    public function discovery_is_idempotent_per_provider_instance(): void
    {
        $provider = new ListenerProvider();

        EventListenerDiscovery::discover($provider, new Container(), self::FIXTURES);
        $afterFirstPass = count([...$provider->getListenersForEvent(new DemoEvent())]);

        self::assertSame(1, $afterFirstPass);
    }

    /** Un écouteur vit aussi longtemps que le worker : le conteneur le remet à zéro entre deux requêtes. */
    #[Test]
    public function a_listener_keeping_state_is_reset_with_the_container(): void
    {
        $container = new Container();
        $provider = new ListenerProvider();
        EventListenerDiscovery::discover($provider, $container, __DIR__ . '/../Fixture/StatefulListener');
        $container->lock();

        $listener = $container->get(CountingListener::class);
        self::assertInstanceOf(CountingListener::class, $listener);
        new EventDispatcher($provider)->dispatch(new DemoEvent());
        $seen = [$listener->seen];

        $container->reset();
        $seen[] = $listener->seen;

        self::assertSame([1, 0], $seen);
    }

    #[Test]
    public function a_listener_leaking_state_is_refused_by_the_development_scan(): void
    {
        $container = new Container(strictComplianceScan: true);
        EventListenerDiscovery::discover(new ListenerProvider(), $container, __DIR__ . '/../Fixture/LeakyListener');

        $this->expectException(ComplianceException::class);
        $this->expectExceptionMessage('LeakyListener::$seen');

        $container->lock();
    }
}
