
<?php

ini_set("session.use_strict_mode", "1");

session_set_cookie_params([
    "httponly" => true,
    "secure" => false,
    "samesite" => "Strict",
    "path" => "/"
]);

session_start();

echo "<h2>TruthLens Session Test</h2>";

echo "<p>Session ID: " . htmlspecialchars(session_id()) . "</p>";

echo "<pre>";
var_dump($_COOKIE);
echo "\n";
var_dump($_SESSION);
echo "</pre>";

echo "<hr>";

if (
    isset($_SESSION["truthlens_admin"]) &&
    $_SESSION["truthlens_admin"] === true
) {
    echo "<h2 style='color:green'>Admin Session Working!</h2>";
} else {
    echo "<h2 style='color:red'>Admin Session Not Found!</h2>";
}

?>
