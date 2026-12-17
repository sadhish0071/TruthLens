
<?php

// =====================================
// TRUTHLENS ADMIN - SESSION SECURITY
// =====================================

ini_set("session.use_strict_mode", "1");

session_set_cookie_params([
    "httponly" => true,
    "secure" => false, // Localhost HTTP
    "samesite" => "Strict"
]);

session_start();

include "db.php";

// =====================================
// ADMIN LOGIN PROTECTION
// =====================================

if (
    !isset($_SESSION["truthlens_admin"]) ||
    $_SESSION["truthlens_admin"] !== true
) {
    header("Location: admin_login.php");
    exit;
}

// Session inactivity timeout: 30 minutes
$sessionTimeout = 1800;

if (
    isset($_SESSION["last_activity"]) &&
    (time() - $_SESSION["last_activity"]) > $sessionTimeout
) {
    session_unset();
    session_destroy();

    header("Location: admin_login.php?timeout=1");
    exit;
}

$_SESSION["last_activity"] = time();

// Session ID validation
if (!isset($_SESSION["created_at"])) {
    $_SESSION["created_at"] = time();
}

if (time() - $_SESSION["created_at"] > 900) {
    session_regenerate_id(true);
    $_SESSION["created_at"] = time();
}

// =====================================
// CSRF TOKEN
// =====================================

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

// =====================================
// COUNT HELPER
// =====================================

function getCount($conn, $sql) {

    $result = $conn->query($sql);

    if ($result) {
        $row = $result->fetch_assoc();
        return (int)($row["total"] ?? 0);
    }

    return 0;
}

// =====================================
// DASHBOARD STATISTICS
// =====================================

$totalUploads = getCount($conn, "SELECT COUNT(*) AS total FROM media");

$totalImages = getCount($conn,
    "SELECT COUNT(*) AS total FROM media WHERE file_type LIKE 'image/%'"
);

$totalVideos = getCount($conn,
    "SELECT COUNT(*) AS total FROM media WHERE file_type LIKE 'video/%'"
);

$totalAI = getCount($conn,
    "SELECT COUNT(*) AS total FROM media WHERE detection_result LIKE '%AI-generated%'"
);

$totalAuthentic = getCount($conn,
    "SELECT COUNT(*) AS total FROM media WHERE detection_result LIKE '%authentic%'"
);

$totalInconclusive = getCount($conn,
    "SELECT COUNT(*) AS total FROM media WHERE detection_result LIKE '%Inconclusive%'"
);

// =====================================
// SEARCH AND FILTERS
// =====================================

$search = trim($_GET["search"] ?? "");
$type = $_GET["type"] ?? "";
$resultFilter = $_GET["result"] ?? "";

$startDate = $_GET["start_date"] ?? "";
$endDate = $_GET["end_date"] ?? "";

if (!in_array($type, ["", "image", "video"], true)) {
    $type = "";
}

if (!in_array($resultFilter, ["", "ai", "authentic", "inconclusive"], true)) {
    $resultFilter = "";
}

function validDate($date) {

    if ($date === "") {
        return true;
    }

    $d = DateTime::createFromFormat("Y-m-d", $date);

    return $d && $d->format("Y-m-d") === $date;
}

if (!validDate($startDate)) {
    $startDate = "";
}

if (!validDate($endDate)) {
    $endDate = "";
}

if ($startDate && $endDate && $startDate > $endDate) {
    $startDate = "";
    $endDate = "";
}

// =====================================
// BUILD FILTER QUERY
// =====================================

$where = [];
$params = [];
$paramTypes = "";

if ($search !== "") {

    $where[] = "file_name LIKE ?";
    $params[] = "%" . $search . "%";
    $paramTypes .= "s";
}

if ($type === "image") {

    $where[] = "file_type LIKE 'image/%'";

} elseif ($type === "video") {

    $where[] = "file_type LIKE 'video/%'";

}

if ($resultFilter === "ai") {

    $where[] = "detection_result LIKE '%AI-generated%'";

} elseif ($resultFilter === "authentic") {

    $where[] = "detection_result LIKE '%authentic%'";

} elseif ($resultFilter === "inconclusive") {

    $where[] = "detection_result LIKE '%Inconclusive%'";

}

if ($startDate !== "") {

    $where[] = "upload_date >= ?";
    $params[] = $startDate . " 00:00:00";
    $paramTypes .= "s";
}

if ($endDate !== "") {

    $where[] = "upload_date <= ?";
    $params[] = $endDate . " 23:59:59";
    $paramTypes .= "s";
}

$whereSQL = count($where)
    ? "WHERE " . implode(" AND ", $where)
    : "";

// =====================================
// COUNT FILTERED RECORDS
// =====================================

$countSQL = "SELECT COUNT(*) AS total FROM media $whereSQL";

$countStmt = $conn->prepare($countSQL);

if (!$countStmt) {
    die("Database error.");
}

if ($paramTypes !== "") {
    $countStmt->bind_param($paramTypes, ...$params);
}

$countStmt->execute();

$countResult = $countStmt->get_result();

$totalFiltered = (int)$countResult->fetch_assoc()["total"];

$countStmt->close();

// =====================================
// PAGINATION
// =====================================

$perPage = 10;

$totalPages = max(
    1,
    (int)ceil($totalFiltered / $perPage)
);

$page = max(1, (int)($_GET["page"] ?? 1));

$page = min($page, $totalPages);

$offset = ($page - 1) * $perPage;

// =====================================
// FETCH RECORDS
// =====================================

$sql = "SELECT * FROM media
        $whereSQL
        ORDER BY id DESC
        LIMIT ? OFFSET ?";

$stmt = $conn->prepare($sql);

if (!$stmt) {
    die("Database error.");
}

$finalParams = $params;
$finalTypes = $paramTypes . "ii";

$finalParams[] = $perPage;
$finalParams[] = $offset;

$stmt->bind_param($finalTypes, ...$finalParams);

$stmt->execute();

$records = $stmt->get_result();

// =====================================
// PAGINATION URL
// =====================================

function pageUrl(
    $pageNumber,
    $search,
    $type,
    $resultFilter,
    $startDate,
    $endDate
) {

    return "?" . http_build_query([
        "search" => $search,
        "type" => $type,
        "result" => $resultFilter,
        "start_date" => $startDate,
        "end_date" => $endDate,
        "page" => $pageNumber
    ]);
}

// =====================================
// EXPORT URLS
// =====================================

$exportUrl = "admin_export.php?" . http_build_query([
    "search" => $search,
    "type" => $type,
    "result" => $resultFilter,
    "start_date" => $startDate,
    "end_date" => $endDate
]);

$pdfUrl = "admin_export_pdf.php?" . http_build_query([
    "search" => $search,
    "type" => $type,
    "result" => $resultFilter,
    "start_date" => $startDate,
    "end_date" => $endDate
]);

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">

<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>TruthLens - Admin Dashboard</title>

<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

<style>

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
}

body {
    font-family: Arial, sans-serif;
    background: #101426;
    color: white;
    padding: 25px;
}

.container {
    max-width: 1400px;
    margin: auto;
}

.header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 15px;
    margin-bottom: 30px;
}

.header h1 {
    color: #6c8cff;
}

.header-buttons {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
}

.btn {
    display: inline-block;
    padding: 11px 17px;
    border-radius: 8px;
    text-decoration: none;
    color: white;
    background: #536dfe;
    border: none;
    cursor: pointer;
    font-size: 14px;
}

.logout {
    background: #dc3545;
}

.stats {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
    gap: 18px;
    margin-bottom: 30px;
}

.stat-card {
    background: #1b2340;
    padding: 22px;
    border-radius: 14px;
    border: 1px solid #303b61;
}

.stat-card h3 {
    font-size: 14px;
    color: #aab5d5;
    margin-bottom: 12px;
}

.stat-card p {
    font-size: 30px;
    font-weight: bold;
    color: #6c8cff;
}

.section {
    background: #1b2340;
    padding: 22px;
    border-radius: 14px;
    margin-bottom: 25px;
    border: 1px solid #303b61;
}

.section h2 {
    margin-bottom: 20px;
}

.chart-container {
    max-width: 700px;
    height: 300px;
}

.filters {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    margin-bottom: 20px;
}

input, select {
    background: #101a32;
    color: white;
    border: 1px solid #455477;
    border-radius: 7px;
    padding: 11px;
    min-width: 140px;
}

input::placeholder {
    color: #aab5d5;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 950px;
}

th, td {
    padding: 13px;
    border-bottom: 1px solid #34405f;
    text-align: left;
    font-size: 13px;
}

th {
    color: #8fa8ff;
    background: #202b4c;
}

.table-wrapper {
    overflow-x: auto;
}

.preview {
    width: 90px;
    height: 65px;
    object-fit: cover;
    border-radius: 7px;
    background: #101426;
}

video.preview {
    object-fit: contain;
}

.action {
    display: inline-block;
    padding: 7px 10px;
    border-radius: 6px;
    text-decoration: none;
    color: white;
    background: #536dfe;
    margin: 3px;
    font-size: 12px;
}

.delete-btn {
    background: #dc3545;
    border: none;
    padding: 8px 11px;
    color: white;
    border-radius: 6px;
    cursor: pointer;
    margin: 3px;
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
    border-radius: 6px;
    background: #29365b;
    color: white;
    text-decoration: none;
}

.pagination .active {
    background: #536dfe;
}

.empty {
    padding: 25px;
    text-align: center;
    color: #aab5d5;
}

@media(max-width: 600px) {

    body {
        padding: 12px;
    }

    .section {
        padding: 14px;
    }

    .header h1 {
        font-size: 23px;
    }

}

</style>

</head>

<body>

<div class="container">

<div class="header">

    <h1>TruthLens Admin Dashboard</h1>

    <div class="header-buttons">

        <a href="index.php" class="btn">Home</a>

        <a href="history.php" class="btn">Upload History</a>

        <a href="admin_logout.php" class="btn logout">Logout</a>

    </div>

</div>

<!-- STATISTICS -->

<div class="stats">

    <div class="stat-card">
        <h3>Total Uploads</h3>
        <p><?php echo $totalUploads; ?></p>
    </div>

    <div class="stat-card">
        <h3>Total Images</h3>
        <p><?php echo $totalImages; ?></p>
    </div>

    <div class="stat-card">
        <h3>Total Videos</h3>
        <p><?php echo $totalVideos; ?></p>
    </div>

    <div class="stat-card">
        <h3>AI Generated</h3>
        <p><?php echo $totalAI; ?></p>
    </div>

    <div class="stat-card">
        <h3>Likely Authentic</h3>
        <p><?php echo $totalAuthentic; ?></p>
    </div>

    <div class="stat-card">
        <h3>Inconclusive</h3>
        <p><?php echo $totalInconclusive; ?></p>
    </div>

</div>

<!-- DETECTION CHART -->

<div class="section">

    <h2>Detection Analytics</h2>

    <div class="chart-container">
        <canvas id="detectionChart"></canvas>
    </div>

</div>

<script>

new Chart(document.getElementById("detectionChart"), {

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
                "#ff5c75",
                "#35c98b",
                "#ffbd4a"
            ],

            borderRadius: 8

        }]

    },

    options: {

        responsive: true,

        maintainAspectRatio: false,

        plugins: {

            legend: {
                labels: {
                    color: "white"
                }
            }

        },

        scales: {

            x: {
                ticks: {
                    color: "white"
                },
                grid: {
                    color: "#34405f"
                }
            },

            y: {
                beginAtZero: true,
                ticks: {
                    color: "white",
                    precision: 0
                },
                grid: {
                    color: "#34405f"
                }
            }

        }

    }

});

</script>

<!-- RECENT UPLOADS -->

<div class="section">

    <h2>Recent Uploads</h2>

    <!-- SEARCH AND FILTERS -->

    <form method="GET" class="filters">

        <input
            type="text"
            name="search"
            placeholder="Search filename..."
            value="<?php echo htmlspecialchars($search, ENT_QUOTES, "UTF-8"); ?>"
        >

        <select name="type">

            <option value="">All Media</option>

            <option value="image" <?php if ($type === "image") echo "selected"; ?>>
                Images
            </option>

            <option value="video" <?php if ($type === "video") echo "selected"; ?>>
                Videos
            </option>

        </select>

        <select name="result">

            <option value="">All Results</option>

            <option value="ai" <?php if ($resultFilter === "ai") echo "selected"; ?>>
                AI Generated
            </option>

            <option value="authentic" <?php if ($resultFilter === "authentic") echo "selected"; ?>>
                Likely Authentic
            </option>

            <option value="inconclusive" <?php if ($resultFilter === "inconclusive") echo "selected"; ?>>
                Inconclusive
            </option>

        </select>

        <input
            type="date"
            name="start_date"
            value="<?php echo htmlspecialchars($startDate, ENT_QUOTES, "UTF-8"); ?>"
        >

        <input
            type="date"
            name="end_date"
            value="<?php echo htmlspecialchars($endDate, ENT_QUOTES, "UTF-8"); ?>"
        >

        <button type="submit" class="btn">Apply Filters</button>

        <a href="admin.php" class="btn logout">Reset</a>

    </form>

    <!-- EXPORT BUTTONS -->

    <div class="filters">

        <a href="<?php echo htmlspecialchars($exportUrl, ENT_QUOTES, "UTF-8"); ?>" class="btn">
            Download CSV
        </a>

        <a
            href="<?php echo htmlspecialchars($pdfUrl, ENT_QUOTES, "UTF-8"); ?>"
            class="btn"
            style="background:#dc3545;"
        >
            Download PDF
        </a>

    </div>

    <p style="margin-bottom:15px;color:#aab5d5;">

        Showing <?php echo $records->num_rows; ?>

        of <?php echo $totalFiltered; ?> records

    </p>

    <div class="table-wrapper">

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

        <?php if ($records->num_rows > 0): ?>

            <?php while ($row = $records->fetch_assoc()): ?>

                <?php

                $fileName = basename($row["file_name"]);

                $fileUrl = "uploads/" . rawurlencode($fileName);

                $isVideo = strpos($row["file_type"], "video/") === 0;

                ?>

                <tr>

                    <td>
                        <?php echo (int)$row["id"]; ?>
                    </td>

                    <td>

                        <?php if ($isVideo): ?>

                            <video class="preview" controls preload="metadata">

                                <source src="<?php echo htmlspecialchars($fileUrl, ENT_QUOTES, "UTF-8"); ?>">

                            </video>

                        <?php else: ?>

                            <a href="<?php echo htmlspecialchars($fileUrl, ENT_QUOTES, "UTF-8"); ?>" target="_blank" rel="noopener noreferrer">

                                <img
                                    src="<?php echo htmlspecialchars($fileUrl, ENT_QUOTES, "UTF-8"); ?>"
                                    class="preview"
                                    alt="Media preview"
                                >

                            </a>

                        <?php endif; ?>

                    </td>

                    <td>
                        <?php echo htmlspecialchars($fileName, ENT_QUOTES, "UTF-8"); ?>
                    </td>

                    <td>
                        <?php echo htmlspecialchars($row["file_type"], ENT_QUOTES, "UTF-8"); ?>
                    </td>

                    <td>
                        <?php echo htmlspecialchars($row["detection_result"], ENT_QUOTES, "UTF-8"); ?>
                    </td>

                    <td>
                        <?php echo htmlspecialchars($row["upload_date"], ENT_QUOTES, "UTF-8"); ?>
                    </td>

                    <td>

                        <a
                            href="<?php echo htmlspecialchars($fileUrl, ENT_QUOTES, "UTF-8"); ?>"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="action"
                        >
                            View Media
                        </a>

                        <a
                            href="result.php?id=<?php echo (int)$row["id"]; ?>"
                            class="action"
                        >
                            View Result
                        </a>

                        <form
                            method="POST"
                            action="admin_delete.php"
                            style="display:inline;"
                            onsubmit="return confirm('Are you sure you want to delete this upload?');"
                        >

                            <input
                                type="hidden"
                                name="id"
                                value="<?php echo (int)$row["id"]; ?>"
                            >

                            <input
                                type="hidden"
                                name="csrf_token"
                                value="<?php echo htmlspecialchars($_SESSION["csrf_token"], ENT_QUOTES, "UTF-8"); ?>"
                            >

                            <button type="submit" class="delete-btn">
                                Delete
                            </button>

                        </form>

                    </td>

                </tr>

            <?php endwhile; ?>

        <?php else: ?>

            <tr>
                <td colspan="7" class="empty">
                    No uploads found.
                </td>
            </tr>

        <?php endif; ?>

        </tbody>

    </table>

    </div>

    <!-- PAGINATION -->

    <?php if ($totalFiltered > 0): ?>

        <div class="pagination">

            <?php if ($page > 1): ?>

                <a href="<?php echo htmlspecialchars(pageUrl(
                    $page - 1,
                    $search,
                    $type,
                    $resultFilter,
                    $startDate,
                    $endDate
                ), ENT_QUOTES, "UTF-8"); ?>">
                    Previous
                </a>

            <?php endif; ?>

            <?php for ($i = 1; $i <= $totalPages; $i++): ?>

                <?php if ($i === $page): ?>

                    <span class="active">
                        <?php echo $i; ?>
                    </span>

                <?php else: ?>

                    <a href="<?php echo htmlspecialchars(pageUrl(
                        $i,
                        $search,
                        $type,
                        $resultFilter,
                        $startDate,
                        $endDate
                    ), ENT_QUOTES, "UTF-8"); ?>">
                        <?php echo $i; ?>
                    </a>

                <?php endif; ?>

            <?php endfor; ?>

            <?php if ($page < $totalPages): ?>

                <a href="<?php echo htmlspecialchars(pageUrl(
                    $page + 1,
                    $search,
                    $type,
                    $resultFilter,
                    $startDate,
                    $endDate
                ), ENT_QUOTES, "UTF-8"); ?>">
                    Next
                </a>

            <?php endif; ?>

        </div>

    <?php endif; ?>

</div>

</div>

</body>
</html>

<?php

$stmt->close();
$conn->close();

?>
