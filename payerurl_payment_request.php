<?php
/**
 * Unique order ID. This order number must be unique.
 */
$invoiceid = (string)floor(microtime(true) * 1000);

/**
 * Order total amount
 */
$amount = 120.00;  // float value

/**
 * Order amount currency
 */
$currency = 'usd';  // currency in small letters

/**
 * Billing user info
 */
$billing_fname = 'First name';
$billing_lname = 'Last name';
$billing_email = 'test@email.com';

/**
 * After a successful payment the customer is redirected to this URL (order received page).
 */
$redirect_to = 'https://your-site.com/payerurl_payment_success.php';

/*****
 **** THIS IS A VERY IMPORTANT VARIABLE ****
 * Callback URL: PayerURL sends the payment result only to this URL,
 * a few seconds after the payment is complete.
 *****/
$notify_url = 'https://your-site.com/payerurl_payment_response.php';

/**
 * If the customer cancels the payment, they are redirected to this URL (checkout page).
 */
$cancel_url = 'https://your-site.com/payerurl_payment_cancel.php';

/**
 * PayerURL API credentials
 * KEEP THESE PRIVATE. Never put them in public code, front-end code or a public repository.
 * Get your API keys: https://dashboard.payerurl.com/profile/api-management
 */
$payerurl_public_key = '';
$payerurl_secret_key = '';

if (trim($payerurl_public_key) === '' || trim($payerurl_secret_key) === '') {
    exit('PayerURL API keys are not configured.');
}

/**
 * Order items
 */
$items = [
    [
        'name'  => str_replace(' ', '_', 'Order item name'), // spaces are not allowed, use '_'
        'qty'   => (string)'10',     // integer
        'price' => (string)'12.00',  // float value
    ],
];

/**
 * API params
 */
$args = [
    'order_id'      => $invoiceid,  // must be unique
    'amount'        => $amount,     // float value
    'items'         => $items,
    'currency'      => strtolower(trim((string)$currency)),
    'billing_fname' => $billing_fname,
    'billing_lname' => $billing_lname,
    'billing_email' => $billing_email,
    'redirect_to'   => $redirect_to,  // order received page
    'notify_url'    => $notify_url,   // PayerURL sends the callback here
    'cancel_url'    => $cancel_url,   // checkout page
    'type'          => 'php',
];

/**
 * Generate signature
 */
ksort($args);
$args      = http_build_query($args);
$signature = hash_hmac('sha256', $args, $payerurl_secret_key);
$authStr   = base64_encode(sprintf('%s:%s', $payerurl_public_key, $signature));

/**
 * Send API request
 */
$ch = curl_init();
curl_setopt_array($ch, [
    CURLOPT_URL            => 'https://api-v2.payerurl.com/api/payment',
    CURLOPT_POST           => true,
    CURLOPT_HEADER         => false,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POSTFIELDS     => $args,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT        => 30,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2,
    CURLOPT_HTTPHEADER     => [
        'Content-Type: application/x-www-form-urlencoded;charset=UTF-8',
        'Authorization: ' . sprintf('Bearer %s', $authStr),
    ],
]);

$response = curl_exec($ch);
$httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

$response = ($response === false) ? null : json_decode($response);

/**
 * Redirect the customer to the PayerURL payment page (only https://*.payerurl.com).
 */
if ($httpCode === 200 && !empty($response->redirectTO)) {
    $parts = parse_url((string)$response->redirectTO);
    $host  = strtolower($parts['host'] ?? '');

    if (($parts['scheme'] ?? '') === 'https'
        && ($host === 'payerurl.com' || substr($host, -strlen('.payerurl.com')) === '.payerurl.com')) {
        header('Location: ' . $response->redirectTO);
        exit();
    }
}

echo 'Payment could not be started: ' . htmlspecialchars($response->message ?? 'unknown error', ENT_QUOTES, 'UTF-8');
exit();
