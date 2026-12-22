<?php
require_once __DIR__ . '/../private/config.php';
require_once __DIR__ . '/../private/db.php';
require_once __DIR__ . '/../private/admin_auth.php';
require_once __DIR__ . '/../private/admin_sample.php';

session_start();

$error = '';
$success = '';
$sampleMode = isAdminSampleMode();
['authenticated' => $authenticated, 'error' => $error] = adminPageAuth(\Wedding\AdminArea::Registry, '/admin-registry');

/** Reject an unverified Registry manager submission with a 403 page, if rejected. */
function exitWithRegistryRejectionIfAny(?string $rejection): void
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
    <title>Forbidden - Manage Registry</title>
</head>
<body>
    <p><?php echo htmlspecialchars($rejection, ENT_QUOTES, 'UTF-8'); ?>. <a href="/admin-registry">Return to Registry Manager</a>.</p>
</body>
</html>
<?php
    exit;
}

// Verify the ten POST handlers below before any other handler in this page
// acquires the database, so an unverified submission (including a combined
// request such as a forged POST to ?move_up=1&id=2) changes nothing and
// never reaches the DB. Each handler also verifies at its own top.
if (!$sampleMode && $authenticated && $_SERVER['REQUEST_METHOD'] === 'POST'
    && (isset($_POST['title']) || isset($_POST['admin_mark_purchased'])
        || isset($_POST['bulk_mark_available']) || isset($_POST['bulk_reorder'])
        || isset($_POST['delete']) || isset($_POST['toggle_purchased'])
        || isset($_POST['toggle_most_wanted']) || isset($_POST['toggle_low_alert'])
        || isset($_POST['move_up']) || isset($_POST['move_down']))) {
    exitWithRegistryRejectionIfAny(adminVerifyRequest(adminSubmittedFormCsrfToken()));
}

// Handle adding new item or updating existing item
if (!$sampleMode && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['title'])) {
    if (!$authenticated) {
        // Session expired - show error message
        $error = 'Your session has expired. Please log in again. Your form data has been saved and will be restored after you log in.';
    } else {
        exitWithRegistryRejectionIfAny(adminVerifyRequest(adminSubmittedFormCsrfToken()));
        try {
            $pdo = getDbConnection();
            $itemId = $_POST['item_id'] ?? null;
            
            if ($itemId) {
                // Update existing item
                $price = !empty($_POST['price']) ? $_POST['price'] : null;
                $published = isset($_POST['published']) && $_POST['published'] === '1' ? 1 : 0;
                $mostWanted = isset($_POST['most_wanted']) && $_POST['most_wanted'] === '1' ? 1 : 0;
                $stmt = $pdo->prepare("
                    UPDATE registry_items
                    SET title = ?, description = ?, url = ?, image_url = ?, price = ?, published = ?, most_wanted = ?
                    WHERE id = ?
                ");
                $stmt->execute([
                    trim($_POST['title'] ?? ''),
                    trim($_POST['description'] ?? ''),
                    trim($_POST['url'] ?? ''),
                    trim($_POST['image_url'] ?? ''),
                    $price,
                    $published,
                    $mostWanted,
                    $itemId
                ]);
                // Redirect to clear edit parameter and show success
                header('Location: /admin-registry?updated=1');
                exit;
            } else {
                // Insert new item - default to published (1)
                $price = !empty($_POST['price']) ? $_POST['price'] : null;
                $published = isset($_POST['published']) && $_POST['published'] === '1' ? 1 : 1; // Default to published
                $mostWanted = isset($_POST['most_wanted']) && $_POST['most_wanted'] === '1' ? 1 : 0;
                $maxOrder = (int) $pdo->query("SELECT COALESCE(MAX(sort_order), 0) + 1 FROM registry_items")->fetchColumn();
                $stmt = $pdo->prepare("
                    INSERT INTO registry_items (title, description, url, image_url, price, published, most_wanted, sort_order)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([
                    trim($_POST['title'] ?? ''),
                    trim($_POST['description'] ?? ''),
                    trim($_POST['url'] ?? ''),
                    trim($_POST['image_url'] ?? ''),
                    $price,
                    $published,
                    $mostWanted,
                    $maxOrder
                ]);
                $success = 'Registry item added successfully!';
            }
        } catch (Exception $e) {
            $error = 'Error saving item: ' . htmlspecialchars($e->getMessage());
        }
    }
}

// Fetch item for editing
$editItem = null;
if ($sampleMode && isset($_GET['edit'])) {
    foreach (getSampleRegistryItems() as $sampleItem) {
        if ((int) $sampleItem['id'] === (int) $_GET['edit']) {
            $editItem = $sampleItem;
            break;
        }
    }
} elseif ($authenticated && isset($_GET['edit'])) {
    try {
        $pdo = getDbConnection();
        $stmt = $pdo->prepare("
            SELECT id, title, description, url, image_url, price, published, most_wanted
            FROM registry_items
            WHERE id = ?
        ");
        $stmt->execute([$_GET['edit']]);
        $editItem = $stmt->fetch();
    } catch (Exception $e) {
        $error = 'Error loading item: ' . htmlspecialchars($e->getMessage());
    }
}

// Handle deleting item
if (!$sampleMode && $authenticated && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete'])) {
    exitWithRegistryRejectionIfAny(adminVerifyRequest(adminSubmittedFormCsrfToken()));
    try {
        $pdo = getDbConnection();
        $stmt = $pdo->prepare("DELETE FROM registry_items WHERE id = ?");
        $stmt->execute([(int) $_POST['delete']]);
        $success = 'Registry item deleted successfully!';
    } catch (Exception $e) {
        $error = 'Error deleting item: ' . htmlspecialchars($e->getMessage());
    }
}

// Handle admin marking an item as purchased with a name / optional message.
// This is the admin-side counterpart to /api/mark-purchased.php on the
// public registry. No Turnstile check — the request is already gated by
// the admin session.
if (!$sampleMode && $authenticated && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['admin_mark_purchased'])) {
    exitWithRegistryRejectionIfAny(adminVerifyRequest(adminSubmittedFormCsrfToken()));
    try {
        $pdo = getDbConnection();
        $markId = (int) ($_POST['item_id'] ?? 0);
        $purchaserName = trim((string) ($_POST['purchaser_name'] ?? ''));
        $purchaserMessage = trim((string) ($_POST['purchase_message'] ?? ''));
        if (mb_strlen($purchaserMessage) > 2000) {
            $purchaserMessage = mb_substr($purchaserMessage, 0, 2000);
        }
        if ($markId > 0) {
            $stmt = $pdo->prepare("
                UPDATE registry_items
                SET purchased = 1,
                    purchased_by = ?,
                    purchase_message = ?
                WHERE id = ?
            ");
            $stmt->execute([
                $purchaserName !== '' ? $purchaserName : null,
                $purchaserMessage !== '' ? $purchaserMessage : null,
                $markId,
            ]);
            header('Location: /admin-registry?marked=' . $markId);
            exit;
        }
    } catch (Exception $e) {
        $error = 'Error marking item as purchased: ' . htmlspecialchars($e->getMessage());
    }
}

// Handle toggling purchased status
if (!$sampleMode && $authenticated && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_purchased'])) {
    exitWithRegistryRejectionIfAny(adminVerifyRequest(adminSubmittedFormCsrfToken()));
    $togglePurchasedId = (int) $_POST['toggle_purchased'];
    try {
        $pdo = getDbConnection();
        // First get current status
        $stmt = $pdo->prepare("SELECT purchased FROM registry_items WHERE id = ?");
        $stmt->execute([$togglePurchasedId]);
        $item = $stmt->fetch();
        
        if ($item) {
            $newPurchasedStatus = !$item['purchased'];
            // Update with proper purchased_by handling - clear it when toggling
            $stmt = $pdo->prepare("
                UPDATE registry_items
                SET purchased = ?,
                    purchased_by = NULL,
                    purchase_message = NULL
                WHERE id = ?
            ");
            $stmt->execute([
                $newPurchasedStatus ? 1 : 0,
                $togglePurchasedId
            ]);
            $success = 'Item status updated!';
        }
    } catch (Exception $e) {
        $error = 'Error updating item: ' . htmlspecialchars($e->getMessage());
    }
}

// Handle toggling most wanted status
if (!$sampleMode && $authenticated && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_most_wanted'])) {
    exitWithRegistryRejectionIfAny(adminVerifyRequest(adminSubmittedFormCsrfToken()));
    $toggleMostWantedId = (int) $_POST['toggle_most_wanted'];
    try {
        $pdo = getDbConnection();
        $stmt = $pdo->prepare("SELECT most_wanted FROM registry_items WHERE id = ?");
        $stmt->execute([$toggleMostWantedId]);
        $item = $stmt->fetch();

        if ($item) {
            $newStatus = !$item['most_wanted'];
            $stmt = $pdo->prepare("UPDATE registry_items SET most_wanted = ? WHERE id = ?");
            $stmt->execute([$newStatus ? 1 : 0, $toggleMostWantedId]);
            $success = 'Most wanted status updated!';
        }
    } catch (Exception $e) {
        $error = 'Error updating item: ' . htmlspecialchars($e->getMessage());
    }
}

// Handle toggling the low-availability email alert. After the wedding the
// registry is intentionally allowed to deplete, and the daily cron alert
// becomes noise — admins flip this off here.
if (!$sampleMode && $authenticated && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_low_alert'])) {
    exitWithRegistryRejectionIfAny(adminVerifyRequest(adminSubmittedFormCsrfToken()));
    try {
        $pdo = getDbConnection();
        $stmt = $pdo->prepare("SELECT setting_value FROM site_settings WHERE setting_key = 'registry_low_alert_enabled'");
        $stmt->execute();
        $row = $stmt->fetch();
        $current = $row ? $row['setting_value'] : '1';
        $newValue = $current === '1' ? '0' : '1';
        $pdo->prepare("INSERT INTO site_settings (setting_key, setting_value) VALUES ('registry_low_alert_enabled', ?) ON DUPLICATE KEY UPDATE setting_value = ?")->execute([$newValue, $newValue]);
        $success = $newValue === '1'
            ? 'Low-availability email alert is back on.'
            : 'Low-availability email alert is off. The cron will skip sending until you turn it back on.';
    } catch (Exception $e) {
        $error = 'Error updating alert setting: ' . htmlspecialchars($e->getMessage());
    }
}

// Handle move order (move up / move down)
if (!$sampleMode && $authenticated && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['move_up']) && is_numeric($_POST['move_up'])) {
    exitWithRegistryRejectionIfAny(adminVerifyRequest(adminSubmittedFormCsrfToken()));
    $moveId = (int) $_POST['move_up'];
    try {
        $pdo = getDbConnection();
        $stmt = $pdo->prepare("SELECT id, sort_order FROM registry_items WHERE id = ?");
        $stmt->execute([$moveId]);
        $current = $stmt->fetch();
        if ($current) {
            $stmt = $pdo->prepare("
                SELECT id, sort_order FROM registry_items
                WHERE sort_order < ? OR (sort_order = ? AND id < ?)
                ORDER BY sort_order DESC, id DESC LIMIT 1
            ");
            $stmt->execute([$current['sort_order'], $current['sort_order'], $moveId]);
            $prev = $stmt->fetch();
            if ($prev) {
                $pdo->prepare("UPDATE registry_items SET sort_order = ? WHERE id = ?")->execute([$prev['sort_order'], $moveId]);
                $pdo->prepare("UPDATE registry_items SET sort_order = ? WHERE id = ?")->execute([$current['sort_order'], $prev['id']]);
            }
        }
        header('Location: /admin-registry?reordered=1');
        exit;
    } catch (Exception $e) {
        $error = 'Error reordering: ' . htmlspecialchars($e->getMessage());
    }
}
if (!$sampleMode && $authenticated && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['move_down']) && is_numeric($_POST['move_down'])) {
    exitWithRegistryRejectionIfAny(adminVerifyRequest(adminSubmittedFormCsrfToken()));
    $moveId = (int) $_POST['move_down'];
    try {
        $pdo = getDbConnection();
        $stmt = $pdo->prepare("SELECT id, sort_order FROM registry_items WHERE id = ?");
        $stmt->execute([$moveId]);
        $current = $stmt->fetch();
        if ($current) {
            $stmt = $pdo->prepare("
                SELECT id, sort_order FROM registry_items
                WHERE sort_order > ? OR (sort_order = ? AND id > ?)
                ORDER BY sort_order ASC, id ASC LIMIT 1
            ");
            $stmt->execute([$current['sort_order'], $current['sort_order'], $moveId]);
            $next = $stmt->fetch();
            if ($next) {
                $pdo->prepare("UPDATE registry_items SET sort_order = ? WHERE id = ?")->execute([$next['sort_order'], $moveId]);
                $pdo->prepare("UPDATE registry_items SET sort_order = ? WHERE id = ?")->execute([$current['sort_order'], $next['id']]);
            }
        }
        header('Location: /admin-registry?reordered=1');
        exit;
    } catch (Exception $e) {
        $error = 'Error reordering: ' . htmlspecialchars($e->getMessage());
    }
}

// Handle bulk mark-as-available (used by the Recent Purchases section to clear
// suspected spam/bot purchases in one click)
if (!$sampleMode && $authenticated && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['bulk_mark_available'])) {
    exitWithRegistryRejectionIfAny(adminVerifyRequest(adminSubmittedFormCsrfToken()));
    try {
        $pdo = getDbConnection();
        $ids = $_POST['unmark_ids'] ?? [];
        if (!is_array($ids)) {
            $ids = [];
        }
        $ids = array_values(array_filter(array_map('intval', $ids), function ($id) {
            return $id > 0;
        }));
        if (!empty($ids)) {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $pdo->prepare("UPDATE registry_items SET purchased = 0, purchased_by = NULL, purchase_message = NULL WHERE id IN ($placeholders)");
            $stmt->execute($ids);
            header('Location: /admin-registry?unmarked=' . count($ids) . '#recent-purchases');
            exit;
        }
        header('Location: /admin-registry#recent-purchases');
        exit;
    } catch (Exception $e) {
        $error = 'Error marking items as available: ' . htmlspecialchars($e->getMessage());
    }
}

// Handle bulk reorder
if (!$sampleMode && $authenticated && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['bulk_reorder']) && isset($_POST['positions'])) {
    exitWithRegistryRejectionIfAny(adminVerifyRequest(adminSubmittedFormCsrfToken()));
    try {
        $pdo = getDbConnection();
        $positions = $_POST['positions']; // array of id => new position number
        
        // Collect and validate: id => desired position (1-based)
        $desired = [];
        foreach ($positions as $id => $pos) {
            $id = (int) $id;
            $pos = (int) $pos;
            if ($id > 0 && $pos > 0) {
                $desired[$id] = $pos;
            }
        }
        
        if (!empty($desired)) {
            // Sort by desired position, then by id when positions tie (so duplicate positions are deterministic)
            $pairs = [];
            foreach ($desired as $id => $pos) {
                $pairs[] = [$pos, $id];
            }
            usort($pairs, function ($a, $b) {
                if ($a[0] !== $b[0]) return $a[0] - $b[0];
                return $a[1] - $b[1];
            });
            $stmt = $pdo->prepare("UPDATE registry_items SET sort_order = ? WHERE id = ?");
            foreach ($pairs as $i => $pair) {
                $stmt->execute([$i + 1, $pair[1]]);
            }
        }
        
        header('Location: /admin-registry?reordered=1');
        exit;
    } catch (Exception $e) {
        $error = 'Error reordering: ' . htmlspecialchars($e->getMessage());
    }
}

// Fetch registry items if authenticated
$items = [];
$lowAlertEnabled = true;
if ($sampleMode) {
    $items = getSampleRegistryItems();
} elseif ($authenticated) {
    try {
        $pdo = getDbConnection();
        $stmt = $pdo->query("
            SELECT id, title, description, url, image_url, price, purchased, purchased_by, purchase_message, created_at, updated_at, published, sort_order, most_wanted
            FROM registry_items
            ORDER BY sort_order ASC, id ASC
        ");
        $items = $stmt->fetchAll();

        $stmt = $pdo->prepare("SELECT setting_value FROM site_settings WHERE setting_key = 'registry_low_alert_enabled'");
        $stmt->execute();
        $row = $stmt->fetch();
        $lowAlertEnabled = $row ? $row['setting_value'] === '1' : true;
    } catch (Exception $e) {
        $error = 'Error loading items: ' . htmlspecialchars($e->getMessage());
    }
}

$csrfToken = ($authenticated && !$sampleMode) ? adminCsrf()->token() : '';
// Hidden POST form for one item action, mirrored on the Gift Manager
// toggle forms. The submit button lives inside the bulk or reorder
// form and points here with its form attribute, because forms cannot nest.
$renderItemActionForm = static function (string $formId, string $action, string $field, int $itemId) use ($csrfToken): void {
    ?>
    <form method="POST" action="<?php echo htmlspecialchars($action); ?>" id="<?php echo htmlspecialchars($formId); ?>">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
        <input type="hidden" name="<?php echo htmlspecialchars($field); ?>" value="<?php echo $itemId; ?>">
    </form>
    <?php
};
$page_title = "Manage Registry - " . content('couple_names', 'Our Wedding');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($page_title); ?></title>
    <link rel="icon" type="image/x-icon" href="/favicon.ico">
    <?php include __DIR__ . '/includes/theme_init.php'; ?>
    <?php renderAdminSampleModeAssets(); ?>
    <link rel="stylesheet" href="/css/style.css?v=<?php 
        $cssPath = __DIR__ . '/../css/style.css';
        echo file_exists($cssPath) ? filemtime($cssPath) : time(); 
    ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Cinzel:wght@400&family=Beloved+Script&family=Crimson+Text:ital,wght@0,400;1,400&display=swap" rel="stylesheet">
    <style>
        .admin-container {
            max-width: 1200px;
            margin: 2rem auto;
            padding: 2rem;
        }
        .back-to-site {
            text-align: center;
            margin-bottom: 2rem;
        }
        .back-to-site a {
            color: var(--color-green);
            text-decoration: none;
            font-size: 1.1rem;
            transition: color 0.3s;
        }
        .back-to-site a:hover {
            color: var(--color-gold);
            text-decoration: underline;
        }
        .logout-link {
            text-align: right;
            margin-bottom: 1rem;
        }
        .logout-link a {
            color: var(--color-dark);
            text-decoration: none;
        }
        .logout-link a:hover {
            color: var(--color-green);
        }
        .add-item-form {
            background-color: var(--color-surface);
            padding: 2rem;
            border-radius: 8px;
            box-shadow: 0 2px 10px var(--color-shadow);
            margin-bottom: 2rem;
        }
        .add-item-form-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            width: 100%;
            padding: 0;
            margin: 0;
            border: none;
            background: none;
            cursor: pointer;
            font: inherit;
            text-align: left;
        }
        .add-item-form-header h2 {
            color: var(--color-green);
            margin: 0;
            font-size: 1.5rem;
        }
        .add-item-form-toggle-icon {
            display: inline-block;
            width: 1.1rem;
            height: 1.1rem;
            border-right: 2px solid currentColor;
            border-bottom: 2px solid currentColor;
            color: var(--color-green);
            transform: rotate(-135deg);
            transition: transform 0.25s ease, color 0.2s ease;
            flex-shrink: 0;
            margin-left: 1rem;
        }
        .add-item-form-header:hover .add-item-form-toggle-icon,
        .add-item-form-header:focus .add-item-form-toggle-icon,
        .add-item-form-header:focus-visible .add-item-form-toggle-icon {
            color: var(--color-gold);
        }
        .add-item-form-header:focus-visible {
            outline: 2px solid var(--color-gold);
            outline-offset: 2px;
            border-radius: 4px;
        }
        .add-item-form-body {
            margin-top: 1.5rem;
        }
        .add-item-form.collapsed .add-item-form-toggle-icon {
            transform: rotate(45deg);
        }
        .add-item-form.collapsed .add-item-form-body {
            display: none;
        }
        .items-list {
            background-color: var(--color-surface);
            padding: 2rem;
            border-radius: 8px;
            box-shadow: 0 2px 10px var(--color-shadow);
        }
        .items-list h2 {
            color: var(--color-green);
            margin-bottom: 1.5rem;
        }
        .items-list-controls {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 1rem 1.5rem;
            margin-bottom: 1rem;
            padding-bottom: 1rem;
            border-bottom: 1px solid var(--color-border);
        }
        .items-list-controls .control-group {
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }
        .items-list-controls label {
            color: var(--color-text-secondary);
            font-family: 'Crimson Text', serif;
            margin: 0;
            font-size: 0.95rem;
        }
        .items-list-controls select {
            padding: 0.4rem 0.6rem;
            border: 1px solid var(--color-border);
            border-radius: 4px;
            font-family: 'Crimson Text', serif;
            background-color: var(--color-surface);
            color: var(--color-dark);
        }
        .sort-active-notice {
            display: none;
            margin: 0 0 1rem 0;
            padding: 0.6rem 0.85rem;
            background-color: var(--color-light);
            border-left: 3px solid var(--color-gold);
            border-radius: 4px;
            font-size: 0.9rem;
            color: var(--color-text-secondary);
            font-family: 'Crimson Text', serif;
        }
        .items-list.sort-active .sort-active-notice {
            display: block;
        }
        .items-list.sort-active .reorder-controls,
        .items-list.sort-active .item-position,
        .items-list.filter-active .reorder-controls,
        .items-list.filter-active .item-position {
            display: none;
        }
        .items-list-grid .item-card.filtered-out {
            display: none;
        }
        .items-visible-count {
            color: var(--color-text-secondary);
            font-family: 'Crimson Text', serif;
            font-size: 0.9rem;
            margin-left: auto;
        }
        .items-list-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(300px, 1fr));
            gap: 2rem;
            margin-top: 1.5rem;
        }
        .item-card {
            border: 1px solid var(--color-border);
            border-radius: 8px;
            padding: 1.5rem;
            margin-bottom: 1rem;
            display: flex;
            gap: 1.5rem;
            background-color: var(--color-surface);
            box-shadow: 0 2px 10px var(--color-shadow);
        }
        .item-card.purchased {
            opacity: 0.6;
            background-color: var(--color-light);
        }
        .item-image {
            width: 150px;
            height: 150px;
            object-fit: cover;
            border-radius: 4px;
            flex-shrink: 0;
        }
        .item-content {
            flex: 1;
        }
        /* Mobile layout for item cards */
        @media (max-width: 767px) {
            .items-list {
                padding: 1rem;
            }
            .items-list-grid {
                grid-template-columns: 1fr;
            }
            .item-card {
                flex-direction: column;
                padding: 0;
                overflow: hidden;
            }
            .item-card .item-position {
                order: 1;
                border-bottom: none;
                border-top: 1px solid var(--color-border);
            }
            .item-card .item-image {
                width: 100%;
                height: 200px;
                object-fit: contain;
                border-radius: 0;
                background-color: var(--color-light);
                padding: 0.75rem;
            }
            .item-card .item-content {
                padding: 1rem;
            }
            .item-card .item-title {
                font-size: 1.1rem;
            }
            .item-card .item-actions {
                flex-wrap: wrap;
            }
            .add-item-form {
                padding: 1rem;
            }
            .reorder-controls {
                flex-direction: column;
                align-items: stretch;
            }
        }
        /* Grid layout for wide viewports */
        @media (min-width: 768px) {
            .items-list-grid {
                display: grid;
            }
            .items-list-grid .item-card {
                display: flex;
                flex-direction: column;
                margin-bottom: 0;
                padding: 0;
                overflow: hidden;
                transition: transform 0.3s, box-shadow 0.3s;
            }
            .items-list-grid .item-card:hover {
                transform: translateY(-5px);
                box-shadow: 0 4px 20px var(--color-shadow-hover);
            }
            .items-list-grid .item-image {
                width: 100%;
                height: 250px;
                object-fit: contain;
                border-radius: 0;
                background-color: var(--color-light);
                padding: 1rem;
            }
            .items-list-grid .item-content {
                padding: 1.5rem;
                display: flex;
                flex-direction: column;
                flex: 1;
            }
            .items-list-grid .item-actions {
                margin-top: auto;
                padding-top: 1rem;
            }
        }
        .item-title {
            font-size: 1.3rem;
            font-weight: bold;
            color: var(--color-dark);
            margin-bottom: 0.5rem;
        }
        .item-description {
            color: var(--color-text-secondary);
            margin-bottom: 0.5rem;
            text-transform: none;
            font-family: 'Crimson Text', serif;
            line-height: 1.6;
        }
        #description {
            text-transform: none;
            font-variant: normal;
            font-family: 'Crimson Text', serif;
        }
        .item-price {
            font-size: 1.2rem;
            font-weight: bold;
            color: var(--color-green);
            margin-bottom: 0.5rem;
        }
        .item-url {
            margin-bottom: 0.5rem;
        }
        .item-url a {
            color: var(--color-gold);
            text-decoration: none;
        }
        .item-url a:hover {
            text-decoration: underline;
        }
        .item-meta {
            font-size: 0.9rem;
            color: var(--color-text-muted);
            margin-bottom: 1rem;
        }
        .item-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 0.5rem 1rem;
        }
        .btn-small {
            padding: 0.5rem 1rem;
            font-size: 0.9rem;
            border: none;
            border-radius: 4px;
            cursor: pointer;
            text-decoration: none;
            display: inline-block;
            transition: background-color 0.3s;
        }
        .btn-toggle {
            background-color: var(--color-green);
            color: white;
        }
        .btn-toggle:hover {
            background-color: #2d5016;
        }
        .btn-delete {
            background-color: #dc3545;
            color: white;
        }
        .btn-delete:hover {
            background-color: #c82333;
        }
        .btn-move {
            background-color: #e9ecef;
            color: var(--color-dark);
            min-width: 2rem;
            text-align: center;
        }
        .btn-move:hover {
            background-color: #dee2e6;
            color: var(--color-green);
        }
        .btn-edit {
            background-color: var(--color-gold);
            color: white;
        }
        .btn-edit:hover {
            background-color: hsl(13 37% 55% / 1);
        }
        .form-actions {
            display: flex;
            gap: 1rem;
            align-items: center;
        }
        .btn-secondary {
            background-color: #6c757d;
            color: white;
            text-decoration: none;
            padding: 0.75rem 1.5rem;
            border-radius: 4px;
            display: inline-block;
            transition: background-color 0.3s;
        }
        .btn-secondary:hover {
            background-color: #5a6268;
            color: white;
        }
        .purchased-badge {
            display: inline-block;
            background-color: var(--color-green);
            color: white;
            padding: 0.25rem 0.75rem;
            border-radius: 12px;
            font-size: 0.85rem;
            margin-left: 0.5rem;
        }
        .summary-stats {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 1.5rem;
            margin-bottom: 2rem;
            background-color: var(--color-surface);
            padding: 1.5rem;
            border-radius: 8px;
            box-shadow: 0 2px 10px var(--color-shadow);
        }
        .stat-card {
            text-align: center;
            padding: 1rem;
            border-right: 1px solid var(--color-border);
        }
        .stat-card:last-child {
            border-right: none;
        }
        @media (max-width: 600px) {
            .stat-card {
                border-right: none;
                border-bottom: 1px solid var(--color-border);
            }
            .stat-card:last-child {
                border-bottom: none;
            }
        }
        .stat-value {
            display: block;
            font-size: 2rem;
            font-weight: bold;
            color: var(--color-green);
            margin-bottom: 0.25rem;
        }
        .stat-label {
            display: block;
            color: var(--color-text-secondary);
            font-family: 'Crimson Text', serif;
            font-size: 1.1rem;
        }
        .low-alert-toggle {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 1rem;
            padding: 1rem 1.5rem;
            background-color: var(--color-surface);
            border-radius: 8px;
            box-shadow: 0 2px 10px var(--color-shadow);
            margin-bottom: 2rem;
            flex-wrap: wrap;
        }
        .low-alert-copy {
            display: flex;
            flex-direction: column;
            gap: 0.25rem;
            min-width: 0;
            flex: 1 1 18rem;
        }
        .low-alert-status {
            font-family: 'Crimson Text', serif;
            font-size: 1.1rem;
            font-weight: bold;
        }
        .low-alert-status.on {
            color: var(--color-green);
        }
        .low-alert-status.off {
            color: var(--color-text-muted);
        }
        .low-alert-hint {
            color: var(--color-text-secondary);
            font-family: 'Crimson Text', serif;
            font-size: 0.95rem;
            line-height: 1.4;
        }
        .btn-hide {
            background-color: #6c757d;
            color: white;
        }
        .btn-hide:hover {
            background-color: #5a6268;
        }
        .btn-show {
            background-color: var(--color-green);
            color: white;
        }
        .btn-show:hover {
            background-color: #2d5016;
        }
        .price-band-table-container {
            background-color: var(--color-surface);
            padding: 1.5rem;
            border-radius: 8px;
            box-shadow: 0 2px 10px var(--color-shadow);
            margin-bottom: 2rem;
        }
        .price-band-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            width: 100%;
            padding: 0;
            margin: 0 0 0.5rem 0;
            border: none;
            background: none;
            cursor: pointer;
            font: inherit;
            text-align: left;
        }
        .price-band-header h2 {
            color: var(--color-green);
            margin: 0;
            font-size: 1.5rem;
        }
        .price-band-toggle-icon {
            display: inline-block;
            width: 1.1rem;
            height: 1.1rem;
            border-right: 2px solid currentColor;
            border-bottom: 2px solid currentColor;
            color: var(--color-green);
            transform: rotate(-135deg); /* up chevron when expanded */
            transition: transform 0.25s ease, color 0.2s ease;
            flex-shrink: 0;
            margin-left: 1rem;
        }
        .price-band-header:hover .price-band-toggle-icon,
        .price-band-header:focus .price-band-toggle-icon,
        .price-band-header:focus-visible .price-band-toggle-icon {
            color: var(--color-gold);
        }
        .price-band-header:focus-visible {
            outline: 2px solid var(--color-gold);
            outline-offset: 2px;
            border-radius: 4px;
        }
        .price-band-body {
            margin-top: 0.25rem;
        }
        .price-band-table-container.collapsed .price-band-toggle-icon {
            transform: rotate(45deg); /* down chevron when collapsed */
        }
        .price-band-table-container.collapsed .price-band-body {
            display: none;
        }
        .price-band-note {
            margin: 0 0 1rem 0;
            font-size: 0.95rem;
            color: var(--color-text-secondary);
            font-family: 'Crimson Text', serif;
            line-height: 1.5;
        }
        .price-band-table {
            width: 100%;
            border-collapse: collapse;
            background-color: var(--color-surface);
        }
        .price-band-table th,
        .price-band-table td {
            padding: 0.85rem 1rem;
            text-align: left;
            border-bottom: 1px solid var(--color-border);
            vertical-align: top;
        }
        .price-band-table th {
            background-color: var(--color-green);
            color: white;
            font-family: 'Cinzel', serif;
            font-weight: 400;
        }
        .price-band-table tbody tr:hover {
            background-color: var(--color-light);
        }
        .price-band-status {
            font-weight: bold;
            font-family: 'Crimson Text', serif;
        }
        .price-band-status.low {
            color: #b02a37;
        }
        .price-band-status.ok {
            color: #2d5016;
        }
        .price-band-status.high {
            color: #b45309;
        }
        .price-band-status.na {
            color: #6c757d;
            font-weight: normal;
        }
        .most-wanted-badge {
            display: inline-block;
            background-color: var(--color-gold);
            color: var(--color-dark);
            padding: 0.25rem 0.75rem;
            border-radius: 12px;
            font-size: 0.85rem;
            font-weight: bold;
            margin-left: 0.5rem;
        }
        .btn-most-wanted {
            background-color: var(--color-surface-alt);
            color: var(--color-text-secondary);
            border: 1px solid var(--color-border);
        }
        .btn-most-wanted:hover {
            background-color: var(--color-gold);
            color: var(--color-dark);
        }
        .btn-most-wanted-active {
            background-color: var(--color-gold);
            color: var(--color-dark);
            font-weight: bold;
        }
        .btn-most-wanted-active:hover {
            background-color: var(--color-surface-alt);
            color: var(--color-text-secondary);
            border: 1px solid var(--color-border);
        }
        .unpublished-badge {
            display: inline-block;
            background-color: #6c757d;
            color: white;
            padding: 0.25rem 0.75rem;
            border-radius: 12px;
            font-size: 0.85rem;
            margin-left: 0.5rem;
        }
        .reorder-controls {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 1rem;
            margin-bottom: 1.5rem;
            flex-wrap: wrap;
        }
        .reorder-hint {
            font-size: 0.9rem;
            color: var(--color-text-secondary);
            margin: 0;
            font-family: 'Crimson Text', serif;
        }
        .btn-save-order {
            white-space: nowrap;
        }
        .btn-save-order:disabled {
            opacity: 0.5;
            cursor: not-allowed;
        }
        .item-position {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            padding: 0.75rem 1.5rem;
            background-color: var(--color-surface-alt);
            border-bottom: 1px solid var(--color-border);
            font-size: 0.85rem;
        }
        .item-position label {
            color: var(--color-text-secondary);
            font-family: 'Crimson Text', serif;
            margin: 0;
        }
        .position-input {
            width: 4rem;
            padding: 0.25rem 0.4rem;
            border: 1px solid var(--color-border);
            border-radius: 4px;
            text-align: center;
            font-size: 0.9rem;
        }
        .position-input:focus {
            border-color: var(--color-green);
            outline: none;
            box-shadow: 0 0 0 2px rgba(127, 143, 101, 0.25);
        }
        .position-input.changed {
            border-color: var(--color-gold);
            background-color: var(--color-registry-prompt-bg);
        }
        .recent-purchases-container {
            background-color: var(--color-surface);
            padding: 1.5rem;
            border-radius: 8px;
            box-shadow: 0 2px 10px var(--color-shadow);
            margin-bottom: 2rem;
        }
        .recent-purchases-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            width: 100%;
            padding: 0;
            margin: 0 0 0.5rem 0;
            border: none;
            background: none;
            cursor: pointer;
            font: inherit;
            text-align: left;
        }
        .recent-purchases-header h2 {
            color: var(--color-green);
            margin: 0;
            font-size: 1.5rem;
        }
        .recent-purchases-toggle-icon {
            display: inline-block;
            width: 1.1rem;
            height: 1.1rem;
            border-right: 2px solid currentColor;
            border-bottom: 2px solid currentColor;
            color: var(--color-green);
            transform: rotate(-135deg);
            transition: transform 0.25s ease, color 0.2s ease;
            flex-shrink: 0;
            margin-left: 1rem;
        }
        .recent-purchases-container.collapsed .recent-purchases-toggle-icon {
            transform: rotate(45deg);
        }
        .recent-purchases-container.collapsed .recent-purchases-body {
            display: none;
        }
        .recent-purchases-note {
            margin: 0 0 1rem 0;
            font-size: 0.95rem;
            color: var(--color-text-secondary);
            font-family: 'Crimson Text', serif;
            line-height: 1.5;
        }
        .recent-purchases-controls {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 1rem;
            margin-bottom: 1rem;
            flex-wrap: wrap;
        }
        .recent-purchases-select-all {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            font-family: 'Crimson Text', serif;
            color: var(--color-text-secondary);
            cursor: pointer;
        }
        .btn-mark-available-bulk {
            background-color: #dc3545;
            color: white;
            border: none;
            padding: 0.6rem 1.2rem;
            border-radius: 4px;
            font-family: 'Cinzel', serif;
            cursor: pointer;
            transition: background-color 0.2s;
        }
        .btn-mark-available-bulk:hover:not(:disabled) {
            background-color: #c82333;
        }
        .btn-mark-available-bulk:disabled {
            opacity: 0.5;
            cursor: not-allowed;
        }
        .recent-purchases-table-wrapper {
            overflow-x: auto;
        }
        .recent-purchases-table {
            width: 100%;
            border-collapse: collapse;
            background-color: var(--color-surface);
        }
        .recent-purchases-table th,
        .recent-purchases-table td {
            padding: 0.6rem 0.75rem;
            text-align: left;
            border-bottom: 1px solid var(--color-border);
            vertical-align: middle;
            font-family: 'Crimson Text', serif;
        }
        .recent-purchases-table th {
            background-color: var(--color-green);
            color: white;
            font-family: 'Cinzel', serif;
            font-weight: 400;
            font-size: 0.9rem;
            white-space: nowrap;
        }
        .recent-purchases-table tbody tr:hover {
            background-color: var(--color-light);
        }
        .recent-purchases-table .rp-col-title a {
            color: var(--color-gold);
            text-decoration: none;
        }
        .recent-purchases-table .rp-col-title a:hover {
            text-decoration: underline;
        }
        .recent-purchases-table .rp-message {
            margin-top: 0.35rem;
            padding: 0.4rem 0.6rem;
            border-left: 3px solid var(--color-green);
            background-color: var(--color-light);
            color: var(--color-text-secondary);
            font-style: italic;
            font-size: 0.92rem;
            line-height: 1.4;
            max-width: 36rem;
            white-space: normal;
        }
        .recent-purchases-table .rp-col-check {
            width: 1.5rem;
        }
        .recent-purchases-table .rp-col-time {
            white-space: nowrap;
            color: var(--color-dark);
            font-size: 0.9rem;
        }
        .recent-purchases-table .rp-col-price {
            white-space: nowrap;
            color: var(--color-green);
            font-weight: bold;
        }
        .recent-purchases-table .rp-col-name {
            color: var(--color-dark);
        }
        .recent-purchases-table .rp-col-action {
            white-space: nowrap;
            text-align: right;
        }
        .recent-purchases-table .rp-cluster td.rp-col-time {
            border-left: 3px solid var(--color-gold);
            padding-left: 0.5rem;
        }
        .rp-name-input {
            width: 100%;
            min-width: 9rem;
            padding: 0.3rem 0.45rem;
            border: 1px solid transparent;
            border-radius: 4px;
            background-color: transparent;
            color: inherit;
            font: inherit;
            font-family: 'Crimson Text', serif;
            transition: border-color 0.2s, background-color 0.2s;
        }
        .rp-name-input:hover {
            border-color: var(--color-border);
        }
        .rp-name-input:focus {
            outline: none;
            border-color: var(--color-green);
            background-color: var(--color-surface);
            box-shadow: 0 0 0 2px rgba(127, 143, 101, 0.25);
        }
        .rp-name-input.rp-name-input-empty::placeholder {
            color: #b02a37;
            font-style: italic;
            opacity: 1;
        }
        .rp-name-input[readonly] {
            cursor: default;
        }
        .rp-name-status {
            display: inline-block;
            margin-left: 0.4rem;
            font-size: 0.8rem;
            font-family: 'Crimson Text', serif;
            color: var(--color-text-secondary);
            min-width: 3rem;
        }
        .rp-name-status.rp-status-saving {
            color: var(--color-text-secondary);
        }
        .rp-name-status.rp-status-saved {
            color: #2d5016;
        }
        .rp-name-status.rp-status-error {
            color: #b02a37;
        }
        .recent-purchases-table tr.rp-noname.rp-cluster {
            background-color: #fff6f6;
        }
        [data-theme="dark"] .recent-purchases-table tr.rp-noname.rp-cluster {
            background-color: rgba(176, 42, 55, 0.15);
        }
    </style>
</head>
<body>
    <?php include __DIR__ . '/includes/admin_menu.php'; ?>
    <main class="page-container">
        <?php renderAdminSampleBanner('Registry Sample Mode'); ?>
        <div class="back-to-site">
            <a href="/">← Back to Main Site</a>
        </div>
        <?php if (!$authenticated): ?>
            <div class="form-container">
                <h1 class="page-title">Manage Registry</h1>
                <?php if ($error): ?>
                    <div class="alert alert-error">
                        <p><?php echo htmlspecialchars($error); ?></p>
                    </div>
                <?php endif; ?>
                <form method="POST" action="/admin-registry">
                    <div class="form-group required">
                        <label for="password">Password</label>
                        <input type="password" id="password" name="password" required autofocus>
                    </div>
                    <button type="submit" class="btn">Login</button>
                </form>
            </div>
        <?php else: ?>
            <div class="admin-container">
                <div class="logout-link">
                    <a href="/admin-registry?logout=1">Logout</a>
                </div>
                <h1 class="page-title">Manage Registry</h1>
                
                <?php if ($error): ?>
                    <div class="alert alert-error">
                        <p><?php echo htmlspecialchars($error); ?></p>
                    </div>
                <?php endif; ?>
                
                <?php if (isset($_GET['updated'])): ?>
                    <div class="alert alert-success">
                        <p>Registry item updated successfully!</p>
                    </div>
                <?php endif; ?>
                <?php if (isset($_GET['reordered'])): ?>
                    <div class="alert alert-success">
                        <p>Order updated.</p>
                    </div>
                <?php endif; ?>
                <?php if (isset($_GET['unmarked'])): ?>
                    <div class="alert alert-success">
                        <p><?php echo (int) $_GET['unmarked']; ?> item(s) marked as available.</p>
                    </div>
                <?php endif; ?>
                <?php if ($success): ?>
                    <div class="alert alert-success">
                        <p><?php echo htmlspecialchars($success); ?></p>
                    </div>
                <?php endif; ?>
                
                <?php
                // Summary and price-band counts only cover published items so they
                // match what guests actually see on the public /registry page.
                // Unpublished drafts are still listed below but are excluded from counts.
                $publishedItems = array_values(array_filter($items, function ($it) {
                    return !empty($it['published']);
                }));
                $totalItems = count($publishedItems);
                $purchasedItems = 0;
                $availableItems = 0;
                foreach ($publishedItems as $item) {
                    if ($item['purchased']) {
                        $purchasedItems++;
                    } else {
                        $availableItems++;
                    }
                }
                $unpublishedCount = count($items) - $totalItems;

                // Price band guidance (kept in sync with private/sources/Registry Guidance.md)
                $targetTotalMin = 50;
                $targetTotalMax = 75;
                $priceBands = [
                    [
                        'key' => 'under_25',
                        'label' => 'Under $25',
                        'min' => 0.01,
                        'max' => 25.0,
                        'minPct' => 0.10,
                        'maxPct' => 0.15
                    ],
                    [
                        'key' => '25_50',
                        'label' => '$25–$50',
                        'min' => 25.0,
                        'max' => 50.0,
                        'minPct' => 0.25,
                        'maxPct' => 0.35
                    ],
                    [
                        'key' => '50_100',
                        'label' => '$50–$100',
                        'min' => 50.0,
                        'max' => 100.0,
                        'minPct' => 0.25,
                        'maxPct' => 0.30
                    ],
                    [
                        'key' => '100_200',
                        'label' => '$100–$200',
                        'min' => 100.0,
                        'max' => 200.0,
                        'minPct' => 0.15,
                        'maxPct' => 0.20
                    ],
                    [
                        'key' => '200_400',
                        'label' => '$200–$400',
                        'min' => 200.0,
                        'max' => 400.0,
                        'minPct' => 0.05,
                        'maxPct' => 0.10
                    ],
                    [
                        'key' => '400_plus',
                        'label' => '$400+',
                        'min' => 400.0,
                        'max' => null,
                        'minPct' => 0.00,
                        'maxPct' => 0.05
                    ],
                ];

                $bandCounts = [];
                foreach ($priceBands as $band) {
                    $bandCounts[$band['key']] = ['total' => 0, 'available' => 0, 'purchased' => 0];
                }
                $noPriceCounts = ['total' => 0, 'available' => 0, 'purchased' => 0];

                foreach ($publishedItems as $item) {
                    $priceRaw = $item['price'] ?? null;
                    $price = is_numeric($priceRaw) ? (float) $priceRaw : null;
                    $isPurchased = !empty($item['purchased']);
                    $bucket = null;

                    if (empty($price) || $price <= 0) {
                        $bucket = &$noPriceCounts;
                    } else {
                        foreach ($priceBands as $band) {
                            $min = $band['min'];
                            $max = $band['max'];
                            if ($price >= $min && ($max === null || $price < $max)) {
                                $bucket = &$bandCounts[$band['key']];
                                break;
                            }
                        }
                        if ($bucket === null) {
                            // Should never happen (band coverage is exhaustive), but don't lose the item if it does.
                            $bucket = &$noPriceCounts;
                        }
                    }

                    $bucket['total']++;
                    if ($isPurchased) {
                        $bucket['purchased']++;
                    } else {
                        $bucket['available']++;
                    }
                    unset($bucket);
                }

                $targetRangeForBand = function (array $band) use ($targetTotalMin, $targetTotalMax) {
                    $minTarget = (int) ceil(($band['minPct'] ?? 0) * $targetTotalMin);
                    $maxTarget = (int) floor(($band['maxPct'] ?? 0) * $targetTotalMax);
                    return [$minTarget, $maxTarget];
                };
                ?>
                
                <div class="summary-stats">
                    <div class="stat-card">
                        <span class="stat-value"><?php echo $totalItems; ?></span>
                        <span class="stat-label">Published Items<?php if ($unpublishedCount > 0): ?> <small>(+<?php echo $unpublishedCount; ?> unpublished)</small><?php endif; ?></span>
                    </div>
                    <div class="stat-card">
                        <span class="stat-value"><?php echo $availableItems; ?></span>
                        <span class="stat-label">Available</span>
                    </div>
                    <div class="stat-card">
                        <span class="stat-value"><?php echo $purchasedItems; ?></span>
                        <span class="stat-label">Purchased</span>
                    </div>
                </div>

                <div class="low-alert-toggle">
                    <div class="low-alert-copy">
                        <span class="low-alert-status <?php echo $lowAlertEnabled ? 'on' : 'off'; ?>">
                            <?php echo $lowAlertEnabled ? 'Low-availability alert: ON' : 'Low-availability alert: OFF'; ?>
                        </span>
                        <span class="low-alert-hint">
                            Daily cron emails admins when available items drop to the threshold. Turn off after the wedding when depletion is expected.
                        </span>
                    </div>
                    <form method="POST" action="/admin-registry" id="toggle-low-alert-form">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                        <input type="hidden" name="toggle_low_alert" value="1">
                        <button type="submit" class="btn btn-small <?php echo $lowAlertEnabled ? 'btn-hide' : 'btn-show'; ?>">
                            <?php echo $lowAlertEnabled ? 'Turn Off Alerts' : 'Turn On Alerts'; ?>
                        </button>
                    </form>
                </div>

                <div class="price-band-table-container">
                    <button type="button" class="price-band-header" id="price-band-toggle" aria-expanded="true" aria-controls="price-band-body">
                        <h2>Registry items by price band</h2>
                        <span class="price-band-toggle-icon" aria-hidden="true"></span>
                    </button>
                    <div class="price-band-body" id="price-band-body">
                        <p class="price-band-note">
                            Counts cover <strong>published</strong> items only, matching what guests see on the public registry page. Suggested ranges assume a 50–75 physical-item &ldquo;shield&rdquo; for ~150 guests.
                        </p>
                        <table class="price-band-table">
                            <thead>
                                <tr>
                                    <th>Price band</th>
                                    <th>Current</th>
                                    <th>Suggested (50–75 items)</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($priceBands as $band): ?>
                                    <?php
                                        [$minTarget, $maxTarget] = $targetRangeForBand($band);
                                        $current = $bandCounts[$band['key']]['total'] ?? 0;
                                        $statusText = 'OK';
                                        $statusClass = 'ok';
                                        if ($current < $minTarget) {
                                            $statusText = 'Low (need +' . ($minTarget - $current) . ')';
                                            $statusClass = 'low';
                                        } elseif ($current > $maxTarget) {
                                            $statusText = 'High (+' . ($current - $maxTarget) . ')';
                                            $statusClass = 'high';
                                        }
                                    ?>
                                    <tr>
                                        <td><?php echo htmlspecialchars($band['label']); ?></td>
                                        <td>
                                            <?php echo (int) $current; ?>
                                            <span style="color:var(--color-text-secondary); font-family:'Crimson Text', serif;">
                                                (<?php echo (int) ($bandCounts[$band['key']]['available'] ?? 0); ?> avail / <?php echo (int) ($bandCounts[$band['key']]['purchased'] ?? 0); ?> purchased)
                                            </span>
                                        </td>
                                        <td><?php echo (int) $minTarget; ?>–<?php echo (int) $maxTarget; ?></td>
                                        <td><span class="price-band-status <?php echo $statusClass; ?>"><?php echo htmlspecialchars($statusText); ?></span></td>
                                    </tr>
                                <?php endforeach; ?>

                                <tr>
                                    <td>No price</td>
                                    <td>
                                        <?php echo (int) $noPriceCounts['total']; ?>
                                        <span style="color:var(--color-text-secondary); font-family:'Crimson Text', serif;">
                                            (<?php echo (int) $noPriceCounts['available']; ?> avail / <?php echo (int) $noPriceCounts['purchased']; ?> purchased)
                                        </span>
                                    </td>
                                    <td>0</td>
                                    <td><span class="price-band-status na">Add prices so planning works</span></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
                
                <?php
                // Build the Recent Purchases log (purchased items, most recent first).
                // Sorted by updated_at since we don't track a dedicated purchased_at yet;
                // for still-purchased items the last update is almost always the purchase event.
                $purchasedItemsList = array_values(array_filter($items, function ($it) {
                    return !empty($it['purchased']);
                }));
                usort($purchasedItemsList, function ($a, $b) {
                    return strcmp($b['updated_at'] ?? $b['created_at'] ?? '', $a['updated_at'] ?? $a['created_at'] ?? '');
                });
                $displayTz = new DateTimeZone('America/New_York');
                $utcTz = new DateTimeZone('UTC');
                ?>
                <div class="recent-purchases-container" id="recent-purchases">
                    <button type="button" class="recent-purchases-header" id="recent-purchases-toggle" aria-expanded="true" aria-controls="recent-purchases-body">
                        <h2>Recent Purchases (<?php echo count($purchasedItemsList); ?>)</h2>
                        <span class="recent-purchases-toggle-icon" aria-hidden="true"></span>
                    </button>
                    <div class="recent-purchases-body" id="recent-purchases-body">
                        <p class="recent-purchases-note">
                            Most recently purchased first. Times shown in Eastern Time. Rows are grouped visually when multiple purchases
                            happened in the same minute &mdash; a tight cluster of anonymous purchases is a good sign of bot/spam activity.
                        </p>
                        <?php if (empty($purchasedItemsList)): ?>
                            <p>No items have been marked as purchased yet.</p>
                        <?php else: ?>
                            <form method="POST" action="/admin-registry#recent-purchases" id="bulk-unmark-form">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                                <input type="hidden" name="bulk_mark_available" value="1">
                                <div class="recent-purchases-controls">
                                    <label class="recent-purchases-select-all">
                                        <input type="checkbox" id="select-all-purchases"> Select all
                                    </label>
                                    <button type="submit" class="btn btn-mark-available-bulk" id="bulk-unmark-btn" disabled
                                            onclick="return confirm('Mark the selected items as available again? This cannot be undone.');">
                                        Mark selected as Available
                                    </button>
                                </div>
                                <div class="recent-purchases-table-wrapper">
                                    <table class="recent-purchases-table">
                                        <thead>
                                            <tr>
                                                <th class="rp-col-check"></th>
                                                <th class="rp-col-time">Purchased (ET)</th>
                                                <th class="rp-col-title">Item</th>
                                                <th class="rp-col-price">Price</th>
                                                <th class="rp-col-name">Purchased by</th>
                                                <th class="rp-col-action"></th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php
                                            $prevMinute = null;
                                            foreach ($purchasedItemsList as $p):
                                                $raw = $p['updated_at'] ?? $p['created_at'] ?? null;
                                                $formatted = '';
                                                $thisMinute = null;
                                                if ($raw) {
                                                    try {
                                                        $dt = new DateTime($raw, $utcTz);
                                                        $dt->setTimezone($displayTz);
                                                        $formatted = $dt->format('M j, Y g:i A');
                                                        $thisMinute = $dt->format('Y-m-d H:i');
                                                    } catch (Exception $e) {
                                                        $formatted = htmlspecialchars($raw);
                                                    }
                                                }
                                                $clusterClass = ($prevMinute !== null && $thisMinute === $prevMinute) ? ' rp-cluster' : '';
                                                $prevMinute = $thisMinute;
                                                $noName = empty(trim((string) ($p['purchased_by'] ?? '')));
                                            ?>
                                            <tr class="rp-row<?php echo $clusterClass; ?><?php echo $noName ? ' rp-noname' : ''; ?>">
                                                <td class="rp-col-check">
                                                    <input type="checkbox" name="unmark_ids[]" value="<?php echo (int) $p['id']; ?>" class="rp-checkbox">
                                                </td>
                                                <td class="rp-col-time"><?php echo htmlspecialchars($formatted); ?></td>
                                                <td class="rp-col-title">
                                                    <a href="<?php echo htmlspecialchars($p['url']); ?>" target="_blank" rel="noopener noreferrer">
                                                        <?php echo htmlspecialchars($p['title']); ?>
                                                    </a>
                                                    <?php if (!empty($p['purchase_message'])): ?>
                                                        <div class="rp-message">&ldquo;<?php echo nl2br(htmlspecialchars($p['purchase_message'])); ?>&rdquo;</div>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="rp-col-price"><?php echo $p['price'] ? '$' . number_format((float) $p['price'], 2) : '—'; ?></td>
                                                <td class="rp-col-name">
                                                    <input type="text"
                                                           class="rp-name-input<?php echo $noName ? ' rp-name-input-empty' : ''; ?>"
                                                           value="<?php echo htmlspecialchars((string) ($p['purchased_by'] ?? '')); ?>"
                                                           placeholder="(add name)"
                                                           maxlength="255"
                                                           data-item-id="<?php echo (int) $p['id']; ?>"
                                                           data-original="<?php echo htmlspecialchars((string) ($p['purchased_by'] ?? '')); ?>"
                                                           <?php echo $sampleMode ? 'readonly' : ''; ?>>
                                                    <span class="rp-name-status" aria-live="polite"></span>
                                                </td>
                                                <td class="rp-col-action">
                                                    <button type="submit" form="toggle-purchased-recent-form-<?php echo (int) $p['id']; ?>" class="btn-small btn-toggle">Mark Available</button>
                                                </td>
                                            </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </form>
                            <?php foreach ($purchasedItemsList as $p): ?>
                                <?php $renderItemActionForm('toggle-purchased-recent-form-' . (int) $p['id'], '/admin-registry#recent-purchases', 'toggle_purchased', (int) $p['id']); ?>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="add-item-form" id="add-item-form-container">
                    <button type="button" class="add-item-form-header" id="add-item-form-toggle" aria-expanded="true" aria-controls="add-item-form-body">
                        <h2 id="form-title"><?php echo $editItem ? 'Edit Registry Item' : 'Add New Registry Item'; ?></h2>
                        <span class="add-item-form-toggle-icon" aria-hidden="true"></span>
                    </button>
                    <div class="add-item-form-body" id="add-item-form-body">
                    <form method="POST" action="/admin-registry" id="item-form">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                        <?php if ($editItem): ?>
                            <input type="hidden" name="item_id" value="<?php echo htmlspecialchars($editItem['id']); ?>">
                        <?php endif; ?>
                        <div class="form-group required">
                            <label for="title">Title</label>
                            <input type="text" id="title" name="title" value="<?php echo $editItem ? htmlspecialchars($editItem['title']) : ''; ?>" required>
                        </div>
                        <div class="form-group">
                            <label for="description">Description</label>
                            <textarea id="description" name="description" rows="3"><?php echo $editItem ? htmlspecialchars($editItem['description']) : ''; ?></textarea>
                        </div>
                        <div class="form-group required">
                            <label for="url">URL</label>
                            <input type="url" id="url" name="url" value="<?php echo $editItem ? htmlspecialchars($editItem['url']) : ''; ?>" required>
                        </div>
                        <div class="form-group">
                            <label for="image_url">Image URL (optional)</label>
                            <input type="url" id="image_url" name="image_url" value="<?php echo $editItem ? htmlspecialchars($editItem['image_url']) : ''; ?>">
                        </div>
                        <div class="form-group">
                            <label for="price">Price (optional)</label>
                            <input type="number" id="price" name="price" step="0.01" min="0" value="<?php echo $editItem && $editItem['price'] ? htmlspecialchars($editItem['price']) : ''; ?>" placeholder="0.00">
                        </div>
                        <div class="form-group">
                            <label for="published">Publishing Status</label>
                            <select id="published" name="published">
                                <option value="1" <?php echo (!$editItem || ($editItem && $editItem['published'])) ? 'selected' : ''; ?>>Published</option>
                                <option value="0" <?php echo ($editItem && !$editItem['published']) ? 'selected' : ''; ?>>Unpublished</option>
                            </select>
                            <small style="display: block; margin-top: 0.5rem; color: var(--color-text-secondary);">Published items appear on the public registry page. Unpublished items are only visible in the admin area.</small>
                        </div>
                        <div class="form-group">
                            <label for="most_wanted">Most Wanted</label>
                            <select id="most_wanted" name="most_wanted">
                                <option value="0" <?php echo ($editItem && !empty($editItem['most_wanted'])) ? '' : 'selected'; ?>>No</option>
                                <option value="1" <?php echo ($editItem && !empty($editItem['most_wanted'])) ? 'selected' : ''; ?>>Yes</option>
                            </select>
                            <small style="display: block; margin-top: 0.5rem; color: var(--color-text-secondary);">Most wanted items are highlighted and shown first on the public registry page.</small>
                        </div>
                        <div class="form-actions">
                            <button type="submit" class="btn" id="submit-btn"><?php echo $editItem ? 'Update Item' : 'Add Item'; ?></button>
                            <?php if ($editItem): ?>
                                <a href="/admin-registry" class="btn btn-secondary">Cancel</a>
                            <?php endif; ?>
                        </div>
                    </form>
                    </div>
                </div>

                <div class="items-list" id="items-list">
                    <h2>Registry Items (<?php echo count($items); ?>)</h2>
                    <?php if (empty($items)): ?>
                        <p>No registry items yet. Add one above!</p>
                    <?php else: ?>
                        <div class="items-list-controls">
                            <div class="control-group">
                                <label for="items-sort">Sort:</label>
                                <select id="items-sort">
                                    <option value="default">Manual order</option>
                                    <option value="available-first">Not purchased first</option>
                                </select>
                            </div>
                            <div class="control-group">
                                <label>
                                    <input type="checkbox" id="items-filter-available">
                                    Show only not-purchased items
                                </label>
                            </div>
                            <span class="items-visible-count" id="items-visible-count" aria-live="polite"></span>
                        </div>
                        <p class="sort-active-notice">Sort is overriding the saved order &mdash; switch back to &ldquo;Manual order&rdquo; to rearrange items.</p>
                        <form method="POST" action="/admin-registry" id="reorder-form">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                            <input type="hidden" name="bulk_reorder" value="1">
                            <div class="reorder-controls">
                                <p class="reorder-hint">Change position numbers and click "Save Order" to rearrange items. Use ↑↓ for single-step moves.</p>
                                <button type="submit" class="btn btn-save-order" id="save-order-btn" disabled>Save Order</button>
                            </div>
                            <div class="items-list-grid">
                                <?php $position = 1; ?>
                                <?php foreach ($items as $item): ?>
                                    <div class="item-card <?php echo $item['purchased'] ? 'purchased' : ''; ?>" data-purchased="<?php echo $item['purchased'] ? '1' : '0'; ?>" data-default-order="<?php echo $position; ?>">
                                        <div class="item-position">
                                            <label for="pos-<?php echo $item['id']; ?>">Position</label>
                                            <input type="number" name="positions[<?php echo $item['id']; ?>]" id="pos-<?php echo $item['id']; ?>" value="<?php echo $position; ?>" min="1" max="<?php echo count($items); ?>" class="position-input" data-original="<?php echo $position; ?>">
                                        </div>
                                        <?php if ($item['image_url']): ?>
                                            <img src="<?php echo htmlspecialchars($item['image_url']); ?>" alt="<?php echo htmlspecialchars($item['title']); ?>" class="item-image">
                                        <?php endif; ?>
                                        <div class="item-content">
                                            <div class="item-title">
                                                <?php echo htmlspecialchars($item['title']); ?>
                                                <?php if ($item['purchased']): ?>
                                                    <span class="purchased-badge">Purchased</span>
                                                <?php endif; ?>
                                                <?php if (!empty($item['most_wanted'])): ?>
                                                    <span class="most-wanted-badge">Most Wanted</span>
                                                <?php endif; ?>
                                                <?php if (!$item['published']): ?>
                                                    <span class="unpublished-badge">Unpublished</span>
                                                <?php endif; ?>
                                            </div>
                                            <?php if ($item['description']): ?>
                                                <div class="item-description"><?php echo htmlspecialchars($item['description']); ?></div>
                                            <?php endif; ?>
                                            <?php if ($item['price']): ?>
                                                <div class="item-price">$<?php echo number_format($item['price'], 2); ?></div>
                                            <?php endif; ?>
                                            <div class="item-url">
                                                <a href="<?php echo htmlspecialchars($item['url']); ?>" target="_blank" rel="noopener noreferrer">
                                                    View Item →
                                                </a>
                                            </div>
                                            <div class="item-meta">
                                                Added: <?php echo date('M j, Y', strtotime($item['created_at'])); ?>
                                                <?php if ($item['purchased_by']): ?>
                                                    | Purchased by: <?php echo htmlspecialchars($item['purchased_by']); ?>
                                                <?php endif; ?>
                                            </div>
                                            <div class="item-actions">
                                                <button type="submit" form="move-up-form-<?php echo (int) $item['id']; ?>" class="btn-small btn-move" title="Move earlier">↑</button>
                                                <button type="submit" form="move-down-form-<?php echo (int) $item['id']; ?>" class="btn-small btn-move" title="Move later">↓</button>
                                                <a href="/admin-registry?edit=<?php echo $item['id']; ?>" class="btn-small btn-edit">
                                                    Edit
                                                </a>
                                                <?php if ($item['purchased']): ?>
                                                    <button type="submit" form="toggle-purchased-form-<?php echo (int) $item['id']; ?>" class="btn-small btn-toggle">
                                                        Mark as Available
                                                    </button>
                                                <?php else: ?>
                                                    <button type="button" class="btn-small btn-toggle js-open-purchase-modal"
                                                            data-item-id="<?php echo (int) $item['id']; ?>"
                                                            data-item-title="<?php echo htmlspecialchars($item['title']); ?>">
                                                        Mark as Purchased
                                                    </button>
                                                <?php endif; ?>
                                                <button type="submit" form="toggle-most-wanted-form-<?php echo (int) $item['id']; ?>" class="btn-small <?php echo !empty($item['most_wanted']) ? 'btn-most-wanted-active' : 'btn-most-wanted'; ?>">
                                                    <?php echo !empty($item['most_wanted']) ? '★ Most Wanted' : '☆ Most Wanted'; ?>
                                                </button>
                                                <button type="button" class="btn-small btn-delete js-delete-item"
                                                        data-item-id="<?php echo (int) $item['id']; ?>"
                                                        data-item-title="<?php echo htmlspecialchars($item['title']); ?>">
                                                    Delete
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                    <?php $position++; ?>
                                <?php endforeach; ?>
                            </div>
                        </form>
                        <?php foreach ($items as $item): ?>
                            <?php if ($item['purchased']): ?>
                                <?php $renderItemActionForm('toggle-purchased-form-' . (int) $item['id'], '/admin-registry', 'toggle_purchased', (int) $item['id']); ?>
                            <?php endif; ?>
                            <?php $renderItemActionForm('toggle-most-wanted-form-' . (int) $item['id'], '/admin-registry', 'toggle_most_wanted', (int) $item['id']); ?>
                            <?php $renderItemActionForm('move-up-form-' . (int) $item['id'], '/admin-registry', 'move_up', (int) $item['id']); ?>
                            <?php $renderItemActionForm('move-down-form-' . (int) $item['id'], '/admin-registry', 'move_down', (int) $item['id']); ?>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </main>
    <?php if ($authenticated): ?>
    <!-- Admin-side mark-as-purchased modal (no Turnstile; already authenticated) -->
    <div id="admin-purchase-modal" class="modal">
        <div class="modal-content">
            <span class="modal-close" id="admin-purchase-modal-close">&times;</span>
            <h3>Mark Item as Purchased</h3>
            <p id="admin-purchase-modal-item" style="font-family: 'Cinzel', serif; color: var(--color-dark); font-weight: bold; margin-bottom: 1rem;"></p>
            <form method="POST" action="/admin-registry" id="admin-purchase-form">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                <input type="hidden" name="admin_mark_purchased" value="1">
                <input type="hidden" name="item_id" id="admin-purchase-item-id">
                <div class="form-group">
                    <label for="admin-purchaser-name">Purchaser Name (optional)</label>
                    <input type="text" id="admin-purchaser-name" name="purchaser_name" maxlength="255" placeholder="Who it's from">
                </div>
                <div class="form-group">
                    <label for="admin-purchaser-message">Message (optional)</label>
                    <textarea id="admin-purchaser-message" name="purchase_message" rows="3" maxlength="2000" placeholder="Note that came with the gift"></textarea>
                </div>
                <div class="modal-actions">
                    <button type="submit" class="btn">Mark as Purchased</button>
                    <button type="button" class="btn btn-secondary" id="admin-purchase-modal-cancel">Cancel</button>
                </div>
            </form>
        </div>
    </div>
    <script>
        (function() {
            const modal = document.getElementById('admin-purchase-modal');
            if (!modal) return;
            const idInput = document.getElementById('admin-purchase-item-id');
            const nameInput = document.getElementById('admin-purchaser-name');
            const messageInput = document.getElementById('admin-purchaser-message');
            const titleEl = document.getElementById('admin-purchase-modal-item');
            const closeBtn = document.getElementById('admin-purchase-modal-close');
            const cancelBtn = document.getElementById('admin-purchase-modal-cancel');

            function open(itemId, itemTitle) {
                if (idInput) idInput.value = itemId;
                if (titleEl) titleEl.textContent = itemTitle || '';
                if (nameInput) nameInput.value = '';
                if (messageInput) messageInput.value = '';
                modal.style.display = 'block';
                setTimeout(function() { if (nameInput) nameInput.focus(); }, 50);
            }
            function close() { modal.style.display = 'none'; }

            document.querySelectorAll('.js-open-purchase-modal').forEach(function(btn) {
                btn.addEventListener('click', function(e) {
                    e.preventDefault();
                    open(btn.dataset.itemId, btn.dataset.itemTitle);
                });
            });

            if (closeBtn) closeBtn.addEventListener('click', close);
            if (cancelBtn) cancelBtn.addEventListener('click', close);
            modal.addEventListener('click', function(e) {
                if (e.target === modal) close();
            });
            document.addEventListener('keydown', function(e) {
                if (e.key === 'Escape' && modal.style.display === 'block') close();
            });
        })();

        // Inline delete: remove the item card without a full page reload so
        // the admin doesn't lose scroll position when pruning the list.
        (function() {
            document.querySelectorAll('.js-delete-item').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    const itemId = parseInt(btn.dataset.itemId, 10);
                    const title = btn.dataset.itemTitle || 'this item';
                    if (!itemId) return;
                    if (!confirm('Delete "' + title + '"? This cannot be undone.')) return;

                    btn.disabled = true;
                    const originalText = btn.textContent;
                    btn.textContent = 'Deleting…';

                    fetch('/api/delete-registry-item.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ item_id: itemId })
                    })
                    .then(function(resp) {
                        return resp.json().then(function(data) { return { ok: resp.ok, data: data }; });
                    })
                    .then(function(result) {
                        if (result.ok && result.data && result.data.success) {
                            const card = btn.closest('.item-card');
                            if (card) {
                                card.style.transition = 'opacity 150ms ease';
                                card.style.opacity = '0';
                                setTimeout(function() {
                                    card.remove();
                                    document.dispatchEvent(new CustomEvent('registry-item-removed', {
                                        detail: { itemId: itemId }
                                    }));
                                }, 150);
                            }
                        } else {
                            const msg = (result.data && result.data.error) ? result.data.error : 'Delete failed';
                            alert(msg);
                            btn.disabled = false;
                            btn.textContent = originalText;
                        }
                    })
                    .catch(function() {
                        alert('Network error — could not delete item');
                        btn.disabled = false;
                        btn.textContent = originalText;
                    });
                });
            });
        })();
    </script>
    <?php endif; ?>
    <script>
        // Add Item form fold/unfold
        (function() {
            const ADD_ITEM_COLLAPSED_KEY = 'admin-registry-add-item-collapsed';
            const container = document.getElementById('add-item-form-container');
            const toggle = document.getElementById('add-item-form-toggle');
            const body = document.getElementById('add-item-form-body');
            if (!container || !toggle || !body) return;

            // Force expanded when editing an existing item so the form is visible.
            const isEditing = container.querySelector('input[name="item_id"]') !== null;

            function setCollapsed(collapsed) {
                container.classList.toggle('collapsed', collapsed);
                toggle.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
                try {
                    localStorage.setItem(ADD_ITEM_COLLAPSED_KEY, collapsed ? '1' : '0');
                } catch (e) {}
            }

            function isCollapsed() {
                try {
                    return localStorage.getItem(ADD_ITEM_COLLAPSED_KEY) === '1';
                } catch (e) {
                    return false;
                }
            }

            setCollapsed(isEditing ? false : isCollapsed());
            toggle.addEventListener('click', function() {
                setCollapsed(!container.classList.contains('collapsed'));
            });
        })();

        // Price band table fold/unfold
        (function() {
            const PRICE_BAND_COLLAPSED_KEY = 'admin-registry-price-bands-collapsed';
            const container = document.querySelector('.price-band-table-container');
            const toggle = document.getElementById('price-band-toggle');
            const body = document.getElementById('price-band-body');
            if (!container || !toggle || !body) return;

            function setCollapsed(collapsed) {
                container.classList.toggle('collapsed', collapsed);
                toggle.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
                try {
                    localStorage.setItem(PRICE_BAND_COLLAPSED_KEY, collapsed ? '1' : '0');
                } catch (e) {}
            }

            function isCollapsed() {
                try {
                    return localStorage.getItem(PRICE_BAND_COLLAPSED_KEY) === '1';
                } catch (e) {
                    return false;
                }
            }

            setCollapsed(isCollapsed());
            toggle.addEventListener('click', function() {
                setCollapsed(!container.classList.contains('collapsed'));
            });
        })();

        // Recent Purchases: fold/unfold and bulk unmark wiring
        (function() {
            const registryCsrfToken = <?php echo json_encode($csrfToken, JSON_HEX_TAG | JSON_HEX_AMP); ?>;
            const RP_COLLAPSED_KEY = 'admin-registry-recent-purchases-collapsed';
            const container = document.querySelector('.recent-purchases-container');
            const toggle = document.getElementById('recent-purchases-toggle');
            const body = document.getElementById('recent-purchases-body');
            if (container && toggle && body) {
                function setCollapsed(collapsed) {
                    container.classList.toggle('collapsed', collapsed);
                    toggle.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
                    try { localStorage.setItem(RP_COLLAPSED_KEY, collapsed ? '1' : '0'); } catch (e) {}
                }
                function isCollapsed() {
                    try { return localStorage.getItem(RP_COLLAPSED_KEY) === '1'; } catch (e) { return false; }
                }
                setCollapsed(isCollapsed());
                toggle.addEventListener('click', function() {
                    setCollapsed(!container.classList.contains('collapsed'));
                });
            }

            const selectAll = document.getElementById('select-all-purchases');
            const bulkBtn = document.getElementById('bulk-unmark-btn');
            const checkboxes = document.querySelectorAll('.rp-checkbox');
            function refreshBulkState() {
                if (!bulkBtn) return;
                const anyChecked = Array.from(checkboxes).some(c => c.checked);
                bulkBtn.disabled = !anyChecked;
            }
            if (selectAll) {
                selectAll.addEventListener('change', function() {
                    checkboxes.forEach(c => { c.checked = selectAll.checked; });
                    refreshBulkState();
                });
            }
            checkboxes.forEach(c => c.addEventListener('change', function() {
                if (!c.checked && selectAll) selectAll.checked = false;
                refreshBulkState();
            }));
            refreshBulkState();

            // Inline edit of purchased_by name
            const nameInputs = document.querySelectorAll('.rp-name-input');
            nameInputs.forEach(function(input) {
                if (input.readOnly) return;
                const status = input.parentElement.querySelector('.rp-name-status');

                function setStatus(text, cls) {
                    if (!status) return;
                    status.textContent = text;
                    status.className = 'rp-name-status' + (cls ? ' ' + cls : '');
                }

                function saveIfChanged() {
                    const current = input.value.trim();
                    const original = (input.dataset.original || '').trim();
                    if (current === original) {
                        setStatus('', '');
                        return;
                    }
                    setStatus('Saving…', 'rp-status-saving');
                    fetch('/api/update-purchaser.php', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-Token': registryCsrfToken
                        },
                        body: JSON.stringify({
                            item_id: parseInt(input.dataset.itemId, 10),
                            purchaser_name: current
                        })
                    })
                    .then(function(resp) {
                        return resp.json().then(function(data) { return { ok: resp.ok, data: data }; });
                    })
                    .then(function(result) {
                        if (result.ok && result.data && result.data.success) {
                            input.dataset.original = current;
                            input.classList.toggle('rp-name-input-empty', current === '');
                            const row = input.closest('tr');
                            if (row) row.classList.toggle('rp-noname', current === '');
                            setStatus('Saved ✓', 'rp-status-saved');
                            setTimeout(function() { setStatus('', ''); }, 2000);
                        } else {
                            const msg = (result.data && result.data.error) ? result.data.error : 'Error';
                            setStatus(msg, 'rp-status-error');
                        }
                    })
                    .catch(function() {
                        setStatus('Network error', 'rp-status-error');
                    });
                }

                input.addEventListener('blur', saveIfChanged);
                input.addEventListener('keydown', function(e) {
                    if (e.key === 'Enter') {
                        e.preventDefault(); // don't submit the bulk-unmark form
                        input.blur();       // triggers saveIfChanged
                    } else if (e.key === 'Escape') {
                        input.value = input.dataset.original || '';
                        input.blur();
                        setStatus('', '');
                    }
                });
            });
        })();

        // Items list sort + filter (client-side, persisted)
        (function() {
            const SORT_KEY = 'admin-registry-items-sort';
            const FILTER_KEY = 'admin-registry-items-filter-available';
            const list = document.getElementById('items-list');
            const sortSelect = document.getElementById('items-sort');
            const filterCheckbox = document.getElementById('items-filter-available');
            const grid = list ? list.querySelector('.items-list-grid') : null;
            const countEl = document.getElementById('items-visible-count');
            if (!list || !sortSelect || !filterCheckbox || !grid) return;

            let cards = Array.from(grid.querySelectorAll('.item-card'));
            let totalCount = cards.length;

            function applySort(mode) {
                let ordered;
                if (mode === 'available-first') {
                    ordered = cards.slice().sort(function (a, b) {
                        const ap = a.dataset.purchased === '1' ? 1 : 0;
                        const bp = b.dataset.purchased === '1' ? 1 : 0;
                        if (ap !== bp) return ap - bp;
                        return parseInt(a.dataset.defaultOrder, 10) - parseInt(b.dataset.defaultOrder, 10);
                    });
                } else {
                    ordered = cards.slice().sort(function (a, b) {
                        return parseInt(a.dataset.defaultOrder, 10) - parseInt(b.dataset.defaultOrder, 10);
                    });
                }
                ordered.forEach(function (card) { grid.appendChild(card); });
                list.classList.toggle('sort-active', mode !== 'default');
            }

            function applyFilter(active) {
                let visible = 0;
                cards.forEach(function (card) {
                    const hide = active && card.dataset.purchased === '1';
                    card.classList.toggle('filtered-out', hide);
                    if (!hide) visible++;
                });
                list.classList.toggle('filter-active', active);
                if (countEl) {
                    countEl.textContent = active
                        ? 'Showing ' + visible + ' of ' + totalCount + ' items'
                        : '';
                }
            }

            let initialSort = 'default';
            try {
                const saved = localStorage.getItem(SORT_KEY);
                if (saved === 'available-first') initialSort = 'available-first';
            } catch (e) {}
            let initialFilter = false;
            try {
                initialFilter = localStorage.getItem(FILTER_KEY) === '1';
            } catch (e) {}

            sortSelect.value = initialSort;
            filterCheckbox.checked = initialFilter;
            applySort(initialSort);
            applyFilter(initialFilter);

            sortSelect.addEventListener('change', function () {
                const mode = sortSelect.value;
                try { localStorage.setItem(SORT_KEY, mode); } catch (e) {}
                applySort(mode);
            });
            filterCheckbox.addEventListener('change', function () {
                const active = filterCheckbox.checked;
                try { localStorage.setItem(FILTER_KEY, active ? '1' : '0'); } catch (e) {}
                applyFilter(active);
            });

            // Re-sync after a card is removed in place (e.g., delete) so the
            // filter count stays accurate without a page reload.
            document.addEventListener('registry-item-removed', function () {
                cards = Array.from(grid.querySelectorAll('.item-card'));
                totalCount = cards.length;
                applyFilter(filterCheckbox.checked);
            });
        })();

        // Reorder position inputs
        (function() {
            const saveBtn = document.getElementById('save-order-btn');
            const positionInputs = document.querySelectorAll('.position-input');
            if (!saveBtn || positionInputs.length === 0) return;

            function checkChanges() {
                let hasChanges = false;
                positionInputs.forEach(input => {
                    if (input.value !== input.dataset.original) {
                        input.classList.add('changed');
                        hasChanges = true;
                    } else {
                        input.classList.remove('changed');
                    }
                });
                saveBtn.disabled = !hasChanges;
            }

            positionInputs.forEach(input => {
                input.addEventListener('input', checkChanges);
                input.addEventListener('change', checkChanges);
            });
        })();

        // Form data persistence to prevent data loss on session timeout
        (function() {
            const FORM_STORAGE_KEY = 'admin-registry-form-data';
            const form = document.getElementById('item-form');
            
            if (!form) return;
            
            // Don't auto-save if editing an existing item (it's already saved)
            const isEditing = form.querySelector('input[name="item_id"]') !== null;
            
            // Save form data to localStorage
            function saveFormData() {
                if (isEditing) return; // Don't save when editing
                
                const formData = {
                    title: document.getElementById('title')?.value || '',
                    description: document.getElementById('description')?.value || '',
                    url: document.getElementById('url')?.value || '',
                    image_url: document.getElementById('image_url')?.value || '',
                    price: document.getElementById('price')?.value || '',
                    published: document.getElementById('published')?.value || '1',
                    most_wanted: document.getElementById('most_wanted')?.value || '0'
                };
                
                // Only save if at least one field has content
                const hasContent = Object.values(formData).some(val => val.trim() !== '');
                if (hasContent) {
                    localStorage.setItem(FORM_STORAGE_KEY, JSON.stringify(formData));
                } else {
                    localStorage.removeItem(FORM_STORAGE_KEY);
                }
            }
            
            // Restore form data from localStorage
            function restoreFormData() {
                if (isEditing) return; // Don't restore when editing
                
                const saved = localStorage.getItem(FORM_STORAGE_KEY);
                if (!saved) return;
                
                try {
                    const formData = JSON.parse(saved);
                    const hasContent = Object.entries(formData).some(([key, val]) => {
                        if (key === 'published') return val !== undefined && val !== '';
                        return val && typeof val === 'string' && val.trim() !== '';
                    });
                    
                    if (hasContent) {
                        // Check if form is already filled (user might have manually entered data)
                        const title = document.getElementById('title')?.value || '';
                        const url = document.getElementById('url')?.value || '';
                        
                        // Only restore if form is empty
                        if (!title && !url) {
                            if (formData.title) document.getElementById('title').value = formData.title;
                            if (formData.description) document.getElementById('description').value = formData.description;
                            if (formData.url) document.getElementById('url').value = formData.url;
                            if (formData.image_url) document.getElementById('image_url').value = formData.image_url;
                            if (formData.price) document.getElementById('price').value = formData.price;
                            if (formData.published) {
                                const publishedSelect = document.getElementById('published');
                                if (publishedSelect) publishedSelect.value = formData.published;
                            }
                            if (formData.most_wanted) {
                                const mostWantedSelect = document.getElementById('most_wanted');
                                if (mostWantedSelect) mostWantedSelect.value = formData.most_wanted;
                            }
                            
                            // Show a notice that data was restored
                            const notice = document.createElement('div');
                            notice.className = 'alert alert-info';
                            notice.style.marginTop = '1rem';
                            notice.style.padding = '0.75rem 1rem';
                            notice.style.backgroundColor = '#d1ecf1';
                            notice.style.border = '1px solid #bee5eb';
                            notice.style.borderRadius = '4px';
                            notice.style.color = '#0c5460';
                            notice.innerHTML = '<p>⚠️ Your previous form data has been restored. Your session may have expired - please verify your data before submitting.</p>';
                            form.parentElement.insertBefore(notice, form);
                            
                            // Auto-remove notice after 10 seconds
                            setTimeout(() => {
                                if (notice.parentElement) {
                                    notice.remove();
                                }
                            }, 10000);
                        }
                    }
                } catch (e) {
                    console.error('Error restoring form data:', e);
                    localStorage.removeItem(FORM_STORAGE_KEY);
                }
            }
            
            // Clear saved form data
            function clearFormData() {
                localStorage.removeItem(FORM_STORAGE_KEY);
            }
            
            // Auto-save on input changes (debounced)
            let saveTimeout;
            const inputs = form.querySelectorAll('input, textarea, select');
            inputs.forEach(input => {
                input.addEventListener('input', () => {
                    clearTimeout(saveTimeout);
                    saveTimeout = setTimeout(saveFormData, 500); // Debounce 500ms
                });
                input.addEventListener('change', () => {
                    clearTimeout(saveTimeout);
                    saveTimeout = setTimeout(saveFormData, 500); // Debounce 500ms
                });
            });
            
            // Clear saved data on successful submission
            form.addEventListener('submit', function(e) {
                // Don't prevent submission, just clear saved data
                clearFormData();
            });
            
            // Restore on page load
            document.addEventListener('DOMContentLoaded', function() {
                restoreFormData();
                
                // Scroll to form when editing
                <?php if ($editItem): ?>
                if (form) {
                    form.scrollIntoView({ behavior: 'smooth', block: 'start' });
                    // Focus on first input
                    const firstInput = form.querySelector('input[type="text"]');
                    if (firstInput) {
                        firstInput.focus();
                    }
                }
                <?php endif; ?>
            });
            
            // Also restore immediately if DOM is already loaded
            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', restoreFormData);
            } else {
                restoreFormData();
            }
        })();
    </script>
</body>
</html>
