<?php

class PayerUrlRequest
{
    const API_URL = 'https://api-v2.payerurl.com/api/payment';

    /**
     * Create a PayerURL payment and redirect the customer to the payment page.
     *
     * $data keys:
     *  - public_key, secret_key            (required, keep them private)
     *  - redirect_url, notify_url, cancel_url (required)
     *  - first_name, last_name, email      (optional)
     *  - items                             (optional) [['name' => ..., 'qty' => ..., 'price' => ...], ...]
     */
    public function payment($invoiceId, $amount, $currency, array $data)
    {
        try {
            // Basic validation
            $invoiceId = trim((string)$invoiceId);
            if ($invoiceId === '' || !is_numeric($amount) || (float)$amount <= 0) {
                throw new InvalidArgumentException('Invalid invoice ID or amount.');
            }

            $currency = strtolower(trim((string)($currency ?: 'usd')));
            if (!preg_match('/^[a-z]{3,5}$/', $currency)) {
                throw new InvalidArgumentException('Invalid currency.');
            }

            // API credentials (never use empty keys)
            $publicKey = trim((string)($data['public_key'] ?? ''));
            $secretKey = trim((string)($data['secret_key'] ?? ''));

            if ($publicKey === '' || $secretKey === '') {
                throw new InvalidArgumentException('Missing API credentials.');
            }

            // Redirect URLs
            $redirectUrl = $data['redirect_url'] ?? '';
            $notifyUrl   = $data['notify_url'] ?? '';   // PayerURL sends the payment callback here.
            $cancelUrl   = $data['cancel_url'] ?? '';

            foreach ([$redirectUrl, $notifyUrl, $cancelUrl] as $url) {
                if (!filter_var($url, FILTER_VALIDATE_URL)) {
                    throw new InvalidArgumentException('Missing or invalid redirect, notify, or cancel URL.');
                }
            }

            // Billing details
            $billingFname = $data['first_name'] ?? 'First name';
            $billingLname = $data['last_name'] ?? 'Last name';
            $billingEmail = $data['email'] ?? 'test@email.com';

            // Order items (no spaces allowed in names)
            $items = [];
            if (!empty($data['items']) && is_array($data['items'])) {
                foreach ($data['items'] as $item) {
                    $items[] = [
                        'name'  => str_replace(' ', '_', (string)($item['name'] ?? 'Item')),
                        'qty'   => (string)($item['qty'] ?? 1),
                        'price' => (string)($item['price'] ?? 0),
                    ];
                }
            }
            if (empty($items)) {
                $items[] = [
                    'name'  => 'Invoice_' . preg_replace('/\s+/', '_', $invoiceId),
                    'qty'   => '1',
                    'price' => (string)$amount,
                ];
            }

            // Prepare API parameters
            $params = [
                'order_id'      => $invoiceId,
                'amount'        => $amount,
                'items'         => $items,
                'currency'      => $currency,
                'billing_fname' => $billingFname,
                'billing_lname' => $billingLname,
                'billing_email' => $billingEmail,
                'redirect_to'   => $redirectUrl,
                'notify_url'    => $notifyUrl,
                'cancel_url'    => $cancelUrl,
                'type'          => 'php',
            ];

            // Generate signature
            ksort($params);
            $queryString = http_build_query($params);
            $signature   = hash_hmac('sha256', $queryString, $secretKey);
            $authHeader  = 'Bearer ' . base64_encode($publicKey . ':' . $signature);

            // Execute API request
            $ch = curl_init(self::API_URL);
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POSTFIELDS     => $queryString,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT        => 30,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_HTTPHEADER     => [
                    'Content-Type: application/x-www-form-urlencoded;charset=UTF-8',
                    'Authorization: ' . $authHeader,
                ],
            ]);

            $response = curl_exec($ch);
            $curlErr  = curl_error($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($response === false) {
                throw new RuntimeException('Could not reach PayerURL: ' . $curlErr);
            }

            $result = json_decode($response);

            if ($httpCode === 200 && !empty($result->redirectTO) && self::isPayerUrl($result->redirectTO)) {
                header('Location: ' . $result->redirectTO);
                exit;
            }

            return [
                'status'  => false,
                'message' => $result->message ?? 'Something went wrong during payment initialization.',
            ];
        } catch (Throwable $e) {
            return [
                'status'  => false,
                'message' => $e->getMessage(),
            ];
        }
    }

    /** Only redirect customers to https://payerurl.com or a subdomain of it. */
    private static function isPayerUrl($url)
    {
        $parts = parse_url((string)$url);
        if (!$parts || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
            return false;
        }
        $host = strtolower($parts['host']);
        return $host === 'payerurl.com' || substr($host, -strlen('.payerurl.com')) === '.payerurl.com';
    }
}
