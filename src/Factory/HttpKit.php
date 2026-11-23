<?php

declare(strict_types=1);

namespace App\Factory;

use Waffle\Commons\Contracts\Telemetry\TextMapPropagatorInterface;
use Waffle\Commons\Contracts\Telemetry\TracerInterface;
use Waffle\Commons\Http\Factory\ResponseFactory;
use Waffle\Commons\Http\Factory\StreamFactory;

/**
 * Les fabriques PSR-17 et le traçage que partagent les middlewares de la pile.
 */
final readonly class HttpKit
{
    public function __construct(
        public ResponseFactory $responseFactory,
        public StreamFactory $streamFactory,
        public TracerInterface $tracer,
        public TextMapPropagatorInterface $propagator,
    ) {}
}
