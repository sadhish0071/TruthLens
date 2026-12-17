
<?php
ini_set("session.use_strict_mode", "1");
session_start();

require_once "db.php";

// Check login sessions
$isAdmin = (
    isset($_SESSION["truthlens_admin"]) &&
    $_SESSION["truthlens_admin"] === true
);

$userId = isset($_SESSION["user_id"])
    ? (int)$_SESSION["user_id"]
    : 0;

// Allow only logged-in users or admins
if (!$isAdmin && $userId <= 0) {
    header("Location: login.php");
    exit;
}

// Validate media ID
$id = filter_input(INPUT_GET, "id", FILTER_VALIDATE_INT);

if (!$id || $id <= 0) {
    http_response_code(400);
    die("Invalid media request!");
}

// Fetch media
$stmt = $conn->prepare(
    "SELECT * FROM media WHERE id = ? LIMIT 1"
);

if (!$stmt) {
    http_response_code(500);
    die("Database query error.");
}

$stmt->bind_param("i", $id);
$stmt->execute();

$queryResult = $stmt->get_result();

if (!$queryResult || $queryResult->num_rows === 0) {
    http_response_code(404);
    die("Media not found!");
}

$media = $queryResult->fetch_assoc();

// IMPORTANT: Ownership verification
$mediaUserId = (int)($media["user_id"] ?? 0);

if (!$isAdmin && $mediaUserId !== $userId) {
    http_response_code(403);
    die("Access denied! You cannot view another user's result.");
}

// Media information
$fileName = $media["file_name"] ?? "";
$fileType = strtolower($media["file_type"] ?? "");
$filePath = trim($media["file_path"] ?? "");

$detectionResult = $media["detection_result"] ?? "Inconclusive";
$probability = $media["ai_probability"] ?? null;

// Validate media URL
$mediaURL = "";

if ($filePath !== "") {

    $parts = parse_url($filePath);

    if (
        is_array($parts) &&
        strtolower($parts["scheme"] ?? "") === "https" &&
        strtolower($parts["host"] ?? "") === "res.cloudinary.com"
    ) {
        $mediaURL = $filePath;

    } elseif (
        !preg_match('/^[a-z][a-z0-9+.-]*:/i', $filePath) &&
        strpos($filePath, "\\") === false &&
        strpos($filePath, "..") === false
    ) {
        $mediaURL = $filePath;
    }
}

// Identify media type
$isImage = (
    $fileType === "image" ||
    strpos($fileType, "image/") === 0
);

$isVideo = (
    $fileType === "video" ||
    strpos($fileType, "video/") === 0
);

$mediaType = $isImage ? "IMAGE" : ($isVideo ? "VIDEO" : "MEDIA");

// Detection result
$detection = strtolower(trim($detectionResult));

if (strpos($detection, "ai-generated") !== false) {

    $resultTitle = "AI-GENERATED " . $mediaType;
    $resultMessage = "This media is predicted to be AI-generated.";

} elseif (strpos($detection, "authentic") !== false) {

    $resultTitle = "LIKELY AUTHENTIC " . $mediaType;
    $resultMessage = "This media is predicted to be likely authentic.";

} elseif (strpos($detection, "inconclusive") !== false) {

    $resultTitle = "UNCERTAIN RESULT";
    $resultMessage = "The system could not confidently classify this media.";

} else {

    $resultTitle = "ANALYSIS RESULT";
    $resultMessage = "Detection result: " . $detectionResult;
}

// Probability
$aiProbability = ($probability !== null)
    ? (float)$probability
    : null;

$authenticity = ($aiProbability !== null)
    ? max(0, min(100, 100 - $aiProbability))
    : null;

$stmt->close();
$conn->close();

function e($value) {
    return htmlspecialchars(
        (string)$value,
        ENT_QUOTES,
        "UTF-8"
    );
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>TruthLens - Detection Result</title>

<style>
* {
    box-sizing: border-box;
}

body {
    margin: 0;
    padding: 30px 15px;
    font-family: Arial, sans-serif;
    background: #101426;
    color: white;
}

.container {
    max-width: 750px;
    margin: auto;
    padding: 30px;
    background: #1b2340;
    border-radius: 18px;
    text-align: center;
}

h1 {
    font-size: 28px;
}

.result-title {
    color: #42d392;
    font-size: 25px;
    margin: 25px 0 10px;
}

.percentage {
    font-size: 48px;
    font-weight: bold;
    margin: 15px 0;
}

.subtitle {
    color: #b8c3df;
}

.media-preview {
    width: 100%;
    max-height: 420px;
    object-fit: contain;
    border-radius: 12px;
    margin: 20px 0;
    background: #080d1c;
}

.progress {
    height: 12px;
    background: #080d1c;
    border-radius: 20px;
    overflow: hidden;
    margin: 20px 0;
}

.progress-bar {
    height: 100%;
    background: #42d392;
}

.details {
    text-align: left;
    margin-top: 25px;
    padding: 20px;
    background: #101a33;
    border-radius: 12px;
    overflow-wrap: anywhere;
}

.details p {
    margin: 12px 0;
}

.message {
    color: #cbd5e1;
    line-height: 1.6;
}

.note {
    color: #aab5ce;
    font-size: 13px;
    margin-top: 20px;
    line-height: 1.5;
}

.btn {
    display: inline-block;
    margin: 12px 5px 0;
    padding: 12px 22px;
    border-radius: 8px;
    background: #42d392;
    color: #101426;
    text-decoration: none;
    font-weight: bold;
}

.btn:hover {
    background: #2dbb7b;
}
</style>
</head>

<body>

<div class="container">

    <h1>TruthLens Detection Result</h1>

    <h2 class="result-title">
        <?php echo e($resultTitle); ?>
    </h2>

    <?php if ($authenticity !== null): ?>

        <div class="percentage">
            <?php echo number_format($authenticity, 2); ?>%
        </div>

        <p class="subtitle">Authenticity Score</p>

        <div class="progress">
            <div class="progress-bar"
                 style="width: <?php echo $authenticity; ?>%">
            </div>
        </div>

    <?php else: ?>

        <p class="subtitle">
            Authenticity score not available.
        </p>

    <?php endif; ?>

    <?php if ($mediaURL !== "" && $isImage): ?>

        <img class="media-preview"
             src="<?php echo e($mediaURL); ?>"
             alt="Uploaded image">

    <?php elseif ($mediaURL !== "" && $isVideo): ?>

        <video class="media-preview"
               controls
               preload="metadata">

            <source src="<?php echo e($mediaURL); ?>">

            Your browser does not support video playback.

        </video>

    <?php else: ?>

        <p class="note">
            Media preview is unavailable.
        </p>

    <?php endif; ?>

    <p class="message">
        <?php echo e($resultMessage); ?>
    </p>

    <p class="note">
        This percentage is a model prediction,
        not a guarantee of authenticity.
    </p>

    <div class="details">

        <h3>Media Details</h3>

        <p>
            <strong>File Name:</strong>
            <?php echo e($fileName); ?>
        </p>

        <p>
            <strong>File Type:</strong>
            <?php echo e($fileType); ?>
        </p>

        <p>
            <strong>Detection Result:</strong>
            <?php echo e($detectionResult); ?>
        </p>

        <p>
            <strong>AI Probability:</strong>

            <?php
            echo $aiProbability !== null
                ? number_format($aiProbability, 2) . "%"
                : "Not available";
            ?>
        </p>

        <p>
            <strong>Upload Date:</strong>
            <?php echo e($media["upload_date"] ?? "Not available"); ?>
        </p>

    </div>

    <?php if ($isAdmin): ?>

        <a href="admin.php" class="btn">
            Back to Admin
        </a>

    <?php else: ?>

        <a href="history.php" class="btn">
            Back to History
        </a>

    <?php endif; ?>

    <a href="index.php" class="btn">
        Home
    </a>

</div>

</body>
</html>
