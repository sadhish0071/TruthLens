<?php
ini_set("session.use_strict_mode", "1");

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        "httponly" => true,
        "secure" => !empty($_SERVER["HTTPS"]) && $_SERVER["HTTPS"] !== "off",
        "samesite" => "Strict"
    ]);
    session_start();
}

require_once "db.php";

// User login protection
// Adjust this session key only if your login.php uses a different key.
$userId = $_SESSION["user_id"] ?? null;

if (!$userId) {
    header("Location: login.php");
    exit;
}

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

function getMediaUrl($row) {
    $path = trim($row["file_path"] ?? "");

    if ($path === "") {
        return "";
    }

    $parts = parse_url($path);

    if (
        is_array($parts) &&
        strtolower($parts["scheme"] ?? "") === "https" &&
        strtolower($parts["host"] ?? "") === "res.cloudinary.com"
    ) {
        return $path;
    }

    return "";
}

// Pagination
$perPage = 10;
$page = filter_input(INPUT_GET, "page", FILTER_VALIDATE_INT);
$page = ($page && $page > 0) ? $page : 1;

$countStmt = $conn->prepare(
    "SELECT COUNT(*) AS total FROM media WHERE user_id = ?"
);

if (!$countStmt) {
    die("Database error.");
}

$countStmt->bind_param("i", $userId);
$countStmt->execute();

$totalUploads = (int)$countStmt->get_result()
    ->fetch_assoc()["total"];

$countStmt->close();

$totalPages = max(1, (int)ceil($totalUploads / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

// Fetch only this user's uploads
$stmt = $conn->prepare(
    "SELECT * FROM media
     WHERE user_id = ?
     ORDER BY id DESC
     LIMIT ? OFFSET ?"
);

if (!$stmt) {
    die("Database error.");
}

$stmt->bind_param("iii", $userId, $perPage, $offset);
$stmt->execute();

$records = $stmt->get_result();

$conn->close();
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>TruthLens - My Upload History</title>

<style>
* {
    box-sizing: border-box;
    margin: 0;
    padding: 0;
}

body {
    font-family: Arial, sans-serif;
    background: #0f172a;
    color: white;
    padding: 22px;
}

.container {
    max-width: 1200px;
    margin: auto;
}

header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 15px;
    margin-bottom: 25px;
}

h1 {
    color: #38bdf8;
}

.subtitle {
    color: #94a3b8;
    margin-top: 8px;
}

.section {
    background: #1e293b;
    border: 1px solid #334155;
    border-radius: 12px;
    padding: 22px;
    margin-bottom: 22px;
}

.btn {
    display: inline-block;
    padding: 10px 15px;
    background: #0284c7;
    color: white;
    border-radius: 7px;
    text-decoration: none;
    margin: 3px;
    font-size: 13px;
}

.table-wrap {
    overflow-x: auto;
}

table {
    width: 100%;
    min-width: 750px;
    border-collapse: collapse;
}

th, td {
    text-align: left;
    padding: 13px;
    border-bottom: 1px solid #334155;
    vertical-align: middle;
}

th {
    background: #334155;
    color: #38bdf8;
}

.preview {
    width: 100px;
    height: 75px;
    object-fit: cover;
    border-radius: 7px;
    background: #080d1c;
}

video.preview {
    object-fit: contain;
}

.empty {
    text-align: center;
    padding: 30px;
    color: #94a3b8;
}

.pagination {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-top: 20px;
}

.pagination a,
.pagination span {
    padding: 9px 13px;
    background: #334155;
    color: white;
    text-decoration: none;
    border-radius: 5px;
}

.pagination .active {
    background: #0284c7;
}

@media(max-width: 600px) {
    body { padding: 12px; }
    .section { padding: 13px; }
}
</style>
</head>

<body>
<div class="container">

<header>
    <div>
        <h1>My Upload History</h1>
        <p class="subtitle">
            View your uploaded images, videos and detection results.
        </p>
    </div>

    <a href="index.php" class="btn">Back to Home</a>
</header>

<div class="section">
    <h2>My Uploads</h2>

    <p class="subtitle" style="margin:12px 0 20px;">
        Total uploads: <?php echo $totalUploads; ?>
    </p>

    <div class="table-wrap">
    <table>
        <thead>
        <tr>
            <th>ID</th>
            <th>Preview</th>
            <th>File Name</th>
            <th>Type</th>
            <th>Detection Result</th>
            <th>Upload Date</th>
            <th>Actions</th>
        </tr>
        </thead>

        <tbody>
        <?php if ($records->num_rows > 0): ?>

            <?php while ($row = $records->fetch_assoc()): ?>

                <?php
                $mediaURL = getMediaUrl($row);
                $fileType = strtolower($row["file_type"] ?? "");

                $isImage = (
                    $fileType === "image" ||
                    strpos($fileType, "image/") === 0
                );

                $isVideo = (
                    $fileType === "video" ||
                    strpos($fileType, "video/") === 0
                );
                ?>

                <tr>
                    <td><?php echo (int)$row["id"]; ?></td>

                    <td>
                        <?php if ($mediaURL && $isImage): ?>
                            <a href="<?php echo e($mediaURL); ?>"
                               target="_blank" rel="noopener noreferrer">
                                <img class="preview"
                                     src="<?php echo e($mediaURL); ?>"
                                     alt="Uploaded image">
                            </a>

                        <?php elseif ($mediaURL && $isVideo): ?>
                            <video class="preview" controls preload="metadata">
                                <source src="<?php echo e($mediaURL); ?>">
                            </video>

                        <?php else: ?>
                            Preview unavailable
                        <?php endif; ?>
                    </td>

                    <td><?php echo e($row["file_name"]); ?></td>

                    <td><?php echo e($row["file_type"]); ?></td>

                    <td><?php echo e($row["detection_result"]); ?></td>

                    <td><?php echo e($row["upload_date"]); ?></td>

                    <td>
                        <?php if ($mediaURL): ?>
                            <a class="btn"
                               href="<?php echo e($mediaURL); ?>"
                               target="_blank"
                               rel="noopener noreferrer">
                                View Media
                            </a>
                        <?php endif; ?>

                        <a class="btn"
                           href="result.php?id=<?php echo (int)$row["id"]; ?>">
                            View Result
                        </a>
                    </td>
                </tr>

            <?php endwhile; ?>

        <?php else: ?>
            <tr>
                <td colspan="7" class="empty">
                    You have not uploaded any media yet.
                </td>
            </tr>
        <?php endif; ?>
        </tbody>
    </table>
    </div>

    <?php if ($totalPages > 1): ?>
    <div class="pagination">

        <?php for ($i = 1; $i <= $totalPages; $i++): ?>
            <?php if ($i === $page): ?>
                <span class="active"><?php echo $i; ?></span>
            <?php else: ?>
                <a href="history.php?page=<?php echo $i; ?>">
                    <?php echo $i; ?>
                </a>
            <?php endif; ?>
        <?php endfor; ?>

    </div>
    <?php endif; ?>
</div>

</div>
</body>
</html>

<?php
$stmt->close();
?>
