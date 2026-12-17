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

use ESL\SDK\V1_0_0\OptionStorageInterface;

/**
 * In-memory option storage for testing.
 *
 * Stores options in a PHP array.
 * Allows inspection and manipulation for test assertions.
 *
 * @since 0.8.0
 */
final class InMemoryOptionStorage implements OptionStorageInterface
{
    /**
     * Internal storage.
     *
     * @var array<string, mixed>
     */
    private array $options = [];

    /**
     * Create with initial options.
     *
     * @param array<string, mixed> $initial Initial options.
     */
    public function __construct(array $initial = [])
    {
        $this->options = $initial;
    }

    /**
     * @inheritDoc
     */
    public function get(string $key, $default = false)
    {
        return $this->options[$key] ?? $default;
    }

    /**
     * @inheritDoc
     */
    public function update(string $key, $value, ?bool $autoload = null): bool
    {
        $this->options[$key] = $value;

        return true;
    }

    /**
     * @inheritDoc
     */
    public function delete(string $key): bool
    {
        if ( ! \array_key_exists($key, $this->options)) {
            return false;
        }

        unset($this->options[$key]);

        return true;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test helpers - not part of interface
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Check if option exists.
     *
     * @param string $key Option key.
     *
     * @return bool
     */
    public function has(string $key): bool
    {
        return \array_key_exists($key, $this->options);
    }

    /**
     * Get all stored options.
     *
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return $this->options;
    }

    /**
     * Clear all options.
     *
     * @return void
     */
    public function clear(): void
    {
        $this->options = [];
    }
}
