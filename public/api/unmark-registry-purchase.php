<?php
/**
 * Unmark a registry item as purchased from the admin gift manager.
 * Matches the existing admin-registry toggle behavior: clears the
 * purchaser name and message but preserves the thank-you and
 * received tracking fields in case the action was accidental.
 *
 * POST /api/unmark-registry-purchase
 * Headers: Content-Type: application/json, X-CSRF-Token (or JSON "csrf_token") + same-origin POST metadata
 * Body (JSON): { "item_id": 123 }
 */

require_once __DIR__ . '/../../private/config.php';
require_once __DIR__ . '/../../private/db.php';
require_once __DIR__ . '/../../private/admin_auth.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
$authed = adminAuth()->isAuthorized(\Wedding\AdminArea::Registry);
if (!$authed) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Admin authentication required']);
    exit;
}

$contentType = $_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '';
$mediaType = is_string($contentType)
    ? strtolower(trim(explode(';', $contentType, 2)[0]))
    : '';
if ($mediaType !== 'application/json') {
    http_response_code(415);
    echo json_encode(['success' => false, 'error' => 'Content-Type must be application/json']);
    exit;
}

$rawBody = file_get_contents('php://input');
$decoded = is_string($rawBody) ? json_decode($rawBody, true) : null;
$input = is_array($decoded) ? $decoded : [];

$submittedToken = array_key_exists('HTTP_X_CSRF_TOKEN', $_SERVER)
    ? (is_string($_SERVER['HTTP_X_CSRF_TOKEN']) ? $_SERVER['HTTP_X_CSRF_TOKEN'] : '')
    : (is_string($input['csrf_token'] ?? null) ? $input['csrf_token'] : '');
$rejection = adminVerifyRequest($submittedToken);
if ($rejection !== null) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => $rejection]);
    exit;
}

$itemId = (int) ($input['item_id'] ?? 0);
if ($itemId <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid item_id']);
    exit;
}

try {
    $pdo = getDbConnection();
    $stmt = $pdo->prepare("SELECT purchased FROM registry_items WHERE id = ?");
    $stmt->execute([$itemId]);
    $row = $stmt->fetch();
    if (!$row) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Item not found']);
        exit;
    }
    if (empty($row['purchased'])) {
        // Already unpurchased — succeed idempotently
        echo json_encode(['success' => true, 'item_id' => $itemId, 'purchased' => false]);
        exit;
    }
    $upd = $pdo->prepare("
        UPDATE registry_items
        SET purchased = 0,
            purchased_by = NULL,
            purchase_message = NULL
        WHERE id = ?
    ");
    $upd->execute([$itemId]);
    echo json_encode(['success' => true, 'item_id' => $itemId, 'purchased' => false]);
} catch (Exception $e) {
    error_log('unmark-registry-purchase error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Database error']);
}
