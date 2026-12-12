<?php
// OCEVIA Local XAMPP Admin Sync & Real Image Folder Storage API
// Saves uploaded images directly into assets/images/uploads/ and persists catalog JSON into assets/data/catalog.json
header('Content-Type: application/json; charset=utf-8');

$baseDir = dirname(__DIR__);
$uploadDir = $baseDir . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'images' . DIRECTORY_SEPARATOR . 'uploads';
$dataDir = $baseDir . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'data';
$catalogFile = $dataDir . DIRECTORY_SEPARATOR . 'catalog.json';

if (!is_dir($uploadDir)) {
    @mkdir($uploadDir, 0775, true);
}
if (!is_dir($dataDir)) {
    @mkdir($dataDir, 0775, true);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {
    if (file_exists($catalogFile)) {
        $raw = file_get_contents($catalogFile);
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            echo json_encode(['ok' => true, 'products' => $decoded]);
            exit;
        }
    }
    echo json_encode(['ok' => true, 'products' => null]);
    exit;
}

if ($method !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

$action = $_POST['action'] ?? $_GET['action'] ?? '';

// 1. Multipart File Upload (Single or Bulk Multiple Files)
if ($action === 'upload_images' && !empty($_FILES['files'])) {
    $savedFiles = [];
    $files = $_FILES['files'];
    $isMulti = is_array($files['name']);
    $count = $isMulti ? count($files['name']) : 1;

    for ($i = 0; $i < $count; $i++) {
        $origName = $isMulti ? $files['name'][$i] : $files['name'];
        $tmpName = $isMulti ? $files['tmp_name'][$i] : $files['tmp_name'];
        $err = $isMulti ? $files['error'][$i] : $files['error'];

        if ($err !== UPLOAD_ERR_OK || !is_uploaded_file($tmpName)) {
            continue;
        }
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            continue;
        }
        $baseName = preg_replace('/[^a-zA-Z0-9._-]/', '_', pathinfo($origName, PATHINFO_FILENAME));
        $safeFileName = $baseName . '_' . substr(md5($origName . microtime(true)), 0, 6) . '.' . $ext;
        $destPath = $uploadDir . DIRECTORY_SEPARATOR . $safeFileName;

        if (move_uploaded_file($tmpName, $destPath)) {
            $savedFiles[] = [
                'originalName' => $origName,
                'path' => 'assets/images/uploads/' . $safeFileName,
            ];
        }
    }

    echo json_encode(['ok' => true, 'files' => $savedFiles]);
    exit;
}

// 2. JSON Body Actions (Save Catalog JSON or Base64 Image)
$inputRaw = file_get_contents('php://input');
$payload = json_decode($inputRaw, true);

if (is_array($payload) && ($payload['action'] ?? '') === 'save_catalog' && isset($payload['products']) && is_array($payload['products'])) {
    $written = file_put_contents(
        $catalogFile,
        json_encode($payload['products'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
    );
    if ($written !== false) {
        echo json_encode(['ok' => true, 'savedCount' => count($payload['products']), 'file' => 'assets/data/catalog.json']);
        exit;
    }
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Unable to write catalog.json']);
    exit;
}

http_response_code(400);
echo json_encode(['ok' => false, 'error' => 'Invalid request']);
