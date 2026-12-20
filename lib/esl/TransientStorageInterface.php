<?php

/*
 * ESL License SDK.
 *
 * Boundary for expiring values (transients).
 *
 * Ported from ESL 0.39.0 (src/Adapters), trimmed to the methods the SDK uses.
 */

namespace ESL\SDK\V0_3_0;

\defined('ABSPATH') || exit;

interface TransientStorageInterface
{
    /**
     * @return mixed The value, or false when missing or expired.
     */
    public function get(string $key);

    /**
     * @param mixed $value
     * @param int   $expiration Seconds until expiry; 0 for no expiry.
     */
    public function set(string $key, $value, int $expiration): bool;

    public function delete(string $key): bool;
}
