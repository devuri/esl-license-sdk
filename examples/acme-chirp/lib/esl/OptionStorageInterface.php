<?php

/*
 * ESL License SDK.
 *
 * Boundary for persistent options (wp_options).
 *
 * Ported from ESL 0.39.0 (src/Adapters), trimmed to the methods the SDK uses.
 */

namespace Acme\Chirp\EslSdk_0f8366b1153b;

\defined('ABSPATH') || exit;

interface OptionStorageInterface
{
    /**
     * @param mixed $default Returned when the option does not exist.
     *
     * @return mixed
     */
    public function get(string $key, $default = false);

    /**
     * @param mixed     $value
     * @param null|bool $autoload Null leaves WordPress's default.
     */
    public function update(string $key, $value, ?bool $autoload = null): bool;

    public function delete(string $key): bool;
}
