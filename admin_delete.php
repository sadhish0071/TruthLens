
<?php
ini_set("session.use_strict_mode", "1");

session_set_cookie_params([
    "httponly" => true,
    "secure" => false,
    "samesite" => "Strict"
]);

session_start();
include "db.php";

// Check admin login
if (!isset($_SESSION["truthlens_admin"]) ||
    $_SESSION["truthlens_admin"] !== true) {
    header("Location: admin_login.php");
    exit;
}

// Only POST requests allowed
if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    exit("Method not allowed.");
}

// Verify CSRF token
$submittedToken = $_POST["csrf_token"] ?? "";
$sessionToken = $_SESSION["csrf_token"] ?? "";

if (
    $submittedToken === "" ||
    $sessionToken === "" ||
    !hash_equals($sessionToken, $submittedToken)
) {
    exit("Invalid security token. Please go back and try again.");
}

// Validate media ID
$id = filter_input(INPUT_POST, "id", FILTER_VALIDATE_INT);

if (!$id || $id < 1) {
    exit("Invalid media ID.");
}

// Get file path from database
$stmt = $conn->prepare("SELECT file_path FROM media WHERE id = ?");
$stmt->bind_param("i", $id);
$stmt->execute();

$result = $stmt->get_result();
$media = $result->fetch_assoc();
$stmt->close();

if (!$media) {
    exit("Media record not found.");
}

// Delete database record
$deleteStmt = $conn->prepare("DELETE FROM media WHERE id = ?");
$deleteStmt->bind_param("i", $id);

if (!$deleteStmt->execute()) {
    exit("Unable to delete media record.");
}

$deleteStmt->close();

// Delete uploaded file safely
$uploadDirectory = realpath(__DIR__ . "/uploads");

if ($uploadDirectory && !empty($media["file_path"])) {

    $filePath = realpath(__DIR__ . "/" . $media["file_path"]);

    if (
        $filePath &&
        strpos($filePath, $uploadDirectory . DIRECTORY_SEPARATOR) === 0 &&
        is_file($filePath)
    ) {
        unlink($filePath);
    }
}

header("Location: admin.php?deleted=1");
exit;
