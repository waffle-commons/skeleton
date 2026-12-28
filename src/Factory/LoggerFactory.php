<?php

declare(strict_types=1);

namespace App\Factory;

use Psr\Log\InvalidArgumentException;
use Waffle\Commons\Log\Channel\LogChannel;
use Waffle\Commons\Log\StreamLogger;

/**
 * Les journaux JSON de l'application ({@see StreamLogger}) : une seule fabrique, donc
 * une seule destination pour tous les canaux.
 *
 * Par défaut, la sortie d'erreur du processus, que Docker et Kubernetes collectent.
 * WAFFLE_LOG_STREAM en choisit une autre : un flux PHP (`php://stdout`), un chemin
 * absolu, ou un chemin relatif, résolu sous la racine du projet et jamais sous le
 * répertoire courant. Elle est lue dans l'environnement du processus (Docker,
 * Kubernetes, phpunit.xml), pas dans `.env`. phpunit.xml la pose sur
 * `var/log/test.log` : les journaux des tests négatifs ne couvrent plus la sortie de
 * PHPUnit.
 *
 * Sans état : chaque appel ouvre son flux, que le logger ferme à sa destruction.
 */
final class LoggerFactory
{
    /** Variable d'environnement de la destination des journaux. */
    public const string STREAM_ENV_KEY = 'WAFFLE_LOG_STREAM';

    /** Destination par défaut : la sortie d'erreur du processus. */
    public const string DEFAULT_STREAM = 'php://stderr';

    /**
     * Un logger JSON du canal `$channel`, qui écrit vers {@see self::stream()}.
     *
     * @throws InvalidArgumentException La destination ne s'ouvre pas.
     */
    public static function create(string $channel = LogChannel::APP): StreamLogger
    {
        return new StreamLogger(streamPath: self::stream(), channel: $channel);
    }

    /**
     * La destination des journaux : WAFFLE_LOG_STREAM quand elle est renseignée, sinon
     * la sortie d'erreur. Un flux (`schéma://…`) ou un chemin absolu est gardé tel quel ;
     * un chemin relatif part de la racine du projet.
     */
    public static function stream(): string
    {
        $stream = getenv(self::STREAM_ENV_KEY);
        if ($stream === false || $stream === '') {
            return self::DEFAULT_STREAM;
        }

        if (str_contains($stream, '://') || str_starts_with($stream, '/')) {
            return $stream;
        }

        return dirname(__DIR__, 2) . '/' . $stream;
    }
}
