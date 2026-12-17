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

use ESL\SDK\V1_0_0\EnvironmentInterface;

/**
 * Mock environment for testing.
 *
 * Returns deterministic values for all environment functions.
 * All values are configurable.
 *
 * @since 0.8.0
 */
final class MockEnvironment implements EnvironmentInterface
{
    /**
     * Base home URL.
     *
     * @var string
     */
    private string $homeUrl;

    /**
     * Base admin URL.
     *
     * @var string
     */

    /**
     * Frozen timestamp for deterministic testing.
     *
     * @var int
     */
    private int $frozenTimestamp;

    /**
     * Current screen ID for admin context.
     *
     * @var null|string
     */
    private ?string $currentScreenId = null;

    private string $remoteAddress = '203.0.113.10';

    /**
     * Create with configurable values.
     *
     * @param string   $homeUrl   Home URL (default: https://example.com).
     * @param null|int $timestamp Frozen timestamp (default: current time).
     */
    public function __construct(
        string $homeUrl = 'https://example.com',
        ?int $timestamp = null
    ) {
        $this->homeUrl = rtrim($homeUrl, '/');
        $this->frozenTimestamp = $timestamp ?? time();
    }

    /**
     * @inheritDoc
     */
    public function homeUrl(string $path = ''): string
    {
        if ('' === $path) {
            return $this->homeUrl;
        }

        return $this->homeUrl . '/' . ltrim($path, '/');
    }

    /**
     * @inheritDoc
     *
     * @return int|string
     */
    public function currentTime(string $type)
    {
        switch ($type) {
            case 'timestamp':
                return $this->frozenTimestamp;

            case 'mysql':
                return gmdate('Y-m-d H:i:s', $this->frozenTimestamp);

            default:
                return gmdate($type, $this->frozenTimestamp);
        }
    }

    /**
     * The frozen timestamp, as time() would return it.
     */
    public function now(): int
    {
        return $this->frozenTimestamp;
    }

    public function remoteAddress(): string
    {
        return $this->remoteAddress;
    }

    /**
     * Set the client address the next requests appear to come from.
     */
    public function setRemoteAddress(string $address): void
    {
        $this->remoteAddress = $address;
    }

    /**
     * {@inheritDoc}
     *
     * In tests, we apply basic sanitization for realism.
     */
    public function sanitizeTextField(string $value): string
    {
        return trim(strip_tags($value));
    }

    /**
     * {@inheritDoc}
     *
     * In tests, we apply basic key sanitization.
     */
    public function sanitizeKey(string $key): string
    {
        return preg_replace('/[^a-z0-9_\-]/', '', strtolower($key));
    }

    /**
     * @inheritDoc
     */
    public function escHtml(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }

    /**
     * @inheritDoc
     */
    public function escUrl(string $url): string
    {
        $sanitized = filter_var($url, FILTER_SANITIZE_URL);

        return $sanitized ?: '';
    }

    /**
     * @inheritDoc
     */
    public function escAttr(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }

    /**
     * {@inheritDoc}
     *
     * Pass through in tests - just return as-is.
     */
    public function wpKsesPost(string $value): string
    {
        return $value;
    }

    /**
     * @inheritDoc
     */
    public function getCurrentScreenId(): ?string
    {
        return $this->currentScreenId;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test helpers
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Set frozen timestamp.
     *
     * @param int $timestamp Unix timestamp.
     *
     * @return void
     */
    public function setTimestamp(int $timestamp): void
    {
        $this->frozenTimestamp = $timestamp;
    }

    /**
     * Advance time by seconds.
     *
     * @param int $seconds Seconds to advance.
     *
     * @return void
     */
    public function advanceTime(int $seconds): void
    {
        $this->frozenTimestamp += $seconds;
    }

    /**
     * Set the current screen ID.
     *
     * @param null|string $screenId Screen ID or null.
     *
     * @return void
     */
    public function setCurrentScreenId(?string $screenId): void
    {
        $this->currentScreenId = $screenId;
    }
}
