<?php

declare(strict_types=1);

namespace AppTests\Fixture\StatefulListener;

use AppTests\Fixture\Listener\DemoEvent;
use Waffle\Commons\Contracts\EventDispatcher\EventListenerInterface;
use Waffle\Commons\Contracts\Service\ResettableInterface;
use Waffle\Commons\EventDispatcher\Attribute\AsEventListener;

/** Écouteur qui garde un état par requête et sait le rendre, comme le framework le demande. */
final class CountingListener implements EventListenerInterface, ResettableInterface
{
    public private(set) int $seen = 0;

    #[AsEventListener]
    public function onDemo(DemoEvent $_event): void
    {
        $this->seen++;
    }

    #[\Override]
    public function reset(): void
    {
        $this->seen = 0;
    }
}
