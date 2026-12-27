<?php

declare(strict_types=1);

namespace App\Security;

use Closure;
use Redis;
use Throwable;
use Waffle\Commons\Contracts\Data\Connection\RedisConnectionPoolInterface;
use Waffle\Commons\Contracts\RateLimit\LimiterStateStorageInterface;
use Waffle\Commons\Contracts\RateLimit\RateLimitDecision;
use Waffle\Commons\Contracts\RateLimit\TokenBucket;
use Waffle\Commons\Data\RateLimit\StateStorageException;

/**
 * Les adresses arrêtées après trop d'identifiants refusés : une marque par adresse dans
 * Redis, qui s'efface d'elle-même à la fin de l'attente.
 *
 * Lue par un limiteur comme l'état d'un seau, elle ne prend jamais rien : c'est ce qui
 * permet de ne pas compter les identifiants acceptés. Une panne de Redis suit donc
 * `on_storage_failure`, comme pour un seau.
 */
final readonly class RefusalMarks implements LimiterStateStorageInterface
{
    public function __construct(
        private RedisConnectionPoolInterface $pool,
        private string $prefix,
    ) {}

    /**
     * Arrête `$key` pendant `$seconds` secondes.
     *
     * @throws StateStorageException Redis injoignable.
     */
    public function stop(string $key, int $seconds): void
    {
        $this->run(fn(Redis $redis): int => $redis->setex($this->prefix . $key, $seconds, '1') ? $seconds : 0);
    }

    /** @throws StateStorageException Redis injoignable. */
    #[\Override]
    public function consume(string $key, TokenBucket $bucket, int $cost): RateLimitDecision
    {
        $wait = $this->run(function (Redis $redis) use ($key): int {
            $seconds = $redis->ttl($this->prefix . $key);

            return is_int($seconds) ? $seconds : 0;
        });

        return $wait > 0
            ? new RateLimitDecision(false, $bucket->capacity, 0, $wait, $wait)
            // Rien n'est compté : sans `enforced`, la réponse garde les en-têtes du seau principal.
            : new RateLimitDecision(true, $bucket->capacity, $bucket->capacity, 0, 0, false);
    }

    /**
     * @param Closure(Redis): int $command
     *
     * @throws StateStorageException Redis injoignable.
     */
    private function run(Closure $command): int
    {
        try {
            $lease = $this->pool->acquire();
        } catch (Throwable $e) {
            throw StateStorageException::transport($e);
        }

        try {
            $client = $lease->client();

            return $client instanceof Redis ? $command($client) : throw StateStorageException::unexpectedClient();
        } catch (StateStorageException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw StateStorageException::transport($e);
        } finally {
            $this->pool->release($lease);
        }
    }
}
