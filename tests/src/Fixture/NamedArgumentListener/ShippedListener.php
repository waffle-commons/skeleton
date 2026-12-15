<?php

declare(strict_types=1);

namespace AppTests\Fixture\NamedArgumentListener;

use AppTests\Fixture\Listener\DemoEvent;
use Waffle\Commons\Contracts\EventDispatcher\EventListenerInterface;
use Waffle\Commons\EventDispatcher\Attribute\AsEventListener;

/**
 * Écouteur dont l'attribut, posé sur la classe, nomme l'événement par `::class`
 * puis un second argument nommé : le jeton `class` de `DemoEvent::class` précède
 * la vraie déclaration et ne doit pas être pris pour elle.
 */
#[AsEventListener(event: DemoEvent::class, priority: 5)]
final class ShippedListener implements EventListenerInterface
{
    public function __invoke(DemoEvent $event): void
    {
        // Aucun effet de bord : seul l'enregistrement est vérifié.
    }
}
