<?php
// OCEVIA Local XAMPP Admin Sync & Real File Storage API (PHP 5.6 / 7 / 8 compatible)
// Persists uploaded images into assets/images/uploads/, catalog into assets/data/catalog.json,
// and orders into assets/data/orders.json so Localhost and GitHub Pages stay 100% synced.
header('Content-Type: application/json; charset=utf-8');

$baseDir = dirname(__DIR__);
$uploadDir = $baseDir . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'images' . DIRECTORY_SEPARATOR . 'uploads';
$dataDir = $baseDir . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'data';
$catalogFile = $dataDir . DIRECTORY_SEPARATOR . 'catalog.json';
$ordersFile = $dataDir . DIRECTORY_SEPARATOR . 'orders.json';

if (!is_dir($uploadDir)) {
    @mkdir($uploadDir, 0775, true);
}
if (!is_dir($dataDir)) {
    @mkdir($dataDir, 0775, true);
}

// Helper: automatically extract any data:image/...;base64,... string into a real file in assets/images/uploads/
function extractBase64Image($val, $prefix, $uploadDir) {
    if (!is_string($val) || strpos($val, 'data:image/') !== 0) {
        return $val;
    }
    if (!preg_match('/^data:image\/(png|jpeg|jpg|webp);base64,(.+)$/i', $val, $m)) {
        return $val;
    }
    $ext = strtolower($m[1]) === 'jpeg' ? 'jpg' : strtolower($m[1]);
    $bin = base64_decode($m[2]);
    if ($bin === false || strlen($bin) < 64) {
        return $val;
    }
    $hash = substr(md5($bin), 0, 10);
    $safePrefix = preg_replace('/[^a-zA-Z0-9_-]/', '_', $prefix);
    $fileName = $safePrefix . '_' . $hash . '.' . $ext;
    $dest = $uploadDir . DIRECTORY_SEPARATOR . $fileName;
    if (!file_exists($dest)) {
        @file_put_contents($dest, $bin);
    }
    if (file_exists($dest)) {
        return 'assets/images/uploads/' . $fileName;
    }
    return $val;
}

$method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';

if ($method === 'GET') {
    $products = null;
    if (file_exists($catalogFile)) {
        $decoded = json_decode(file_get_contents($catalogFile), true);
        if (is_array($decoded)) {
            $products = $decoded;
        }
    }
    $orders = null;
    if (file_exists($ordersFile)) {
        $decodedOrd = json_decode(file_get_contents($ordersFile), true);
        if (is_array($decodedOrd)) {
            $orders = $decodedOrd;
        }
    }
    echo json_encode(array('ok' => true, 'products' => $products, 'orders' => $orders));
    exit;
}

if ($method !== 'POST') {
    http_response_code(405);
    echo json_encode(array('ok' => false, 'error' => 'Method not allowed'));
    exit;
}

$action = '';
if (isset($_POST['action'])) {
    $action = $_POST['action'];
} elseif (isset($_GET['action'])) {
    $action = $_GET['action'];
}

// 1. Multipart File Upload (Single or Bulk Multiple Files)
if ($action === 'upload_images' && !empty($_FILES['files'])) {
    $savedFiles = array();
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
        if (!in_array($ext, array('jpg', 'jpeg', 'png', 'webp'), true)) {
            continue;
        }
        $baseName = preg_replace('/[^a-zA-Z0-9._-]/', '_', pathinfo($origName, PATHINFO_FILENAME));
        $safeFileName = $baseName . '_' . substr(md5($origName . microtime(true)), 0, 6) . '.' . $ext;
        $destPath = $uploadDir . DIRECTORY_SEPARATOR . $safeFileName;

        if (move_uploaded_file($tmpName, $destPath)) {
            $savedFiles[] = array(
                'originalName' => $origName,
                'path' => 'assets/images/uploads/' . $safeFileName,
            );
        }
    }

    echo json_encode(array('ok' => true, 'files' => $savedFiles));
    exit;
}

// 2. JSON Body Actions (Save Catalog JSON, Save Orders JSON, or Save Both)
$inputRaw = file_get_contents('php://input');
$payload = json_decode($inputRaw, true);

if (!is_array($payload)) {
    http_response_code(400);
    echo json_encode(array('ok' => false, 'error' => 'Invalid JSON payload'));
    exit;
}

$jsonAction = isset($payload['action']) ? $payload['action'] : '';
$jsonFlags = 0;
if (defined('JSON_PRETTY_PRINT')) $jsonFlags |= JSON_PRETTY_PRINT;
if (defined('JSON_UNESCAPED_SLASHES')) $jsonFlags |= JSON_UNESCAPED_SLASHES;
if (defined('JSON_UNESCAPED_UNICODE')) $jsonFlags |= JSON_UNESCAPED_UNICODE;

$savedCatalogCount = null;
$extractedCount = 0;
$cleanedProducts = null;

if (($jsonAction === 'save_catalog' || $jsonAction === 'save_all') && isset($payload['products']) && is_array($payload['products'])) {
    $cleanedProducts = array();
    foreach ($payload['products'] as $prod) {
        if (!is_array($prod)) continue;
        $pid = isset($prod['id']) ? $prod['id'] : 'prod';
        foreach (array('image', 'hoverImage', 'frontLabelImage', 'backLabelImage') as $field) {
            if (!empty($prod[$field]) && is_string($prod[$field]) && strpos($prod[$field], 'data:image/') === 0) {
                $newPath = extractBase64Image($prod[$field], $pid . '_' . $field, $uploadDir);
                if ($newPath !== $prod[$field]) {
                    $prod[$field] = $newPath;
                    $extractedCount++;
                }
            }
        }
        if (!empty($prod['variants']) && is_array($prod['variants'])) {
            foreach ($prod['variants'] as $vIdx => $v) {
                if (!empty($v['image']) && is_string($v['image']) && strpos($v['image'], 'data:image/') === 0) {
                    $newPath = extractBase64Image($v['image'], $pid . '_v' . $vIdx, $uploadDir);
                    if ($newPath !== $v['image']) {
                        $prod['variants'][$vIdx]['image'] = $newPath;
                        $extractedCount++;
                    }
                }
            }
        }
        $cleanedProducts[] = $prod;
    }

    $written = file_put_contents($catalogFile, json_encode($cleanedProducts, $jsonFlags));
    if ($written === false) {
        http_response_code(500);
        echo json_encode(array('ok' => false, 'error' => 'Unable to write catalog.json'));
        exit;
    }
    $savedCatalogCount = count($cleanedProducts);

    if ($jsonAction === 'save_catalog') {
        echo json_encode(array(
            'ok' => true,
            'savedCount' => $savedCatalogCount,
            'extractedImages' => $extractedCount,
            'products' => $cleanedProducts,
            'file' => 'assets/data/catalog.json',
        ));
        exit;
    }
}

if (($jsonAction === 'save_orders' || $jsonAction === 'save_all') && isset($payload['orders']) && is_array($payload['orders'])) {
    $writtenOrd = file_put_contents($ordersFile, json_encode($payload['orders'], $jsonFlags));
    if ($writtenOrd === false) {
        http_response_code(500);
        echo json_encode(array('ok' => false, 'error' => 'Unable to write orders.json'));
        exit;
    }

    echo json_encode(array(
        'ok' => true,
        'savedCount' => $savedCatalogCount,
        'extractedImages' => $extractedCount,
        'savedOrders' => count($payload['orders']),
        'file' => 'assets/data/orders.json',
    ));
    exit;
}

http_response_code(400);
echo json_encode(array('ok' => false, 'error' => 'Invalid request'));
