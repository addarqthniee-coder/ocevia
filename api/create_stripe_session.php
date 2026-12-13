<?php
// OCEVIA Stripe Checkout Session API (Sandbox / Test Mode — MYR with FPX & Card)
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed. Use POST.']);
    exit;
}

// 1. Load STRIPE_SECRET_KEY from project root .env
function loadEnvFile($path) {
    $vars = [];
    if (!file_exists($path)) return $vars;
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || strpos($trimmed, '#') === 0) continue;
        $pos = strpos($trimmed, '=');
        if ($pos === false) continue;
        $key = trim(substr($trimmed, 0, $pos));
        $val = trim(substr($trimmed, $pos + 1));
        $val = trim($val, "\"'");
        $vars[$key] = $val;
    }
    return $vars;
}

$env = loadEnvFile(dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env');
$stripeSecretKey = isset($env['STRIPE_SECRET_KEY']) ? $env['STRIPE_SECRET_KEY'] : (getenv('STRIPE_SECRET_KEY') ? getenv('STRIPE_SECRET_KEY') : '');

if (!$stripeSecretKey || strpos($stripeSecretKey, 'sk_') !== 0) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Stripe Secret Key not configured in .env file.']);
    exit;
}

// 2. Parse incoming cart payload
$raw = file_get_contents('php://input');
$payload = json_decode($raw, true);

if (!is_array($payload) || empty($payload['items']) || !is_array($payload['items'])) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Cart items are required to create a Stripe Checkout Session.']);
    exit;
}

$items = $payload['items'];
$shippingRM = isset($payload['shipping']) ? max(0, floatval($payload['shipping'])) : 0.0;
$discountRM = isset($payload['discount']) ? max(0, floatval($payload['discount'])) : 0.0;
$customerEmail = isset($payload['customerEmail']) ? trim((string)$payload['customerEmail']) : '';
$fpxBankCode = isset($payload['fpxBankCode']) ? preg_replace('/[^a-z0-9_]/', '', strtolower(trim((string)$payload['fpxBankCode']))) : 'maybank2u';
$fpxBankName = isset($payload['fpxBankName']) ? trim((string)$payload['fpxBankName']) : 'Maybank2u';

// Determine safe redirect base URL (e.g. http://localhost/ocevia/)
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'localhost';
$scriptName = isset($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : '/ocevia/api/create_stripe_session.php';
$dir = rtrim(dirname(dirname($scriptName)), '/\\');
$defaultBaseUrl = $scheme . '://' . $host . ($dir ? $dir . '/' : '/');
$baseUrl = !empty($payload['baseUrl']) ? rtrim((string)$payload['baseUrl'], '/') . '/' : $defaultBaseUrl;

// 3. Build Stripe line_items in MYR (sen) with minimum RM2.00 (200 sen) enforcement
$subtotalSen = 0;
$normalizedItems = [];
foreach ($items as $it) {
    $qty = max(1, intval(isset($it['qty']) ? $it['qty'] : 1));
    $unitSen = intval(round(floatval(isset($it['salePrice']) ? $it['salePrice'] : 0) * 100));
    if ($unitSen < 200) {
        $unitSen = 200; // Enforce Stripe MYR minimum RM2.00 (200 sen) per item
    }
    $name = trim((string)(isset($it['name']) ? $it['name'] : 'Ocevia Product'));
    $variant = trim((string)(isset($it['variantLabel']) ? $it['variantLabel'] : ''));
    if ($variant !== '') {
        $name .= ' (' . $variant . ')';
    }
    $subtotalSen += ($unitSen * $qty);
    $normalizedItems[] = [
        'name' => $name,
        'qty' => $qty,
        'unitSen' => $unitSen,
    ];
}

$shippingSen = intval(round($shippingRM * 100));
$discountSen = intval(round($discountRM * 100));
$grandTotalSen = max(200, $subtotalSen - $discountSen + $shippingSen);

// Build Stripe form-encoded payload (MYR currency with FPX & Card enabled + selected FPX bank metadata)
$postFields = [
    'mode' => 'payment',
    'allowed_payment_method_types[0]' => 'fpx',
    'allowed_payment_method_types[1]' => 'card',
    'metadata[fpx_bank_code]' => $fpxBankCode,
    'metadata[fpx_bank_name]' => $fpxBankName,
    'payment_intent_data[metadata][fpx_bank_code]' => $fpxBankCode,
    'payment_intent_data[metadata][fpx_bank_name]' => $fpxBankName,
    'success_url' => $baseUrl . '#/checkout?stripe_status=success&session_id={CHECKOUT_SESSION_ID}',
    'cancel_url' => $baseUrl . '#/checkout?stripe_status=failed&reason=cancelled',
];

if ($customerEmail !== '' && filter_var($customerEmail, FILTER_VALIDATE_EMAIL)) {
    $postFields['customer_email'] = $customerEmail;
}

if ($discountSen > 0) {
    // When voucher discount is applied, pass exact net total (>= 200 sen) so Stripe matches OCEVIA total to the exact sen
    $summaryNames = array_map(function ($it) {
        return $it['name'] . ' x' . $it['qty'];
    }, $normalizedItems);
    $desc = implode(', ', $summaryNames);
    if (strlen($desc) > 450) {
        $desc = substr($desc, 0, 447) . '...';
    }
    $postFields['line_items[0][price_data][currency]'] = 'myr';
    $postFields['line_items[0][price_data][unit_amount]'] = $grandTotalSen;
    $postFields['line_items[0][price_data][product_data][name]'] = 'OCEVIA Wellness Order (Voucher Applied)';
    $postFields['line_items[0][price_data][product_data][description]'] = $desc;
    $postFields['line_items[0][quantity]'] = 1;
} else {
    $idx = 0;
    foreach ($normalizedItems as $it) {
        $postFields["line_items[$idx][price_data][currency]"] = 'myr';
        $postFields["line_items[$idx][price_data][unit_amount]"] = $it['unitSen'];
        $postFields["line_items[$idx][price_data][product_data][name]"] = $it['name'];
        $postFields["line_items[$idx][quantity]"] = $it['qty'];
        $idx++;
    }
    if ($shippingSen > 0) {
        $postFields["line_items[$idx][price_data][currency]"] = 'myr';
        $postFields["line_items[$idx][price_data][unit_amount]"] = max(200, $shippingSen);
        $postFields["line_items[$idx][price_data][product_data][name]"] = 'Malaysia Express Shipping';
        $postFields["line_items[$idx][quantity]"] = 1;
    }
}

// 4. Call Stripe Checkout Sessions API via cURL
function callStripeApi($url, $secretKey, $postFields = null, $verifySsl = true) {
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERPWD => $secretKey . ':',
        CURLOPT_TIMEOUT => 25,
        CURLOPT_SSL_VERIFYPEER => $verifySsl,
        CURLOPT_SSL_VERIFYHOST => $verifySsl ? 2 : 0,
    ];
    if ($postFields !== null) {
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_POSTFIELDS] = http_build_query($postFields);
    }
    curl_setopt_array($ch, $opts);
    $body = curl_exec($ch);
    $errno = curl_errno($ch);
    $err = curl_error($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$httpCode, $body, $errno, $err];
}

list($httpCode, $body, $errno, $err) = callStripeApi(
    'https://api.stripe.com/v1/checkout/sessions',
    $stripeSecretKey,
    $postFields,
    true
);

// Fallback for local Windows XAMPP setups without a configured cacert.pem bundle
if ($errno === 60 || $errno === 77) {
    list($httpCode, $body, $errno, $err) = callStripeApi(
        'https://api.stripe.com/v1/checkout/sessions',
        $stripeSecretKey,
        $postFields,
        false
    );
}

if ($errno !== 0) {
    http_response_code(502);
    echo json_encode(['ok' => false, 'error' => 'Unable to reach Stripe API: ' . $err]);
    exit;
}

$stripeResp = json_decode($body, true);

if ($httpCode < 200 || $httpCode >= 300 || empty($stripeResp['url'])) {
    http_response_code($httpCode ? $httpCode : 400);
    $msg = (isset($stripeResp['error']['message']) ? $stripeResp['error']['message'] : 'Stripe Checkout Session creation failed.');
    echo json_encode(['ok' => false, 'error' => $msg, 'details' => $stripeResp]);
    exit;
}

echo json_encode([
    'ok' => true,
    'id' => $stripeResp['id'],
    'url' => $stripeResp['url'],
    'currency' => 'myr',
    'payment_method_types' => isset($stripeResp['payment_method_types']) ? $stripeResp['payment_method_types'] : ['fpx', 'card'],
    'amount_total' => isset($stripeResp['amount_total']) ? $stripeResp['amount_total'] : $grandTotalSen,
]);
