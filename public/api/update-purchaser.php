<?php
/**
 * Update the purchased_by name on a registry item that is already marked
 * purchased. Used by the admin Recent Purchases inline edit.
 *
 * POST /api/update-purchaser
 * Headers: Content-Type: application/json, X-CSRF-Token (or JSON "csrf_token") + same-origin POST metadata
 * Body (JSON): { "item_id": 1, "purchaser_name": "Aunt Sue" }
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

$contentTypeRejection = adminJsonContentTypeRejection();
if ($contentTypeRejection !== null) {
    http_response_code(415);
    echo json_encode(['success' => false, 'error' => $contentTypeRejection]);
    exit;
}

$rawBody = file_get_contents('php://input');
$decoded = is_string($rawBody) ? json_decode($rawBody, true) : null;
$input = is_array($decoded) ? $decoded : [];

$rejection = adminVerifyRequest(adminSubmittedCsrfToken($input));
if ($rejection !== null) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => $rejection]);
    exit;
}

$itemId = (int) ($input['item_id'] ?? 0);
$purchaserName = (string) ($input['purchaser_name'] ?? '');

if ($itemId <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Item ID is required']);
    exit;
}

try {
    $purchases = new \Wedding\AdminRegistryPurchases(getDbConnection());
    $name = $purchases->editPurchaser($itemId, $purchaserName);
    echo json_encode(['success' => true, 'purchased_by' => $name]);
} catch (OutOfBoundsException $e) {
    http_response_code(404);
    echo json_encode(['success' => false, 'error' => 'Item not found']);
} catch (DomainException $e) {
    http_response_code(409);
    echo json_encode(['success' => false, 'error' => 'Item is not currently marked as purchased']);
} catch (Exception $e) {
    error_log('update-purchaser error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Database error']);
}
