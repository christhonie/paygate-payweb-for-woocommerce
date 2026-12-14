<?php

declare(strict_types=1);

/**
 * The in-memory state the WordPress fakes read and write. Reset before every test.
 */
final class World
{
    /** @var array<int, FakeOrder> */
    public static array $orders = [];
    /** @var array<string, mixed> */
    public static array $transients = [];
    /** @var list<string> */
    public static array $redirects = [];
    /** @var list<array{level: string, message: string}> */
    public static array $log = [];
    /** @var list<int> post ids whose cache was cleared */
    public static array $cacheCleared = [];
    /**
     * What happened, in order: "lock:<id>", "unlock:<id>", "read:<id>" (a fresh read) and
     * "write:<id>:<from>-><to>" (a status change). Lets a test assert that a handler re-read and
     * wrote an order while holding its lock.
     *
     * @var list<string>
     */
    public static array $events = [];
    /** @var list<array{type: string, message: string}> wc_print_notice */
    public static array $printedNotices = [];
    /** @var array<string, mixed> wp_cache */
    public static array $cache = [];

    public static function reset(): void
    {
        self::$orders     = [];
        self::$transients = [];
        self::$redirects  = [];
        self::$log        = [];
        self::$cacheCleared = [];
        self::$events     = [];
        self::$cache      = [];
        self::$printedNotices = [];
        $GLOBALS['wpdb']  = new FakeWpdb();
        $_POST            = [];
        $_GET             = [];
        WC()->session     = null;
    }

    public static function addOrder(FakeOrder $order): FakeOrder
    {
        self::$orders[$order->get_id()] = $order;

        return $order;
    }
}

/**
 * WC_Logger stand-in.
 */
final class FakeLogger
{
    public function add($handle, $message): bool
    {
        World::$log[] = ['level' => 'debug', 'message' => (string)$message];

        return true;
    }

    public function warning($message, $context = []): void
    {
        World::$log[] = ['level' => 'warning', 'message' => (string)$message];
    }

    public function error($message, $context = []): void
    {
        World::$log[] = ['level' => 'error', 'message' => (string)$message];
    }

    public function info($message, $context = []): void
    {
        World::$log[] = ['level' => 'info', 'message' => (string)$message];
    }
}

/**
 * $wpdb stand-in for the order lock: GET_LOCK always succeeds and is recorded.
 */
final class FakeWpdb
{
    public string $dbname = 'shop';
    public string $prefix = 'wp_';
    /** Set to make GET_LOCK time out. */
    public bool $lockFails = false;

    public function prepare($query, ...$args): string
    {
        return vsprintf(str_replace(['%s', '%d'], ["'%s'", '%d'], $query), $args);
    }

    public function get_var($query)
    {
        if (str_starts_with($query, 'SELECT GET_LOCK')) {
            World::$events[] = 'lock';

            return $this->lockFails ? '0' : '1';
        }
        if (str_starts_with($query, 'SELECT RELEASE_LOCK')) {
            World::$events[] = 'unlock';

            return '1';
        }

        return null;
    }
}
