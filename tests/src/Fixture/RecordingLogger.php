<?php

declare(strict_types=1);

namespace AppTests\Fixture;

use Psr\Log\AbstractLogger;
use Stringable;

/**
 * Journal espion des tests : retient le niveau et le message de chaque entrée, et les
 * valeurs textuelles de son contexte.
 */
final class RecordingLogger extends AbstractLogger
{
    /** @var list<string> */
    public private(set) array $levels = [];

    /** @var list<string> */
    public private(set) array $messages = [];

    /** @var list<array<string, string>> */
    public private(set) array $contexts = [];

    #[\Override]
    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->levels[] = is_string($level) ? $level : 'unknown';
        $this->messages[] = (string) $message;
        $texts = [];
        foreach ($context as $key => $value) {
            if (!is_string($key) || !is_string($value)) {
                continue;
            }

            $texts[$key] = $value;
        }

        $this->contexts[] = $texts;
    }
}
