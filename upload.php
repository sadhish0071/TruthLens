
<?php

header("Content-Type: application/json; charset=UTF-8");

set_time_limit(0);
ini_set("max_execution_time", "0");

include "db.php";

function sendResponse($success, $message, $extra = []) {
    echo json_encode(array_merge([
        "success" => $success,
        "message" => $message
    ], $extra));
    exit;
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    sendResponse(false, "Invalid request!");
}

if (!isset($_FILES["media"])) {
    sendResponse(false, "No file selected!");
}

$file = $_FILES["media"];

if ($file["error"] !== UPLOAD_ERR_OK) {
    sendResponse(false, "Upload failed! Error code: " . $file["error"]);
}

// Allowed file types
$allowed = [
    "image/jpeg" => "jpg",
    "image/png" => "png",
    "image/webp" => "webp",
    "video/mp4" => "mp4",
    "video/webm" => "webm"
];

// Maximum size: 500 MB
if ($file["size"] > 500 * 1024 * 1024) {
    sendResponse(false, "File size must be below 500 MB!");
}

// Check MIME type
$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime = $finfo->file($file["tmp_name"]);

if (!isset($allowed[$mime])) {
    sendResponse(false, "Invalid file type!");
}

$isImage = strpos($mime, "image/") === 0;

// Upload directory
$uploadDir = __DIR__ . "/uploads/";

if (!is_dir($uploadDir)) {
    if (!mkdir($uploadDir, 0755, true)) {
        sendResponse(false, "Upload folder creation failed!");
    }
}

// Generate unique filename
$filename = bin2hex(random_bytes(16)) . "." . $allowed[$mime];

$destination = $uploadDir . $filename;
$filePath = "uploads/" . $filename;

// Move uploaded file
if (!move_uploaded_file($file["tmp_name"], $destination)) {
    sendResponse(false, "File upload failed!");
}

// Default values
$detectionResult = "Analysis Failed";
$probability = null;

// Python environment
$python = "C:\\xampp\\htdocs\\truthlens\\ai_env313\\Scripts\\python.exe";

// Select detection script
if ($isImage) {
    $script = __DIR__ . DIRECTORY_SEPARATOR . "image_test.py";
} else {
    $script = __DIR__ . DIRECTORY_SEPARATOR . "video_test.py";
}

// Run AI detection
$command = escapeshellarg($python) . " "
         . escapeshellarg($script) . " "
         . escapeshellarg($destination) . " 2>&1";

$output = [];
$returnCode = 0;

exec($command, $output, $returnCode);

// Process detection result
if ($returnCode === 0) {

    $data = json_decode(implode("\n", $output), true);

    if (
        is_array($data) &&
        isset($data["success"]) &&
        $data["success"] === true &&
        isset($data["ai_probability"])
    ) {

        $probability = (float)$data["ai_probability"];

        if ($probability >= 65) {
            $detectionResult = "Likely AI-generated";
        } elseif ($probability <= 35) {
            $detectionResult = "Likely authentic";
        } else {
            $detectionResult = "Inconclusive";
        }
    }
}

// Save to database
$stmt = $conn->prepare(
    "INSERT INTO media
    (file_name, file_type, file_path, detection_result, ai_probability)
    VALUES (?, ?, ?, ?, ?)"
);

if (!$stmt) {
    sendResponse(false, "Database query preparation failed!");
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
    sendResponse(false, "Database save failed!");
}

$stmt->close();
$conn->close();

// Prepare result title
$mediaType = $isImage ? "IMAGE" : "VIDEO";

if ($detectionResult === "Likely authentic") {
    $resultTitle = "ORIGINAL " . $mediaType;
    $resultMessage = "This " . strtolower($mediaType) . " is predicted to be likely authentic.";
} elseif ($detectionResult === "Likely AI-generated") {
    $resultTitle = "AI-GENERATED " . $mediaType;
    $resultMessage = "This " . strtolower($mediaType) . " is predicted to be AI-generated.";
} elseif ($detectionResult === "Inconclusive") {
    $resultTitle = "UNCERTAIN RESULT";
    $resultMessage = "The system could not confidently classify this " . strtolower($mediaType) . ".";
} else {
    $resultTitle = "ANALYSIS FAILED";
    $resultMessage = "Unable to analyze this media. Please try again.";
}

// Send JSON response
sendResponse(true, "Media processed successfully!", [
    "file_name" => $filename,
    "file_type" => $mime,
    "file_path" => $filePath,
    "detection_result" => $detectionResult,
    "result_title" => $resultTitle,
    "result_message" => $resultMessage,
    "ai_probability" => $probability ?? 0,
    "authenticity_score" => $probability !== null ? 100 - $probability : 0
]);

?>
