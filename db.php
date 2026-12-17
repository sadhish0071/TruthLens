
<?php

mysqli_report(MYSQLI_REPORT_OFF);

// Hosting environment variables
$host = getenv("DB_HOST");
$port = (int)(getenv("DB_PORT") ?: 4000);
$username = getenv("DB_USER");
$password = getenv("DB_PASSWORD");
$database = getenv("DB_NAME") ?: "truthlens_db";

// Local private configuration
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

// Validate configuration
if (!$host || !$username || !$password) {
    die("Database configuration is missing.");
}

// TiDB SSL connection
$conn = mysqli_init();

if (!$conn) {
    die("Database initialization failed.");
}

$conn->options(MYSQLI_OPT_CONNECT_TIMEOUT, 15);

if ($ca && file_exists($ca)) {
    $conn->ssl_set(null, null, $ca, null, null);
    $sslMode = MYSQLI_CLIENT_SSL;
} else {
    die("Database SSL certificate not found.");
}

if (!$conn->real_connect(
    $host,
    $username,
    $password,
    $database,
    $port,
    null,
    $sslMode
)) {
    die("TiDB Connection Failed: " . mysqli_connect_error());
}

$conn->set_charset("utf8mb4");

?>
