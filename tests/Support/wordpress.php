<?php

declare(strict_types=1);

/*
 * WordPress and WooCommerce functions the gateway calls on the paths under test.
 */

function __($text, $domain = 'default')
{
    return $text;
}

function esc_html($text)
{
    return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8');
}

function wp_json_encode($data)
{
    return json_encode($data);
}

function get_transient($key)
{
    return World::$transients[$key] ?? false;
}

function set_transient($key, $value, $expiration = 0)
{
    World::$transients[$key] = $value;

    return true;
}

function wc_get_order($id)
{
    return World::$orders[(int)$id] ?? false;
}

function wc_get_logger()
{
    return new FakeLogger();
}

function wp_redirect($location, $status = 302)
{
    World::$redirects[] = (string)$location;

    return true;
}

function get_permalink($id = 0)
{
    return 'https://shop.test/my-account/';
}

function wc_get_page_id($page)
{
    return 1;
}

function WC()
{
    static $wc = null;
    if ($wc === null) {
        $wc = new class {
            public $session = null;
            public $cart;

            public function __construct()
            {
                $this->cart = new class {
                    public function empty_cart(): void
                    {
                    }
                };
            }
        };
    }

    return $wc;
}

/**
 * WordPress adds slashes to $_POST before any handler runs (wp_magic_quotes). Tests build
 * requests through this so that the gateway sees what it sees in production.
 */
function wp_magic_quotes_post(array $fields): array
{
    return array_map(static fn($v) => is_string($v) ? addslashes($v) : $v, $fields);
}

function clean_post_cache($post)
{
    World::$cacheCleared[] = (int)$post;
    World::$events[]       = 'read';
}

function esc_html__($text, $domain = 'default')
{
    return esc_html($text);
}

function wp_cache_get($key, $group = '')
{
    return World::$cache[$key] ?? false;
}

function wp_cache_set($key, $data, $group = '', $expire = 0)
{
    World::$cache[$key] = $data;

    return true;
}

/** Notes newest first, as WooCommerce returns them. */
function wc_get_order_notes($args)
{
    $order = World::$orders[(int)($args['order_id'] ?? 0)] ?? null;
    if ($order === null) {
        return [];
    }

    return array_map(static fn($text) => (object)['content' => $text], array_reverse($order->notes));
}

function is_wp_error($thing): bool
{
    return $thing instanceof WP_Error;
}

class WP_Error
{
    public function __construct(public string $code = '', public string $message = '')
    {
    }

    public function get_error_message(): string
    {
        return $this->message;
    }

    public function get_error_code(): string
    {
        return $this->code;
    }
}

/**
 * WC_Session stand-in: the buyer's checkout choices.
 */
final class FakeSession
{
    /** @param array<string, mixed> $values */
    public function __construct(public array $values = [])
    {
    }

    public function get($key, $default = null)
    {
        return $this->values[$key] ?? $default;
    }

    public function set($key, $value): void
    {
        $this->values[$key] = $value;
    }
}

function wp_unslash($value)
{
    return is_string($value) ? stripslashes($value) : $value;
}

function sanitize_key($key): string
{
    // As WordPress: a non-scalar key sanitises to ''.
    return is_scalar($key) ? preg_replace('/[^a-z0-9_\-]/', '', strtolower((string)$key)) : '';
}

function wc_print_notice($message, $notice_type = 'success'): void
{
    World::$printedNotices[] = ['type' => $notice_type, 'message' => (string)$message];
}
