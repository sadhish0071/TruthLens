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
echo "<!DOCTYPE html>";
echo "<html lang='en'>";
echo "<head>";
echo "<meta charset='UTF-8'>";
echo "<meta name='viewport' content='width=device-width, initial-scale=1.0'>";
echo "<title>TruthLens Session Test</title>";
echo "</head>";
echo "<body>";

echo "<h2>TruthLens Admin Session Test</h2>";

echo "<p>Session Status: " . session_status() . "</p>";

echo "<p>Session Cookie Name: " .
    htmlspecialchars(session_name(), ENT_QUOTES, "UTF-8") . "</p>";

$cookieStatus = isset($_COOKIE[session_name()]) ? "YES" : "NO";

echo "<p>Cookie Received: " . $cookieStatus . "</p>";

$adminStatus = (
    isset($_SESSION["truthlens_admin"]) &&
    $_SESSION["truthlens_admin"] === true
) ? "YES" : "NO";

echo "<p>Admin Login: " . $adminStatus . "</p>";

echo "<p>Database: " .
    ($conn->ping() ? "Connected" : "Not Connected") . "</p>";

echo "</body>";
echo "</html>";

$conn->close();

exit;
