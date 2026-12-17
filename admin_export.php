
<?php
session_start();
include "db.php";

// Admin login check
if (!isset($_SESSION["truthlens_admin"])) {
    header("Location: admin_login.php");
    exit;
}

// Get filters
$search = trim($_GET["search"] ?? "");
$type = $_GET["type"] ?? "";
$resultFilter = $_GET["result"] ?? "";
$startDate = $_GET["start_date"] ?? "";
$endDate = $_GET["end_date"] ?? "";

// Validate filters
if (!in_array($type, ["", "image", "video"], true)) {
    $type = "";
}

if (!in_array($resultFilter, ["", "ai", "authentic", "inconclusive"], true)) {
    $resultFilter = "";
}

function validExportDate($date) {
    if (!$date) return "";
    $d = DateTime::createFromFormat("Y-m-d", $date);
    return ($d && $d->format("Y-m-d") === $date) ? $date : "";
}

$startDate = validExportDate($startDate);
$endDate = validExportDate($endDate);

if ($startDate && $endDate && $startDate > $endDate) {
    exit("Invalid date range.");
}

// Build query
$where = " WHERE 1=1 ";
$params = [];
$types = "";

// Filename search
if ($search !== "") {
    $where .= " AND file_name LIKE ?";
    $params[] = "%" . $search . "%";
    $types .= "s";
}

// Image / Video filter
if ($type === "image") {
    $where .= " AND file_type LIKE 'image/%'";
} elseif ($type === "video") {
    $where .= " AND file_type LIKE 'video/%'";
}

// Detection result filter
if ($resultFilter === "ai") {
    $where .= " AND detection_result LIKE '%AI-generated%'";
} elseif ($resultFilter === "authentic") {
    $where .= " AND detection_result LIKE '%authentic%'";
} elseif ($resultFilter === "inconclusive") {
    $where .= " AND detection_result LIKE '%Inconclusive%'";
}

// Date filters
if ($startDate !== "") {
    $where .= " AND upload_date >= ?";
    $params[] = $startDate . " 00:00:00";
    $types .= "s";
}

if ($endDate !== "") {
    $where .= " AND upload_date <= ?";
    $params[] = $endDate . " 23:59:59";
    $types .= "s";
}

// Fetch records
$sql = "SELECT id, file_name, file_type, detection_result, upload_date
        FROM media $where ORDER BY id DESC";

$stmt = $conn->prepare($sql);

if (!$stmt) {
    exit("Database query failed.");
}

if (!empty($params)) {
    $stmt->bind_param($types, ...$params);
}

$stmt->execute();
$data = $stmt->get_result();

// CSV download
$filename = "TruthLens_Report_" . date("Y-m-d_H-i-s") . ".csv";

header("Content-Type: text/csv; charset=UTF-8");
header("Content-Disposition: attachment; filename=\"$filename\"");

$output = fopen("php://output", "w");

// UTF-8 BOM for Excel
fprintf($output, chr(0xEF) . chr(0xBB) . chr(0xBF));

// CSV headings
fputcsv($output, [
    "ID",
    "File Name",
    "File Type",
    "Detection Result",
    "Upload Date"
]);

while ($row = $data->fetch_assoc()) {

    // Reduce spreadsheet formula execution risk
    foreach (["file_name", "file_type", "detection_result"] as $field) {
        $value = (string)($row[$field] ?? "");

        if (preg_match('/^[\s]*[=+\-@]/', $value)) {
            $row[$field] = "'" . $value;
        }
    }

    fputcsv($output, [
        $row["id"],
        $row["file_name"],
        $row["file_type"],
        $row["detection_result"],
        $row["upload_date"]
    ]);
}

fclose($output);
$stmt->close();
$conn->close();
exit;
