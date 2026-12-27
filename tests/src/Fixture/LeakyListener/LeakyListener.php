<?php

declare(strict_types=1);

namespace AppTests\Fixture\LeakyListener;

use AppTests\Fixture\Listener\DemoEvent;
use Waffle\Commons\Contracts\EventDispatcher\EventListenerInterface;
use Waffle\Commons\EventDispatcher\Attribute\AsEventListener;

/** Écouteur fautif : un état modifiable, sans ResettableInterface. */
final class LeakyListener implements EventListenerInterface
{
    public private(set) int $seen = 0;

    #[AsEventListener]
    public function onDemo(DemoEvent $_event): void
    {
        $this->seen++;
    }
}
