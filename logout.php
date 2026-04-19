<?php
session_start();
require_once __DIR__ . '/src/db.php';
date_default_timezone_set('Asia/Manila');
$conn->exec("SET time_zone = '+08:00';");
if (isset($_SESSION['user_id'])) {
    // -------------------------
    // UPDATE LAST USER LOG
    // -------------------------
    $stmt = $conn->prepare("
        UPDATE user_logs
        SET logout_time = NOW()
        WHERE user_id = :user_id
          AND branch_id = :branch_id
          AND logout_time IS NULL
        ORDER BY login_time DESC
        LIMIT 1
    ");
    $stmt->execute([
        ':user_id' => $_SESSION['user_id'],
        ':branch_id' => $_SESSION['branch_id']
    ]);
}

// -------------------------
// DESTROY SESSION
// -------------------------
session_unset();
session_destroy();

// Redirect to login page
header("Location:  login.php");
exit;
