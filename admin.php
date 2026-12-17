
<?php

ini_set("session.use_strict_mode", "1");

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        "httponly" => true,
        "secure" => false,
        "samesite" => "Strict"
    ]);
    session_start();
}

require_once "db.php";

// Admin login protection
if (
    !isset($_SESSION["truthlens_admin"]) ||
    $_SESSION["truthlens_admin"] !== true
) {
    header("Location: admin_login.php");
    exit;
}

// Session timeout
if (
    isset($_SESSION["last_activity"]) &&
    time() - $_SESSION["last_activity"] > 1800
) {
    $_SESSION = [];
    session_destroy();
    header("Location: admin_login.php?expired=1");
    exit;
}

$_SESSION["last_activity"] = time();

// Session ID regeneration
if (!isset($_SESSION["created_at"])) {
    $_SESSION["created_at"] = time();
} elseif (time() - $_SESSION["created_at"] > 900) {
    session_regenerate_id(true);
    $_SESSION["created_at"] = time();
}

// CSRF token
if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION["csrf_token"];

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

// Filters
$search = trim($_GET["search"] ?? "");

$type = $_GET["type"] ?? "";
if (!in_array($type, ["", "image", "video"], true)) {
    $type = "";
}

$resultFilter = $_GET["result"] ?? "";
if (!in_array($resultFilter, ["", "ai", "authentic", "inconclusive"], true)) {
    $resultFilter = "";
}

$startDate = $_GET["start_date"] ?? "";
$endDate = $_GET["end_date"] ?? "";

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)) {
    $startDate = "";
}

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) {
    $endDate = "";
}

if ($startDate && $endDate && $startDate > $endDate) {
    $startDate = "";
    $endDate = "";
}

// Build SQL filters
$where = [];
$params = [];
$types = "";

if ($search !== "") {
    $where[] = "file_name LIKE ?";
    $params[] = "%" . $search . "%";
    $types .= "s";
}

if ($type === "image") {
    $where[] = "file_type LIKE ?";
    $params[] = "image/%";
    $types .= "s";
} elseif ($type === "video") {
    $where[] = "file_type LIKE ?";
    $params[] = "video/%";
    $types .= "s";
}

if ($resultFilter === "ai") {
    $where[] = "LOWER(detection_result) LIKE ?";
    $params[] = "%ai-generated%";
    $types .= "s";
} elseif ($resultFilter === "authentic") {
    $where[] = "LOWER(detection_result) LIKE ?";
    $params[] = "%authentic%";
    $types .= "s";
} elseif ($resultFilter === "inconclusive") {
    $where[] = "LOWER(detection_result) LIKE ?";
    $params[] = "%inconclusive%";
    $types .= "s";
}

if ($startDate !== "") {
    $where[] = "DATE(upload_date) >= ?";
    $params[] = $startDate;
    $types .= "s";
}

if ($endDate !== "") {
    $where[] = "DATE(upload_date) <= ?";
    $params[] = $endDate;
    $types .= "s";
}

$whereSQL = count($where)
    ? " WHERE " . implode(" AND ", $where)
    : "";

// Prepared statement helper
function prepareAndBind($conn, $sql, $types = "", $params = []) {

    $stmt = $conn->prepare($sql);

    if (!$stmt) {
        die("Database query error.");
    }

    if ($types !== "" && count($params) > 0) {

        $bindParams = [$types];

        foreach ($params as $key => $value) {
            $bindParams[] = &$params[$key];
        }

        call_user_func_array([$stmt, "bind_param"], $bindParams);
    }

    if (!$stmt->execute()) {
        die("Database execution error.");
    }

    return $stmt;
}

// Statistics
function getCount($conn, $sql) {

    $result = $conn->query($sql);

    if (!$result) {
        return 0;
    }

    $row = $result->fetch_assoc();

    return (int)($row["total"] ?? 0);
}

$totalUploads = getCount(
    $conn,
    "SELECT COUNT(*) AS total FROM media"
);

$totalImages = getCount(
    $conn,
    "SELECT COUNT(*) AS total FROM media WHERE file_type LIKE 'image/%'"
);

$totalVideos = getCount(
    $conn,
    "SELECT COUNT(*) AS total FROM media WHERE file_type LIKE 'video/%'"
);

$totalAI = getCount(
    $conn,
    "SELECT COUNT(*) AS total FROM media WHERE LOWER(detection_result) LIKE '%ai-generated%'"
);

$totalAuthentic = getCount(
    $conn,
    "SELECT COUNT(*) AS total FROM media WHERE LOWER(detection_result) LIKE '%authentic%'"
);

$totalInconclusive = getCount(
    $conn,
    "SELECT COUNT(*) AS total FROM media WHERE LOWER(detection_result) LIKE '%inconclusive%'"
);

// Pagination
$perPage = 10;

$page = filter_input(INPUT_GET, "page", FILTER_VALIDATE_INT);
$page = ($page && $page > 0) ? $page : 1;

// Count filtered records
$countSQL = "SELECT COUNT(*) AS total FROM media" . $whereSQL;

$countStmt = prepareAndBind(
    $conn,
    $countSQL,
    $types,
    $params
);

$countResult = $countStmt->get_result();
$totalFiltered = (int)$countResult->fetch_assoc()["total"];

$countStmt->close();

$totalPages = max(1, (int)ceil($totalFiltered / $perPage));

if ($page > $totalPages) {
    $page = $totalPages;
}

$offset = ($page - 1) * $perPage;

// Fetch records
$dataSQL = "SELECT * FROM media" .
           $whereSQL .
           " ORDER BY id DESC LIMIT ? OFFSET ?";

$dataTypes = $types . "ii";
$dataParams = $params;

$dataParams[] = $perPage;
$dataParams[] = $offset;

$dataStmt = prepareAndBind(
    $conn,
    $dataSQL,
    $dataTypes,
    $dataParams
);

$mediaResult = $dataStmt->get_result();

// Export URLs
$exportParams = [
    "search" => $search,
    "type" => $type,
    "result" => $resultFilter,
    "start_date" => $startDate,
    "end_date" => $endDate
];

$exportQuery = http_build_query($exportParams);

$csvURL = "admin_export.php?" . $exportQuery;
$pdfURL = "admin_export_pdf.php?" . $exportQuery;

// Pagination URL
function pageURL($pageNumber, $params) {
    $params["page"] = $pageNumber;
    return "admin.php?" . http_build_query($params);
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>TruthLens Admin Dashboard</title>

<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

<style>

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
}

body {
    font-family: Arial, sans-serif;
    background: #0f172a;
    color: #f8fafc;
    padding: 25px;
}

.container {
    max-width: 1400px;
    margin: auto;
}

header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 15px;
    margin-bottom: 30px;
}

h1 {
    color: #38bdf8;
}

h2 {
    margin-bottom: 18px;
    color: #e2e8f0;
}

.subtitle {
    color: #94a3b8;
    margin-top: 7px;
}

.actions {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
}

.btn {
    display: inline-block;
    padding: 10px 15px;
    border: none;
    border-radius: 7px;
    text-decoration: none;
    cursor: pointer;
    font-size: 13px;
    font-weight: bold;
}

.btn-blue {
    background: #0284c7;
    color: white;
}

.btn-green {
    background: #059669;
    color: white;
}

.btn-red {
    background: #dc2626;
    color: white;
}

.btn-purple {
    background: #7c3aed;
    color: white;
}

.btn-gray {
    background: #475569;
    color: white;
}

.btn:hover {
    opacity: 0.85;
}

.stats {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
    gap: 18px;
    margin-bottom: 30px;
}

.stat-card {
    background: #1e293b;
    padding: 22px;
    border-radius: 12px;
    border: 1px solid #334155;
}

.stat-card p {
    color: #94a3b8;
    margin-bottom: 12px;
}

.stat-card h2 {
    font-size: 30px;
    margin: 0;
    color: #38bdf8;
}

.section {
    background: #1e293b;
    padding: 22px;
    border-radius: 12px;
    margin-bottom: 25px;
    border: 1px solid #334155;
}

.chart-container {
    max-width: 650px;
    height: 300px;
}

.filters {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    margin-bottom: 20px;
}

input, select {
    background: #0f172a;
    color: white;
    border: 1px solid #475569;
    padding: 11px;
    border-radius: 6px;
}

input[type="text"] {
    min-width: 200px;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 900px;
}

.table-wrap {
    overflow-x: auto;
}

th, td {
    padding: 13px;
    border-bottom: 1px solid #334155;
    text-align: left;
    vertical-align: middle;
}

th {
    background: #334155;
    color: #38bdf8;
}

td {
    color: #e2e8f0;
}

.preview {
    width: 100px;
    max-height: 85px;
    object-fit: cover;
    border-radius: 6px;
}

video.preview {
    background: #000;
}

.result-ai {
    color: #f87171;
    font-weight: bold;
}

.result-authentic {
    color: #4ade80;
    font-weight: bold;
}

.result-inconclusive {
    color: #facc15;
    font-weight: bold;
}

.pagination {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-top: 22px;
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

.pagination .disabled {
    opacity: 0.4;
}

.empty {
    text-align: center;
    padding: 30px;
    color: #94a3b8;
}

@media(max-width: 600px) {

    body {
        padding: 12px;
    }

    .section {
        padding: 14px;
    }

    header {
        align-items: flex-start;
    }

}

</style>

</head>

<body>

<div class="container">

<header>

    <div>
        <h1>TruthLens Admin</h1>
        <p class="subtitle">
            Admin Dashboard & Media Management
        </p>
    </div>

    <!-- Admin Navigation -->
    <div class="actions">

        <a href="index.php" class="btn btn-blue">
            Home
        </a>

        <a href="history.php" class="btn btn-gray">
            Upload History
        </a>

        <a href="admin_settings.php" class="btn btn-purple">
            Admin Settings
        </a>

        <a href="admin_change_password.php" class="btn btn-green">
            Change Password
        </a>

        <a href="system_status.php" class="btn btn-purple">
            System Health Check
        </a>

        <a
            href="admin_logout.php"
            class="btn btn-red"
            onclick="return confirm('Are you sure you want to logout?');"
        >
            Logout
        </a>

    </div>

</header>

<?php if (isset($_GET["deleted"])): ?>

<div class="section">
    <p style="color:#4ade80;">
        Media record deleted successfully.
    </p>
</div>

<?php endif; ?>

<!-- Dashboard Statistics -->

<div class="stats">

    <div class="stat-card">
        <p>Total Uploads</p>
        <h2><?php echo $totalUploads; ?></h2>
    </div>

    <div class="stat-card">
        <p>Total Images</p>
        <h2><?php echo $totalImages; ?></h2>
    </div>

    <div class="stat-card">
        <p>Total Videos</p>
        <h2><?php echo $totalVideos; ?></h2>
    </div>

    <div class="stat-card">
        <p>AI Generated</p>
        <h2><?php echo $totalAI; ?></h2>
    </div>

    <div class="stat-card">
        <p>Likely Authentic</p>
        <h2><?php echo $totalAuthentic; ?></h2>
    </div>

    <div class="stat-card">
        <p>Inconclusive</p>
        <h2><?php echo $totalInconclusive; ?></h2>
    </div>

</div>

<!-- Analytics Chart -->

<div class="section">

    <h2>Analytics Overview</h2>

    <div class="chart-container">
        <canvas id="analyticsChart"></canvas>
    </div>

</div>

<!-- Backup and Export -->

<div class="section">

    <h2>Reports & Backup Management</h2>

    <div class="actions">

        <a href="<?php echo e($csvURL); ?>" class="btn btn-green">
            Export CSV
        </a>

        <a href="<?php echo e($pdfURL); ?>" class="btn btn-purple">
            Export PDF
        </a>

        <a
            href="admin_backup.php?token=<?php echo urlencode($csrfToken); ?>"
            class="btn btn-blue"
            onclick="return confirm('Download database backup?');"
        >
            Database Backup
        </a>

        <a
            href="admin_media_backup.php?token=<?php echo urlencode($csrfToken); ?>"
            class="btn btn-green"
            onclick="return confirm('Download all uploaded media files as ZIP?');"
        >
            Media Backup ZIP
        </a>

        <a href="system_status.php" class="btn btn-purple">
            System Health Check
        </a>

    </div>

</div>

<!-- Search and Filters -->

<div class="section">

    <h2>Search & Filter Uploads</h2>

    <form method="GET" action="admin.php" class="filters">

        <input
            type="text"
            name="search"
            placeholder="Search filename..."
            value="<?php echo e($search); ?>"
        >

        <select name="type">

            <option value="">All Media Types</option>

            <option
                value="image"
                <?php echo $type === "image" ? "selected" : ""; ?>
            >
                Images
            </option>

            <option
                value="video"
                <?php echo $type === "video" ? "selected" : ""; ?>
            >
                Videos
            </option>

        </select>

        <select name="result">

            <option value="">All Results</option>

            <option
                value="ai"
                <?php echo $resultFilter === "ai" ? "selected" : ""; ?>
            >
                AI Generated
            </option>

            <option
                value="authentic"
                <?php echo $resultFilter === "authentic" ? "selected" : ""; ?>
            >
                Likely Authentic
            </option>

            <option
                value="inconclusive"
                <?php echo $resultFilter === "inconclusive" ? "selected" : ""; ?>
            >
                Inconclusive
            </option>

        </select>

        <input
            type="date"
            name="start_date"
            value="<?php echo e($startDate); ?>"
        >

        <input
            type="date"
            name="end_date"
            value="<?php echo e($endDate); ?>"
        >

        <button type="submit" class="btn btn-blue">
            Apply Filters
        </button>

        <a href="admin.php" class="btn btn-gray">
            Reset
        </a>

    </form>

    <p class="subtitle">
        Showing <?php echo $totalFiltered; ?> matching records.
    </p>

</div>

<!-- Recent Uploads -->

<div class="section">

    <h2>Recent Uploads</h2>

    <div class="table-wrap">

        <table>

            <thead>

                <tr>
                    <th>ID</th>
                    <th>Preview</th>
                    <th>File Name</th>
                    <th>File Type</th>
                    <th>Detection Result</th>
                    <th>Upload Date</th>
                    <th>Actions</th>
                </tr>

            </thead>

            <tbody>

            <?php if ($mediaResult->num_rows > 0): ?>

                <?php while ($row = $mediaResult->fetch_assoc()): ?>

                    <?php

                    $fileName = basename($row["file_name"]);

                    $fileURL = "uploads/" . rawurlencode($fileName);

                    $fileType = strtolower($row["file_type"] ?? "");

                    $detection = strtolower(
                        $row["detection_result"] ?? ""
                    );

                    $resultClass = "result-inconclusive";

                    if (
                        strpos($detection, "ai-generated") !== false
                    ) {
                        $resultClass = "result-ai";

                    } elseif (
                        strpos($detection, "authentic") !== false
                    ) {
                        $resultClass = "result-authentic";
                    }

                    $isImage = strpos($fileType, "image/") === 0;

                    $isVideo = strpos($fileType, "video/") === 0;

                    ?>

                    <tr>

                        <td>
                            <?php echo (int)$row["id"]; ?>
                        </td>

                        <td>

                            <?php if ($isImage): ?>

                                <a
                                    href="<?php echo e($fileURL); ?>"
                                    target="_blank"
                                >

                                    <img
                                        src="<?php echo e($fileURL); ?>"
                                        class="preview"
                                        alt="Uploaded image"
                                        loading="lazy"
                                    >

                                </a>

                            <?php elseif ($isVideo): ?>

                                <video
                                    class="preview"
                                    controls
                                    preload="metadata"
                                >

                                    <source
                                        src="<?php echo e($fileURL); ?>"
                                        type="<?php echo e($fileType); ?>"
                                    >

                                </video>

                            <?php else: ?>

                                <span>Preview unavailable</span>

                            <?php endif; ?>

                        </td>

                        <td>
                            <?php echo e($row["file_name"]); ?>
                        </td>

                        <td>
                            <?php echo e($row["file_type"]); ?>
                        </td>

                        <td class="<?php echo e($resultClass); ?>">
                            <?php echo e($row["detection_result"]); ?>
                        </td>

                        <td>
                            <?php echo e($row["upload_date"]); ?>
                        </td>

                        <td>

                            <div class="actions">

                                <a
                                    href="<?php echo e($fileURL); ?>"
                                    target="_blank"
                                    class="btn btn-blue"
                                >
                                    View Media
                                </a>

                                <a
                                    href="result.php?id=<?php echo (int)$row["id"]; ?>"
                                    class="btn btn-green"
                                >
                                    View Result
                                </a>

                                <form
                                    method="POST"
                                    action="admin_delete.php"
                                    onsubmit="return confirm('Are you sure you want to delete this media?');"
                                >

                                    <input
                                        type="hidden"
                                        name="id"
                                        value="<?php echo (int)$row["id"]; ?>"
                                    >

                                    <input
                                        type="hidden"
                                        name="csrf_token"
                                        value="<?php echo e($csrfToken); ?>"
                                    >

                                    <button
                                        type="submit"
                                        class="btn btn-red"
                                    >
                                        Delete
                                    </button>

                                </form>

                            </div>

                        </td>

                    </tr>

                <?php endwhile; ?>

            <?php else: ?>

                <tr>

                    <td colspan="7" class="empty">
                        No media records found.
                    </td>

                </tr>

            <?php endif; ?>

            </tbody>

        </table>

    </div>

    <!-- Pagination -->

    <?php if ($totalPages > 1): ?>

        <div class="pagination">

            <?php if ($page > 1): ?>

                <a href="<?php echo e(pageURL($page - 1, $exportParams)); ?>">
                    Previous
                </a>

            <?php else: ?>

                <span class="disabled">Previous</span>

            <?php endif; ?>

            <?php for ($i = 1; $i <= $totalPages; $i++): ?>

                <?php if ($i === $page): ?>

                    <span class="active">
                        <?php echo $i; ?>
                    </span>

                <?php else: ?>

                    <a href="<?php echo e(pageURL($i, $exportParams)); ?>">
                        <?php echo $i; ?>
                    </a>

                <?php endif; ?>

            <?php endfor; ?>

            <?php if ($page < $totalPages): ?>

                <a href="<?php echo e(pageURL($page + 1, $exportParams)); ?>">
                    Next
                </a>

            <?php else: ?>

                <span class="disabled">Next</span>

            <?php endif; ?>

        </div>

    <?php endif; ?>

</div>

</div>

<script>

const chartCanvas = document.getElementById("analyticsChart");

new Chart(chartCanvas, {

    type: "bar",

    data: {

        labels: [
            "AI Generated",
            "Likely Authentic",
            "Inconclusive"
        ],

        datasets: [{

            label: "Media Count",

            data: [
                <?php echo $totalAI; ?>,
                <?php echo $totalAuthentic; ?>,
                <?php echo $totalInconclusive; ?>
            ],

            backgroundColor: [
                "#ef4444",
                "#22c55e",
                "#eab308"
            ],

            borderRadius: 7

        }]

    },

    options: {

        responsive: true,

        maintainAspectRatio: false,

        plugins: {

            legend: {

                labels: {
                    color: "#ffffff"
                }

            }

        },

        scales: {

            x: {

                ticks: {
                    color: "#ffffff"
                },

                grid: {
                    color: "#334155"
                }

            },

            y: {

                beginAtZero: true,

                ticks: {
                    color: "#ffffff",
                    precision: 0
                },

                grid: {
                    color: "#334155"
                }

            }

        }

    }

});

</script>

</body>
</html>

<?php

$dataStmt->close();
$conn->close();

?>
