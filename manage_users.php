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

echo "<h2>TruthLens Cookie Test</h2>";

echo "Session Status: " . session_status() . "<br>";

echo "Session Cookie Name: " . htmlspecialchars(session_name()) . "<br>";

echo "Session Cookie Received: ";

echo isset($_COOKIE[session_name()]) ? "YES" : "NO";

echo "<br>";

echo "Admin Login: ";

echo (
    isset($_SESSION["truthlens_admin"]) &&
    $_SESSION["truthlens_admin"] === true
) ? "YES" : "NO";

echo "<br>";

echo "Database: " . ($conn->ping() ? "Connected" : "Not Connected");

$conn->close();
