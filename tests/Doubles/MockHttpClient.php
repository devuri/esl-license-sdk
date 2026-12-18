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

use ESL\SDK\V0_2_0\HttpClientInterface;

/**
 * Mock HTTP client for testing.
 *
 * Returns pre-configured responses for specific URLs or patterns.
 * Records requests for assertion.
 *
 * @since 0.8.0
 */
final class MockHttpClient implements HttpClientInterface
{
    /**
     * Default response when no specific response configured.
     *
     * @var array
     */
    private array $defaultResponse = [
        'is_error'      => false,
        'error_message' => null,
        'code'          => 200,
        'body'          => '{}',
        'file'          => null,
    ];

    /**
     * Configured responses by URL pattern.
     *
     * @var array<string, array>
     */
    private array $responses = [];

    /**
     * Request history for assertions.
     *
     * @var array<int, array{method: string, url: string, args: array}>
     */
    private array $requestHistory = [];

    /**
     * Create with a default response.
     *
     * @param null|array $defaultResponse Default response for all requests.
     */
    public function __construct(?array $defaultResponse = null)
    {
        if (null !== $defaultResponse) {
            $this->defaultResponse = array_merge($this->defaultResponse, $defaultResponse);
        }
    }

    /**
     * @inheritDoc
     */
    public function post(string $url, array $args = []): array
    {
        return $this->request('POST', $url, $args);
    }

    /**
     * @inheritDoc
     */
    public function get(string $url, array $args = []): array
    {
        return $this->request('GET', $url, $args);
    }

    /**
     * @inheritDoc
     */
    public function download(string $url, array $args = []): array
    {
        return $this->request('DOWNLOAD', $url, $args);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Configuration methods
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Configure response for URL pattern.
     *
     * @param string $urlPattern Substring to match in URL.
     * @param array  $response   Response to return.
     *
     * @return self
     */
    public function addResponse(string $urlPattern, array $response): self
    {
        $this->responses[$urlPattern] = array_merge($this->defaultResponse, $response);

        return $this;
    }

    /**
     * Configure JSON response body.
     *
     * @param string $urlPattern Substring to match in URL.
     * @param array  $data       Data to JSON encode.
     * @param int    $code       HTTP status code.
     *
     * @return self
     */
    public function addJsonResponse(string $urlPattern, array $data, int $code = 200): self
    {
        return $this->addResponse($urlPattern, [
            'code' => $code,
            'body' => json_encode($data),
        ]);
    }

    /**
     * Configure error response.
     *
     * @param string $urlPattern   Substring to match in URL.
     * @param string $errorMessage Error message.
     *
     * @return self
     */
    public function addErrorResponse(string $urlPattern, string $errorMessage): self
    {
        return $this->addResponse($urlPattern, [
            'is_error'      => true,
            'error_message' => $errorMessage,
            'code'          => 0,
            'body'          => '',
        ]);
    }

    /**
     * Configure a successful file download.
     */
    public function addDownloadResponse(string $urlPattern, string $file): self
    {
        return $this->addResponse($urlPattern, [
            'code' => 200,
            'body' => '',
            'file' => $file,
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Assertion helpers
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Get all recorded requests.
     *
     * @return array<int, array{method: string, url: string, args: array}>
     */
    public function getRequestHistory(): array
    {
        return $this->requestHistory;
    }

    /**
     * Get the last request.
     *
     * @return null|array{method: string, url: string, args: array}
     */
    public function getLastRequest(): ?array
    {
        if (empty($this->requestHistory)) {
            return null;
        }

        return $this->requestHistory[\count($this->requestHistory) - 1];
    }

    /**
     * Get request count.
     *
     * @return int
     */
    public function getRequestCount(): int
    {
        return \count($this->requestHistory);
    }

    /**
     * Clear request history.
     *
     * @return void
     */
    public function clearHistory(): void
    {
        $this->requestHistory = [];
    }

    /**
     * Assert a request was made to URL pattern.
     *
     * @param string $urlPattern URL pattern to find.
     *
     * @return bool
     */
    public function wasRequestMadeTo(string $urlPattern): bool
    {
        foreach ($this->requestHistory as $request) {
            if (false !== strpos($request['url'], $urlPattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Record and resolve a configured request.
     */
    private function request(string $method, string $url, array $args): array
    {
        $this->requestHistory[] = [
            'method' => $method,
            'url'    => $url,
            'args'   => $args,
        ];

        foreach ($this->responses as $pattern => $response) {
            if (false !== strpos($url, $pattern)) {
                return $response;
            }
        }

        return $this->defaultResponse;
    }
}
