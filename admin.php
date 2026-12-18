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

if (
    !isset($_SESSION["truthlens_admin"]) ||
    $_SESSION["truthlens_admin"] !== true
) {
    header("Location: admin_login.php");
    exit;
}

// Session timeout
if (
    isset($_SESSION["last_activity"]) &&
    time() - $_SESSION["last_activity"] > 1800
) {
    $_SESSION = [];
    session_destroy();
    header("Location: admin_login.php?expired=1");
    exit;
}
