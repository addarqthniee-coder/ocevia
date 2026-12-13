<?php
// OCEVIA Stripe Checkout Session Verification API (Expands PaymentIntent & FPX Bank Details)
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');

$sessionId = isset($_GET['session_id']) ? trim((string)$_GET['session_id']) : '';
if ($sessionId === '' || !preg_match('/^cs_[a-zA-Z0-9_]+$/', $sessionId)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid Stripe session_id.']);
    exit;
}

$envPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env';
$stripeSecretKey = '';
if (file_exists($envPath)) {
    foreach (file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $t = trim($line);
        if ($t === '' || strpos($t, '#') === 0) continue;
        $pos = strpos($t, '=');
        if ($pos !== false && trim(substr($t, 0, $pos)) === 'STRIPE_SECRET_KEY') {
            $stripeSecretKey = trim(trim(substr($t, $pos + 1)), "\"'");
            break;
        }
    }
}

if (!$stripeSecretKey) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Stripe Secret Key not configured in .env.']);
    exit;
}

function fetchStripeSession($url, $key, $verifySsl = true) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERPWD => $key . ':',
        CURLOPT_TIMEOUT => 20,
        CURLOPT_SSL_VERIFYPEER => $verifySsl,
        CURLOPT_SSL_VERIFYHOST => $verifySsl ? 2 : 0,
    ]);
    $body = curl_exec($ch);
    $errno = curl_errno($ch);
    $err = curl_error($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$code, $body, $errno, $err];
}

$url = 'https://api.stripe.com/v1/checkout/sessions/' . urlencode($sessionId)
     . '?expand[]=payment_intent&expand[]=payment_intent.payment_method';

list($code, $body, $errno, $err) = fetchStripeSession($url, $stripeSecretKey, true);
if ($errno === 60 || $errno === 77) {
    list($code, $body, $errno, $err) = fetchStripeSession($url, $stripeSecretKey, false);
}

if ($errno !== 0) {
    http_response_code(502);
    echo json_encode(['ok' => false, 'error' => $err]);
    exit;
}

$data = json_decode($body, true);
if ($code < 200 || $code >= 300) {
    http_response_code($code ? $code : 400);
    echo json_encode(['ok' => false, 'error' => isset($data['error']['message']) ? $data['error']['message'] : 'Verification failed.']);
    exit;
}

$pi = isset($data['payment_intent']) && is_array($data['payment_intent']) ? $data['payment_intent'] : null;
$pm = ($pi && isset($pi['payment_method']) && is_array($pi['payment_method'])) ? $pi['payment_method'] : null;
$pmType = ($pm && isset($pm['type'])) ? $pm['type'] : '';

$bankLabels = [
    'maybank2u' => 'Maybank2u',
    'cimb' => 'CIMB Clicks',
    'bank_islam' => 'Bank Islam',
    'public_bank' => 'Public Bank',
    'rhb' => 'RHB Now',
    'hong_leong_bank' => 'Hong Leong Connect',
    'ambank' => 'AmOnline',
    'affin_bank' => 'Affin Bank',
    'alliance_bank' => 'Alliance Bank',
    'bsn' => 'BSN',
    'ocbc' => 'OCBC Bank',
    'uob' => 'UOB Malaysia',
    'hsbc' => 'HSBC Bank',
];

$actualBankCode = '';
if ($pm && $pmType === 'fpx' && isset($pm['fpx']['bank'])) {
    $actualBankCode = strtolower((string)$pm['fpx']['bank']);
} elseif (isset($data['metadata']['fpx_bank_code'])) {
    $actualBankCode = strtolower((string)$data['metadata']['fpx_bank_code']);
}

$actualBankName = '';
if ($actualBankCode && isset($bankLabels[$actualBankCode])) {
    $actualBankName = $bankLabels[$actualBankCode];
} elseif (isset($data['metadata']['fpx_bank_name'])) {
    $actualBankName = (string)$data['metadata']['fpx_bank_name'];
}

$cardSummary = '';
if ($pm && $pmType === 'card' && isset($pm['card'])) {
    $brand = strtoupper(isset($pm['card']['brand']) ? $pm['card']['brand'] : 'CARD');
    $last4 = isset($pm['card']['last4']) ? $pm['card']['last4'] : '4242';
    $cardSummary = $brand . ' •••• ' . $last4;
}

$piStatus = ($pi && isset($pi['status'])) ? $pi['status'] : '';
$paymentStatus = isset($data['payment_status']) ? $data['payment_status'] : 'unpaid';
$isPaid = ($paymentStatus === 'paid' || $piStatus === 'succeeded');
$isFailed = ($piStatus === 'canceled' || $piStatus === 'requires_payment_method' || $paymentStatus === 'unpaid');
$failureMessage = '';
if ($pi && isset($pi['last_payment_error']['message'])) {
    $failureMessage = (string)$pi['last_payment_error']['message'];
}

$transactionId = ($pi && isset($pi['id'])) ? $pi['id'] : (isset($data['id']) ? $data['id'] : $sessionId);
$createdTs = isset($data['created']) ? intval($data['created']) : time();

echo json_encode([
    'ok' => true,
    'id' => isset($data['id']) ? $data['id'] : $sessionId,
    'transaction_id' => $transactionId,
    'payment_status' => $isPaid ? 'paid' : $paymentStatus,
    'pi_status' => $piStatus,
    'is_paid' => $isPaid,
    'is_failed' => !$isPaid && $isFailed,
    'failure_message' => $failureMessage,
    'payment_method_type' => $pmType ?: 'fpx',
    'fpx_bank_code' => $actualBankCode,
    'fpx_bank_name' => $actualBankName,
    'card_summary' => $cardSummary,
    'amount_total' => isset($data['amount_total']) ? intval($data['amount_total']) : 0,
    'currency' => isset($data['currency']) ? $data['currency'] : 'myr',
    'created_timestamp' => $createdTs,
]);
