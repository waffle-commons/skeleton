<?php

declare(strict_types=1);

namespace AppTests\Fixture\Listener;

/**
 * Ce fichier mentionne AsEventListener dans sa documentation mais n'implémente
 * pas EventListenerInterface : la découverte le rejette sans l'instancier ni
 * l'enregistrer.
 */
final class NotAListener
{
    public function handle(): void {}
}
