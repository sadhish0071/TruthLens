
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

$error = "";

// Already logged in
if (
    isset($_SESSION["truthlens_admin"]) &&
    $_SESSION["truthlens_admin"] === true
) {
    header("Location: admin.php");
    exit;
}

// Login attempt protection
if (!isset($_SESSION["login_attempts"])) {
    $_SESSION["login_attempts"] = 0;
}

if (!isset($_SESSION["login_locked_until"])) {
    $_SESSION["login_locked_until"] = 0;
}

// CSRF token
if (empty($_SESSION["login_csrf"])) {
    $_SESSION["login_csrf"] = bin2hex(random_bytes(32));
}

// Login processing
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    if (time() < $_SESSION["login_locked_until"]) {

        $error = "Too many attempts. Try again after 5 minutes.";

    } elseif (
        !isset($_POST["csrf_token"]) ||
        !hash_equals($_SESSION["login_csrf"], $_POST["csrf_token"])
    ) {

        $error = "Invalid request. Refresh the page and try again.";

    } else {

        $username = trim($_POST["username"] ?? "");
        $password = $_POST["password"] ?? "";

        $stmt = $conn->prepare(
            "SELECT id, username, password_hash
             FROM admin_users
             WHERE username = ?
             LIMIT 1"
        );

        if (!$stmt) {

            $error = "Database error. Please try again.";

        } else {

            $stmt->bind_param("s", $username);
            $stmt->execute();

            $result = $stmt->get_result();
            $admin = $result->fetch_assoc();

            $stmt->close();

            if (
                $admin &&
                password_verify($password, $admin["password_hash"])
            ) {

                session_regenerate_id(true);

                $_SESSION["truthlens_admin"] = true;
                $_SESSION["admin_id"] = (int)$admin["id"];
                $_SESSION["admin_username"] = $admin["username"];

                $_SESSION["login_attempts"] = 0;
                $_SESSION["login_locked_until"] = 0;

                $_SESSION["csrf_token"] = bin2hex(random_bytes(32));

                unset($_SESSION["login_csrf"]);

                header("Location: admin.php");
                exit;

            } else {

                $_SESSION["login_attempts"]++;

                if ($_SESSION["login_attempts"] >= 5) {

                    $_SESSION["login_locked_until"] = time() + 300;
                    $_SESSION["login_attempts"] = 0;

                    $error = "Too many attempts. Try again after 5 minutes.";

                } else {

                    $error = "Invalid username or password.";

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

<title>TruthLens Admin Login</title>

<style>

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    min-height: 100vh;
    display: flex;
    justify-content: center;
    align-items: center;
    background: #101426;
    font-family: Arial, sans-serif;
    color: white;
}

.login-box {
    width: 90%;
    max-width: 400px;
    padding: 35px;
    background: #1c2340;
    border-radius: 15px;
    border: 1px solid #39405c;
}

h1 {
    text-align: center;
    color: #9b8aff;
}

p {
    text-align: center;
    color: #aab2cc;
}

input {
    width: 100%;
    padding: 14px;
    margin-top: 15px;
    border: 1px solid #39405c;
    border-radius: 8px;
    background: #101426;
    color: white;
}

button {
    width: 100%;
    padding: 14px;
    margin-top: 20px;
    border: none;
    border-radius: 8px;
    background: #6547d9;
    color: white;
    font-size: 16px;
    cursor: pointer;
}

button:hover {
    background: #8068f5;
}

.error {
    color: #ff7777;
    text-align: center;
    margin-top: 15px;
}

</style>

</head>

<body>

<div class="login-box">

<h1>TruthLens</h1>

<p>Admin Login</p>

<?php if ($error !== ""): ?>

<div class="error">
    <?php echo htmlspecialchars($error, ENT_QUOTES, "UTF-8"); ?>
</div>

<?php endif; ?>

<form method="POST">

<input
    type="hidden"
    name="csrf_token"
    value="<?php echo htmlspecialchars($_SESSION["login_csrf"], ENT_QUOTES, "UTF-8"); ?>"
>

<input
    type="text"
    name="username"
    placeholder="Admin Username"
    autocomplete="username"
    required
>

<input
    type="password"
    name="password"
    placeholder="Admin Password"
    autocomplete="current-password"
    required
>

<button type="submit">Login</button>

</form>

</div>

</body>
</html>
