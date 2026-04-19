<?php 
require_once __DIR__ . '/src/db.php';
session_start();

// Redirect already logged-in users
if (isset($_SESSION['user_id'])) {
    if ($_SESSION['role_id'] == 1) {
        header("Location: index.php");
    } elseif ($_SESSION['role_id'] == 2) {
        header("Location: /public/pos.php");
    }
    exit;
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $branch_id = 1; // Hardcode for backoffice login

    if ($username === '' || $password === '') {
        $error = "Please enter username and password.";
    } else {
        // Fetch user
        $stmt = $conn->prepare("
            SELECT id, username, password, role_id, full_name, is_active
            FROM users 
            WHERE username = :username AND is_active = 1
            LIMIT 1
        ");
        $stmt->execute([':username' => $username]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($user && password_verify($password, $user['password'])) {

            // ------------------------------------
            // ✔ CHECK BRANCH ACCESS VALIDATION
            // ------------------------------------
            $access_stmt = $conn->prepare("SELECT branch_id FROM user_branch_access WHERE user_id = ?");
            $access_stmt->execute([$user['id']]);
            $accessible_branches = $access_stmt->fetchAll(PDO::FETCH_COLUMN);

            // Admins (role_id 1) get access to all branches.
            $is_admin = ($user['role_id'] == 1);
            $has_access = in_array($branch_id, $accessible_branches);

            if (!$is_admin && !$has_access) {
                $error = "❌ Access Denied: You do not have permission to use this branch.";
            } else {

                // ------------------------------------
                // ✔ SET SESSION
                // ------------------------------------
                $_SESSION['user_id'] = $user['id'];
                $_SESSION['username'] = $user['username'];
                $_SESSION['role_id'] = $user['role_id'];
                $_SESSION['full_name'] = $user['full_name'];
                $_SESSION['branch_id'] = $branch_id;

                // ------------------------------------
                // ✔ INSERT USER LOG
                // ------------------------------------
                $stmt = $conn->prepare("
                    INSERT INTO user_logs (user_id, branch_id, login_time, ip_address)
                    VALUES (:user_id, :branch_id, NOW(), :ip_address)
                ");
                $stmt->execute([
                    ':user_id' => $user['id'],
                    ':branch_id' => $branch_id,
                    ':ip_address' => $_SERVER['REMOTE_ADDR']
                ]);

                // ------------------------------------
                // ✔ REDIRECT
                // ------------------------------------
                if ($user['role_id'] == 1) {
                    header("Location: index.php");
                } elseif ($user['role_id'] == 2) {
                    header("Location: /public/pos.php");
                } else {
                    header("Location: index.php");
                }
                exit;
            }
        } else {
            $error = "Invalid username or password.";
        }
    }
}


?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Login | KAPPER Industries Corporation</title>
<link rel="icon" type="image/png" href="/public/assets/img/kapper_logo.png">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="/public/assets/css/styles.css" rel="stylesheet">
</head>
<body class="bg-dark d-flex align-items-center justify-content-center vh-100">
<div class="card p-4 shadow-lg bg-black text-light" style="width:100%; max-width:400px;">
    <div class="text-center mb-3">
        <img src="/public/assets/img/kapper_logo.png" alt="KAPPER" style="height:60px;">
        <h4 class="fw-bold mt-3 text-light">KAPPER Industries Corporation</h4>
    </div>

    <?php if (!empty($error)): ?>
        <div class="alert alert-danger text-center"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <form id="loginForm" method="POST" action="">
        <div class="mb-3">
            <label for="username" class="form-label">Username</label>
            <input type="text" name="username" id="username" class="form-control bg-dark text-light border-secondary" required>
        </div>
        <div class="mb-3">
            <label for="password" class="form-label">Password</label>
            <input type="password" name="password" id="password" class="form-control bg-dark text-light border-secondary" required>
        </div>
        <button type="submit" class="btn btn-warning w-100 fw-bold mt-4">Login</button>
    </form>

    
</div>

<script>
// Client-side validation
document.getElementById('loginForm').addEventListener('submit', function(e){
    const username = document.getElementById('username').value.trim();
    const password = document.getElementById('password').value.trim();

    if(username === '' || password === ''){
        e.preventDefault();
        alert('Please enter username and password.');
    }
});
</script>
</body>
</html>
