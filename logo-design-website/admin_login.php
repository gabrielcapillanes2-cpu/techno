<?php
session_start();
include 'includes/db.php';

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Check if it's a create default admin request
    if (isset($_POST['create_default_admin'])) {
        $username = 'harold';
        $password = 'harold123';
        $email = 'harold@logostudio.com';
        $password_hash = password_hash($password, PASSWORD_DEFAULT);
        
        $check_sql = "SELECT id FROM admin_users WHERE username = ?";
        $check_stmt = $conn->prepare($check_sql);
        $check_stmt->bind_param("s", $username);
        $check_stmt->execute();
        $check_result = $check_stmt->get_result();
        
        if ($check_result->num_rows === 0) {
            $insert_sql = "INSERT INTO admin_users (username, password_hash, email) VALUES (?, ?, ?)";
            $insert_stmt = $conn->prepare($insert_sql);
            $insert_stmt->bind_param("sss", $username, $password_hash, $email);
            
            if ($insert_stmt->execute()) {
                $error = '<div class="alert alert-success">✅ Default admin account created! Username: admin, Password: admin123</div>';
            } else {
                $error = '<div class="alert alert-error">❌ Error creating admin account</div>';
            }
        } else {
            $error = '<div class="alert alert-error">❌ Admin account already exists!</div>';
        }
    } 
    // Check if it's a login request
    elseif (isset($_POST['username']) && isset($_POST['password'])) {
        $username = sanitize($_POST['username']);
        $password = sanitize($_POST['password']);

        if (empty($username) || empty($password)) {
            $error = '<div class="alert alert-error">Username and password are required!</div>';
        } else {
            // Query for admin
            $sql = "SELECT id, username, password_hash, email FROM admin_users WHERE username = ?";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("s", $username);
            $stmt->execute();
            $result = $stmt->get_result();

            if ($result->num_rows === 1) {
                $admin = $result->fetch_assoc();
                
                // Verify password
                if (password_verify($password, $admin['password_hash'])) {
                    // Create session
                    session_regenerate_id(true);
                    $_SESSION['admin_id'] = $admin['id'];
                    $_SESSION['username'] = $admin['username'];
                    $_SESSION['email'] = $admin['email'];
                    $_SESSION['role'] = 'admin';
                    
                    redirect('admin_dashboard.php');
                } else {
                    $error = '<div class="alert alert-error">Invalid username or password!</div>';
                }
            } else {
                $error = '<div class="alert alert-error">Invalid username or password!</div>';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Login - Logo Design Studio</title>
    <link rel="stylesheet" href="css/style.css">
</head>
<body>
    <div class="auth-container">
        <div class="auth-box admin-login">
            <h2>🔐 Admin Login</h2>
            
            <?php echo $error; ?>

            <form method="POST" action="">
                <div class="form-group">
                    <label for="username">Username</label>
                    <input type="text" id="username" name="username" placeholder="Enter admin username">
                </div>

                <div class="form-group">
                    <label for="password">Password</label>
                    <input type="password" id="password" name="password" placeholder="Enter admin password">
                </div>

                <button type="submit" class="btn-submit">Admin Login</button>
            </form>

            <p class="auth-link"><a href="index.php">← Back to Home</a></p>

            <div class="demo-credentials" style="margin-top: 20px; padding: 15px; background: #f0f0f0; border-radius: 5px;">
                <p><strong>Default Admin Credentials:</strong></p>
                <p>Username: <code>harold</code></p>
                <p>Password: <code>harold123</code></p>
                <p style="font-size: 12px; color: #666; margin-top: 10px;">If credentials don't work, click the button below to create default admin account:</p>
                <form method="POST" style="margin-top: 10px;">
                    <button type="submit" name="create_default_admin" class="btn-secondary" style="width: 100%; padding: 10px; cursor: pointer;">Create Default Admin Account</button>
                </form>
            </div>
        </div>
    </div>
</body>
</html>