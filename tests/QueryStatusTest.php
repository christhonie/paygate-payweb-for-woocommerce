<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The cron and the admin query: they check every pay request of an order (ADO #1614), and
 * neither can set a paid order to Failed (ADO #1426).
 */
final class QueryStatusTest extends TestCase
{
    protected function setUp(): void
    {
        World::reset();
    }

    private static function answer(string $status, string $transactionId = ''): array
    {
        return ['TRANSACTION_STATUS' => $status, 'TRANSACTION_ID' => $transactionId, 'RESULT_CODE' => '', 'RESULT_DESC' => ''];
    }

    /** An order with pay requests A then B recorded in meta. */
    private static function orderWithTwoPayRequests(int $id = 1): FakeOrder
    {
        $order = World::addOrder(new FakeOrder($id, 'pending'));
        $order->meta[WC_Gateway_PayGate_Rules::PAY_REQUESTS_META] = [
            ['id' => 'A', 'amount' => '25000', 'reference' => '1-1', 'at' => 1000, 'response' => ['PAY_REQUEST_ID' => 'A']],
            ['id' => 'B', 'amount' => '25000', 'reference' => '1-1', 'at' => 2000, 'response' => ['PAY_REQUEST_ID' => 'B']],
        ];

        return $order;
    }

    public static function statuses(): array
    {
        return ['not done' => ['0'], 'declined' => ['2'], 'user cancelled' => ['4'], 'no answer' => ['Null']];
    }

    public static function callers(): array
    {
        return ['cron' => ['PayWeb Cron'], 'admin query' => ['PayWeb query']];
    }

    #[DataProvider('statuses')]
    public function testALeavesPaidOrderAlone(string $status): void
    {
        $order = World::addOrder(FakeOrder::paid(1));

        $text = WC_Gateway_PayGate::applyQueryAnswers($order, [['payRequestId' => 'A', 'status' => $status]], '', 'PayWeb Cron');

        self::assertSame('completed', $order->get_status());
        self::assertSame([], $order->statusHistory);
        self::assertStringContainsString('already paid', $text);
    }

    /**
     * Notify paid the order while the PayWeb queries ran. The caller still holds the copy it
     * loaded first, which says Pending; the order must be re-read and left paid.
     */
    #[DataProvider('statuses')]
    public function testRereadsAnOrderPaidDuringTheQuery(string $status): void
    {
        $stale  = new FakeOrder(1, 'pending');
        $stored = World::addOrder(FakeOrder::paid(1));

        $text = WC_Gateway_PayGate::applyQueryAnswers($stale, [['payRequestId' => 'A', 'status' => $status]], '', 'PayWeb Cron');

        self::assertSame('completed', $stored->get_status());
        self::assertSame([], $stored->statusHistory);
        self::assertSame([], $stale->statusHistory, 'the stale copy must not be written');
        self::assertSame([1], World::$cacheCleared);
        self::assertStringContainsString('already paid', $text);
    }

    public function testTheDecisionIsTakenUnderTheOrderLock(): void
    {
        World::addOrder(new FakeOrder(1, 'pending'));

        WC_Gateway_PayGate::applyQueryAnswers(new FakeOrder(1, 'pending'), [['payRequestId' => 'A', 'status' => '1', 'transactionId' => 'T1']], '', 'PayWeb Cron');

        self::assertSame(['lock', 'read', 'write:pending->processing', 'unlock'], World::$events);
    }

    /** Acceptance: with A and B recorded and B paid, the order is completed with B's transaction. */
    #[DataProvider('callers')]
    public function testCompletesWithThePayRequestThatWasPaid(string $who): void
    {
        $order  = self::orderWithTwoPayRequests();
        $portal = TestablePortal::create();
        $portal->answersById = ['A' => self::answer('4'), 'B' => self::answer('1', 'T-B')];

        $this->query($portal, $order, $who);

        self::assertSame('processing', $order->get_status());
        self::assertSame('T-B', $order->transactionId);
        self::assertSame(['B', 'A'], $portal->queried, 'every pay request is queried, newest first');
        self::assertNotEmpty(array_filter($order->notes, static fn($n) => str_contains($n, 'Pay Request Id: B')));
    }

    /** Acceptance: with A abandoned and B "not done", the order stays Pending. */
    #[DataProvider('callers')]
    public function testLeavesTheOrderPendingWhileAPayRequestIsNotDone(string $who): void
    {
        $order  = self::orderWithTwoPayRequests();
        $portal = TestablePortal::create();
        $portal->answersById = ['A' => self::answer('4'), 'B' => self::answer('0')];

        $this->query($portal, $order, $who);

        self::assertSame('pending', $order->get_status());
        self::assertSame([], $order->statusHistory);
    }

    #[DataProvider('callers')]
    public function testFailsTheOrderOnlyWhenEveryPayRequestFailed(string $who): void
    {
        $order  = self::orderWithTwoPayRequests();
        $portal = TestablePortal::create();
        $portal->answersById = ['A' => self::answer('4'), 'B' => self::answer('2')];

        $this->query($portal, $order, $who);

        self::assertSame('failed', $order->get_status());
    }

    /** An order started before the change has its pay requests only in notes; all are queried. */
    public function testQueriesEveryPayRequestNamedInTheNotesOfAnOlderOrder(): void
    {
        $order = World::addOrder(new FakeOrder(1, 'pending'));
        $order->add_order_note('Initiate on PayGate started. Pay Request Id: OLD-1');
        $order->add_order_note('Initiate on Payfast Gateway started. Pay Request Id: OLD-2');
        $portal = TestablePortal::create();
        $portal->answersById = ['OLD-1' => self::answer('4'), 'OLD-2' => self::answer('1', 'T-2')];

        WC_Gateway_PayGate_Cron::queryOrder($portal, $order, 'PayWeb Cron');

        self::assertSame(['OLD-2', 'OLD-1'], $portal->queried);
        self::assertSame('processing', $order->get_status());
        self::assertSame('T-2', $order->transactionId);
    }

    /** Acceptance: an order with no pay request is skipped, not the end of the run. */
    public function testAnOrderWithNoPayRequestIsSkipped(): void
    {
        $order  = World::addOrder(new FakeOrder(1, 'pending'));
        $portal = TestablePortal::create();

        self::assertNull(WC_Gateway_PayGate_Cron::queryOrder($portal, $order, 'PayWeb Cron'));
        self::assertSame([], $portal->queried);
        self::assertSame('pending', $order->get_status());
    }

    public function testTheCronLoopContinuesPastAnOrderWithNoPayRequest(): void
    {
        $source = file_get_contents(__DIR__ . '/../paygate-payweb-for-woocommerce/classes/WC_Gateway_PayGate_Cron.php');

        self::assertStringNotContainsString('break;', $source, 'one order without a pay request must not stop the cron');
        self::assertStringContainsString('continue;', $source);
    }

    private function query(TestablePortal $portal, FakeOrder $order, string $who): void
    {
        WC_Gateway_PayGate_Cron::queryOrder($portal, $order, $who);
    }

    /**
     * PR 7 review: the buyer starts pay request C while the queries for A and B run. Their
     * failures do not fail the order, because C has no answer yet.
     */
    #[DataProvider('callers')]
    public function testAPayRequestStartedDuringTheQueriesKeepsTheOrderFromFailing(string $who): void
    {
        $order  = self::orderWithTwoPayRequests();
        $portal = TestablePortal::create();
        $portal->answersById = ['A' => self::answer('4'), 'B' => self::answer('2')];
        $portal->onQuery = static function () use ($order) {
            $order->meta[WC_Gateway_PayGate_Rules::PAY_REQUESTS_META][] = ['id' => 'C', 'amount' => '25000', 'reference' => 'r', 'at' => time(), 'response' => ['PAY_REQUEST_ID' => 'C']];
        };

        $this->query($portal, $order, $who);

        self::assertSame('pending', $order->get_status());
        self::assertNotContains('C', $portal->queried);
    }
}
