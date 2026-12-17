<?php

/*
 * ESL License SDK.
 *
 * WordPress hooks and REST route registration.
 *
 * Ported from ESL 0.39.0 (src/Adapters), trimmed to the methods the SDK uses.
 */

namespace Acme\Chirp\EslSdk_0f8366b1153b;

\defined('ABSPATH') || exit;

final class WPHooks implements HooksInterface
{
    public function addAction(string $tag, callable $callback, int $priority = 10, int $args = 1): bool
    {
        return add_action($tag, $callback, $priority, $args);
    }

    public function addFilter(string $tag, callable $callback, int $priority = 10, int $args = 1): bool
    {
        return add_filter($tag, $callback, $priority, $args);
    }

    public function registerRestRoute(string $namespace, string $route, array $args): bool
    {
        return register_rest_route($namespace, $route, $args);
    }
}
