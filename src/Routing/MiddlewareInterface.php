<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Routing;

/**
 * Onion-style middleware (simplified PSR-15, no HTTP message dependency:
 * an Update is not an HTTP request). Call $next($context) to continue the
 * pipeline, or simply don't (or call $context->stopPropagation()) to
 * short-circuit it.
 */
interface MiddlewareInterface
{
    /**
     * Handles the update and decides whether to continue the pipeline.
     *
     * @param Context $context Current update context.
     * @param \Closure $next Continuation: call $next($context) to run the rest of the pipeline.
     */
    public function process(Context $context, \Closure $next): void;
}
