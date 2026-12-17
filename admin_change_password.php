
<?php

ini_set("session.use_strict_mode", "1");

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        "httponly" => true,
        "secure" => false,
        "samesite" => "Strict"
    ]);

    session_start();
}

require_once "db.php";

// Admin login protection
if (
    !isset($_SESSION["truthlens_admin"]) ||
    $_SESSION["truthlens_admin"] !== true ||
    empty($_SESSION["admin_id"])
) {
    header("Location: admin_login.php");
    exit;
}

// CSRF token
if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

$message = "";
$error = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $token = $_POST["csrf_token"] ?? "";

    if (
        !is_string($token) ||
        !hash_equals($_SESSION["csrf_token"], $token)
    ) {
        $error = "Invalid security token. Refresh the page.";

    } else {

        $currentPassword = $_POST["current_password"] ?? "";
        $newPassword = $_POST["new_password"] ?? "";
        $confirmPassword = $_POST["confirm_password"] ?? "";

        if (
            $currentPassword === "" ||
            $newPassword === "" ||
            $confirmPassword === ""
        ) {
            $error = "All fields are required.";

        } elseif (strlen($newPassword) < 12) {
            $error = "New password must contain at least 12 characters.";

        } elseif (!hash_equals($newPassword, $confirmPassword)) {
            $error = "New password and confirmation do not match.";

        } elseif ($currentPassword === $newPassword) {
            $error = "New password must be different from current password.";

        } else {

            $adminId = (int)$_SESSION["admin_id"];

            // Verify current password
            $stmt = $conn->prepare(
                "SELECT password_hash
                 FROM admin_users
                 WHERE id = ?
                 LIMIT 1"
            );

            if (!$stmt) {

                $error = "Database error.";

            } else {

                $stmt->bind_param("i", $adminId);
                $stmt->execute();

                $result = $stmt->get_result();
                $admin = $result->fetch_assoc();

                $stmt->close();

                if (
                    !$admin ||
                    !password_verify(
                        $currentPassword,
                        $admin["password_hash"]
                    )
                ) {

                    $error = "Current password is incorrect.";

                } else {

                    // Create secure password hash
                    $newPasswordHash = password_hash(
                        $newPassword,
                        PASSWORD_DEFAULT
                    );

                    // Update database
                    $update = $conn->prepare(
                        "UPDATE admin_users
                         SET password_hash = ?
                         WHERE id = ?"
                    );

                    if (!$update) {

                        $error = "Unable to prepare password update.";

                    } else {

                        $update->bind_param(
                            "si",
                            $newPasswordHash,
                            $adminId
                        );

                        if ($update->execute() && $update->affected_rows === 1) {

                            $message = "Password changed successfully! Please login again.";

                            // Regenerate CSRF token
                            $_SESSION["csrf_token"] = bin2hex(random_bytes(32));

                            // Invalidate current session after password change
                            $_SESSION = [];

                            if (ini_get("session.use_cookies")) {
                                $params = session_get_cookie_params();

                                setcookie(
                                    session_name(),
                                    "",
                                    [
                                        "expires" => time() - 42000,
                                        "path" => $params["path"],
                                        "domain" => $params["domain"],
                                        "secure" => $params["secure"],
                                        "httponly" => $params["httponly"],
                                        "samesite" => "Strict"
                                    ]
                                );
                            }

                            session_destroy();

                            $redirectToLogin = true;

                        } else {

                            $error = "Password update failed.";

                        }

                        $update->close();
                    }
                }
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

<title>Change Admin Password - TruthLens</title>

<style>

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    padding: 20px;
    min-height: 100vh;
    display: flex;
    justify-content: center;
    align-items: center;
    background: #0f172a;
    color: white;
    font-family: Arial, sans-serif;
}

.container {
    width: 100%;
    max-width: 480px;
    background: #1e293b;
    padding: 30px;
    border-radius: 14px;
    border: 1px solid #334155;
}

h1 {
    color: #38bdf8;
    text-align: center;
}

.subtitle {
    text-align: center;
    color: #94a3b8;
}

label {
    display: block;
    margin-top: 18px;
    margin-bottom: 8px;
}

input {
    width: 100%;
    padding: 13px;
    border: 1px solid #475569;
    border-radius: 7px;
    background: #0f172a;
    color: white;
}

button,
.back {
    display: inline-block;
    width: 100%;
    padding: 13px;
    margin-top: 20px;
    border: none;
    border-radius: 7px;
    background: #0284c7;
    color: white;
    text-align: center;
    text-decoration: none;
    cursor: pointer;
    font-size: 15px;
}

button:hover,
.back:hover {
    background: #0369a1;
}

.success {
    padding: 12px;
    border-radius: 7px;
    background: #14532d;
    color: #bbf7d0;
}

.error {
    padding: 12px;
    border-radius: 7px;
    background: #7f1d1d;
    color: #fecaca;
}

</style>

</head>

<body>

<div class="container">

<h1>Change Password</h1>

<p class="subtitle">TruthLens Administrator Security</p>

<?php if ($message !== ""): ?>

<p class="success">
    <?php echo htmlspecialchars($message, ENT_QUOTES, "UTF-8"); ?>
</p>

<?php endif; ?>

<?php if ($error !== ""): ?>

<p class="error">
    <?php echo htmlspecialchars($error, ENT_QUOTES, "UTF-8"); ?>
</p>

<?php endif; ?>

<?php if (!empty($redirectToLogin)): ?>

<a href="admin_login.php" class="back">
    Go to Admin Login
</a>

<?php else: ?>

<form method="POST">

<input
    type="hidden"
    name="csrf_token"
    value="<?php echo htmlspecialchars($_SESSION["csrf_token"], ENT_QUOTES, "UTF-8"); ?>"
>

<label for="current_password">Current Password</label>

<input
    type="password"
    id="current_password"
    name="current_password"
    autocomplete="current-password"
    required
>

<label for="new_password">New Password</label>

<input
    type="password"
    id="new_password"
    name="new_password"
    minlength="12"
    autocomplete="new-password"
    required
>

<label for="confirm_password">Confirm New Password</label>

<input
    type="password"
    id="confirm_password"
    name="confirm_password"
    minlength="12"
    autocomplete="new-password"
    required
>

<button type="submit">Update Password</button>

</form>

<a href="admin.php" class="back">
    Back to Dashboard
</a>

<?php endif; ?>

</div>

</body>
</html>
