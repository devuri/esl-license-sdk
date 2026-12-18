<?php

/*
 * ESL License SDK.
 *
 * Boundary for hook and REST route registration.
 *
 * Ported from ESL 0.39.0 (src/Adapters), trimmed to the methods the SDK uses.
 */

namespace ESL\SDK\V0_2_0;

\defined('ABSPATH') || exit;

interface HooksInterface
{
    public function addAction(string $tag, callable $callback, int $priority = 10, int $args = 1): bool;

    public function addFilter(string $tag, callable $callback, int $priority = 10, int $args = 1): bool;

    public function registerRestRoute(string $namespace, string $route, array $args): bool;
}
