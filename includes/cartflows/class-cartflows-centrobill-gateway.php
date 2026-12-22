<?php

/**
 * CartFlows Pro offer gateway adapter for Centrobill.
 *
 * Enables one-click upsell/downsell (MIT) charges against a stored consumer.
 * Registered with CartFlows Pro via the `cartflows_offer_supported_payment_gateways` filter.
 */
defined('ABSPATH') || exit;

if (!class_exists('Cartflows_Pro_Gateway_Centrobill')) {
    /**
     * Class Cartflows_Pro_Gateway_Centrobill
     */
    class Cartflows_Pro_Gateway_Centrobill
    {
        /**
         * @var Cartflows_Pro_Gateway_Centrobill
         */
        private static $instance;

        /**
         * Gateway slug (matches WC_Centrobill_Gateway_CC::$id).
         *
         * @var string
         */
        public $key = 'centrobill';

        /**
         * Offer refunds are processed through the CentroBill credit endpoint.
         *
         * @var bool
         */
        public $is_api_refund = true;

        /**
         * @return Cartflows_Pro_Gateway_Centrobill
         */
        public static function get_instance()
        {
            if (!isset(self::$instance)) {
                self::$instance = new self();
            }

            return self::$instance;
        }

        /**
         * Whether the order is paid with CentroBill and its consumer can be charged (MIT).
         *
         * @param WC_Order $order
         *
         * @return bool
         */
        public function has_token($order)
        {
            if (!$order instanceof WC_Order || !$this->is_payment_confirmed($order)) {
                return false;
            }

            return !empty($order->get_meta(META_DATA_CB_USER)) || $order->get_customer_id() > 0;
        }

        /**
         * The transaction id is stored only for a successful payment, possibly before the IPN
         * marks the order paid.
         *
         * @param WC_Order $order
         *
         * @return bool
         */
        private function is_payment_confirmed(WC_Order $order)
        {
            if (
                !$this->is_centrobill_order($order)
                || $order->has_status([WC_STATUS_FAILED, WC_STATUS_REFUNDED, WC_STATUS_CANCELLED])
            ) {
                return false;
            }

            return $order->is_paid() || !empty($order->get_meta(META_DATA_CB_TRANSACTION_ID));
        }

        /**
         * Charge the offer product against the stored consumer.
         *
         * @param WC_Order $order Parent order created and passed by CartFlows.
         * @param array $product Offer product data (expects `step_id`, `total`).
         *
         * @return bool
         */
        public function process_offer_payment($order, $product)
        {
            if (!$order instanceof WC_Order) {
                return false;
            }

            $stepId = isset($product['step_id']) ? $product['step_id'] : 0;

            // Skip if this offer step was already charged.
            if (!empty($order->get_meta($this->get_txn_meta_key($stepId)))) {
                $this->log(sprintf('Offer step %s already charged, skipping.', $stepId));

                return true;
            }

            $amount = (float)(isset($product['total']) ? $product['total'] : 0);
            if ($amount <= 0) {
                $this->log('Offer amount is zero, nothing to charge.');

                return true;
            }

            if (!$this->has_token($order)) {
                $this->wait_for_ipn($order);
            }

            if (!$this->has_token($order)) {
                $this->log('The order is not paid or has no stored consumer, cannot process offer.');

                return false;
            }

            $metadata = [
                'source' => METADATA_SOURCE_CARTFLOWS,
                'offer_type' => $this->get_offer_type($stepId),
                'offer_step_id' => (int)$stepId,
            ];

            try {
                $response = wc_centrobill()->api->processMitPayment($order, $amount, $metadata);
            } catch (Exception $e) {
                $note = sprintf('Centrobill offer payment failed. %s', $e->getMessage());
                $order->add_order_note($note);
                $this->log($note);

                return false;
            }

            if (!wc_centrobill_is_payment_successful($response)) {
                $note = sprintf(
                    'Centrobill offer payment failed. %s',
                    wc_centrobill_retrieve_response_text($response)
                );
                $order->add_order_note($note);
                $this->log($note);

                return false;
            }

            $transactionId = $response['payment']['transactionId'];
            try {
                $this->store_offer_transaction($order, ['id' => $transactionId], $product);
            } catch (Exception $e) {
                $this->log(sprintf(
                    'Offer charged (transaction %s) but persisting it failed: %s',
                    $transactionId,
                    $e->getMessage()
                ));
            }

            return true;
        }

        /**
         * Persist the offer transaction id.
         *
         * @param WC_Order $order
         * @param array $response Expects `id`.
         * @param array $product Expects `step_id`.
         *
         * @return void
         */
        public function store_offer_transaction($order, $response, $product)
        {
            $stepId = isset($product['step_id']) ? $product['step_id'] : 0;

            $order->update_meta_data($this->get_txn_meta_key($stepId), $response['id']);
            $order->save();

            $note = sprintf('Centrobill offer payment approved. Transaction ID: %s', $response['id']);
            $order->add_order_note($note);
            $this->log($note);
        }

        /**
         * Refund a one-click offer transaction through the CentroBill credit endpoint.
         *
         * @param WC_Order $order
         * @param array $offer_data
         *
         * @return string|false Refund transaction id on success, false on failure.
         */
        public function process_offer_refund($order, $offer_data)
        {
            if (!$order instanceof WC_Order) {
                return false;
            }

            $transactionId = isset($offer_data['transaction_id']) ? $offer_data['transaction_id'] : '';
            if (empty($transactionId)) {
                $this->log('Offer refund failed: transaction id is missing.');

                return false;
            }

            $amount = isset($offer_data['refund_amount']) ? (float)$offer_data['refund_amount'] : null;
            $reason = isset($offer_data['refund_reason']) ? $offer_data['refund_reason'] : '';

            try {
                $response = wc_centrobill()->api->refund(
                    $transactionId,
                    $amount,
                    $order->get_currency(),
                    wc_centrobill_prepare_refund_reason($reason, $order),
                    wc_centrobill_get_current_user_email()
                );
            } catch (Exception $e) {
                $note = sprintf('Centrobill offer refund failed. %s', wc_centrobill_get_gateway_error_message($e));
                $order->add_order_note($note);
                $this->log($note);

                return false;
            }

            if (!wc_centrobill_is_refund_successful($response)) {
                $note = sprintf(
                    'Centrobill offer refund failed. %s',
                    wc_centrobill_retrieve_response_text($response)
                );
                $order->add_order_note($note);
                $this->log($note);

                return false;
            }

            $refundTransactionId = $response['payment']['transactionId'];

            $note = sprintf('Centrobill offer refund approved. Refund transaction ID: %s', $refundTransactionId);
            $order->add_order_note($note);
            $this->log($note);

            return $refundTransactionId;
        }

        /**
         * @return bool
         */
        public function is_api_refund()
        {
            return $this->is_api_refund;
        }

        /**
         * @param int|string $stepId
         *
         * @return string
         */
        private function get_txn_meta_key($stepId)
        {
            return 'cartflows_offer_txn_resp_' . $stepId;
        }

        /**
         * CartFlows offer step type ('upsell' or 'downsell'); empty if unknown.
         *
         * @param int|string $stepId
         *
         * @return string
         */
        private function get_offer_type($stepId)
        {
            $type = $stepId ? (string)get_post_meta((int)$stepId, 'wcf-step-type', true) : '';

            return in_array($type, ['upsell', 'downsell'], true) ? $type : '';
        }

        /**
         * The buyer can reach the offer before the parent order's IPN (it brings the consumer and
         * marks the order paid).
         *
         * @param WC_Order $order
         *
         * @return void
         */
        private function wait_for_ipn(WC_Order $order)
        {
            if (!$this->is_centrobill_order($order) || $order->is_paid() || $order->has_status([WC_STATUS_FAILED, WC_STATUS_REFUNDED, WC_STATUS_CANCELLED])) {
                return;
            }

            $this->log(sprintf('Order #%s: waiting for the IPN before charging the offer.', $order->get_id()));

            for ($second = 1; $second <= CARTFLOWS_IPN_WAIT_SECONDS; $second++) {
                sleep(1);
                $order->get_data_store()->read($order);
                $order->read_meta_data(true);

                if ($this->is_payment_confirmed($order) || $order->has_status(WC_STATUS_FAILED)) {
                    $this->log(sprintf('Order #%s: IPN received after %d s.', $order->get_id(), $second));

                    return;
                }
            }

            $this->log(sprintf('Order #%s: no IPN within %d s.', $order->get_id(), CARTFLOWS_IPN_WAIT_SECONDS));
        }

        /**
         * @param WC_Order $order
         *
         * @return bool
         */
        private function is_centrobill_order(WC_Order $order)
        {
            return strpos((string)$order->get_payment_method(), $this->key) === 0;
        }

        /**
         * @param string $message
         *
         * @return void
         */
        private function log($message)
        {
            wc_centrobill()->logger->info('[CartFlows] ' . $message);

            if (function_exists('wcf')) {
                wcf()->logger->log('Centrobill: ' . $message);
            }
        }
    }

    Cartflows_Pro_Gateway_Centrobill::get_instance();
}
