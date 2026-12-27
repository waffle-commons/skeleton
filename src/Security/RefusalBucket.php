<?php

declare(strict_types=1);

namespace App\Security;

use Waffle\Commons\Contracts\RateLimit\LimiterStateStorageInterface;
use Waffle\Commons\Contracts\RateLimit\RateLimitDecision;
use Waffle\Commons\Contracts\RateLimit\TokenBucket;

/**
 * Le seau des identifiants refusés : le refus qui le vide arrête l'adresse pendant une
 * période, le temps que le seau se remplisse ({@see RefusalMarks}).
 */
final readonly class RefusalBucket implements LimiterStateStorageInterface
{
    public function __construct(
        private LimiterStateStorageInterface $bucket,
        private RefusalMarks $marks,
    ) {}

    #[\Override]
    public function consume(string $key, TokenBucket $bucket, int $cost): RateLimitDecision
    {
        $decision = $this->bucket->consume($key, $bucket, $cost);
        if ($decision->remaining > 0) {
            return $decision;
        }

        $wait = $bucket->periodSeconds;
        $this->marks->stop($key, $wait);

        // Seau déjà vide : un essai évalué en parallèle. Il annonce l'attente de la marque.
        return $decision->allowed ? $decision : new RateLimitDecision(false, $decision->limit, 0, $wait, $wait);
    }
}
