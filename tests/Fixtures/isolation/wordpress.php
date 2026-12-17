<?php

/*
 * Minimal WordPress for isolation fixtures. Each fixture runs in its own PHP
 * process, so this state lives only for that process.
 */

declare(strict_types=1);

define('ABSPATH', sys_get_temp_dir() . '/esl-sdk-isolation/');

$GLOBALS['wp_test'] = ['hooks' => [], 'options' => [], 'transients' => [], 'routes' => [], 'shortcodes' => [], 'wrong' => []];

function add_filter($tag, $cb, $priority = 10, $args = 1) { $GLOBALS['wp_test']['hooks'][$tag][] = $cb; return true; }
function add_action($tag, $cb, $priority = 10, $args = 1) { return add_filter($tag, $cb, $priority, $args); }
function apply_filters($tag, $value, ...$args) { foreach ($GLOBALS['wp_test']['hooks'][$tag] ?? [] as $cb) { $value = $cb($value, ...$args); } return $value; }
function do_action($tag, ...$args) { foreach ($GLOBALS['wp_test']['hooks'][$tag] ?? [] as $cb) { $cb(...$args); } }
function register_rest_route($ns, $route, $args) { $GLOBALS['wp_test']['routes'][] = $ns . $route; return true; }
function add_shortcode($tag, $cb) { $GLOBALS['wp_test']['shortcodes'][$tag] = $cb; }
function get_option($key, $default = false) { return $GLOBALS['wp_test']['options'][$key] ?? $default; }
function update_option($key, $value, $autoload = null) { $GLOBALS['wp_test']['options'][$key] = $value; return true; }
function delete_option($key) { unset($GLOBALS['wp_test']['options'][$key]); return true; }
function get_transient($key) { return $GLOBALS['wp_test']['transients'][$key] ?? false; }
function set_transient($key, $value, $ttl = 0) { $GLOBALS['wp_test']['transients'][$key] = $value; return true; }
function delete_transient($key) { unset($GLOBALS['wp_test']['transients'][$key]); return true; }
function home_url($path = '') { return 'https://client.example'; }
function admin_url($path = '') { return 'https://client.example/wp-admin/' . $path; }
function current_time($type) { return 'mysql' === $type ? gmdate('Y-m-d H:i:s') : time(); }
function sanitize_key($key) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key)); }
function sanitize_text_field($s) { return trim(strip_tags((string) $s)); }
function __($text, $domain = 'default') { return $text; }
function is_wp_error($thing) { return false; }
function _doing_it_wrong($function, $message, $version) { $GLOBALS['wp_test']['wrong'][] = $message; }
function plugin_basename($file) { return basename(dirname($file)) . '/' . basename($file); }
function get_file_data($file, $headers, $context = '') {
    $data = (string) file_get_contents($file, false, null, 0, 8192);
    $out = [];
    foreach ($headers as $field => $name) {
        $out[$field] = preg_match('/^[ \t\/*#@]*' . preg_quote($name, '/') . ':(.*)$/mi', $data, $m) ? trim($m[1]) : '';
    }
    return $out;
}
