<?php
/*
 *   $Id$
 *
 *   AbanteCart, Ideal OpenSource Ecommerce Solution
 *   http://www.AbanteCart.com
 *
 *   Copyright © 2011-2025 Belavier Commerce LLC
 *
 *   This source file is subject to Open Software License (OSL 3.0)
 *   License details are bundled with this package in the file LICENSE.txt.
 *   It is also available at this URL:
 *   <http://www.opensource.org/licenses/OSL-3.0>
 *
 *  UPGRADE NOTE:
 *    Do not edit or add to this file if you wish to upgrade AbanteCart to newer
 *    versions in the future. If you wish to customize AbanteCart for your
 *    needs, please refer to http://www.AbanteCart.com for more information.
 */

/** @noinspection PhpUndefinedClassInspection */

use PayPalCheckoutSdk\Core\ClientTokenRequest;
use PayPalCheckoutSdk\Core\PayPalHttpClient;
use PayPalCheckoutSdk\Orders\OrdersAuthorizeRequest;
use PayPalCheckoutSdk\Orders\OrdersCaptureRequest;
use PayPalCheckoutSdk\Orders\OrdersCreateRequest;
use PayPalCheckoutSdk\Orders\OrdersGetRequest;
use PayPalCheckoutSdk\Products\ProductCreateRequest;
use PayPalHttp\IOException;

if (!defined('DIR_CORE')) {
    header('Location: static_pages/');
}

/**
 * Class ModelExtensionPaypalCommerce
 *
 * @property ModelExtensionPaypalCommerce $model_extension_paypal_commerce
 * @property ModelCheckoutOrder $model_checkout_order
 * @property ModelCatalogProduct $model_catalog_product
 */
class ModelExtensionPaypalCommerce extends Model
{
    protected PayPalHttpClient $paypal;

    public function __construct($registry)
    {
        parent::__construct($registry);
        $this->paypal = getPaypalClient(
            $this->config->get('paypal_commerce_client_id'),
            $this->config->get('paypal_commerce_client_secret'),
            $this->config->get('paypal_commerce_test_mode')
        );
    }

    /**
     * Method needs in the hooks filtering of payment methods
     *
     * @return bool
     */
    public function isSubscriptionSupported()
    {
        return false;
    }

    public function getClientToken()
    {
        try {
            $request = new ClientTokenRequest();
            /** @var stdClass $response */
            $response = $this->paypal->execute($request);
            return $response->result->client_token;
        } catch (Exception $e) {
            $this->log->write(__FILE__ . "::" . __METHOD__ . " Exception: " . $e->getMessage());
            return false;
        }
    }

    public function getBNCode()
    {
        return 'QWJhbnRlQ2FydF9TUA==';
    }

    /**
     * @param int $customerId
     * @param string $paypalCustomerId
     *
     * @throws AException
     */
    public function savePaypalCustomer($customerId, $paypalCustomerId)
    {
        if (!$customerId || !$paypalCustomerId) {
            return;
        }
        //create stripe customer entry
        $test_mode = $this->config->get('paypal_commerce_test_mode') ? 1 : 0;
        $result = $this->db->query(
            "SELECT *
             FROM " . $this->db->table("paypal_customers") . "
             WHERE  `paypal_test_mode` = '" . (int)$test_mode . "' 
                AND `customer_id` = '" . (int)$customerId . "'"
        );
        $exists = $result->row;
        if ($exists) {
            $this->db->query(
                "UPDATE " . $this->db->table("paypal_customers") . " 
                SET customer_paypal_id = '" . $this->db->escape($paypalCustomerId) . "'
                WHERE paypal_test_mode = '" . (int)$test_mode . "' 
                    AND customer_id = '" . (int)$customerId . "'"
            );
        } else {
            $this->db->query(
                "INSERT INTO `" . $this->db->table("paypal_customers") . "` 
                SET `customer_id` = '" . (int)$customerId . "', 
                    `customer_paypal_id` = '" . $this->db->escape($paypalCustomerId) . "', 
                    `paypal_test_mode` = '" . (int)$test_mode . "', 
                    `date_added` = now()"
            );
        }
    }

    /**
     * @param $paypalOrderId
     *
     * @return stdClass|false
     */
    public function getOrder($paypalOrderId)
    {
        try {
            $request = new OrdersGetRequest($paypalOrderId);
            $response = $this->paypal->execute($request);
            return $response->result;
        } catch (Exception $e) {
            $this->log->write(__FILE__ . "::" . __METHOD__ . " Exception: " . $e->getMessage() . ' (' . $e->getCode() . ')');
        }
        return false;
    }

    public function getMethod($address)
    {
        $this->load->language('paypal_commerce/paypal_commerce');
        if ($this->config->get('paypal_commerce_status')) {
            $query = $this->db->query(
                "SELECT * 
                FROM `" . $this->db->table("zones_to_locations") . "` 
                WHERE location_id = '" . (int)$this->config->get('paypal_commerce_location_id') . "' 
                        AND country_id = '" . (int)$address['country_id'] . "' 
                        AND (zone_id = '" . (int)$address['zone_id'] . "' OR zone_id = '0')"
            );

            if (!in_array($this->currency->getCode(), PAYPAL_SUPPORTED_CURRENCIES)) {
                $status = false;
            } elseif (!$this->config->get('paypal_commerce_location_id')) {
                $status = true;
            } elseif ($query->num_rows) {
                $status = true;
            } else {
                $status = false;
            }
        } else {
            $status = false;
        }

        $payment_data = [];
        if ($status) {
            $payment_data = [
                'id'         => 'paypal_commerce',
                'title'      => $this->language->get('text_title', 'paypal_commerce/paypal_commerce'),
                'sort_order' => $this->config->get('paypal_commerce_sort_order'),
            ];
        }
        return $payment_data;
    }

    public function addShippingAddress($data)
    {
        //encrypt customer data
        $key_sql = '';
        if ($this->dcrypt->active) {
            $data = $this->dcrypt->encrypt_data($data, 'addresses');
            $key_sql = ", key_id = '" . (int)$data['key_id'] . "'";
        }

        if (!has_value($data['country_id'])) {
            $data['country_id'] = $this->getCountryIdByCode2($data['iso_code_2']);
        }

        if (!has_value($data['zone_id'])) {
            $data['zone_id'] = $this->getZoneId($data['country_id'], $data['zone_code']);
        }

        $this->db->query(
            "INSERT INTO " . $this->db->table("addresses") . "
            SET
                customer_id = '" . (int)$this->customer->getId() . "',
                company = '" . (has_value($data['company']) ? $this->db->escape($data['company']) : '') . "',
                firstname = '" . $this->db->escape($data['firstname']) . "',
                lastname = '" . $this->db->escape($data['lastname']) . "',
                address_1 = '" . $this->db->escape($data['address_1']) . "',
                address_2 = '" . (has_value($data['address_2']) ? $this->db->escape($data['address_2']) : '') . "',
                postcode = '" . $this->db->escape($data['postcode']) . "',
                city = '" . $this->db->escape($data['city']) . "',
                zone_id = '" . (int)$data['zone_id'] . "',
                country_id = '" . (int)$data['country_id'] . "'"
            . $key_sql
        );

        $address_id = $this->db->getLastId();

        if (isset($data['default']) && $data['default'] == '1') {
            $this->db->query(
                "UPDATE " . $this->db->table("customers") . "
                SET address_id = '" . (int)$address_id . "'
                WHERE customer_id = '" . (int)$this->customer->getId() . "'"
            );
        }

        return $address_id;
    }

    public function getCountryIdByCode2($code)
    {
        $result = $this->db->query(
            'SELECT country_id 
             FROM ' . $this->db->table('countries') . '
             WHERE iso_code_2 = "' . strtoupper($this->db->escape($code)) . '"'
        );

        if ($result->num_rows > 0) {
            return $result->row['country_id'];
        }
        return null;
    }

    public function getZoneId($country_id, $zone_code)
    {
        $result = $this->db->query(
            'SELECT zone_id 
            FROM ' . $this->db->table('zones') . '
            WHERE country_id = "' . (int)$country_id . '"
                AND code = "' . strtoupper($this->db->escape($zone_code)) . '"'
        );

        if ($result->num_rows > 0) {
            return $result->row['zone_id'];
        }
        return null;
    }

    //record order with paypal database
    public function savePaypalOrder($order_id, $data)
    {
        //settings contains order product meta data such as selected options
        if (isset($data['settings'])) {
            $data['settings'] = !is_string($data['settings'])
                ? serialize($data['settings'])
                : $data['settings'];
        }
        $test_mode = $this->config->get('paypal_commerce_test_mode') ? 1 : 0;
        $this->db->query(
            "INSERT INTO `" . $this->db->table("paypal_orders") . "` 
            SET `order_id` = '" . (int)$order_id . "', 
                `charge_id` = '" . $this->db->escape($data['id']) . "', 
                `charge_id_previous` = '" . $this->db->escape($data['id']) . "', 
                `transaction_id` = '" . $this->db->escape($data['transaction_id']) . "', 
                `paypal_test_mode` = '" . (int)$test_mode . "',
                " . ($data['settings'] ? "`settings` = '" . $this->db->escape($data['settings']) . "'," : '') . " 
                `date_added` = now() "
        );
        return $this->db->getLastId();
    }

    //record order with paypal database
    public function updateOrder($order_id, $data)
    {
        $test_mode = $this->config->get('paypal_commerce_test_mode') ? 1 : 0;
        $fields = [
            'charge_id',
            'charge_id_previous',
            'transaction_id',
            'settings',
        ];
        $upd = [];
        foreach ($fields as $fld) {
            if (isset($data[$fld])) {
                if (!is_string($data[$fld])) {
                    $data[$fld] = serialize($data[$fld]);
                }
                $upd[] = "`" . $fld . "` = '" . $this->db->escape($data[$fld]) . "'";
            }
        }
        if (!$upd) {
            return false;
        }
        $this->db->query(
            "UPDATE `" . $this->db->table("paypal_orders") . "` 
             SET " . implode(", ", $upd) . " 
             WHERE  `order_id` = '" . (int)$order_id . "' AND `paypal_test_mode` = '" . (int)$test_mode . "'"
        );

        return true;
    }

    public function getPaypalOrder($orderId)
    {
        $test_mode = $this->config->get('paypal_commerce_test_mode') ? 1 : 0;
        $result = $this->db->query(
            "SELECT * 
             FROM `" . $this->db->table("paypal_orders") . "` 
             WHERE `order_id` = '" . (int)$orderId . "'
                AND `paypal_test_mode` = '" . (int)$test_mode . "'"
        );
        return $result->row;
    }

    //record order with paypal database
    public function getPaypalOrderByInvoiceId($invoiceId)
    {
        $test_mode = $this->config->get('paypal_commerce_test_mode') ? 1 : 0;
        $result = $this->db->query(
            "SELECT * 
             FROM `" . $this->db->table("paypal_orders") . "` 
             WHERE `transaction_id` = '" . $this->db->escape($invoiceId) . "'
                AND `paypal_test_mode` = '" . (int)$test_mode . "'"
        );
        return $result->row;
    }

    public function updateProductSettings($productId, $settings)
    {
        $productId = (int)$productId;
        if (!is_string($settings)) {
            $settings = serialize($settings);
        }
        $sql = "UPDATE " . $this->db->table('products') . "
                SET settings = '" . $this->db->escape($settings) . "'
                WHERE product_id = '" . $productId . "'";
        $this->db->query($sql);
    }

    /**
     * @param array $settings
     * @param int $product_option_value_id
     *
     * @return array
     */
    protected function convertSubSettings($settings, $product_option_value_id)
    {
        $output = [];
        foreach ($settings as $name => $values) {
            if (is_array($values)) {
                foreach ($values as $pov_id => $value) {
                    if ($pov_id == $product_option_value_id) {
                        $output[$name] = $value;
                    }
                }
            } else {
                $output[$name] = $values;
            }
        }
        return $output;
    }

    /**
     * @param $orderId
     * @param $productId
     *
     * @return array
     * @throws AException
     */
    public function getOrderProduct($orderId, $productId)
    {
        if (!$orderId || !$productId) {
            return [];
        }

        $query = $this->db->query(
            "SELECT *
            FROM " . $this->db->table("order_products") . " op  
            WHERE op.order_id = '" . (int)$orderId . "' 
                AND op.product_id = '" . (int)$productId . "'"
        );

        return $query->row;
    }

    public function getCountryIdByIsoCode2($code)
    {
        $query = $this->db->query(
            "SELECT *
            FROM " . $this->db->table("countries") . " c
            WHERE c.iso_code_2 = '" . $this->db->escape($code) . "'"
        );
        return $query->row;
    }

    /**
     * @param array $data
     * @return stdClass
     * @throws \PayPalHttp\HttpException
     * @throws IOException
     */
    public function createPPOrder($data)
    {
        $request = new OrdersCreateRequest();
        $request->body = json_encode($data, JSON_PRETTY_PRINT);
        $response = $this->paypal->execute($request);
        return $response->result;
    }

    /**
     * @param string $ppOrderId
     * @return array|object|string
     * @throws \PayPalHttp\HttpException
     * @throws IOException
     */
    public function capturePPOrder($ppOrderId)
    {
        $request = new OrdersCaptureRequest($ppOrderId);
        $response = $this->paypal->execute($request);
        return $response->result;
    }

    /**
     * @param string $ppOrderId
     * @return array|object|string
     * @throws \PayPalHttp\HttpException
     * @throws IOException
     */
    public function authorizePPOrder($ppOrderId)
    {
        $request = new OrdersAuthorizeRequest($ppOrderId);
        $response = $this->paypal->execute($request);
        return $response->result;
    }

    /**
     * Verify a PayPal webhook with POST /v1/notifications/verify-webhook-signature.
     * Fail-closed when headers, webhook id, or verification_status are missing.
     *
     * @param string $rawBody
     * @param array $headers
     * @param string $eventName
     *
     * @return bool
     */
    public function verifyWebhookSignature($rawBody, array $headers, $eventName)
    {
        $webhookEvent = json_decode($rawBody);
        if (!is_object($webhookEvent)) {
            $this->log->write(__FILE__ . '::' . __METHOD__ . ' Webhook body is not JSON.');
            return false;
        }

        $webhookId = $this->getWebhookIdForEvent($eventName);
        if ($webhookId === '') {
            $this->log->write(
                __FILE__ . '::' . __METHOD__ . ' No PayPal webhook id for event ' . $eventName
            );
            return false;
        }

        $accessToken = $this->fetchPaypalAccessToken();
        if ($accessToken === '') {
            $this->log->write(__FILE__ . '::' . __METHOD__ . ' Empty access token.');
            return false;
        }

        $payload = [
            'auth_algo'         => $headers['auth_algo'],
            'cert_url'          => $headers['cert_url'],
            'transmission_id'   => $headers['transmission_id'],
            'transmission_sig'  => $headers['transmission_sig'],
            'transmission_time' => $headers['transmission_time'],
            'webhook_id'        => $webhookId,
            'webhook_event'     => $webhookEvent,
        ];
        $decoded = $this->paypalRestJson(
            'POST',
            '/v1/notifications/verify-webhook-signature',
            $accessToken,
            $payload
        );
        if ($decoded === null) {
            return false;
        }
        $status = is_array($decoded) ? (string)($decoded['verification_status'] ?? '') : '';
        if (!paypalCommerceWebhookVerificationIsSuccess($status)) {
            $this->log->write(
                __FILE__ . '::' . __METHOD__ . ' PayPal rejected webhook signature: ' . $status
            );
            return false;
        }
        return true;
    }

    /**
     * @param string $eventName
     *
     * @return string webhook id or empty string
     */
    public function getWebhookIdForEvent($eventName)
    {
        if ($eventName === '') {
            return '';
        }

        $accessToken = $this->fetchPaypalAccessToken();
        if ($accessToken === '') {
            return '';
        }

        $decoded = $this->paypalRestJson('GET', '/v1/notifications/webhooks', $accessToken, null);
        if ($decoded === null || empty($decoded['webhooks']) || !is_array($decoded['webhooks'])) {
            return '';
        }

        foreach ($decoded['webhooks'] as $wh) {
            if (!is_array($wh) || empty($wh['event_types']) || !is_array($wh['event_types'])) {
                continue;
            }
            foreach ($wh['event_types'] as $eventType) {
                $name = $eventType['name'] ?? null;
                if (is_string($name) && $name === $eventName && !empty($wh['id'])) {
                    return (string)$wh['id'];
                }
            }
        }
        return '';
    }

    /**
     * @return string
     */
    protected function fetchPaypalAccessToken()
    {
        $env = $this->paypal->environment;
        $basic = $env->authorizationString();
        $url = rtrim($env->baseUrl(), '/') . '/v1/oauth2/token';
        $ch = curl_init($url);
        if ($ch === false) {
            return '';
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Basic ' . $basic,
                'Content-Type: application/x-www-form-urlencoded',
                'Accept: application/json',
            ],
            CURLOPT_POSTFIELDS     => 'grant_type=client_credentials',
            CURLOPT_TIMEOUT        => 30,
        ]);
        $raw = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if (!is_string($raw) || $raw === '' || $httpCode < 200 || $httpCode >= 300) {
            return '';
        }
        $decoded = json_decode($raw, true);
        $token = is_array($decoded) ? (string)($decoded['access_token'] ?? '') : '';
        return $token;
    }

    /**
     * @param string $method
     * @param string $path
     * @param string $accessToken
     * @param array|null $payload
     *
     * @return array|null
     */
    protected function paypalRestJson($method, $path, $accessToken, $payload)
    {
        $url = rtrim($this->paypal->environment->baseUrl(), '/') . $path;
        $ch = curl_init($url);
        if ($ch === false) {
            return null;
        }
        $headers = [
            'Authorization: Bearer ' . $accessToken,
            'Content-Type: application/json',
            'Accept: application/json',
        ];
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => 30,
        ];
        if ($payload !== null) {
            $bodyJson = json_encode($payload, JSON_UNESCAPED_SLASHES);
            if (!is_string($bodyJson) || $bodyJson === '') {
                curl_close($ch);
                return null;
            }
            $opts[CURLOPT_POSTFIELDS] = $bodyJson;
        }
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = (string)curl_error($ch);
        curl_close($ch);
        if ($curlErr !== '' || !is_string($raw) || $raw === '' || $httpCode < 200 || $httpCode >= 300) {
            $this->log->write(
                __FILE__ . '::' . __METHOD__ . ' ' . $method . ' ' . $path
                . ' failed. HTTP ' . $httpCode . ' ' . $curlErr . ' ' . (is_string($raw) ? $raw : '')
            );
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }
}
