<?php

declare(strict_types=1);

use App\Factory\LoggerFactory;

require_once __DIR__ . '/../vendor/autoload.php';

define('APP_ROOT', realpath(path: dirname(path: __DIR__)));
const APP_CONFIG = 'tests/config';

require_once __DIR__ . '/src/AbstractTestCase.php';

// Les journaux de l'application pendant les tests (phpunit.xml : WAFFLE_LOG_STREAM vaut
// var/log/test.log). Une destination sous var/ est créée si elle manque, var/ n'étant pas
// versionné, et repart vide à chaque lancement : elle ne garde que les journaux du dernier.
// Un flux (php://stderr) ou un chemin hors de var/, choisi avant le lancement, reste intact.
$testLog = LoggerFactory::stream();
if (str_starts_with($testLog, dirname(__DIR__) . '/var/')) {
    $testLogDir = dirname($testLog);
    if (!is_dir($testLogDir) && !mkdir($testLogDir, 0o775, true) && !is_dir($testLogDir)) {
        throw new RuntimeException(sprintf(
            'Le dossier des journaux de test « %s » ne peut pas être créé.',
            $testLogDir,
        ));
    }

    file_put_contents($testLog, '');
}

// Helpers de test requis : inclusion manuelle.
