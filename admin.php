<?php
ini_set("session.use_strict_mode", "1");

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        "httponly" => true,
        "secure" => true,
        "samesite" => "Strict"
    ]);
    session_start();
}

require_once "db.php";

// TEMPORARY ADMIN SESSION DIAGNOSTIC
echo "<h2>Admin Session Test</h2>";
echo "Cookie Received: " . (isset($_COOKIE[session_name()]) ? "YES" : "NO") . "<br>";
echo "Admin Login: " . (
    isset($_SESSION["truthlens_admin"]) &&
    $_SESSION["truthlens_admin"] === true
) ? "YES" : "NO";
exit;

// Original admin authentication continues below after removing the diagnostic block.
if (
    !isset($_SESSION["truthlens_admin"]) ||
    $_SESSION["truthlens_admin"] !== true
) {
    header("Location: admin_login.php");
    exit;
}

// Session timeout
