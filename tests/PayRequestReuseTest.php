<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * ADO #1614: showing the pay page again for an unchanged order reuses its open pay request
 * rather than starting another one at PayGate, and never starts one for a paid order.
 */
final class PayRequestReuseTest extends TestCase
{
    private const ORDER_ID = 41203;

    protected function setUp(): void
    {
        World::reset();
    }

    private static function answer(string $status, string $txid = ''): array
    {
        return ['TRANSACTION_STATUS' => $status, 'TRANSACTION_ID' => $txid];
    }

    /** @return list<array<string, mixed>> */
    private static function recorded(FakeOrder $order): array
    {
        return $order->meta[WC_Gateway_PayGate_Rules::PAY_REQUESTS_META] ?? [];
    }

    public function testFirstShowingStartsAndRecordsAPayRequest(): void
    {
        $order  = World::addOrder(new FakeOrder(self::ORDER_ID, 'pending'));
        $portal = TestablePortal::create();

        $response = $portal->payRequestFor(self::ORDER_ID);

        self::assertSame('PR-1', $response['PAY_REQUEST_ID']);
        self::assertSame([self::ORDER_ID], $portal->initiated);
        self::assertSame(['PR-1'], array_column(self::recorded($order), 'id'));
        self::assertSame('25000', self::recorded($order)[0]['amount']);
    }

    public function testShowingAnUnchangedOrderAgainReusesTheOpenPayRequest(): void
    {
        $order  = World::addOrder(new FakeOrder(self::ORDER_ID, 'pending'));
        $portal = TestablePortal::create();
        $first  = $portal->payRequestFor(self::ORDER_ID);
        $portal->answersById['PR-1'] = self::answer('0');

        $again = $portal->payRequestFor(self::ORDER_ID);

        self::assertSame($first, $again);
        self::assertSame([self::ORDER_ID], $portal->initiated, 'initiated once');
        self::assertSame(['PR-1'], $portal->queried);
        self::assertContains('Pay page shown again; reusing Pay Request Id: PR-1', $order->notes);
    }

    public function testAChangedTotalStartsANewPayRequestAndKeepsBoth(): void
    {
        $order  = World::addOrder(new FakeOrder(self::ORDER_ID, 'pending'));
        $portal = TestablePortal::create();
        $portal->payRequestFor(self::ORDER_ID);
        $portal->answersById['PR-1'] = self::answer('0');
        $order->total = '300.00';

        $again = $portal->payRequestFor(self::ORDER_ID);

        self::assertSame('PR-2', $again['PAY_REQUEST_ID']);
        self::assertSame([], $portal->queried, 'a pay request for another amount is not even asked about');
        self::assertSame(['PR-1', 'PR-2'], array_column(self::recorded($order), 'id'));
    }

    public function testAPayRequestOlderThanFifteenMinutesIsNotReused(): void
    {
        $order  = World::addOrder(new FakeOrder(self::ORDER_ID, 'pending'));
        $portal = TestablePortal::create();
        $portal->payRequestFor(self::ORDER_ID);
        $portal->answersById['PR-1'] = self::answer('0');
        $order->meta[WC_Gateway_PayGate_Rules::PAY_REQUESTS_META][0]['at'] -= WC_Gateway_PayGate_Rules::REUSE_MAX_AGE_SECONDS + 1;

        $again = $portal->payRequestFor(self::ORDER_ID);

        self::assertSame('PR-2', $again['PAY_REQUEST_ID']);
    }

    /** @return array<string, array{string}> */
    public static function finishedStatuses(): array
    {
        return ['declined' => ['2'], 'cancelled' => ['3'], 'user cancelled' => ['4'], 'no answer' => ['']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('finishedStatuses')]
    public function testOnlyAPayRequestPayGateCallsNotDoneIsReused(string $status): void
    {
        World::addOrder(new FakeOrder(self::ORDER_ID, 'pending'));
        $portal = TestablePortal::create();
        $portal->payRequestFor(self::ORDER_ID);
        $portal->answersById['PR-1'] = self::answer($status);

        $again = $portal->payRequestFor(self::ORDER_ID);

        self::assertSame('PR-2', $again['PAY_REQUEST_ID']);
    }

    public function testAnApprovedPayRequestCompletesTheOrderInsteadOfStartingAnother(): void
    {
        $order  = World::addOrder(new FakeOrder(self::ORDER_ID, 'pending'));
        $portal = TestablePortal::create();
        $portal->payRequestFor(self::ORDER_ID);
        $portal->answersById['PR-1'] = self::answer('1', 'T-1');

        $again = $portal->payRequestFor(self::ORDER_ID);

        self::assertInstanceOf(WP_Error::class, $again);
        self::assertSame('paygate-paid', $again->get_error_code());
        self::assertSame([self::ORDER_ID], $portal->initiated);
        self::assertSame('processing', $order->get_status());
        self::assertSame('T-1', $order->transactionId);
    }

    public function testAPaidOrderIsNeverInitiatedNorMoved(): void
    {
        $order  = World::addOrder(FakeOrder::paid(self::ORDER_ID));
        $portal = TestablePortal::create();

        $result = $portal->payRequestFor(self::ORDER_ID);

        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame([], $portal->initiated);
        self::assertSame([], $portal->queried);
        self::assertSame([], $order->statusHistory);
        self::assertSame('completed', $order->get_status());
    }

    /** The exception text goes to the log; the buyer sees a plain message. */
    public function testAFailedStartShowsTheBuyerNoExceptionText(): void
    {
        World::addOrder(new FakeOrder(self::ORDER_ID, 'pending'));
        $portal = TestablePortal::create();
        $portal->initiateThrows = new Exception('cURL error 28: Connection timed out after 30001 ms to secure.paygate.co.za');

        ob_start();
        $portal->getRedirectHTML(self::ORDER_ID);
        $page = (string)ob_get_clean();

        self::assertSame('We could not start your payment. Please try again.', $page);
    }

    /** @return array<string, array{string, mixed}> */
    public static function paymentChoices(): array
    {
        return [
            'another payment method' => ['sub_payment_method', 'EW-ZAPPER'],
            'save the card'          => ['wc-paygate-new-payment-method', 'true'],
            'another saved card'     => ['wc-paygate-payment-token', '17'],
        ];
    }

    /** PR 7 review: the buyer's choices are sent at initiate, so changing one needs a new pay request. */
    #[\PHPUnit\Framework\Attributes\DataProvider('paymentChoices')]
    public function testChangingAPaymentChoiceStartsANewPayRequest(string $key, $value): void
    {
        World::addOrder(new FakeOrder(self::ORDER_ID, 'pending'));
        WC()->session = new FakeSession(['sub_payment_method' => 'CC', 'wc-paygate-payment-token' => '12']);
        $portal = TestablePortal::create();
        $portal->payRequestFor(self::ORDER_ID);
        $portal->answersById['PR-1'] = self::answer('0');

        WC()->session->set($key, $value);
        $again = $portal->payRequestFor(self::ORDER_ID);

        self::assertSame('PR-2', $again['PAY_REQUEST_ID']);
        self::assertSame([], $portal->queried);
    }

    public function testTheSameChoicesReuseThePayRequest(): void
    {
        World::addOrder(new FakeOrder(self::ORDER_ID, 'pending'));
        WC()->session = new FakeSession(['sub_payment_method' => 'CC', 'wc-paygate-payment-token' => '12']);
        $portal = TestablePortal::create();
        $portal->payRequestFor(self::ORDER_ID);
        $portal->answersById['PR-1'] = self::answer('0');

        self::assertSame('PR-1', $portal->payRequestFor(self::ORDER_ID)['PAY_REQUEST_ID']);
    }
}
