<?php
/*
 * Copyright (c) 2026 Payfast (Pty) Ltd
 *
 * Author: App Inlet (Pty) Ltd
 *
 * Released under the GNU General Public License
 */

class WC_Gateway_PayGate_Cron extends WC_Gateway_PayGate
{
    const LOGGING        = 'logging';
    const CUTOFF_MINUTES = 30;

    public static function paygate_order_query_cron()
    {
        $logger = wc_get_logger();

        if (is_multisite()) {
            $logger->add('paygate-cron', 'Starting multisite cron jobs');
            $url = add_query_arg('wc-api', 'WC_Gateway_PayGate_Cron', home_url('/'));
            preg_match_all('/(.*)(\/\?wc.*)/', $url, $parts);
            $sites = get_sites();
            foreach ($sites as $site) {
                $url = $parts[1][0] . $site->path . '?wc-api=WC_Gateway_PayGate_Cron_Site';
                wp_remote_post($url, ['sslverify' => false]);
            }

            return;
        }

        self::paygate_order_query_cron_site();
    }

    /**
     * Multisite queries are redirected here by remote post
     */
    public static function paygate_order_query_cron_site()
    {
        $gwp    = new WC_Gateway_PayGate_Portal();
        $logger = wc_get_logger();
        $logger->add('payfast-gateway-site-cron', 'Redirected to here');

        $cutoffTime    = new DateTime('now', new DateTimeZone('UTC'));
        $cutoffMinutes = self::CUTOFF_MINUTES;
        $cutoff        = $cutoffTime->sub(new DateInterval("P0DT0H{$cutoffMinutes}M"))->getTimestamp();

        // Load the settings
        $settings = get_option('woocommerce_paygate_settings', false);

        $logging = false;

        $logging = self::isLogging($settings, $logging);

        $logging ? $logger->add('payfast-gateway-site-cron', 'Starting site cron job') : '';

        $orders = wc_get_orders([
            'post_status'  => 'wc-pending',
            'date_created' => '<' . $cutoff,
        ]);
        $logging ? $logger->add('payfast-gateway-site-cron', 'Orders: ' . serialize($orders)) : '';

        foreach ($orders as $order) {
            $orderId = $order->get_id();
            self::isOrderValid($logging, $logger, $order);

            $text = self::queryOrder($gwp, $order, 'PayWeb Cron');
            if ($text === null) {
                // Nothing to query for this order; the orders after it are still checked.
                $logging ? $logger->add('payfast-gateway-site-cron', 'No pay request recorded for order ' . $orderId) : '';
                continue;
            }

            $logging ? $logger->add('payfast-gateway-site-cron', 'Response Text: ' . $text) : '';
            $order->add_order_note('Queried by cron at ' . gmdate('Y-m-d H:i') . '<br>Response: <br>' . $text);
        }
    }

    /**
     * Query PayWeb for every pay request recorded for an order and apply the answers
     * (ADO #1614). Before this, only the oldest pay request was queried, so an order paid on a
     * later one was reported as the abandoned first.
     *
     * @return string|null the response text, or null when the order has no pay request to query
     */
    public static function queryOrder($gwp, $order, string $who): ?string
    {
        $payRequestIds = self::orderPayRequestIds($order);
        if ($payRequestIds === []) {
            return null;
        }

        $answers = [];
        $texts   = [];
        foreach ($payRequestIds as $payRequestId) {
            $response  = $gwp->paywebQuery($payRequestId, $order);
            $answers[] = [
                'payRequestId'  => $payRequestId,
                'status'        => $gwp->paywebQueryStatus($response),
                'transactionId' => (string)($response[self::TRANSACTION_ID] ?? ''),
            ];
            $texts[]   = $gwp->paywebQueryText($response, $payRequestId);
        }

        return self::applyQueryAnswers($order, $answers, implode('<br><br>', $texts), $who);
    }

    /**
     * @param $settings
     * @param true $logging
     *
     * @return true
     */
    public static function isLogging($settings, bool $logging): bool
    {
        if (isset($settings[self::LOGGING]) && $settings[self::LOGGING] === 'yes') {
            $logging = true;
        }

        return $logging;
    }

    /**
     * @param bool $logging
     * @param $logger
     * @param mixed $order
     *
     * @return void
     */
    public static function isOrderValid(bool $logging, $logger, mixed $order): void
    {
        try {
            $logging ? $logger->add('payfast-gateway-site-cron', 'Order: ' . serialize($order)) : '';
        } catch (Exception $e) {
            $logging ? $logger->add('payfast-gateway-site-cron', 'Fatal error: ' . $e->getMessage()) : '';
        }
    }
}
