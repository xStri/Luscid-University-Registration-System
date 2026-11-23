<?php
session_start();
require_once __DIR__ . '/../../db.php';

header('Cache-Control: no-store');

if (($_SESSION['logged_in'] ?? false) !== true || !isset($_SESSION['user_id'])) {
    header('Location: ../../account/login.php');
    exit;
}

$adminId = filter_var($_SESSION['user_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($adminId === false) {
    http_response_code(403);
    exit('Access denied.');
}

$adminStmt = $pdo->prepare('SELECT Admin_ID FROM Admin WHERE Admin_ID=:admin_id');
$adminStmt->execute([':admin_id' => $adminId]);
if (!$adminStmt->fetchColumn()) {
    http_response_code(403);
    exit('Access denied.');
}

if (empty($_SESSION['test_data_reset_csrf'])) {
    $_SESSION['test_data_reset_csrf'] = bin2hex(random_bytes(32));
}

$message = '';
$messageType = '';
$resetComplete = false;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $token = $_POST['csrf_token'] ?? null;
    if (!is_string($token) || !hash_equals($_SESSION['test_data_reset_csrf'], $token)) {
        http_response_code(400);
        $message = 'The request could not be verified. Reload the page and try again.';
        $messageType = 'error';
    } elseif (($_POST['action'] ?? '') !== 'reset_database') {
        http_response_code(400);
        $message = 'The requested action is invalid.';
        $messageType = 'error';
    } elseif (($_POST['confirmation'] ?? '') !== 'RESET TEST DATABASE') {
        http_response_code(400);
        $message = 'Enter RESET TEST DATABASE exactly to confirm the reset.';
        $messageType = 'error';
    } elseif ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'registration_system') {
        http_response_code(500);
        $message = 'The reset was stopped because the connected database is not registration_system.';
        $messageType = 'error';
    } else {
        try {
            $schemaPath = __DIR__ . '/../mysql/init_database.sql';
            $testDataPath = __DIR__ . '/../mysql/insert_test_data.sql';
            foreach ([$schemaPath, $testDataPath] as $sqlPath) {
                $sql = file_get_contents($sqlPath);
                if ($sql === false || trim($sql) === '') {
                    throw new RuntimeException('Unable to read SQL file: ' . basename($sqlPath));
                }
                if ($pdo->exec($sql) === false) {
                    throw new RuntimeException('SQL execution failed for ' . basename($sqlPath));
                }
            }

            $_SESSION = [];
            session_regenerate_id(true);
            $message = 'The database was reset and test data was loaded. All sample accounts use the password "testpass123!".';
            $messageType = 'success';
            $resetComplete = true;
        } catch (PDOException $e) {
            error_log('Test database reset failed: ' . $e->getMessage());
            http_response_code(500);
            $message = 'The database reset failed and may be incomplete. Check the PHP error log.';
            $messageType = 'error';
        } catch (RuntimeException $e) {
            error_log('Test database reset failed: ' . $e->getMessage());
            http_response_code(500);
            $message = 'The database reset failed and may be incomplete. Check the PHP error log.';
            $messageType = 'error';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Reset Test Database</title>
    <link rel="stylesheet" href="../../styles.css">
    <style>
        .reset-card { max-width: 720px; margin: 3rem auto; padding: 2rem; background: #fff; border-radius: 8px; box-shadow: 0 1px 5px #0002; }
        .reset-card p { margin: 1rem 0; line-height: 1.5; }
        .reset-card label { display: grid; gap: .5rem; margin: 1rem 0; font-weight: 600; }
        .reset-card input[type="text"] { max-width: 24rem; padding: .65rem; border: 1px solid #94a3b8; border-radius: 4px; font: inherit; }
        .reset-warning, .reset-message { padding: .8rem 1rem; border-radius: 5px; }
        .reset-warning, .reset-message.error { background: #fee2e2; color: #991b1b; }
        .reset-message.success { background: #dcfce7; color: #166534; }
        .reset-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 1rem; margin-top: 1.25rem; }
    </style>
</head>
<body>
    <header class="banner">
        <div class="logo">Luscid University Portal</div>
        <nav class="menu"><a href="../../dashboard/admin.php">Admin Dashboard</a></nav>
    </header>
    <main class="reset-card">
        <h1>Reset Test Database</h1>
        <?php if ($message !== ''): ?>
            <p class="reset-message <?= htmlspecialchars($messageType, ENT_QUOTES, 'UTF-8') ?>" role="status"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>
        <?php if ($resetComplete): ?>
            <p><a class="btn btn-primary" href="../../account/login.php">Log in with a sample account</a></p>
        <?php else: ?>
            <p class="reset-warning"><strong>Warning:</strong> This permanently deletes all data in <code>registration_system</code>, rebuilds its schema, and loads the sample dataset.</p>
            <p>This action is intended for local development and cannot be undone. All sample accounts use the password <code>testpass123!</code>.</p>
            <form method="post" onsubmit="return confirm('This will permanently erase and replace all registration_system data. Continue?');">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['test_data_reset_csrf'], ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="reset_database">
                <label for="confirmation">Type RESET TEST DATABASE to continue
                    <input id="confirmation" name="confirmation" type="text" autocomplete="off" required>
                </label>
                <div class="reset-actions">
                    <button class="btn btn-danger" type="submit">Reset database and load test data</button>
                    <a href="../../dashboard/admin.php">Cancel</a>
                </div>
            </form>
        <?php endif; ?>
    </main>
</body>
</html>
