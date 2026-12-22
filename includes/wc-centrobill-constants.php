<?php

defined('ABSPATH') || exit();

const HTTP_STATUS_OK = 200;
const HTTP_STATUS_CREATED = 201;
const HTTP_STATUS_BAD_REQUEST = 400;
const HTTP_STATUS_UNAUTHORIZED = 401;

const RESULT_CODE_SUCCESS = 0;
const RESULT_OK = 'OK';
const RESULT_NOK = 'NOK';

const API_URL = 'https://api.centrobill.com';

const API_ENDPOINT_PAYMENT = 'payment';
const API_ENDPOINT_TOKENIZE = 'tokenize';
const API_ENDPOINT_PAYMENT_PAGE = 'paymentPage';
const API_ENDPOINT_PAYMENT_METHODS = 'paymentMethods/available';
const API_ENDPOINT_CONSUMER_RESOLVE = 'consumer/resolve';

const PAYMENT_TYPE_TOKEN = 'token';
const PAYMENT_TYPE_SEPA = 'sepa';
const PAYMENT_TYPE_ONLINEBANKING = 'onlinebanking';
const PAYMENT_TYPE_SOFORTBANKING = 'sofortbanking';
const PAYMENT_TYPE_GIROPAY = 'giropay';
const PAYMENT_TYPE_IDEAL = 'ideal';
const PAYMENT_TYPE_PRZELEWY24 = 'przelewy24';
const PAYMENT_TYPE_BANCONTACT = 'bancontact';
const PAYMENT_TYPE_EPS = 'eps';
const PAYMENT_TYPE_MYBANK = 'mybank';
const PAYMENT_TYPE_CRYPTO = 'crypto';
const PAYMENT_TYPE_CONSUMER = 'consumer';
const PAYMENT_TYPE_CC_TOKEN = 'cc_token';

const SKU_TYPE_ONE_TIME = 'one-time';
const SKU_TYPE_INITIAL = 'initial';
const SKU_TYPE_FREE_TRIAL = 'free_trial';

const SKU_TITLE_MAX_LENGTH = 64;

const MODE_PARTIAL_REFUND = 'partial_refund';

const STATUS_SUCCESS = 'success';
const STATUS_CONFIRMED = 'confirmed';
const STATUS_FAIL = 'fail';

const METADATA_SOURCE_CARTFLOWS = 'cartflows';
const CARTFLOWS_IPN_WAIT_SECONDS = 15;

const ACTION_CHARGE = 'charge';
const ACTION_REDIRECT = 'redirect';
const ACTION_CREDIT = 'credit';

const WC_STATUS_COMPLETED = 'completed';
const WC_STATUS_PROCESSING = 'processing';
const WC_STATUS_FAILED = 'failed';
const WC_STATUS_REFUNDED = 'refunded';
const WC_STATUS_CANCELLED = 'cancelled';

const META_DATA_CB_USER = '_cb_ustas';
const META_DATA_CB_TRANSACTION_ID = '_cb_transaction_id';
const META_DATA_CB_REDIRECT_FORM = '_cb_redirect_form';

const SETTING_KEY_ALLOW_SUBSCRIPTIONS = 'allow_subscriptions';
const SETTING_KEY_AUTH_KEY = 'auth_key';
const SETTING_KEY_SITE_ID = 'site_id';
const SETTING_KEY_DEBUG = 'debug';
const SETTING_KEY_IPN_URL = 'ipn_url';
const SETTING_KEY_CC_CARDHOLDER = 'show_cardholder_name';
const SETTING_KEY_SHOW_ICON = 'show_icon';
const SETTING_KEY_USE_PAYMENT_PAGE = 'use_payment_page';
const SETTING_KEY_PAYMENT_PAGE_URL = 'payment_page_url';
const SETTING_KEY_CRYPTO_AVAILABILITY = 'crypto_availability';
const SETTING_KEY_MULTI_ITEM_SKU_TITLE = 'multi_item_sku_title';

const SETTING_OPTION_CRYPTO_ONETIME = 'crypto_availability_option_onetime_only';
const SETTING_OPTION_CRYPTO_ALL_WITH_EXCLUDING = 'crypto_availability_option_all_products_with_excluding';

const SETTING_VALUE_YES = 'yes';
const SETTING_VALUE_NO = 'no';

const TRANSIENT_KEY_PM = 'centrobill_pm_%s';
const OPTION_PM_CACHE_VERSION = 'centrobill_pm_cache_version';

const IPN_SIGNATURE_HEADER = 'HTTP_X_SIGNATURE';
const IPN_ERROR_EMPTY_ORDER_ID = 'Empty order_id';
const IPN_ERROR_ORDER_NOT_FOUND = 'Order not found';
const IPN_ERROR_INVALID_SIGNATURE = 'Invalid signature';
const IPN_ERROR_NOT_CENTROBILL_ORDER = 'Order is not paid with CentroBill';

const IPN_ACTION_PAYMENT_SUCCEEDED = 'payment_succeeded';
const IPN_ACTION_PAYMENT_FAILED = 'payment_failed';
const IPN_ACTION_PAYMENT_IGNORED = 'payment_failure_ignored';
const IPN_ACTION_PAYMENT_SUCCESS_IGNORED = 'payment_success_ignored';
const IPN_ACTION_REFUNDED = 'refunded';
const IPN_ACTION_PARTIAL_REFUND = 'partial_refund_note';
const IPN_ACTION_REFUND_FAILED = 'refund_failed_note';
const IPN_ACTION_REFUND_IGNORED = 'refund_already_applied';
const IPN_ACTION_CARTFLOWS_OFFER = 'cartflows_offer_note';
