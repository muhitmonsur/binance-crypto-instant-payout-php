<?php
/**
 * PayerURL callback (notify_url)
 *
 * PayerURL sends a POST request to this page after a payment.
 * Put this file at the notify_url you send in the payment request.
 *
 * Security:
 *  - Every callback is rejected while either key is empty or still a placeholder,
 *    so nobody can sign a fake callback with an empty key.
 *  - The public key and the HMAC signature are both checked (hash_equals).
 *  - Nothing is logged inside the web root, and keys are never logged.
 *  - In "YOUR CODE HERE", only update an order that is unpaid, was placed with
 *    PayerURL, matches the amount, and whose transaction ID is new.
 */

/**
 * PayerURL API credentials (keep these private, never commit them publicly)
 * Get your API keys: https://dashboard.payerurl.com/profile/api-management
 *
 * Leave these empty to read them from the PAYERURL_PUBLIC_KEY and
 * PAYERURL_SECRET_KEY environment variables. While either key is missing,
 * every callback is rejected with HTTP 403.
 */
$payerurl_public_key = '';
$payerurl_secret_key = '';

if (trim($payerurl_public_key) === '') {
    $payerurl_public_key = (string)getenv('PAYERURL_PUBLIC_KEY');
}
if (trim($payerurl_secret_key) === '') {
    $payerurl_secret_key = (string)getenv('PAYERURL_SECRET_KEY');
}

/**
 * Log folder OUTSIDE the web root (not reachable from a browser).
 */
$payerurl_log_dir = dirname(__DIR__) . '/payerurl_private';

/* ------------------------------------------------------------------ */
/* Helpers                                                             */
/* ------------------------------------------------------------------ */

function payerurl_respond($status, $message, $httpCode = 200)
{
    http_response_code($httpCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['status' => $status, 'message' => $message]);
    exit();
}

function payerurl_log($message)
{
    global $payerurl_log_dir;

    if (!is_dir($payerurl_log_dir)) {
        @mkdir($payerurl_log_dir, 0750, true);
    }
    $ip = $_SERVER['REMOTE_ADDR'] ?? '-';
    @file_put_contents(
        $payerurl_log_dir . '/payerurl.log',
        date('Y-m-d H:i:s') . " [$ip] " . $message . "\n",
        FILE_APPEND | LOCK_EX
    );
}

function payerurl_key_is_set($key)
{
    $key = trim((string)$key);
    // Reject empty keys and the sample placeholders ("your payerurl ... key").
    return $key !== '' && stripos($key, 'your') !== 0;
}

function payerurl_get_auth_header()
{
    if (!empty($_SERVER['HTTP_AUTHORIZATION'])) {
        return $_SERVER['HTTP_AUTHORIZATION'];
    }
    if (!empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
        return $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
    }
    if (function_exists('getallheaders')) {
        foreach ((array)getallheaders() as $name => $value) {
            if (strtolower($name) === 'authorization' && $value !== '') {
                return $value;
            }
        }
    }
    return '';
}

/* ------------------------------------------------------------------ */
/* 1. POST only                                                        */
/* ------------------------------------------------------------------ */

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    payerurl_respond(2030, 'Method not allowed', 405);
}

/* ------------------------------------------------------------------ */
/* 2. Keys must be configured                                          */
/* ------------------------------------------------------------------ */

$payerurl_public_key = trim((string)$payerurl_public_key);
$payerurl_secret_key = trim((string)$payerurl_secret_key);

if (!payerurl_key_is_set($payerurl_public_key) || !payerurl_key_is_set($payerurl_secret_key)) {
    payerurl_log('Rejected: API keys are not configured');
    payerurl_respond(2030, 'Gateway not configured', 403);
}

/* ------------------------------------------------------------------ */
/* 3. Authorization: Bearer base64(public_key:signature)               */
/* ------------------------------------------------------------------ */

$authRaw = payerurl_get_auth_header();
if ($authRaw !== '') {
    $authRaw = preg_replace('/^Bearer\s+/i', '', trim($authRaw));
} else {
    // Some servers strip the Authorization header; PayerURL also sends authStr.
    $authRaw = isset($_POST['authStr']) ? trim((string)$_POST['authStr']) : '';
}

$decoded = base64_decode($authRaw, true);
if ($decoded === false || strpos($decoded, ':') === false) {
    payerurl_log('Rejected: missing or malformed authorization');
    payerurl_respond(2030, 'Credentials no match', 403);
}

list($authPublic, $authSignature) = explode(':', $decoded, 2);

if (!hash_equals($payerurl_public_key, trim($authPublic))) {
    payerurl_log('Rejected: public key mismatch');
    payerurl_respond(2030, "Public key doesn't match", 403);
}

/* ------------------------------------------------------------------ */
/* 4. Signature check (BEFORE using any POST value)                    */
/* ------------------------------------------------------------------ */

$GETDATA = [
    'order_id'              => isset($_POST['order_id']) ? (string)$_POST['order_id'] : '',
    'ext_transaction_id'    => isset($_POST['ext_transaction_id']) ? (string)$_POST['ext_transaction_id'] : '',
    'transaction_id'        => isset($_POST['transaction_id']) ? (string)$_POST['transaction_id'] : '',
    'status_code'           => isset($_POST['status_code']) ? (string)$_POST['status_code'] : '',
    'note'                  => isset($_POST['note']) ? (string)$_POST['note'] : '',
    'confirm_rcv_amnt'      => isset($_POST['confirm_rcv_amnt']) ? (string)$_POST['confirm_rcv_amnt'] : '',
    'confirm_rcv_amnt_curr' => isset($_POST['confirm_rcv_amnt_curr']) ? (string)$_POST['confirm_rcv_amnt_curr'] : '',
    'coin_rcv_amnt'         => isset($_POST['coin_rcv_amnt']) ? (string)$_POST['coin_rcv_amnt'] : '',
    'coin_rcv_amnt_curr'    => isset($_POST['coin_rcv_amnt_curr']) ? (string)$_POST['coin_rcv_amnt_curr'] : '',
    'txn_time'              => isset($_POST['txn_time']) ? (string)$_POST['txn_time'] : '',
];

$signData = $GETDATA;
ksort($signData);
$signature = hash_hmac('sha256', http_build_query($signData), $payerurl_secret_key);

if (!hash_equals($signature, trim($authSignature))) {
    payerurl_log('Rejected: signature not matched for order ' . substr($GETDATA['order_id'], 0, 64));
    payerurl_respond(2030, 'Signature not matched', 403);
}

/* ------------------------------------------------------------------ */
/* 5. Required fields                                                  */
/* ------------------------------------------------------------------ */

$order_id       = trim($GETDATA['order_id']);
$transaction_id = trim($GETDATA['transaction_id']);
$status_code    = (int)$GETDATA['status_code'];
$amount         = (float)$GETDATA['confirm_rcv_amnt'];

if ($transaction_id === '') {
    payerurl_respond(2050, 'Transaction ID not found');
}

if ($order_id === '') {
    payerurl_respond(2050, 'Order ID not found');
}

/* ------------------------------------------------------------------ */
/* 6. Cancelled / not completed                                        */
/* ------------------------------------------------------------------ */

if ($status_code === 20000) {
    /////////////  YOUR CODE HERE   ///////////////////////////
    //
    // Cancel the order ONLY if:
    //  1. The order exists and was placed with PayerURL as the payment method.
    //  2. The order is still unpaid. Never cancel a paid, shipped or
    //     completed order, or an order paid with another payment method.
    //
    // Example:
    //
    // $order = find_order($order_id);
    // if (!$order || $order['payment_method'] !== 'payerurl') {
    //     payerurl_respond(2050, 'Order not found');
    // }
    // if ($order['status'] !== 'unpaid') {
    //     payerurl_respond(2040, 'Order already processed');
    // }
    // cancel_order($order_id);
    //
    ///////////// YOUR CODE HERE ///////////////////////////
    payerurl_log("Order $order_id cancelled by PayerURL");
    payerurl_respond(20000, 'Order Cancelled');
}

if ($status_code !== 200) {
    payerurl_log("Order $order_id not complete (status $status_code)");
    payerurl_respond(2050, 'Order not complete');
}

/////////////  YOUR CODE HERE   ///////////////////////////
//
// The callback is authentic. Before marking the order as paid, check:
//
//  1. The order exists and was placed with PayerURL as the payment method.
//  2. The order is still unpaid (do nothing if it is already paid).
//  3. $amount is at least the order total
//     (and $GETDATA['confirm_rcv_amnt_curr'] is the order currency).
//  4. $transaction_id has not been used before (store it with the order
//     and reject a repeat).
//
// Example:
//
// $order = find_order($order_id);
// if (!$order || $order['payment_method'] !== 'payerurl') {
//     payerurl_respond(2050, 'Order not found');
// }
// if ($order['status'] !== 'unpaid') {
//     payerurl_respond(2040, 'Order already processed');
// }
// if ($amount + 0.00001 < (float)$order['total']) {
//     payerurl_respond(2050, 'Amount is less than order total');
// }
// if (transaction_exists($transaction_id)) {
//     payerurl_respond(2040, 'Duplicate transaction');
// }
// mark_order_paid($order_id, $transaction_id, $amount);
//
///////////// YOUR CODE HERE ///////////////////////////

payerurl_log("Order $order_id paid, transaction $transaction_id, amount $amount");

payerurl_respond(2040, 'Order updated successfully');
