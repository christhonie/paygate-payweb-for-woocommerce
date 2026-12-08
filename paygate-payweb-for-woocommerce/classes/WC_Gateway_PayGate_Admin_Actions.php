<?php
/*
 * Copyright (c) 2026 Payfast (Pty) Ltd
 *
 * Author: App Inlet (Pty) Ltd
 *
 * Released under the GNU General Public License
 */

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

class WC_Gateway_PayGate_Admin_Actions extends WC_Gateway_PayGate
{

    /**
     * Add a notice to the merchant_key and merchant_id fields when in test mode.
     *
     * @since 1.0.0
     */
    public static function add_testmode_admin_settings_notice($form_fields)
    {
        $form_fields[self::PAYGATE_ID_LOWER_CASE][self::DESCRIPTION] .= ' <br><br><strong>' . __(
                'Terminal ID currently in use.',
                'paygate-payweb-for-woocommerce'
            ) . ' ( 10011072130 )</strong>';
        $form_fields[self::ENCRYPTION_KEY][self::DESCRIPTION]        .= ' <br><br><strong>' . __(
                'Payfast Gateway Encryption Key currently in use.',
                'paygate-payweb-for-woocommerce'
            ) . ' ( secret )</strong>';

        return $form_fields;
    }

    /**
     * Custom order action - query order status
     * Add custom action to order actions select box
     *
     * @param $actions
     *
     * @return
     */
    public static function paygate_add_order_meta_box_action($actions)
    {
        global $theorder;
        if ($theorder->get_payment_method() == self::ID) {
            $actions['wc_custom_order_action_paygate'] = __(
                'Query order status with Payfast Gateway',
                'paygate-payweb-for-woocommerce'
            );
        }

        return $actions;
    }

    /**
     * Process custom query action
     *
     * @param $order
     */
    public static function paygate_order_query_action($order)
    {
        $gwp  = new WC_Gateway_PayGate_Portal();
        $text = WC_Gateway_PayGate_Cron::queryOrder($gwp, $order, 'PayWeb query');
        if ($text === null) {
            $order->add_order_note('Queried at ' . gmdate('Y-m-d H:i') . '<br>No pay request is recorded for this order; status unchanged.');

            return;
        }

        $order->add_order_note('Queried at ' . gmdate('Y-m-d H:i') . '<br>Response: <br>' . $text);
    }
}
