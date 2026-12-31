<?php
/**
 * Admin authentication for pages and API endpoints.
 *
 * The rules (which password unlocks which area) live in Wedding\AdminAuth;
 * this file wires it to $_SESSION, the .env passwords, and the HTTP request.
 */

use Wedding\AdminArea;
use Wedding\AdminAuth;
use Wedding\CsrfGuard;
use Wedding\RequestScheme;

require_once __DIR__ . '/admin_sample.php';

function adminStartSession(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    // BASE_URL also covers deployments that terminate TLS before PHP.
    $secure = RequestScheme::fromServer($_SERVER) === 'https'
        || (defined('BASE_URL') && is_string(BASE_URL) && str_starts_with(strtolower(BASE_URL), 'https://'));
    if (!session_start([
        'use_strict_mode' => true,
        'cookie_secure' => $secure,
        'cookie_httponly' => true,
        'cookie_samesite' => 'Lax',
    ])) {
        throw new RuntimeException('Could not start the admin session.');
    }
}

/** The request's AdminAuth, bound to $_SESSION (started on first use). */
function adminAuth(): AdminAuth
{
    static $auth = null;
    adminStartSession();
    if (!$auth instanceof AdminAuth) {
        $env = static fn (string $key): ?string => is_string($_ENV[$key] ?? null) ? $_ENV[$key] : null;
        $auth = new AdminAuth($_SESSION, [
            AdminArea::Admin->value            => $env('ADMIN_PASSWORD'),
            AdminArea::Registry->value         => $env('REGISTRY_ADMIN_PASSWORD'),
            AdminArea::RsvpCheck->value        => $env('RSVP_CHECK_PASSWORD'),
            AdminArea::RehearsalSeating->value => $env('REHEARSAL_SEATING_PASSWORD'),
        ]);
    }
    return $auth;
}

/** The request's CsrfGuard, bound to $_SESSION (started on first use). */
function adminCsrf(): CsrfGuard
{
    adminStartSession();
    $baseUrl = defined('BASE_URL') && is_string(BASE_URL) ? BASE_URL : null;
    return new CsrfGuard($_SESSION, $baseUrl);
}

/** Validate same-origin/same-site request metadata and session-bound CSRF token. */
function adminVerifyRequest(?string $submittedToken): ?string
{
    /** @var array<string,mixed> $server */
    $server = $_SERVER;
    return adminCsrf()->verifyRequest($server, $submittedToken);
}

/** Exit with a 403 page naming the rejection, if the request was rejected. */
function adminExitWithRejectionIfAny(?string $rejection, string $pageTitle, string $returnUrl, string $returnLabel): void
{
    if ($rejection === null) {
        return;
    }
    http_response_code(403);
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Forbidden - <?php echo htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8'); ?></title>
</head>
<body>
    <p><?php echo htmlspecialchars($rejection, ENT_QUOTES, 'UTF-8'); ?>. <a href="<?php echo htmlspecialchars($returnUrl, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($returnLabel, ENT_QUOTES, 'UTF-8'); ?></a>.</p>
</body>
</html>
<?php
    exit;
}

/**
 * The submitted CSRF token for a JSON request: the X-CSRF-Token header when
 * present (even when empty), otherwise the body's csrf_token.
 *
 * @param array<mixed> $input decoded JSON request body
 */
function adminSubmittedCsrfToken(array $input): string
{
    if (array_key_exists('HTTP_X_CSRF_TOKEN', $_SERVER)) {
        return is_string($_SERVER['HTTP_X_CSRF_TOKEN']) ? $_SERVER['HTTP_X_CSRF_TOKEN'] : '';
    }
    return is_string($input['csrf_token'] ?? null) ? $input['csrf_token'] : '';
}

/** The submitted CSRF token for a form request: the body's csrf_token field. */
function adminSubmittedFormCsrfToken(): string
{
    return is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '';
}

/** The rejection reason when the request media type is not application/json, or null. */
function adminJsonContentTypeRejection(): ?string
{
    $contentType = $_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '';
    $mediaType = is_string($contentType)
        ? strtolower(trim(explode(';', $contentType, 2)[0]))
        : '';
    return $mediaType === 'application/json' ? null : 'Content-Type must be application/json';
}

/**
 * Read and verify an authenticated JSON POST or exit with a JSON error.
 * A named read-only action keeps its existing body handling without request verification.
 *
 * @return array<mixed> the decoded request body, or an empty array if it did not decode to an array
 */
function adminReadVerifiedJsonPostOrExit(
    AdminArea $area,
    string $authenticationError = 'Admin authentication required.',
    ?string $readOnlyAction = null,
): array {
    header('Content-Type: application/json');

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: POST');
        http_response_code(405);
        echo json_encode(['error' => 'Method not allowed']);
        exit;
    }

    if (!adminAuth()->isAuthorized($area)) {
        http_response_code(401);
        echo json_encode(['error' => $authenticationError]);
        exit;
    }

    $contentTypeRejection = adminJsonContentTypeRejection();
    $input = [];
    if ($contentTypeRejection === null || $readOnlyAction !== null) {
        $rawBody = file_get_contents('php://input');
        $decoded = is_string($rawBody) ? json_decode($rawBody, true) : null;
        $input = is_array($decoded) ? $decoded : [];
    }

    if ($readOnlyAction !== null && ($input['action'] ?? null) === $readOnlyAction) {
        return $input;
    }

    if ($contentTypeRejection !== null) {
        http_response_code(415);
        echo json_encode(['error' => $contentTypeRejection]);
        exit;
    }

    $rejection = adminVerifyRequest(adminSubmittedCsrfToken($input));
    if ($rejection !== null) {
        http_response_code(403);
        echo json_encode(['error' => $rejection]);
        exit;
    }

    return $input;
}

/**
 * Gate an admin page to one area. Call it before any output.
 *
 * Handles the page's login form (any POST carrying a `password` field while
 * locked) and `?logout` (clears the session, redirects to $logoutRedirect).
 * Sample mode (?sample=1) is always authenticated and never logs in or out.
 *
 * @return array{authenticated:bool,error:string}
 */
function adminPageAuth(AdminArea $area, string $logoutRedirect): array
{
    if (isAdminSampleMode()) {
        return ['authenticated' => true, 'error' => ''];
    }

    $auth = adminAuth();

    if (isset($_GET['logout'])) {
        $auth->logout();
        session_destroy();
        header('Location: ' . $logoutRedirect);
        exit;
    }

    $error = '';
    $password = $_POST['password'] ?? null;
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && is_string($password) && !$auth->isAuthorized($area)) {
        if (!$auth->login($area, trim($password))) {
            $error = 'Incorrect password. Please try again.';
        } elseif (!session_regenerate_id(true)) {
            // Discard the new grant if PHP cannot move it to a fresh session.
            session_abort();
            throw new RuntimeException('Could not renew the admin session.');
        }
    }

    return ['authenticated' => $auth->isAuthorized($area), 'error' => $error];
}
