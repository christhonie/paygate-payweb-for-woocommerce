<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The message the pay page shows when PayGate sends the buyer back (ADO #3542). It comes from
 * the address, because PayGate's return is a cross-site POST that does not carry the WooCommerce
 * session cookie, so a notice added to the session in that request never reaches the buyer.
 */
final class PayPageResultTest extends TestCase
{
    protected function setUp(): void
    {
        World::reset();
    }

    public static function results(): array
    {
        return [
            'declined'    => ['declined', 'Your payment was declined.'],
            'cancelled'   => ['cancelled', 'Your payment was cancelled.'],
            'unconfirmed' => ['unconfirmed', 'Your payment has not been confirmed yet.'],
        ];
    }

    #[DataProvider('results')]
    public function testThePayPageSaysWhatHappenedToThePayment(string $result, string $start): void
    {
        $_GET = ['pay_for_order' => 'true', 'key' => 'wc_order_691', 'paygate_result' => $result];

        WC_Gateway_PayGate::show_pay_page_result();

        self::assertCount(1, World::$printedNotices);
        self::assertSame('error', World::$printedNotices[0]['type']);
        self::assertStringStartsWith($start, World::$printedNotices[0]['message']);
    }

    public static function otherAddresses(): array
    {
        return [
            'no result'     => [[]],
            'unknown value' => [['paygate_result' => 'approved']],
            'markup'        => [['paygate_result' => '<script>alert(1)</script>']],
            'not a string'  => [['paygate_result' => ['declined']]],
        ];
    }

    /**
     * The argument only selects a fixed text: any other value shows nothing.
     */
    #[DataProvider('otherAddresses')]
    public function testAnyOtherAddressShowsNothing(array $get): void
    {
        $_GET = ['pay_for_order' => 'true', 'key' => 'wc_order_691'] + $get;

        WC_Gateway_PayGate::show_pay_page_result();

        self::assertSame([], World::$printedNotices);
    }
}
