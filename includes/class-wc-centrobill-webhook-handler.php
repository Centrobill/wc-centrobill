<?php

defined('ABSPATH') || exit;

if (!class_exists('WC_Centrobill_Webhook_Handler')) {
    /**
     * Class WC_Centrobill_Webhook_Handler
     */
    class WC_Centrobill_Webhook_Handler
    {
        /**
         * @return void
         */
        public function process()
        {
            $callback = file_get_contents('php://input');
            if (!wc_centrobill_is_api_ipn($callback)) {
                return;
            }

            $result = ['result' => RESULT_NOK];
            $httpCode = HTTP_STATUS_OK;

            try {
                $data = json_decode($callback, true);

                if (!$this->isValidSignature($data)) {
                    $httpCode = HTTP_STATUS_UNAUTHORIZED;
                    $result['error'] = IPN_ERROR_INVALID_SIGNATURE;
                } else {
                    wc_centrobill()->logger->info('[IPN] Callback received', $callback);
                    $order = !empty($data['metadata']['wp_order_id']) ? wc_get_order($data['metadata']['wp_order_id']) : false;

                    if (!$order instanceof WC_Order) {
                        $result['error'] = IPN_ERROR_EMPTY_ORDER_ID;
                    } elseif (!$this->isCentrobillOrder($order)) {
                        $result['error'] = IPN_ERROR_NOT_CENTROBILL_ORDER;
                    } else {
                        if ($this->isCartflowsOfferCallback($data)) {
                            $this->processCartflowsOfferCallback($order, $data);
                        } elseif ($this->isRefundCallback($data)) {
                            $this->processRefundCallback($order, $data);
                        } else {
                            $this->processPaymentCallback($order, $data);
                        }

                        $result['result'] = RESULT_OK;
                    }
                }
            } catch (Exception $e) {
                $result['error'] = $e->getMessage();
            }

            wc_centrobill()->logger->info('[IPN] Response', $result);

            http_response_code($httpCode);
            echo json_encode($result);
            exit;
        }

        /**
         * @param WC_Order $order
         * @param array $data
         *
         * @return void
         */
        private function processPaymentCallback(WC_Order $order, array $data)
        {
            $isSuccessful = $this->isSuccessfulCallback($data);
            $transactionId = !empty($data['payment']['transactionId']) ? (string)$data['payment']['transactionId'] : '';

            if (!$isSuccessful) {
                // Another attempt of an already paid order must not roll the order back.
                if ($order->is_paid()) {
                    $order->add_order_note(sprintf(
                        __('Ignored a failed payment notification for a paid order (transaction %s). %s', 'woocommerce-gateway-centrobill'),
                        $transactionId,
                        $this->getDescription($data)
                    ));

                    return;
                }

                $order->update_status(
                    WC_STATUS_FAILED,
                    __(sprintf('Payment failed. %s', $this->getDescription($data)), 'woocommerce-gateway-centrobill')
                );

                return;
            }

            if ($transactionId !== '') {
                $order->update_meta_data(META_DATA_CB_TRANSACTION_ID, $transactionId);
                $order->set_transaction_id($transactionId);
            }
            if (!empty($data['consumer']['id'])) {
                $order->update_meta_data(META_DATA_CB_USER, (string)$data['consumer']['id']);
            }

            $status = WC_STATUS_COMPLETED;
            foreach ($order->get_items() as $product) {
                if (!$product->get_product()->is_downloadable() && !$product->get_product()->is_virtual()) {
                    $status = WC_STATUS_PROCESSING;
                    break;
                }
            }
            $order->update_status($status);
            wc_empty_cart();
        }

        /**
         * @param array $data
         *
         * @return bool
         */
        private function isCartflowsOfferCallback(array $data)
        {
            return isset($data['metadata']['source']) && $data['metadata']['source'] === METADATA_SOURCE_CARTFLOWS;
        }

        /**
         * A CartFlows offer is its own transaction, so record it on the parent order without touching the
         * parent's status, transaction id or consumer.
         *
         * @param WC_Order $order
         * @param array $data
         *
         * @return void
         */
        private function processCartflowsOfferCallback(WC_Order $order, array $data)
        {
            $isSuccessful = $this->isSuccessfulCallback($data);

            if ($this->isRefundCallback($data)) {
                $message = $isSuccessful
                    ? __('CartFlows offer refund processed (transaction %s). %s', 'woocommerce-gateway-centrobill')
                    : __('CartFlows offer refund failed (transaction %s). %s', 'woocommerce-gateway-centrobill');
            } else {
                $message = $isSuccessful
                    ? __('CartFlows offer payment approved (transaction %s). %s', 'woocommerce-gateway-centrobill')
                    : __('CartFlows offer payment failed (transaction %s). %s', 'woocommerce-gateway-centrobill');
            }

            $transactionId = !empty($data['payment']['transactionId']) && is_scalar($data['payment']['transactionId'])
                ? (string)$data['payment']['transactionId']
                : '';

            $order->add_order_note(sprintf($message, $transactionId, $this->getDescription($data)));
        }

        /**
         * @param array $data
         *
         * @return bool
         */
        private function isRefundCallback(array $data)
        {
            return isset($data['payment']['action']) && $data['payment']['action'] === ACTION_CREDIT;
        }

        /**
         * @param WC_Order $order
         * @param array $data
         *
         * @return void
         */
        private function processRefundCallback(WC_Order $order, array $data)
        {
            $isSuccessful = $this->isSuccessfulCallback($data);

            if (!$isSuccessful) {
                $order->add_order_note(sprintf(
                    __('CentroBill refund failed. %s', 'woocommerce-gateway-centrobill'),
                    $this->getDescription($data)
                ));

                return;
            }

            $mode = isset($data['payment']['mode']) ? $data['payment']['mode'] : '';
            if ($mode === MODE_PARTIAL_REFUND) {
                $order->add_order_note(__('CentroBill partial refund processed.', 'woocommerce-gateway-centrobill'));
            } elseif (!$order->has_status(WC_STATUS_REFUNDED)) {
                $order->update_status(WC_STATUS_REFUNDED);
            }
        }

        /**
         * @param array $data
         *
         * @return bool
         */
        private function isSuccessfulCallback(array $data)
        {
            return isset($data['payment']['code'], $data['payment']['status'])
                && (int)$data['payment']['code'] === RESULT_CODE_SUCCESS
                && $data['payment']['status'] === STATUS_SUCCESS;
        }

        /**
         * @param WC_Order $order
         *
         * @return bool
         */
        private function isCentrobillOrder(WC_Order $order)
        {
            return strpos((string)$order->get_payment_method(), 'centrobill') === 0;
        }

        /**
         * @param array $data
         *
         * @return string
         */
        private function getDescription(array $data)
        {
            return !empty($data['payment']['description']) && is_scalar($data['payment']['description'])
                ? wp_strip_all_tags((string)$data['payment']['description'])
                : '';
        }

        /**
         * @return string
         */
        private function getSignatureKey()
        {
            $settings = get_option('woocommerce_centrobill_settings', []);

            return !empty($settings[SETTING_KEY_AUTH_KEY]) && is_string($settings[SETTING_KEY_AUTH_KEY])
                ? trim($settings[SETTING_KEY_AUTH_KEY])
                : '';
        }

        /**
         * The IPN is signed as sha256(key . payment.transactionId . payment.status).
         *
         * @param mixed $data
         *
         * @return bool
         */
        private function isValidSignature($data)
        {
            $signature = isset($_SERVER[IPN_SIGNATURE_HEADER]) ? strtolower(trim((string)$_SERVER[IPN_SIGNATURE_HEADER])) : '';
            $key = $this->getSignatureKey();

            if ($signature === '' || $key === '' || !is_array($data)) {
                return false;
            }

            $id = isset($data['payment']['transactionId']) ? $data['payment']['transactionId'] : '';
            $status = isset($data['payment']['status']) ? $data['payment']['status'] : '';

            if (!is_scalar($id) || !is_scalar($status)) {
                return false;
            }

            return hash_equals(hash('sha256', $key . $id . $status), $signature);
        }
    }
}
