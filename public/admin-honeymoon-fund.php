<?php
require_once __DIR__ . '/../private/config.php';
require_once __DIR__ . '/../private/db.php';
require_once __DIR__ . '/../private/admin_auth.php';
require_once __DIR__ . '/../private/admin_sample.php';

session_start();

$error = '';
$success = '';
$sampleMode = isAdminSampleMode();
['authenticated' => $authenticated, 'error' => $error] = adminPageAuth(\Wedding\AdminArea::Registry, '/admin-honeymoon-fund');

$fundPost = !$sampleMode && $authenticated && $_SERVER['REQUEST_METHOD'] === 'POST';
$saveContribution = $fundPost && isset($_POST['amount']);
$toggleVisibility = $fundPost && isset($_POST['toggle_visibility']);
$deleteContribution = $fundPost && isset($_POST['delete']);
if ($saveContribution || $toggleVisibility || $deleteContribution) {
    adminExitWithRejectionIfAny(
        adminVerifyRequest(adminSubmittedFormCsrfToken()),
        'Manage Honeymoon Fund',
        '/admin-honeymoon-fund',
        'Return to Honeymoon Fund Manager',
    );
}

// Handle adding new contribution or updating existing contribution
if ($saveContribution) {
    try {
        $pdo = getDbConnection();
        $contributionId = $_POST['contribution_id'] ?? null;
        $amount = floatval($_POST['amount'] ?? 0);
        $contributorName = trim($_POST['contributor_name'] ?? '');

        if ($amount <= 0) {
            $error = 'Amount must be greater than 0.';
        } else {
            if ($contributionId) {
                // Update existing contribution
                $stmt = $pdo->prepare("
                    UPDATE honeymoon_fund_contributions
                    SET amount = ?, contributor_name = ?
                    WHERE id = ?
                ");
                $stmt->execute([
                    $amount,
                    $contributorName ?: null,
                    $contributionId
                ]);
                $success = 'Contribution updated successfully!';
            } else {
                // Insert new contribution
                $stmt = $pdo->prepare("
                    INSERT INTO honeymoon_fund_contributions (amount, contributor_name)
                    VALUES (?, ?)
                ");
                $stmt->execute([
                    $amount,
                    $contributorName ?: null
                ]);
                $success = 'Contribution added successfully!';
            }
        }
    } catch (Exception $e) {
        $error = 'Error saving contribution: ' . htmlspecialchars($e->getMessage());
    }
}

// Handle toggling fund visibility
if ($toggleVisibility) {
    try {
        $pdo = getDbConnection();
        $stmt = $pdo->prepare("SELECT setting_value FROM site_settings WHERE setting_key = 'honeymoon_fund_visible'");
        $stmt->execute();
        $row = $stmt->fetch();
        $currentValue = $row ? $row['setting_value'] : '1';
        $newValue = $currentValue === '1' ? '0' : '1';
        $pdo->prepare("INSERT INTO site_settings (setting_key, setting_value) VALUES ('honeymoon_fund_visible', ?) ON DUPLICATE KEY UPDATE setting_value = ?")->execute([$newValue, $newValue]);
        $success = $newValue === '1' ? 'Honeymoon fund is now visible on the registry page.' : 'Honeymoon fund is now hidden from the registry page.';
    } catch (Exception $e) {
        $error = 'Error updating visibility: ' . htmlspecialchars($e->getMessage());
    }
}

// Handle deleting contribution
if ($deleteContribution) {
    try {
        $pdo = getDbConnection();
        $stmt = $pdo->prepare("DELETE FROM honeymoon_fund_contributions WHERE id = ?");
        $stmt->execute([$_POST['delete']]);
        $success = 'Contribution deleted successfully!';
    } catch (Exception $e) {
        $error = 'Error deleting contribution: ' . htmlspecialchars($e->getMessage());
    }
}

// Fetch contribution for editing
$editContribution = null;
if ($sampleMode && isset($_GET['edit'])) {
    foreach (getSampleHoneymoonFundContributions() as $sampleContribution) {
        if ((int) $sampleContribution['id'] === (int) $_GET['edit']) {
            $editContribution = $sampleContribution;
            break;
        }
    }
} elseif ($authenticated && isset($_GET['edit'])) {
    try {
        $pdo = getDbConnection();
        $stmt = $pdo->prepare("SELECT * FROM honeymoon_fund_contributions WHERE id = ?");
        $stmt->execute([$_GET['edit']]);
        $editContribution = $stmt->fetch();
        if (!$editContribution) {
            $error = 'Contribution not found.';
            $editContribution = null;
        }
    } catch (Exception $e) {
        $error = 'Error loading contribution: ' . htmlspecialchars($e->getMessage());
        $editContribution = null;
    }
}

// Fetch all contributions if authenticated
$contributions = [];
$totalAmount = 0;
$fundVisible = true;
if ($sampleMode) {
    $contributions = getSampleHoneymoonFundContributions();
    $totalAmount = array_sum(array_column($contributions, 'amount'));
} elseif ($authenticated) {
    try {
        $pdo = getDbConnection();
        $stmt = $pdo->query("
            SELECT id, amount, contributor_name, created_at
            FROM honeymoon_fund_contributions
            ORDER BY created_at DESC
        ");
        $contributions = $stmt->fetchAll();

        // Calculate total
        $stmt = $pdo->query("
            SELECT COALESCE(SUM(amount), 0) as total
            FROM honeymoon_fund_contributions
        ");
        $result = $stmt->fetch();
        $totalAmount = $result['total'] ?? 0;

        // Fetch visibility setting
        $stmt = $pdo->prepare("SELECT setting_value FROM site_settings WHERE setting_key = 'honeymoon_fund_visible'");
        $stmt->execute();
        $row = $stmt->fetch();
        $fundVisible = $row ? $row['setting_value'] === '1' : true;
    } catch (Exception $e) {
        $error = 'Error loading contributions: ' . htmlspecialchars($e->getMessage());
    }
}

$csrfToken = ($authenticated && !$sampleMode) ? adminCsrf()->token() : '';
$page_title = "Manage Honeymoon Fund - " . content('couple_names', 'Our Wedding');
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
    <?php include __DIR__ . '/includes/admin_menu.php'; ?>
    <style>
        .admin-container {
            max-width: 1200px;
            margin: 2rem auto;
            padding: 2rem;
        }
        .admin-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 2rem;
        }
        .total-summary {
            background-color: var(--color-light);
            padding: 1.5rem;
            border-radius: 8px;
            margin-bottom: 2rem;
            text-align: center;
        }
        .total-summary h2 {
            color: var(--color-green);
            margin-bottom: 0.5rem;
        }
        .total-amount {
            font-size: 2.5rem;
            font-weight: bold;
            color: var(--color-green);
        }
        .contributions-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 2rem;
            background-color: var(--color-surface);
            box-shadow: 0 2px 10px var(--color-shadow);
        }
        .contributions-table th,
        .contributions-table td {
            padding: 1rem;
            text-align: left;
            border-bottom: 1px solid var(--color-border);
        }
        .contributions-table th {
            background-color: var(--color-green);
            color: white;
            font-family: 'Cinzel', serif;
        }
        .contributions-table tr:hover {
            background-color: var(--color-light);
        }
        .actions-cell {
            white-space: nowrap;
        }
        .actions-cell form {
            display: inline;
        }
        .btn-small {
            padding: 0.4rem 0.8rem;
            font-size: 0.9rem;
            margin-right: 0.5rem;
        }
        .btn-edit {
            background-color: var(--color-green);
            color: white;
        }
        .btn-delete {
            background-color: #dc3545;
            color: white;
        }
        .btn-delete:hover {
            background-color: #c82333;
        }
        .form-container {
            background-color: var(--color-surface);
            padding: 2rem;
            border-radius: 8px;
            box-shadow: 0 2px 10px var(--color-shadow);
            margin-bottom: 2rem;
        }
        .visibility-toggle {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 1rem;
            padding: 1rem 1.5rem;
            background-color: var(--color-surface);
            border-radius: 8px;
            box-shadow: 0 2px 10px var(--color-shadow);
            margin-bottom: 2rem;
            flex-wrap: wrap;
        }
        .visibility-status {
            font-family: 'Crimson Text', serif;
            font-size: 1.1rem;
        }
        .visibility-status.visible {
            color: var(--color-green);
            font-weight: bold;
        }
        .visibility-status.hidden {
            color: var(--color-text-muted);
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
        .form-actions {
            display: flex;
            gap: 1rem;
            flex-wrap: wrap;
            margin-top: 1rem;
        }
    </style>
</head>
<body>
    <main class="page-container">
        <div class="admin-container">
            <?php renderAdminSampleBanner('Honeymoon Fund Sample Mode'); ?>
            <div class="back-to-site">
                <a href="/">← Back to Main Site</a>
            </div>

            <?php if (!$authenticated): ?>
                <div class="form-container">
                    <h1 class="page-title">Manage Honeymoon Fund</h1>
                    <?php if ($error): ?>
                        <div class="alert alert-error">
                            <p><?php echo htmlspecialchars($error); ?></p>
                        </div>
                    <?php endif; ?>
                    <form method="POST" action="/admin-honeymoon-fund">
                        <div class="form-group required">
                            <label for="password">Password</label>
                            <input type="password" id="password" name="password" required autofocus>
                        </div>
                        <button type="submit" class="btn">Login</button>
                    </form>
                </div>
            <?php else: ?>
                <div class="admin-header">
                    <h1 class="page-title">Manage Honeymoon Fund</h1>
                    <div>
                        <a href="/admin-honeymoon-fund?logout=1" class="btn btn-secondary">Logout</a>
                    </div>
                </div>

                <?php if ($error): ?>
                    <div class="alert alert-error">
                        <p><?php echo htmlspecialchars($error); ?></p>
                    </div>
                <?php endif; ?>

                <?php if ($success): ?>
                    <div class="alert alert-success">
                        <p><?php echo htmlspecialchars($success); ?></p>
                    </div>
                <?php endif; ?>

                <div class="total-summary">
                    <h2>Total Contributions</h2>
                    <p class="total-amount">$<?php echo number_format($totalAmount, 2); ?></p>
                </div>

                <div class="visibility-toggle">
                    <span class="visibility-status <?php echo $fundVisible ? 'visible' : 'hidden'; ?>">
                        <?php echo $fundVisible ? 'Visible on registry page' : 'Hidden from registry page'; ?>
                    </span>
                    <form method="POST" action="<?php echo htmlspecialchars(adminUrl('/admin-honeymoon-fund')); ?>">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                        <input type="hidden" name="toggle_visibility" value="1">
                        <button type="submit" class="btn btn-small <?php echo $fundVisible ? 'btn-hide' : 'btn-show'; ?>">
                            <?php echo $fundVisible ? 'Hide from Registry' : 'Show on Registry'; ?>
                        </button>
                    </form>
                </div>

                <div class="form-container">
                    <h2><?php echo $editContribution ? 'Edit Contribution' : 'Add New Contribution'; ?></h2>
                    <form method="POST" action="<?php echo htmlspecialchars(adminUrl('/admin-honeymoon-fund')); ?>">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                        <?php if ($editContribution): ?>
                            <input type="hidden" name="contribution_id" value="<?php echo htmlspecialchars($editContribution['id']); ?>">
                        <?php endif; ?>

                        <div class="form-group required">
                            <label for="amount">Amount</label>
                            <input type="number" id="amount" name="amount" step="0.01" min="0.01" required
                                   value="<?php echo htmlspecialchars($editContribution['amount'] ?? ''); ?>">
                        </div>

                        <div class="form-group">
                            <label for="contributor_name">Contributor Name (optional)</label>
                            <input type="text" id="contributor_name" name="contributor_name"
                                   value="<?php echo htmlspecialchars($editContribution['contributor_name'] ?? ''); ?>">
                        </div>

                        <div class="form-actions">
                            <button type="submit" class="btn"><?php echo $editContribution ? 'Update Contribution' : 'Add Contribution'; ?></button>
                            <?php if ($editContribution): ?>
                                <a href="/admin-honeymoon-fund" class="btn btn-secondary">Cancel</a>
                            <?php endif; ?>
                        </div>
                    </form>
                </div>

                <?php if (!empty($contributions)): ?>
                    <div class="form-container">
                        <h2>All Contributions</h2>
                        <table class="contributions-table">
                            <thead>
                                <tr>
                                    <th>ID</th>
                                    <th>Amount</th>
                                    <th>Contributor</th>
                                    <th>Date</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($contributions as $contribution): ?>
                                    <tr>
                                        <td><?php echo htmlspecialchars($contribution['id']); ?></td>
                                        <td>$<?php echo number_format($contribution['amount'], 2); ?></td>
                                        <td><?php echo htmlspecialchars($contribution['contributor_name'] ?? '—'); ?></td>
                                        <td><?php echo date('M j, Y g:i A', strtotime($contribution['created_at'])); ?></td>
                                        <td class="actions-cell">
                                            <a href="/admin-honeymoon-fund?edit=<?php echo $contribution['id']; ?>" class="btn btn-small btn-edit">Edit</a>
                                            <form method="POST" action="<?php echo htmlspecialchars(adminUrl('/admin-honeymoon-fund')); ?>" onsubmit="return confirm('Are you sure you want to delete this contribution?');">
                                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                                                <input type="hidden" name="delete" value="<?php echo htmlspecialchars((string) $contribution['id']); ?>">
                                                <button type="submit" class="btn btn-small btn-delete">Delete</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <div class="form-container">
                        <p>No contributions yet.</p>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </main>
</body>
</html>
