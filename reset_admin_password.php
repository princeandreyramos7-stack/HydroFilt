<?php
/**
 * Admin Password Reset Tool
 * Access this via browser to reset the Administrator password
 * DELETE THIS FILE after use for security!
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

// Load database connection
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/database.php';

$message = '';
$success = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $newPassword = $_POST['password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';
    
    if (empty($newPassword)) {
        $message = 'Password cannot be empty!';
    } elseif (strlen($newPassword) < 8) {
        $message = 'Password must be at least 8 characters long!';
    } elseif ($newPassword !== $confirmPassword) {
        $message = 'Passwords do not match!';
    } else {
        try {
            $pdo = getDB();
            
            // Hash the password using bcrypt
            $hashedPassword = password_hash($newPassword, PASSWORD_BCRYPT, ['cost' => 12]);
            
            // Update the Administrator account
            $stmt = $pdo->prepare('UPDATE users SET password_hash = ?, is_active = 1 WHERE id = 1 OR username = "Administrator"');
            $result = $stmt->execute([$hashedPassword]);
            
            if ($result) {
                $success = true;
                $message = 'Password reset successfully! You can now login with username "Administrator" and your new password.';
            } else {
                $message = 'Failed to update password. Please try again.';
            }
        } catch (Exception $e) {
            $message = 'Error: ' . htmlspecialchars($e->getMessage());
        }
    }
}

?><!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Reset Admin Password - HydroFilt</title>
    <style>
        * { box-sizing: border-box; }
        body { 
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; 
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0;
            padding: 20px;
        }
        .container {
            background: white;
            padding: 40px;
            border-radius: 12px;
            box-shadow: 0 10px 40px rgba(0,0,0,0.2);
            max-width: 500px;
            width: 100%;
        }
        h1 {
            color: #333;
            margin: 0 0 10px 0;
            font-size: 28px;
        }
        .subtitle {
            color: #666;
            margin: 0 0 30px 0;
            font-size: 14px;
        }
        .alert {
            padding: 15px;
            border-radius: 6px;
            margin-bottom: 20px;
        }
        .alert-success {
            background: #d4edda;
            border: 1px solid #c3e6cb;
            color: #155724;
        }
        .alert-error {
            background: #f8d7da;
            border: 1px solid #f5c6cb;
            color: #721c24;
        }
        .form-group {
            margin-bottom: 20px;
        }
        label {
            display: block;
            margin-bottom: 8px;
            color: #333;
            font-weight: 600;
            font-size: 14px;
        }
        input[type="password"] {
            width: 100%;
            padding: 12px 15px;
            border: 2px solid #e1e4e8;
            border-radius: 6px;
            font-size: 14px;
            transition: border-color 0.3s;
        }
        input[type="password"]:focus {
            outline: none;
            border-color: #667eea;
        }
        .btn {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            border: none;
            padding: 14px 30px;
            border-radius: 6px;
            font-size: 16px;
            font-weight: 600;
            cursor: pointer;
            width: 100%;
            transition: transform 0.2s, box-shadow 0.2s;
        }
        .btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 5px 20px rgba(102, 126, 234, 0.4);
        }
        .btn:active {
            transform: translateY(0);
        }
        .info-box {
            background: #e7f3ff;
            border-left: 4px solid #2196F3;
            padding: 15px;
            margin-bottom: 20px;
            border-radius: 4px;
        }
        .info-box strong {
            color: #1976D2;
        }
        .password-requirements {
            font-size: 13px;
            color: #666;
            margin-top: 8px;
            padding-left: 20px;
        }
        .password-requirements li {
            margin: 5px 0;
        }
        .footer {
            margin-top: 30px;
            padding-top: 20px;
            border-top: 1px solid #e1e4e8;
            text-align: center;
            font-size: 13px;
            color: #666;
        }
        .footer a {
            color: #667eea;
            text-decoration: none;
        }
        .warning {
            background: #fff3cd;
            border: 1px solid #ffc107;
            color: #856404;
            padding: 15px;
            border-radius: 6px;
            margin-bottom: 20px;
        }
    </style>
</head>
<body>
    <div class="container">
        <h1>🔐 Reset Admin Password</h1>
        <p class="subtitle">HydroFilt Water Quality Monitoring System</p>

        <?php if (!empty($message)): ?>
            <div class="alert <?= $success ? 'alert-success' : 'alert-error' ?>">
                <?= htmlspecialchars($message) ?>
            </div>
        <?php endif; ?>

        <?php if ($success): ?>
            <div class="info-box">
                <strong>✓ Password Updated Successfully!</strong><br>
                You can now <a href="login.php">login here</a> with:<br>
                • Username: <strong>Administrator</strong><br>
                • Password: <strong>(your new password)</strong>
            </div>
            <div class="warning">
                <strong>⚠️ IMPORTANT SECURITY NOTICE:</strong><br>
                Please DELETE this file (<code>reset_admin_password.php</code>) immediately for security reasons!
            </div>
        <?php else: ?>
            <div class="info-box">
                <strong>Account:</strong> Administrator (User ID: 1)<br>
                <strong>Email:</strong> Admin_Hydrofilt@gmail.com<br>
                Set a new password below to regain access.
            </div>

            <form method="POST" action="">
                <div class="form-group">
                    <label for="password">New Password</label>
                    <input type="password" id="password" name="password" required minlength="8" autocomplete="new-password">
                    <ul class="password-requirements">
                        <li>Minimum 8 characters</li>
                        <li>Use a strong, unique password</li>
                    </ul>
                </div>

                <div class="form-group">
                    <label for="confirm_password">Confirm Password</label>
                    <input type="password" id="confirm_password" name="confirm_password" required minlength="8" autocomplete="new-password">
                </div>

                <button type="submit" class="btn">Reset Password</button>
            </form>
        <?php endif; ?>

        <div class="footer">
            <p><a href="login.php">← Back to Login</a></p>
        </div>
    </div>
</body>
</html>
