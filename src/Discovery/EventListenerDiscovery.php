<?php

declare(strict_types=1);

namespace App\Discovery;

use ReflectionClass;
use Waffle\Commons\Contracts\EventDispatcher\EventListenerInterface;
use Waffle\Commons\EventDispatcher\Attribute\AsEventListener;
use Waffle\Commons\EventDispatcher\Provider\ListenerProvider;
use Waffle\Commons\Utils\Service\ClassParser;

/**
 * Découverte des écouteurs d'événements : scanne un répertoire à la recherche
 * de classes portant `#[AsEventListener]` et les enregistre auprès du
 * `ListenerProvider`.
 *
 * Extrait de `AppKernelFactory` (refactorisation Beta-4) pour garder la fabrique
 * du kernel concentrée sur le câblage. Le nom de classe vient du `ClassParser`
 * partagé (paquet utils, tokenizer natif : un `X::class` dans un attribut n'est
 * jamais pris pour une déclaration), et l'attribut est lu par réflexion sur la
 * classe et ses méthodes, jamais par une recherche de sous-chaîne.
 */
final class EventListenerDiscovery
{
    /**
     * Scanne `$directory` et enregistre chaque écouteur découvert.
     */
    public static function discover(ListenerProvider $provider, string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $parser = new ClassParser();
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(
            $directory,
            \RecursiveDirectoryIterator::SKIP_DOTS,
        ));

        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo) {
                continue;
            }

            self::registerFile($provider, $parser, $file);
        }
    }

    /**
     * Enregistre un unique fichier s'il déclare bien un écouteur.
     */
    private static function registerFile(ListenerProvider $provider, ClassParser $parser, \SplFileInfo $file): void
    {
        if (!$file->isFile() || $file->getExtension() !== 'php') {
            return;
        }

        $fqcn = $parser->className($file->getPathname());
        if ($fqcn === '' || !class_exists($fqcn)) {
            return;
        }

        $class = new ReflectionClass($fqcn);
        if (!$class->implementsInterface(EventListenerInterface::class) || !self::isMarked($class)) {
            return;
        }

        $instance = $class->newInstance();
        if ($instance instanceof EventListenerInterface) {
            $provider->register($instance);
        }
    }

    /**
     * Vrai si la classe, ou l'une de ses méthodes, porte `#[AsEventListener]`.
     *
     * @param ReflectionClass<object> $class
     */
    private static function isMarked(ReflectionClass $class): bool
    {
        if ($class->getAttributes(AsEventListener::class) !== []) {
            return true;
        }

        foreach ($class->getMethods() as $method) {
            if ($method->getAttributes(AsEventListener::class) !== []) {
                return true;
            }
        }

        return false;
    }
}
