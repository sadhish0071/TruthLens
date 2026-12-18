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

echo "<h2>TruthLens Session Test</h2>";

echo "Session Status: " . session_status() . "<br>";

echo "Admin Login: ";

echo (
    isset($_SESSION["truthlens_admin"]) &&
    $_SESSION["truthlens_admin"] === true
) ? "YES" : "NO";

echo "<br>";

echo "Database: " . ($conn->ping() ? "Connected" : "Not Connected");

exit;
