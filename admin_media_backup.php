
<?php

ini_set("session.use_strict_mode", "1");

session_set_cookie_params([
    "httponly" => true,
    "secure" => false,
    "samesite" => "Strict"
]);

session_start();

// Admin login protection
if (
    !isset($_SESSION["truthlens_admin"]) ||
    $_SESSION["truthlens_admin"] !== true
) {
    header("Location: admin_login.php");
    exit;
}

// Check CSRF token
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

// Check ZIP extension
if (!class_exists("ZipArchive")) {
    exit("PHP ZIP extension is not enabled. Enable extension=zip in php.ini and restart Apache.");
}

$uploadDirectory = realpath(__DIR__ . "/uploads");

if (!$uploadDirectory || !is_dir($uploadDirectory)) {
    exit("Uploads folder not found.");
}

// Temporary ZIP file
$zipPath = tempnam(sys_get_temp_dir(), "truthlens_");

if ($zipPath === false) {
    exit("Unable to create backup file.");
}

$zip = new ZipArchive();

if ($zip->open($zipPath, ZipArchive::OVERWRITE) !== true) {
    unlink($zipPath);
    exit("Unable to create ZIP backup.");
}

$fileCount = 0;

$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator(
        $uploadDirectory,
        FilesystemIterator::SKIP_DOTS
    )
);

foreach ($iterator as $file) {

    if (!$file->isFile() || $file->isLink()) {
        continue;
    }

    $realPath = $file->getRealPath();

    if (!$realPath) {
        continue;
    }

    // Include only files inside uploads folder
    if (strpos($realPath, $uploadDirectory . DIRECTORY_SEPARATOR) !== 0) {
        continue;
    }

    $relativePath = substr(
        $realPath,
        strlen($uploadDirectory) + 1
    );

    $relativePath = str_replace("\\", "/", $relativePath);

    if ($zip->addFile($realPath, $relativePath)) {
        $fileCount++;
    }
}

$zip->close();

if ($fileCount === 0) {
    unlink($zipPath);
    exit("No uploaded media files found to back up.");
}

$downloadName = "truthlens_media_backup_" . date("Y-m-d_H-i-s") . ".zip";

if (ob_get_level()) {
    ob_end_clean();
}

header("Content-Type: application/zip");
header("Content-Disposition: attachment; filename=\"$downloadName\"");
header("Content-Length: " . filesize($zipPath));
header("Cache-Control: no-store, no-cache, must-revalidate");

readfile($zipPath);

unlink($zipPath);
exit;

?>
