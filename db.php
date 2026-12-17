<?php

mysqli_report(MYSQLI_REPORT_OFF);

// Database configuration from Render Environment Variables
$host = getenv("DB_HOST") ?: "";
$port = (int)(getenv("DB_PORT") ?: 4000);
$username = getenv("DB_USER") ?: "";
$password = getenv("DB_PASSWORD") ?: "";
$database = getenv("DB_NAME") ?: "truthlens_db";

// Local configuration for XAMPP
$localConfig = __DIR__ . "/db.local.php";

if (file_exists($localConfig)) {
    $local = require $localConfig;

    $host = $host ?: ($local["host"] ?? "");
    $port = $port ?: ($local["port"] ?? 4000);
    $username = $username ?: ($local["username"] ?? "");
    $password = $password ?: ($local["password"] ?? "");
    $database = $local["database"] ?? $database;
    $ca = $local["ca"] ?? "";
} else {
    $ca = __DIR__ . "/certs/isrgrootx1.pem";
}

// Check database configuration
if ($host === "" || $username === "" || $password === "") {
    die("Database configuration is missing.");
}

// Check SSL certificate
if ($ca === "" || !file_exists($ca)) {
    die("Database SSL certificate not found.");
}

// Initialize MySQL connection
$conn = mysqli_init();

if (!$conn) {
    die("Database initialization failed.");
}

// Connection timeout
$conn->options(MYSQLI_OPT_CONNECT_TIMEOUT, 15);

// Enable SSL
$conn->ssl_set(null, null, $ca, null, null);

// Connect to TiDB Cloud
$connected = $conn->real_connect(
    $host,
    $username,
    $password,
    $database,
    $port,
    null,
    MYSQLI_CLIENT_SSL
);

if (!$connected) {
    error_log("TruthLens database connection failed: " . mysqli_connect_error());
    die("Database connection failed. Please try again later.");
}

// Set character encoding
$conn->set_charset("utf8mb4");

// Do not add closing PHP tag.
