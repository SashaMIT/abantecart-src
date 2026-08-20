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

use PayPalCheckoutSdk\Core\PayPalHttpClient;
use PayPalCheckoutSdk\Core\ProductionEnvironment;
use PayPalCheckoutSdk\Core\SandboxEnvironment;

/**
 * @param string $accountId
 * @param string $secretKey
 * @param int $testMode
 *
 * @return PayPalHttpClient
 */
function getPaypalClient($accountId, $secretKey, $testMode = 0)
{
    if ($testMode) {
        $env = new SandboxEnvironment($accountId, $secretKey);
    } else {
        $env = new ProductionEnvironment($accountId, $secretKey);
    }

    return new PayPalHttpClient($env);
}

function getNonce($uniqueID, $urlencoded = true)
{
    if ($urlencoded) {
        $uniqueID = urlencode($uniqueID);
    }

    $len = mb_strlen($uniqueID);
    if ($len > 128) {
        $uniqueID = mb_substr($uniqueID, 0, 128);
    } elseif ($len < 44) {
        $uniqueID = str_pad($uniqueID, 44, '0', STR_PAD_RIGHT);
    }

    return $uniqueID;
}

/**
 * Pull PayPal webhook transmission headers from a PHP $_SERVER-style array.
 * Missing or blank required headers return null (fail-closed).
 *
 * @param array $server
 *
 * @return array{auth_algo:string,cert_url:string,transmission_id:string,transmission_sig:string,transmission_time:string}|null
 */
function paypalCommerceExtractWebhookHeaders(array $server)
{
    $headers = [
        'auth_algo'         => trim((string)($server['HTTP_PAYPAL_AUTH_ALGO'] ?? '')),
        'cert_url'          => trim((string)($server['HTTP_PAYPAL_CERT_URL'] ?? '')),
        'transmission_id'   => trim((string)($server['HTTP_PAYPAL_TRANSMISSION_ID'] ?? '')),
        'transmission_sig'  => trim((string)($server['HTTP_PAYPAL_TRANSMISSION_SIG'] ?? '')),
        'transmission_time' => trim((string)($server['HTTP_PAYPAL_TRANSMISSION_TIME'] ?? '')),
    ];
    foreach ($headers as $value) {
        if ($value === '') {
            return null;
        }
    }
    return $headers;
}

/**
 * PayPal verify-webhook-signature returns SUCCESS or FAILURE.
 *
 * @param string $status
 *
 * @return bool
 */
function paypalCommerceWebhookVerificationIsSuccess($status)
{
    return strtoupper(trim((string)$status)) === 'SUCCESS';
}