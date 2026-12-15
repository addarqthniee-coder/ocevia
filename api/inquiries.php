<?php
// OCEVIA Wholesale & Customer Inquiries Storage API (XAMPP Local Persistence)
// Persists submitted inquiries into assets/data/inquiries.json
header('Content-Type: application/json; charset=utf-8');

$baseDir = dirname(__DIR__);
$dataDir = $baseDir . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'data';
$inquiriesFile = $dataDir . DIRECTORY_SEPARATOR . 'inquiries.json';

if (!is_dir($dataDir)) {
    @mkdir($dataDir, 0775, true);
}

$method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';

if ($method === 'GET') {
    if (file_exists($inquiriesFile)) {
        $raw = file_get_contents($inquiriesFile);
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            echo json_encode(['ok' => true, 'inquiries' => $decoded]);
            exit;
        }
    }
    echo json_encode(['ok' => true, 'inquiries' => []]);
    exit;
}

if ($method !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

$inputRaw = file_get_contents('php://input');
$payload = json_decode($inputRaw, true);
$action = (is_array($payload) && isset($payload['action'])) ? $payload['action'] : '';

if ($action === 'save_inquiries' && isset($payload['inquiries']) && is_array($payload['inquiries'])) {
    $written = file_put_contents(
        $inquiriesFile,
        json_encode($payload['inquiries'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
    );
    if ($written !== false) {
        echo json_encode([
            'ok' => true,
            'savedCount' => count($payload['inquiries']),
            'file' => 'assets/data/inquiries.json',
        ]);
        exit;
    }
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Unable to write inquiries.json']);
    exit;
}

http_response_code(400);
echo json_encode(['ok' => false, 'error' => 'Invalid request']);
