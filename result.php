
<?php
include "db.php";

if (!isset($_GET["file"])) {
    die("Invalid file request!");
}

$filename = basename($_GET["file"]);

$stmt = $conn->prepare("SELECT * FROM media WHERE file_name = ?");
$stmt->bind_param("s", $filename);
$stmt->execute();

$result = $stmt->get_result();

if ($result->num_rows === 0) {
    die("Media not found!");
}

$media = $result->fetch_assoc();

$fileName = $media["file_name"];
$fileType = $media["file_type"];
$filePath = $media["file_path"];
$detectionResult = $media["detection_result"];
$probability = $media["ai_probability"];

$isImage = strpos($fileType, "image/") === 0;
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

$aiProbability = ($probability !== null) ? (float)$probability : 0;
$authenticity = 100 - $aiProbability;

$stmt->close();
$conn->close();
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
    color: #ffffff;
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
        <?php echo htmlspecialchars($resultTitle); ?>
    </h2>

    <div class="percentage">
        <?php echo number_format($authenticity, 2); ?>%
    </div>

    <p class="subtitle">Authenticity Score</p>

    <div class="progress">
        <div class="progress-bar"
             style="width: <?php echo max(0, min(100, $authenticity)); ?>%">
        </div>
    </div>

    <?php if ($isImage): ?>

        <img
            class="media-preview"
            src="<?php echo htmlspecialchars($filePath); ?>"
            alt="Uploaded image">

    <?php else: ?>

        <video class="media-preview" controls>
            <source
                src="<?php echo htmlspecialchars($filePath); ?>"
                type="<?php echo htmlspecialchars($fileType); ?>">
            Your browser does not support video playback.
        </video>

    <?php endif; ?>

    <p class="message">
        <?php echo htmlspecialchars($resultMessage); ?>
    </p>

    <p class="note">
        This percentage is a model prediction, not a guarantee of authenticity.
    </p>

    <div class="details">

        <h3>Media Details</h3>

        <p><strong>File Name:</strong>
            <?php echo htmlspecialchars($fileName); ?>
        </p>

        <p><strong>File Type:</strong>
            <?php echo htmlspecialchars($fileType); ?>
        </p>

        <p><strong>Detection Result:</strong>
            <?php echo htmlspecialchars($detectionResult); ?>
        </p>

        <p><strong>AI Probability:</strong>
            <?php
            echo $probability !== null
                ? number_format($aiProbability, 2) . "%"
                : "Not available";
            ?>
        </p>

        <p><strong>Upload Date:</strong>
            <?php echo htmlspecialchars($media["upload_date"] ?? "Not available"); ?>
        </p>

    </div>

    <a href="index.php" class="btn">Upload Another Media</a>
    <a href="history.php" class="btn">View History</a>

</div>

</body>
</html>
