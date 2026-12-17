
<?php
ini_set("session.use_strict_mode", "1");

session_set_cookie_params([
    "httponly" => true,
    "secure" => false,
    "samesite" => "Strict"
]);

session_start();

if (
    !isset($_SESSION["truthlens_admin"]) ||
    $_SESSION["truthlens_admin"] !== true
) {
    header("Location: admin_login.php");
    exit;
}

require_once "db.php";

// Verify CSRF token
$token = $_GET["token"] ?? "";
$sessionToken = $_SESSION["csrf_token"] ?? "";

if (
    $token === "" ||
    $sessionToken === "" ||
    !hash_equals($sessionToken, $token)
) {
    http_response_code(403);
    exit("Invalid security token.");
}

// Database settings from db.php
$dbName = "truthlens";

$sql = "-- TruthLens Database Backup\n";
$sql .= "-- Generated: " . date("Y-m-d H:i:s") . "\n\n";
$sql .= "SET FOREIGN_KEY_CHECKS=0;\n\n";

$tablesResult = $conn->query("SHOW TABLES");

if (!$tablesResult) {
    exit("Unable to read database tables.");
}

while ($tableRow = $tablesResult->fetch_array()) {
    $table = $tableRow[0];

    $createResult = $conn->query("SHOW CREATE TABLE `$table`");

    if (!$createResult) {
        exit("Unable to read table structure.");
    }

    $createRow = $createResult->fetch_assoc();

    $sql .= "\nDROP TABLE IF EXISTS `$table`;\n";
    $sql .= $createRow["Create Table"] . ";\n\n";

    $dataResult = $conn->query("SELECT * FROM `$table`");

    while ($dataRow = $dataResult->fetch_assoc()) {
        $columns = array_map(
            fn($column) => "`" . str_replace("`", "``", $column) . "`",
            array_keys($dataRow)
        );

        $values = [];

        foreach ($dataRow as $value) {
            if ($value === null) {
                $values[] = "NULL";
            } else {
                $values[] = "'" . $conn->real_escape_string($value) . "'";
            }
        }

        $sql .= "INSERT INTO `$table` (" .
            implode(", ", $columns) . ") VALUES (" .
            implode(", ", $values) . ");\n";
    }

    $sql .= "\n";
}

$sql .= "SET FOREIGN_KEY_CHECKS=1;\n";

$filename = "truthlens_backup_" . date("Y-m-d_H-i-s") . ".sql";

header("Content-Type: application/sql; charset=utf-8");
header("Content-Disposition: attachment; filename=\"$filename\"");
header("Content-Length: " . strlen($sql));

echo $sql;
exit;
?>
