<?php

declare(strict_types=1);

/**
 * The real portal handlers, with three seams replaced: the request ends by exception (after
 * halt() has released the order locks, so that release is under test), the PayWeb query returns
 * a scripted answer, and notices are not rendered. The constructor is skipped; it reads settings
 * and registers WordPress hooks, none of which is under test.
 */
final class TestablePortal extends WC_Gateway_PayGate_Portal
{
    public const MERCHANT_ID = '10011072130';
    public const KEY         = 'secret';

    /** @var array<string, string>|null the parsed PayWeb query response */
    public ?array $queryResponse = null;
    /** @var list<string> pay request ids queried */
    public array $queried = [];
    /** Runs during the PayWeb query, to simulate what happens meanwhile. */
    public ?Closure $onQuery = null;
    /** @var array<string, array<string, string>> scripted PayWeb answers by pay request id */
    public array $answersById = [];
    /** @var list<int> orders initiate_transaction was called for */
    public array $initiated = [];
    /** Pay request ids initiate_transaction hands out, in turn. */
    public int $nextPayRequest = 1;
    /** Thrown by initiate_transaction instead of answering, as a failed network call would. */
    public ?Throwable $initiateThrows = null;

    public static function create(array $settings = []): self
    {
        /** @var self $portal */
        $portal = (new ReflectionClass(self::class))->newInstanceWithoutConstructor();
        $portal->settings = $settings + [
            self::DISABLENOTIFY         => 'no',
            self::ALTERNATECARTHANDLING => 'no',
        ];
        $portal->merchant_id          = self::MERCHANT_ID;
        $portal->encryption_key       = self::KEY;
        $portal->customPGReference    = false;
        $portal->order_meta_reference = '';
        $portal->payVault             = 'no';
        $portal->logging              = false;
        self::$wc_logger              = new FakeLogger();

        return $portal;
    }

    /**
     * Run a handler and return normally where the gateway would have exited.
     */
    public function run(callable $handler): void
    {
        ob_start();
        try {
            $handler();
        } catch (HaltException) {
            // the request ended
        } finally {
            ob_end_clean();
        }
    }

    /** @var list<string>|null World::$events as they stood when the request ended */
    public ?array $eventsAtEnd = null;

    protected function end(): never
    {
        $this->eventsAtEnd = World::$events;
        throw new HaltException();
    }

    public function paywebQuery($payRequestId, $order): mixed
    {
        $this->queried[] = (string)$payRequestId;
        if ($this->onQuery !== null) {
            ($this->onQuery)();
        }

        if (isset($this->answersById[(string)$payRequestId])) {
            return $this->answersById[(string)$payRequestId];
        }

        return $this->queryResponse;
    }

    /**
     * Stands in for the network call to PayWeb's initiate: hands out PR-1, PR-2, ... and sets
     * the order Pending, as the real one does.
     */
    public function initiate_transaction($order_id)
    {
        $this->initiated[] = (int)$order_id;
        if ($this->initiateThrows !== null) {
            throw $this->initiateThrows;
        }
        $order = wc_get_order($order_id);
        $id    = 'PR-' . $this->nextPayRequest++;
        $order->add_order_note('Initiate on Payfast Gateway started. Pay Request Id: ' . $id);
        if (!$order->has_status('pending') && !$order->is_paid()) {
            $order->update_status('pending');
        }

        return ['PAYGATE_ID' => self::MERCHANT_ID, 'PAY_REQUEST_ID' => $id, 'REFERENCE' => $order_id . '-' . $order_id, 'CHECKSUM' => md5($id)];
    }

    public function add_notice($message, $notice_type = 'success', $order_id = '')
    {
    }

    protected function custom_print_notices($return = false)
    {
    }
}
