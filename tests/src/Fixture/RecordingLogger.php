<?php

declare(strict_types=1);

namespace AppTests\Fixture;

use Psr\Log\AbstractLogger;
use Stringable;

/**
 * Journal espion des tests : retient le niveau et le message de chaque entrée.
 */
final class RecordingLogger extends AbstractLogger
{
    /** @var list<string> */
    public private(set) array $levels = [];

    /** @var list<string> */
    public private(set) array $messages = [];

    #[\Override]
    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->levels[] = is_string($level) ? $level : 'unknown';
        $this->messages[] = (string) $message;
    }
}
