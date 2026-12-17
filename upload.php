<?php
ob_start();

ini_set("display_errors", "0");
ini_set("log_errors", "1");
ini_set("max_execution_time", "300");
set_time_limit(300);

header("Content-Type: application/json; charset=UTF-8");

function sendResponse($success, $message, $extra = [], $status = 200) {
    if (ob_get_length()) {
        ob_clean();
    }

    http_response_code($status);

    echo json_encode(
        array_merge([
            "success" => $success,
            "message" => $message
        ], $extra),
        JSON_UNESCAPED_SLASHES
    );

    exit;
}

/* Start session */
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

/* Check login */
$userId = isset($_SESSION["user_id"])
    ? (int)$_SESSION["user_id"]
    : 0;

if ($userId <= 0) {
    sendResponse(false, "Please login before uploading media.", [], 401);
}

/* Request validation */
if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    sendResponse(false, "Invalid request!", [], 405);
}

if (empty($_FILES) && !empty($_SERVER["CONTENT_LENGTH"])) {
    sendResponse(false, "Upload size exceeds server limit.", [], 413);
}

if (!isset($_FILES["media"])) {
    sendResponse(false, "No file selected!", [], 400);
}

$file = $_FILES["media"];

if ($file["error"] !== UPLOAD_ERR_OK) {
    sendResponse(false, "Upload failed. Error code: " . $file["error"], [], 400);
}

if (!is_uploaded_file($file["tmp_name"])) {
    sendResponse(false, "Invalid uploaded file.", [], 400);
}

/* Maximum size: 64 MB */
if ($file["size"] > 64 * 1024 * 1024) {
    sendResponse(false, "Maximum file size is 64 MB.", [], 413);
}

/* Allowed MIME types */
$allowed = [
    "image/jpeg" => "jpg",
    "image/png" => "png",
    "image/webp" => "webp",
    "video/mp4" => "mp4",
    "video/webm" => "webm"
];

$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime = $finfo->file($file["tmp_name"]);

if (!isset($allowed[$mime])) {
    sendResponse(false, "Invalid file type.", [], 400);
}

$isImage = strpos($mime, "image/") === 0;

/* Check cURL */
if (!extension_loaded("curl")) {
    sendResponse(false, "PHP cURL extension is not enabled.", [], 500);
}

/* Cloudinary configuration */
$cloudName = getenv("CLOUDINARY_CLOUD_NAME");
$apiKey = getenv("CLOUDINARY_API_KEY");
$apiSecret = getenv("CLOUDINARY_API_SECRET");

if (!$cloudName || !$apiKey || !$apiSecret) {
    sendResponse(false, "Cloudinary configuration is missing.", [], 500);
}

/* Unique filename */
$filename = bin2hex(random_bytes(16)) . "." . $allowed[$mime];
$publicId = pathinfo($filename, PATHINFO_FILENAME);

$timestamp = time();
$folder = "truthlens";

/* Cloudinary signature */
$signatureString =
    "folder=" . $folder .
    "&public_id=" . $publicId .
    "&timestamp=" . $timestamp .
    $apiSecret;

$signature = sha1($signatureString);

$resourceType = $isImage ? "image" : "video";

$cloudinaryUrl =
    "https://api.cloudinary.com/v1_1/" .
    rawurlencode($cloudName) . "/" .
    $resourceType . "/upload";

/* Cloudinary upload */
$postFields = [
    "file" => new CURLFile(
        $file["tmp_name"],
        $mime,
        $filename
    ),
    "api_key" => $apiKey,
    "timestamp" => $timestamp,
    "folder" => $folder,
    "public_id" => $publicId,
    "signature" => $signature
];

$ch = curl_init($cloudinaryUrl);

curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => $postFields,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 30,
    CURLOPT_TIMEOUT => 300,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2
]);

$cloudResponse = curl_exec($ch);
$curlError = curl_error($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

curl_close($ch);

if ($cloudResponse === false || $curlError !== "") {
    error_log("Cloudinary error: " . $curlError);
    sendResponse(false, "Cloudinary connection failed.", [], 502);
}

$cloudData = json_decode($cloudResponse, true);

if (
    $httpCode < 200 ||
    $httpCode >= 300 ||
    !is_array($cloudData) ||
    empty($cloudData["secure_url"])
) {
    error_log("Cloudinary upload error: " . $cloudResponse);
    sendResponse(false, "Cloudinary media upload failed.", [], 502);
}

$filePath = $cloudData["secure_url"];

/* AI analysis */
$detectionResult = "Analysis Failed";
$probability = null;

if (PHP_OS_FAMILY === "Windows") {
    $python = "C:\\xampp\\htdocs\\truthlens\\ai_env313\\Scripts\\python.exe";
} else {
    $python = "/opt/truthlens-venv/bin/python";
}

$script = __DIR__ . DIRECTORY_SEPARATOR .
    ($isImage ? "image_test.py" : "video_test.py");

if (is_file($python) && is_file($script) && function_exists("exec")) {

    $command = escapeshellarg($python) . " " .
               escapeshellarg($script) . " " .
               escapeshellarg($file["tmp_name"]) . " 2>&1";

    $output = [];
    $returnCode = 0;

    exec($command, $output, $returnCode);

    if ($returnCode === 0) {
        $outputText = implode("\n", $output);
        $data = json_decode($outputText, true);

        if (!is_array($data)) {
            foreach (array_reverse($output) as $line) {
                $decoded = json_decode(trim($line), true);

                if (is_array($decoded)) {
                    $data = $decoded;
                    break;
                }
            }
        }

        if (
            is_array($data) &&
            !empty($data["success"]) &&
            isset($data["ai_probability"]) &&
            is_numeric($data["ai_probability"])
        ) {
            $probability = max(
                0,
                min(100, (float)$data["ai_probability"])
            );

            if ($probability >= 65) {
                $detectionResult = "Likely AI-generated";
            } elseif ($probability <= 35) {
                $detectionResult = "Likely authentic";
            } else {
                $detectionResult = "Inconclusive";
            }
        }
    }
}

/* Database connection */
require_once __DIR__ . "/db.php";

if (!isset($conn) || !($conn instanceof mysqli) || $conn->connect_error) {
    sendResponse(false, "Database connection failed.", [], 500);
}

/* Save media with logged-in user ID */
$stmt = $conn->prepare(
    "INSERT INTO media
    (file_name, file_type, file_path, detection_result, ai_probability, user_id)
    VALUES (?, ?, ?, ?, ?, ?)"
);

if (!$stmt) {
    error_log("Database prepare error: " . $conn->error);
    sendResponse(false, "Database query preparation failed.", [], 500);
}

$stmt->bind_param(
    "ssssdi",
    $filename,
    $mime,
    $filePath,
    $detectionResult,
    $probability,
    $userId
);

if (!$stmt->execute()) {
    error_log("Database insert error: " . $stmt->error);
    $stmt->close();
    sendResponse(false, "Database save failed.", [], 500);
}

$mediaId = $stmt->insert_id;

$stmt->close();
$conn->close();

/* Result information */
$mediaType = $isImage ? "IMAGE" : "VIDEO";

if ($detectionResult === "Likely authentic") {
    $resultTitle = "ORIGINAL " . $mediaType;
    $resultMessage = "This media is predicted to be likely authentic.";
} elseif ($detectionResult === "Likely AI-generated") {
    $resultTitle = "AI-GENERATED " . $mediaType;
    $resultMessage = "This media is predicted to be AI-generated.";
} elseif ($detectionResult === "Inconclusive") {
    $resultTitle = "UNCERTAIN RESULT";
    $resultMessage = "The system could not confidently classify this media.";
} else {
    $resultTitle = "ANALYSIS FAILED";
    $resultMessage = "Media was uploaded, but AI analysis could not be completed.";
}

/* JSON response */
sendResponse(true, "Media processed successfully!", [
    "media_id" => $mediaId,
    "file_name" => $filename,
    "file_type" => $mime,
    "file_path" => $filePath,
    "detection_result" => $detectionResult,
    "result_title" => $resultTitle,
    "result_message" => $resultMessage,
    "ai_probability" => $probability ?? 0,
    "authenticity_score" => $probability !== null
        ? 100 - $probability
        : 0
]);
