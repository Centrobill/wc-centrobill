<?php

defined('ABSPATH') || exit;

if (!class_exists('WC_Centrobill_Api')) {
    /**
     * Class WC_Centrobill_Api
     */
    class WC_Centrobill_Api
    {
        /**
         * @var array
         */
        private $settings;

        /**
         * @param array $settings
         */
        public function __construct(array $settings)
        {
            $this->settings = $settings;
        }

        /**
         * @param array $data
         *
         * @return array
         * @throws WC_Centrobill_Exception
         */
        public function getToken(array $data)
        {
            $response = $this->request($this->prepareTokenRequestParams($data), API_ENDPOINT_TOKENIZE, true);
            wc_centrobill()->logger->info('[API] Get token response', $response);

            if (empty($response['token'])) {
                throw new WC_Centrobill_Exception('Token is missing.');
            }

            return $response;
        }

        /**
         * @param array $paymentSource
         * @param int $orderId
         *
         * @return array
         * @throws WC_Centrobill_Exception
         */
        public function pay(array $paymentSource, $orderId)
        {
            $response = $this->request(
                $this->preparePaymentRequestParams($paymentSource, $orderId),
                API_ENDPOINT_PAYMENT
            );
            wc_centrobill()->logger->info('[API] Payment response', $response);

            return $response;
        }

        /**
         * @param float $amount
         * @param WC_Order $order
         *
         * @return array
         * @throws WC_Centrobill_Exception
         */
        public function processRecurringPayment($amount, WC_Order $order)
        {
            $response = $this->request(
                $this->prepareRecurringPaymentRequestParams($amount, $order),
                API_ENDPOINT_PAYMENT
            );
            wc_centrobill()->logger->info('[API] Recurring payment response', $response);

            return $response;
        }

        /**
         * @param WC_Order $order
         * @param float $amount
         * @param array $metadata
         *
         * @return array
         * @throws WC_Centrobill_Exception
         */
        public function processMitPayment(WC_Order $order, $amount, array $metadata = [])
        {
            $response = $this->request(
                $this->preparePaymentRequestParams(
                    [
                        'type' => PAYMENT_TYPE_CONSUMER,
                        'value' => $this->getConsumer($order),
                    ],
                    $order,
                    $amount,
                    $metadata
                ),
                API_ENDPOINT_PAYMENT
            );
            wc_centrobill()->logger->info('[API] MIT payment response', $response);

            return $response;
        }

        /**
         * Refund (credit/void) a previously-successful transaction.
         *
         * @param string $transactionId Original sale transaction id.
         * @param float|null $amount
         * @param string|null $currency
         * @param string $reason
         * @param string|null $authorEmail
         *
         * @return array
         * @throws WC_Centrobill_Exception
         */
        public function refund($transactionId, $amount, $currency, $reason, $authorEmail = null)
        {
            $params = ['reason' => $reason];

            if ($amount !== null) {
                $params['amount'] = (float)$amount;
                $params['currency'] = $currency;
            }

            if (!empty($authorEmail)) {
                $params['authorEmail'] = $authorEmail;
            }

            if (!ctype_digit((string)$transactionId)) {
                throw new WC_Centrobill_Exception('Invalid transaction ID.');
            }

            $response = $this->request($params, sprintf('%s/%s/credit', API_ENDPOINT_PAYMENT, $transactionId));
            wc_centrobill()->logger->info('[API] Refund response', $response);

            return $response;
        }

        /**
         * @param int|WC_Order $orderId
         *
         * @return array
         * @throws WC_Centrobill_Exception
         */
        public function getPaymentPage($orderId)
        {
            $response = $this->request(
                $this->preparePaymentPageRequestParams($orderId),
                API_ENDPOINT_PAYMENT_PAGE
            );
            wc_centrobill()->logger->info('[API] Get payment page', $response);

            if (empty($response['url'])) {
                throw new WC_Centrobill_Exception('Payment page URL is missing.');
            }

            return $response;
        }

        /**
         * Payment methods available for the given purchase context.
         *
         * @param array $params
         *
         * @return string[]
         * @throws WC_Centrobill_Exception
         */
        public function getAvailablePaymentMethods(array $params)
        {
            $params['siteId'] = $this->getSiteId();

            $params = array_filter($params, function ($value) {
                return $value !== null && $value !== '';
            });

            $response = $this->request($params, API_ENDPOINT_PAYMENT_METHODS);
            $methods = [];
            if (!empty($response['paymentMethods']) && is_array($response['paymentMethods'])) {
                $methods = array_values(array_filter($response['paymentMethods'], 'is_string'));
            }

            wc_centrobill()->logger->info('[API] Available payment methods response', [
                'payment_methods' => $methods,
            ]);

            return $methods;
        }

        /**
         * @param array $params
         * @param string $endpoint
         * @param bool $xhr
         *
         * @return array
         * @throws WC_Centrobill_Exception
         */
        private function request(array $params, $endpoint, $xhr = false)
        {
            $url = sprintf('%s/%s', API_URL, untrailingslashit($endpoint));
            $headers = [
                'Authorization' => $this->getAuthKey(),
                'Content-Type' => 'application/json',
            ];
            $data = [
                'headers' => !$xhr ? $headers : array_merge($headers, ['X-Requested-With' => 'XMLHttpRequest']),
                'body' => json_encode($params),
                'timeout' => 60,
                'user-agent' => wc_centrobill_build_useragent(),
            ];

            wc_centrobill()->logger->info('[API] Request', ['url' => $url, 'body' => $data['body']]);
            $response = wp_remote_post($url, $data);

            $code = wp_remote_retrieve_response_code($response);
            $body = wp_remote_retrieve_body($response);

            if (is_wp_error($response) || !wc_centrobill_is_valid_json($body)) {
                $message = ($response instanceof WP_Error)
                    ? $response->get_error_message() : wp_remote_retrieve_response_message($response);
                wc_centrobill()->logger->error('[API] Payment gateway error', ['message' => $message]);

                throw new WC_Centrobill_Exception(sprintf('Payment gateway error. %s', $message));
            }

            $response = json_decode($body, true);

            if (!in_array($code, [HTTP_STATUS_OK, HTTP_STATUS_CREATED], true)) {
                wc_centrobill()->logger->error('[API] Payment gateway error', [
                    'response_code' => $code,
                    'message' => isset($response['message']) ? $response['message'] : '',
                    'errors' => isset($response['errors']) ? $response['errors'] : [],
                ]);
                if ($code === HTTP_STATUS_BAD_REQUEST && !empty($response['errors']) && is_array($response['errors'])) {
                    $messages = wc_centrobill_get_validation_messages($response);
                    throw new WC_Centrobill_Validation_Exception(implode('. ', $messages), $response['errors'], HTTP_STATUS_BAD_REQUEST);
                }

                throw new WC_Centrobill_Exception(sprintf(
                    'Payment gateway error. %s',
                    isset($response['message']) ? $response['message'] : ''
                ));
            }

            return $response;
        }

        /**
         * @param array $data
         *
         * @return array
         */
        private function prepareTokenRequestParams(array $data)
        {
            if (!empty($data['centrobill_cardholder_name'])) {
                $cardHolder = $data['centrobill_cardholder_name'];
            } else {
                $cardHolder = sprintf(
                    '%s %s',
                    !empty($data['billing_first_name']) ? $data['billing_first_name'] : '',
                    !empty($data['billing_last_name']) ? $data['billing_last_name'] : ''
                );
            }

            $expirationMonth = $expirationYear = '';
            if (!empty($data['centrobill_expiration_date'])) {
                list($expirationMonth, $expirationYear) = explode('/', $data['centrobill_expiration_date']);
            }

            return [
                'cardHolder' => $cardHolder,
                'expirationMonth' => trim($expirationMonth),
                'expirationYear' => trim($expirationYear),
                'number' => str_replace(' ', '', !empty($data['centrobill_card_number']) ? $data['centrobill_card_number'] : ''),
                'cvv' => !empty($data['centrobill_cvv']) ? $data['centrobill_cvv'] : '',
                'zip' => !empty($data['billing_postcode']) ? $data['billing_postcode'] : '',
            ];
        }

        /**
         * @param array $paymentSource
         * @param int|WC_Order $orderId
         * @param float|null $amount
         * @param array $metadata Extra metadata merged into the request metadata.
         *
         * @return array
         * @throws WC_Centrobill_Exception
         */
        private function preparePaymentRequestParams(
            array $paymentSource,
            $orderId,
            $amount = null,
            array $metadata = []
        ) {
            $order = wc_get_order($orderId);
            $subscription = $this->getSubscription($order);

            $request = [
                'paymentSource' => $paymentSource,
                'sku' => [
                    'title' => $this->getSkuTitle($order, $subscription),
                    'siteId' => $this->getSiteId(),
                    'price' => [
                        [
                            'offset' => '0d',
                            'amount' => (float)($amount ?: $order->get_total()),
                            'currency' => $order->get_currency(),
                            'repeat' => false,
                        ],
                    ],
                ],
                'consumer' => $this->prepareConsumerData($order),
                'url' => [
                    'ipnUrl' => wc_centrobill_get_ipn_url(),
                    'redirectUrl' => $order->get_checkout_order_received_url(),
                ],
                'metadata' => [
                    'version' => WC_CENTROBILL_VERSION,
                    'wp_order_id' => $order->get_id(),
                    'trial' => (int)$this->hasTrialPeriod($order),
                    'invoice_external_id' => ($subscription instanceof WC_Subscription) ?
                        (string)$subscription->get_id() : '',
                ],
            ];

            if ($amount) {
                $request['metadata']['is_vat_included'] = 0;
            }

            if (!empty($metadata)) {
                $request['metadata'] = array_merge($request['metadata'], $metadata);
            }

            return $request;
        }

        /**
         * @param float $amount
         * @param WC_Order $order
         *
         * @return array
         * @throws WC_Centrobill_Exception
         */
        private function prepareRecurringPaymentRequestParams($amount, WC_Order $order)
        {
            if (!$subscription = $this->getSubscription($order)) {
                throw new WC_Centrobill_Exception('Subscription failed');
            }

            return $this->preparePaymentRequestParams(
                [
                    'type' => PAYMENT_TYPE_CONSUMER,
                    'value' => $this->getConsumer($subscription->get_parent_id()),
                ],
                $order,
                $amount
            );
        }

        /**
         * @param int|WC_Order $orderId
         *
         * @return array
         * @throws WC_Centrobill_Exception
         */
        private function preparePaymentPageRequestParams($orderId)
        {
            $order = wc_get_order($orderId);
            $subscription = $this->getSubscription($order);

            return [
                'sku' => [
                    'title' => $this->getSkuTitle($order, $subscription),
                    'siteId' => $this->getSiteId(),
                    'price' => [
                        [
                            'offset' => '0d',
                            'amount' => (float)$order->get_total(),
                            'currency' => $order->get_currency(),
                            'repeat' => false,
                        ],
                    ],
                    'url' => [
                        'ipnUrl' => wc_centrobill_get_ipn_url(),
                        'redirectUrl' => $order->get_checkout_order_received_url(),
                    ],
                ],
                'consumer' => $this->prepareConsumerData($order),
                'metadata' => [
                    'version' => WC_CENTROBILL_VERSION,
                    'wp_order_id' => $order->get_id(),
                    'trial' => (int)$this->hasTrialPeriod($order),
                    'invoice_external_id' => ($subscription instanceof WC_Subscription) ?
                        (string)$subscription->get_id() : '',
                ],
                'payment' => [
                    'domain' => wc_centrobill_get_payment_page_url($this->settings),
                ],
            ];
        }

        /**
         * @param WC_Order $order
         *
         * @return array
         * @throws WC_Centrobill_Exception
         */
        private function prepareConsumerData(WC_Order $order)
        {
            $data = [
                'email' => $order->get_billing_email(),
                'firstName' => $order->get_billing_first_name(),
                'lastName' => $order->get_billing_last_name(),
                'externalId' => $this->getExternalUserId($order),
                'ip' => $order->get_customer_ip_address() ?: wc_centrobill_get_ip_address(),
                'browserLanguage' => wc_centrobill_get_browser_language(),
            ];

            if (!empty($userAgent = wc_centrobill_get_useragent())) {
                $data['userAgent'] = $userAgent;
            }

            if (!empty($browserAcceptHeader = wc_centrobill_get_browser_accept_header())) {
                $data['browserAcceptHeader'] = $browserAcceptHeader;
            }

            if (!empty($phone = $order->get_billing_phone())) {
                $data['phone'] = $phone;
            }

            if (!empty($country = wc_centrobill_country_convert_to_iso3($order->get_billing_country()))) {
                $data['country'] = $country;
            }

            if (!empty($state = $order->get_billing_state())) {
                $data['state'] = $state;
            }

            if (!empty($city = $order->get_billing_city())) {
                $data['city'] = $city;
            }

            $addresses = array_filter([$order->get_billing_address_1(), $order->get_billing_address_2()]);
            if (!empty($addresses)) {
                $data['address'] = implode(', ', $addresses);
            }

            if (!empty($zip = $order->get_billing_postcode())) {
                $data['zip'] = $zip;
            }

            if (!empty($javaEnabled = wc_centrobill_retrieve_post_param('centrobill_browser_java_enabled'))) {
                $data['browserJavaEnabled'] = (bool)$javaEnabled;
            }

            if (!empty($colorDepth = wc_centrobill_retrieve_post_param('centrobill_browser_color_depth'))) {
                $data['browserColorDepth'] = $colorDepth;
            }

            if (!empty($screenHeight = wc_centrobill_retrieve_post_param('centrobill_browser_screen_height'))) {
                $data['browserScreenHeight'] = $screenHeight;
            }

            if (!empty($screenWidth = wc_centrobill_retrieve_post_param('centrobill_browser_screen_width'))) {
                $data['browserScreenWidth'] = $screenWidth;
            }

            if (!empty($timezone = wc_centrobill_retrieve_post_param('centrobill_browser_timezone'))) {
                $data['browserTimezone'] = $timezone;
            }

            return $data;
        }

        /**
         * Resolve the consumer of an order for MIT/recurring payments.
         *
         * The id is stored on the order from the /payment response or the IPN. For orders
         * without it the consumer is resolved via the API and cached on the order.
         *
         * @param int|WC_Order $orderId
         *
         * @return string
         * @throws WC_Centrobill_Exception
         */
        private function getConsumer($orderId)
        {
            // A CartFlows offer may have just re-read the meta the IPN saved,
            // while wc_get_order() would return the cached copy.
            $order = $orderId instanceof WC_Order ? $orderId : wc_get_order($orderId);
            if (!$order instanceof WC_Order) {
                throw new WC_Centrobill_Exception(
                    sprintf('Order #%s not found, cannot resolve the consumer.', is_scalar($orderId) ? $orderId : '')
                );
            }

            if ($consumerId = $order->get_meta(META_DATA_CB_USER)) {
                return $consumerId;
            }

            if (!$order->get_billing_email()) {
                throw new WC_Centrobill_Exception('Customer email is missing.');
            }

            $consumerId = $this->resolveConsumer($order);
            $order->update_meta_data(META_DATA_CB_USER, $consumerId);
            $order->save();

            return $consumerId;
        }

        /**
         * @param WC_Order $order
         *
         * @return string
         * @throws WC_Centrobill_Exception
         */
        private function resolveConsumer(WC_Order $order)
        {
            $params = array_filter([
                'externalId' => $this->getExternalUserId($order),
                'email' => $order->get_billing_email(),
                'firstName' => $order->get_billing_first_name(),
                'lastName' => $order->get_billing_last_name(),
                'country' => wc_centrobill_country_convert_to_iso3($order->get_billing_country()),
            ]);

            $response = $this->request($params, API_ENDPOINT_CONSUMER_RESOLVE);
            wc_centrobill()->logger->info('[API] Resolve consumer response', $response);

            if (empty($response['id'])) {
                throw new WC_Centrobill_Exception('Consumer id is missing in the response.');
            }

            return (string)$response['id'];
        }

        /**
         * @param WC_Order $order
         *
         * @return string
         * @throws WC_Centrobill_Exception
         */
        private function getExternalUserId(WC_Order $order)
        {
            $customerId = $order->get_customer_id();

            return 'wp_' . md5($this->getSiteId() . (!empty($customerId) ? $customerId : $order->get_billing_email()));
        }

        /**
         * Builds sku.title: the joined product names, or the custom multi-item template
         * for an order with more than one line item that is not a subscription order.
         *
         * @param WC_Order $order
         * @param WC_Subscription|null $subscription
         *
         * @return string
         */
        private function getSkuTitle(WC_Order $order, $subscription = null)
        {
            $template = isset($this->settings[SETTING_KEY_MULTI_ITEM_SKU_TITLE])
                ? trim($this->settings[SETTING_KEY_MULTI_ITEM_SKU_TITLE])
                : '';

            if ($template !== '' && $subscription === null && count($order->get_items()) > 1) {
                $title = strtr($template, [
                    '{order_number}' => $order->get_order_number(),
                    '{items_count}' => $order->get_item_count(),
                ]);
            } else {
                $title = join(', ', $this->getProductNames($order));
            }

            return mb_substr($title, 0, SKU_TITLE_MAX_LENGTH);
        }

        /**
         * @param WC_Order $order
         *
         * @return array
         */
        private function getProductNames(WC_Order $order)
        {
            $productNames = [];

            /** @var WC_Order_Item_Product $item */
            foreach ($order->get_items() as $item) {
                $product = $item->get_product();
                $productNames[] = $product->get_name();
            }

            return $productNames;
        }

        /**
         * @param WC_Order $order
         *
         * @return WC_Subscription|null
         */
        private function getSubscription(WC_Order $order)
        {
            if (!wc_centrobill_is_subscriptions_plugin_active()) {
                return null;
            }

            $subscriptions = wcs_get_subscriptions_for_order($order, ['order_type' => ['parent', 'renewal', 'switch']]);
            if ($subscription = end($subscriptions)) {
                return $subscription;
            }

            return null;
        }

        /**
         * @param WC_Order $order
         *
         * @return bool
         */
        private function hasTrialPeriod(WC_Order $order)
        {
            return (($subscription = $this->getSubscription($order)) instanceof WC_Subscription) &&
                $subscription->get_trial_period() &&
                $subscription->get_time('trial_end') > time();
        }

        /**
         * @return string
         * @throws WC_Centrobill_Exception
         */
        private function getAuthKey()
        {
            if (empty($this->settings[SETTING_KEY_AUTH_KEY])) {
                throw new WC_Centrobill_Exception('Authentication key is missing.');
            }

            return $this->settings[SETTING_KEY_AUTH_KEY];
        }

        /**
         * @return int
         * @throws WC_Centrobill_Exception
         */
        public function getSiteId()
        {
            if (empty($this->settings[SETTING_KEY_SITE_ID])) {
                throw new WC_Centrobill_Exception('Site ID is missing.');
            }

            return $this->settings[SETTING_KEY_SITE_ID];
        }
    }
}
