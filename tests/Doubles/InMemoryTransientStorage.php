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

use ESL\SDK\V0_2_0\TransientStorageInterface;

/**
 * In-memory transient storage for testing.
 *
 * Stores transients in a PHP array with expiration tracking.
 * Expiration is checked on get() for realistic behavior.
 *
 * @since 0.8.0
 */
final class InMemoryTransientStorage implements TransientStorageInterface
{
    /**
     * Internal storage: key => ['value' => mixed, 'expires' => int].
     *
     * @var array<string, array{value: mixed, expires: int}>
     */
    private array $transients = [];

    /**
     * Current timestamp for testing.
     * Allows freezing time in tests.
     *
     * @var null|int Null = use real time.
     */
    private ?int $frozenTime = null;

    /**
     * @inheritDoc
     */
    public function get(string $key)
    {
        if ( ! isset($this->transients[$key])) {
            return false;
        }

        $entry = $this->transients[$key];
        $now = $this->frozenTime ?? time();

        // Check expiration
        if ($entry['expires'] > 0 && $entry['expires'] < $now) {
            unset($this->transients[$key]);

            return false;
        }

        return $entry['value'];
    }

    /**
     * @inheritDoc
     */
    public function set(string $key, $value, int $expiration): bool
    {
        $now = $this->frozenTime ?? time();

        $this->transients[$key] = [
            'value'   => $value,
            'expires' => $expiration > 0 ? $now + $expiration : 0,
        ];

        return true;
    }

    /**
     * @inheritDoc
     */
    public function delete(string $key): bool
    {
        if ( ! isset($this->transients[$key])) {
            return false;
        }

        unset($this->transients[$key]);

        return true;
    }

    /**
     * Freeze time for deterministic testing.
     *
     * @param int $timestamp Unix timestamp.
     *
     * @return void
     */
    public function freezeTime(int $timestamp): void
    {
        $this->frozenTime = $timestamp;
    }

    /**
     * Unfreeze time.
     *
     * @return void
     */
    public function unfreezeTime(): void
    {
        $this->frozenTime = null;
    }

    /**
     * Advance frozen time by seconds.
     *
     * @param int $seconds Seconds to advance.
     *
     * @return void
     */
    public function advanceTime(int $seconds): void
    {
        if (null !== $this->frozenTime) {
            $this->frozenTime += $seconds;
        }
    }

    /**
     * Check if transient exists (ignoring expiration).
     *
     * @param string $key Transient key.
     *
     * @return bool
     */
    public function has(string $key): bool
    {
        return isset($this->transients[$key]);
    }

    /**
     * Get all stored transients (for inspection).
     *
     * @return array<string, array{value: mixed, expires: int}>
     */
    public function all(): array
    {
        return $this->transients;
    }

    /**
     * Clear all transients.
     *
     * @return void
     */
    public function clear(): void
    {
        $this->transients = [];
    }
}
