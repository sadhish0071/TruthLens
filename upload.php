<?php
ob_start();

ini_set("display_errors", "0");
ini_set("log_errors", "1");
ini_set("max_execution_time", "0");
set_time_limit(0);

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

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    sendResponse(false, "Invalid request!", [], 405);
}

if (
    empty($_FILES) &&
    !empty($_SERVER["CONTENT_LENGTH"])
) {
    sendResponse(false, "Upload size exceeds server limit.", [], 413);
}

if (!isset($_FILES["media"])) {
    sendResponse(false, "No file selected!", [], 400);
}

$file = $_FILES["media"];

if ($file["error"] !== UPLOAD_ERR_OK) {
    sendResponse(
        false,
        "Upload failed. Error code: " . $file["error"],
        [],
        400
    );
}

if (!is_uploaded_file($file["tmp_name"])) {
    sendResponse(false, "Invalid uploaded file.", [], 400);
}

/* Maximum upload size: 64 MB */
if ($file["size"] > 64 * 1024 * 1024) {
    sendResponse(false, "Maximum file size is 64 MB.", [], 413);
}

/* Allowed media types */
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

/* Upload directory */
$uploadDir = __DIR__ . "/uploads/";

if (!is_dir($uploadDir)) {
    if (!mkdir($uploadDir, 0755, true)) {
        sendResponse(false, "Upload folder creation failed.", [], 500);
    }
}

if (!is_writable($uploadDir)) {
    sendResponse(false, "Upload folder is not writable.", [], 500);
}

/* Unique filename */
$filename = bin2hex(random_bytes(16)) . "." . $allowed[$mime];

$destination = $uploadDir . $filename;
$filePath = "uploads/" . $filename;

if (!move_uploaded_file($file["tmp_name"], $destination)) {
    sendResponse(false, "Unable to save uploaded file.", [], 500);
}

/* Default analysis result */
$detectionResult = "Analysis Failed";
$probability = null;

/* Select Python environment */
if (PHP_OS_FAMILY === "Windows") {
    $python = "C:\\xampp\\htdocs\\truthlens\\ai_env313\\Scripts\\python.exe";
} else {
    $python = "/opt/truthlens-venv/bin/python";
}

/* Select AI script */
$script = __DIR__ . DIRECTORY_SEPARATOR .
    ($isImage ? "image_test.py" : "video_test.py");

/* Run AI analysis */
if (is_file($python) && is_file($script) && function_exists("exec")) {

    $command = escapeshellarg($python) . " " .
               escapeshellarg($script) . " " .
               escapeshellarg($destination) . " 2>&1";

    $output = [];
    $returnCode = 0;

    exec($command, $output, $returnCode);

    if ($returnCode === 0) {

        $outputText = implode("\n", $output);
        $data = json_decode($outputText, true);

        /* Also check individual output lines */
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

/* Save upload record */
$stmt = $conn->prepare(
    "INSERT INTO media
    (file_name, file_type, file_path, detection_result, ai_probability)
    VALUES (?, ?, ?, ?, ?)"
);

if (!$stmt) {
    sendResponse(false, "Database query preparation failed.", [], 500);
}

$stmt->bind_param(
    "ssssd",
    $filename,
    $mime,
    $filePath,
    $detectionResult,
    $probability
);

if (!$stmt->execute()) {
    $stmt->close();
    sendResponse(false, "Database save failed.", [], 500);
}

$stmt->close();
$conn->close();

/* Prepare result */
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

/* Send JSON result */
sendResponse(true, "Media processed successfully!", [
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
