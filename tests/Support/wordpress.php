<?php

/*
 * Stubs for the pure WordPress helpers the SDK calls directly. Each mirrors
 * WordPress's output for the inputs the SDK passes; none keeps state.
 */

declare(strict_types=1);

if ( ! class_exists('WP_Error')) {
    class WP_Error
    {
        private array $errors = [];
        private array $error_data = [];

        public function __construct($code = '', $message = '', $data = '')
        {
            if ('' !== $code) {
                $this->errors[$code][] = $message;
                if ('' !== $data) {
                    $this->error_data[$code] = $data;
                }
            }
        }

        public function get_error_code()
        {
            return array_key_first($this->errors) ?? '';
        }

        public function get_error_message($code = '')
        {
            return $this->errors['' === $code ? $this->get_error_code() : $code][0] ?? '';
        }

        public function get_error_data($code = '')
        {
            return $this->error_data['' === $code ? $this->get_error_code() : $code] ?? null;
        }
    }
}

if ( ! class_exists('WP_REST_Request')) {
    class WP_REST_Request
    {
        private array $params;
        private array $headers = [];

        public function __construct(array $params = [], array $headers = [])
        {
            $this->params = $params;
            foreach ($headers as $name => $value) {
                $this->headers[strtolower(str_replace('-', '_', $name))] = $value;
            }
        }

        public function get_param($key)
        {
            return $this->params[$key] ?? null;
        }

        public function get_header($key)
        {
            return $this->headers[strtolower(str_replace('-', '_', $key))] ?? null;
        }
    }
}

if ( ! class_exists('WP_REST_Response')) {
    class WP_REST_Response
    {
        private $data;
        private int $status;

        public function __construct($data = null, int $status = 200)
        {
            $this->data   = $data;
            $this->status = $status;
        }

        public function get_data()
        {
            return $this->data;
        }

        public function get_status(): int
        {
            return $this->status;
        }
    }
}

if ( ! function_exists('__')) {
    function __($text, $domain = 'default')
    {
        return $text;
    }
}

if ( ! function_exists('is_wp_error')) {
    function is_wp_error($thing): bool
    {
        return $thing instanceof WP_Error;
    }
}

if ( ! function_exists('sanitize_key')) {
    function sanitize_key($key): string
    {
        return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key));
    }
}

if ( ! function_exists('admin_url')) {
    function admin_url($path = ''): string
    {
        return 'https://client.example/wp-admin/' . ltrim((string) $path, '/');
    }
}

/*
 * WordPress calls made by LicensePage, the UI layer. State is held in
 * WordPressStub and reset by each test that uses it.
 */

final class WordPressStub
{
    public static array $transients = [];
    public static bool $user_can = true;
    public static ?object $screen = null;

    public static function reset(): void
    {
        self::$transients = [];
        self::$user_can   = true;
        self::$screen     = null;
        $_POST            = [];
    }

    /** What wp_create_nonce() returns here: a value bound to its action. */
    public static function nonce(string $action): string
    {
        return 'nonce:' . $action;
    }
}

if ( ! function_exists('wp_verify_nonce')) {
    function wp_verify_nonce($nonce, $action = -1)
    {
        return WordPressStub::nonce((string) $action) === $nonce ? 1 : false;
    }
}

if ( ! function_exists('wp_nonce_field')) {
    function wp_nonce_field($action = -1, $name = '_wpnonce', $referer = true, $display = true)
    {
        $field = '<input type="hidden" name="' . $name . '" value="' . WordPressStub::nonce((string) $action) . '" />';
        if ($display) {
            echo $field;
        }

        return $field;
    }
}

if ( ! function_exists('current_user_can')) {
    function current_user_can($capability, ...$args): bool
    {
        return WordPressStub::$user_can;
    }
}

if ( ! function_exists('set_transient')) {
    function set_transient($key, $value, $expiration = 0): bool
    {
        WordPressStub::$transients[$key] = $value;

        return true;
    }
}

if ( ! function_exists('get_transient')) {
    function get_transient($key)
    {
        return WordPressStub::$transients[$key] ?? false;
    }
}

if ( ! function_exists('delete_transient')) {
    function delete_transient($key): bool
    {
        $had = isset(WordPressStub::$transients[$key]);
        unset(WordPressStub::$transients[$key]);

        return $had;
    }
}

if ( ! function_exists('get_current_screen')) {
    function get_current_screen()
    {
        return WordPressStub::$screen;
    }
}

if ( ! function_exists('wp_unslash')) {
    function wp_unslash($value)
    {
        return is_string($value) ? stripslashes($value) : $value;
    }
}

if ( ! function_exists('sanitize_text_field')) {
    function sanitize_text_field($value): string
    {
        return trim(preg_replace('/[\r\n\t ]+/', ' ', strip_tags((string) $value)));
    }
}

if ( ! function_exists('esc_html')) {
    function esc_html($text): string
    {
        return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
    }
}

if ( ! function_exists('esc_attr')) {
    function esc_attr($text): string
    {
        return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
    }
}

if ( ! function_exists('esc_html_e')) {
    function esc_html_e($text, $domain = 'default'): void
    {
        echo esc_html($text);
    }
}
