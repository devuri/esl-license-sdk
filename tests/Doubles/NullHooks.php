<?php

/*
 * Test double ported from ESL 0.39.0 (src/Connect/Testing).
 *
 * The full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

/*
 * This file is part of the Easy Software License plugin.
 *
 * Minimum supported PHP version: 7.4 (also tested on 8.0–8.2).
 *
 * Design business logic to be testable without WordPress or WooCommerce.
 * WordPress-specific integration (hooks, options, meta) is tested separately.
 * Limit WordPress usage to thin integration layers tested separately.
 *
 * See the PremiumPocket Coding Standards and Testing Guidelines
 * documentation in this repository for full details.
 */

namespace ESL\SDK\Tests\Doubles;

use ESL\SDK\V1_0_0\HooksInterface;

/**
 * Null hooks implementation for testing.
 *
 * All hook registrations are no-ops.
 * Optionally records registrations for assertions.
 *
 * @since 0.8.0
 */
final class NullHooks implements HooksInterface
{
    /**
     * Recorded action registrations.
     *
     * @var array<int, array{tag: string, priority: int, args: int}>
     */
    private array $actions = [];

    /**
     * Recorded filter registrations.
     *
     * @var array<int, array{tag: string, priority: int, args: int}>
     */
    private array $filters = [];

    /**
     * Recorded REST route registrations.
     *
     * @var array<int, array{namespace: string, route: string, args: array}>
     */
    private array $restRoutes = [];

    /**
     * @inheritDoc
     */
    public function addAction(string $tag, callable $callback, int $priority = 10, int $args = 1): bool
    {
        $this->actions[] = [
            'tag'      => $tag,
            'priority' => $priority,
            'args'     => $args,
            'callback' => $callback,
        ];

        return true;
    }

    /**
     * @inheritDoc
     */
    public function addFilter(string $tag, callable $callback, int $priority = 10, int $args = 1): bool
    {
        $this->filters[] = [
            'tag'      => $tag,
            'priority' => $priority,
            'args'     => $args,
            'callback' => $callback,
        ];

        return true;
    }

    /**
     * @inheritDoc
     */
    public function registerRestRoute(string $namespace, string $route, array $args): bool
    {
        $this->restRoutes[] = [
            'namespace' => $namespace,
            'route'     => $route,
            'args'      => $args,
        ];

        return true;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Assertion helpers
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Check if action was registered.
     *
     * @param string $tag Action tag.
     *
     * @return bool
     */
    public function hasAction(string $tag): bool
    {
        foreach ($this->actions as $action) {
            if ($action['tag'] === $tag) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if filter was registered.
     *
     * @param string $tag Filter tag.
     *
     * @return bool
     */
    public function hasFilter(string $tag): bool
    {
        foreach ($this->filters as $filter) {
            if ($filter['tag'] === $tag) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if REST route was registered.
     *
     * @param string $route Route path (partial match).
     *
     * @return bool
     */
    public function hasRestRoute(string $route): bool
    {
        foreach ($this->restRoutes as $registered) {
            if (false !== strpos($registered['route'], $route)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get all registered actions.
     *
     * @return array
     */
    public function getActions(): array
    {
        return $this->actions;
    }

    /**
     * Get all registered filters.
     *
     * @return array
     */
    public function getFilters(): array
    {
        return $this->filters;
    }

    /**
     * Get all registered REST routes.
     *
     * @return array
     */
    public function getRestRoutes(): array
    {
        return $this->restRoutes;
    }

    /**
     * Clear all recorded registrations.
     *
     * @return void
     */
    public function clear(): void
    {
        $this->actions = [];
        $this->filters = [];
        $this->restRoutes = [];
    }

    /**
     * Callbacks registered for a tag, actions and filters alike, in order.
     *
     * @return callable[]
     */
    public function callbacksFor(string $tag): array
    {
        $callbacks = [];
        foreach (array_merge($this->actions, $this->filters) as $hook) {
            if ($hook['tag'] === $tag) {
                $callbacks[] = $hook['callback'];
            }
        }

        return $callbacks;
    }
}
