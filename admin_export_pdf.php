
<?php
session_start();
include "db.php";

// Admin login protection
if (!isset($_SESSION["truthlens_admin"])) {
    header("Location: admin_login.php");
    exit;
}

// Validate date
function validPDFDate($date) {
    if (!$date) return "";

    $d = DateTime::createFromFormat("Y-m-d", $date);

    return ($d && $d->format("Y-m-d") === $date) ? $date : "";
}

// Get filters
$search = trim($_GET["search"] ?? "");
$type = $_GET["type"] ?? "";
$resultFilter = $_GET["result"] ?? "";

$startDate = validPDFDate($_GET["start_date"] ?? "");
$endDate = validPDFDate($_GET["end_date"] ?? "");

// Validate filter values
if (!in_array($type, ["", "image", "video"], true)) {
    $type = "";
}

if (!in_array($resultFilter, ["", "ai", "authentic", "inconclusive"], true)) {
    $resultFilter = "";
}

if ($startDate && $endDate && $startDate > $endDate) {
    exit("Invalid date range.");
}

// Build SQL query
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
        FROM media" . $where . " ORDER BY id DESC";

$stmt = $conn->prepare($sql);

if (!$stmt) {
    exit("Database query failed.");
}

if (!empty($params)) {
    $stmt->bind_param($types, ...$params);
}

$stmt->execute();
$result = $stmt->get_result();

// Convert text to PDF-safe ASCII
function pdfText($text) {
    $text = (string)$text;

    if (function_exists("iconv")) {
        $converted = @iconv("UTF-8", "ASCII//TRANSLIT//IGNORE", $text);

        if ($converted !== false) {
            $text = $converted;
        }
    }

    $text = preg_replace('/[^\x20-\x7E]/', '?', $text);

    return str_replace(
        ["\\", "(", ")"],
        ["\\\\", "\\(", "\\)"],
        $text
    );
}

// Prepare report rows
$lines = [];

$lines[] = "TRUTHLENS - MEDIA DETECTION REPORT";
$lines[] = "Generated: " . date("d-m-Y H:i:s");
$lines[] = "Filename Search: " . ($search ?: "All Files");
$lines[] = "Media Type: " . ($type ?: "All Media");
$lines[] = "Result Filter: " . ($resultFilter ?: "All Results");
$lines[] = "Start Date: " . ($startDate ?: "All");
$lines[] = "End Date: " . ($endDate ?: "All");
$lines[] = "Total Records: " . $result->num_rows;
$lines[] = "";
$lines[] = "ID | FILE NAME | FILE TYPE | DETECTION RESULT | UPLOAD DATE";
$lines[] = str_repeat("-", 105);

while ($row = $result->fetch_assoc()) {

    $id = (string)$row["id"];
    $name = substr((string)$row["file_name"], 0, 25);
    $fileType = substr((string)$row["file_type"], 0, 12);
    $detection = substr((string)$row["detection_result"], 0, 25);
    $date = (string)$row["upload_date"];

    $line = str_pad($id, 4)
        . " | " . str_pad($name, 25)
        . " | " . str_pad($fileType, 12)
        . " | " . str_pad($detection, 25)
        . " | " . $date;

    $lines[] = $line;
}

$stmt->close();
$conn->close();

// Split report into pages
$chunks = array_chunk($lines, 43);

if (empty($chunks)) {
    $chunks = [[]];
}

$objects = [];

// PDF Catalog
$objects[1] = "<< /Type /Catalog /Pages 2 0 R >>";

// PDF Font
$objects[3] = "<< /Type /Font /Subtype /Type1 /BaseFont /Courier >>";

$pageIds = [];

foreach ($chunks as $index => $chunk) {

    $pageId = 4 + ($index * 2);
    $streamId = $pageId + 1;

    $pageIds[] = $pageId;

    $content = "BT\n/F1 8 Tf\n";
    $y = 800;

    foreach ($chunk as $line) {

        $safeLine = pdfText($line);

        $content .= "1 0 0 1 30 " . $y . " Tm\n";
        $content .= "(" . $safeLine . ") Tj\n";

        $y -= 17;
    }

    $content .= "ET\n";

    $objects[$pageId] =
        "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 842 595] "
        . "/Resources << /Font << /F1 3 0 R >> >> "
        . "/Contents " . $streamId . " 0 R >>";

    $objects[$streamId] =
        "<< /Length " . strlen($content) . " >>\n"
        . "stream\n" . $content . "endstream";
}

// Pages object
$kids = [];

foreach ($pageIds as $id) {
    $kids[] = $id . " 0 R";
}

$objects[2] = "<< /Type /Pages /Kids ["
    . implode(" ", $kids)
    . "] /Count " . count($pageIds) . " >>";

// Build PDF
ksort($objects);

$pdf = "%PDF-1.4\n";
$offsets = [0];

foreach ($objects as $id => $object) {

    $offsets[$id] = strlen($pdf);

    $pdf .= $id . " 0 obj\n";
    $pdf .= $object . "\n";
    $pdf .= "endobj\n";
}

// Cross-reference table
$xrefPosition = strlen($pdf);
$totalObjects = count($objects) + 1;

$pdf .= "xref\n";
$pdf .= "0 " . $totalObjects . "\n";
$pdf .= "0000000000 65535 f \n";

for ($i = 1; $i < $totalObjects; $i++) {
    $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
}

$pdf .= "trailer\n";
$pdf .= "<< /Size " . $totalObjects . " /Root 1 0 R >>\n";
$pdf .= "startxref\n";
$pdf .= $xrefPosition . "\n";
$pdf .= "%%EOF";

// Download PDF
$filename = "TruthLens_Report_" . date("Y-m-d_H-i-s") . ".pdf";

header("Content-Type: application/pdf");
header('Content-Disposition: attachment; filename="' . $filename . '"');
header("Content-Length: " . strlen($pdf));

echo $pdf;
exit;
