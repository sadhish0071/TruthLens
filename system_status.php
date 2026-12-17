
<?php
ini_set("session.use_strict_mode", "1");

session_set_cookie_params([
    "httponly" => true,
    "secure" => false,
    "samesite" => "Strict"
]);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Admin protection
if (
    !isset($_SESSION["truthlens_admin"]) ||
    $_SESSION["truthlens_admin"] !== true
) {
    header("Location: admin_login.php");
    exit;
}

require_once "db.php";

// Helper function
function checkStatus($condition) {
    return $condition ? "ONLINE" : "OFFLINE";
}

function statusColor($status) {
    return $status === "ONLINE" ? "#16a34a" : "#dc2626";
}

// 1. MySQL
$mysqlStatus = isset($conn) && $conn instanceof mysqli
    && $conn->connect_errno === 0;

// 2. Python
$pythonPath = __DIR__ . "/ai_env313/Scripts/python.exe";
$pythonStatus = file_exists($pythonPath);

// 3. ONNX Model
$modelPath = __DIR__ . "/models/image_detector/model.onnx";
$modelStatus = file_exists($modelPath);

// 4. Video detector folder
$videoFolder = __DIR__ . "/models/video_detector";
$videoStatus = is_dir($videoFolder);

// 5. Upload folder
$uploadFolder = __DIR__ . "/uploads";
$uploadStatus = is_dir($uploadFolder) && is_writable($uploadFolder);

// 6. PHP Extensions
$zipStatus = extension_loaded("zip");
$gdStatus = extension_loaded("gd");
$fileinfoStatus = extension_loaded("fileinfo");

// 7. PHP Session
$sessionStatus = session_status() === PHP_SESSION_ACTIVE;

// 8. Upload limits
$uploadLimit = ini_get("upload_max_filesize");
$postLimit = ini_get("post_max_size");

// 9. PHP Version
$phpVersion = PHP_VERSION;

// 10. Overall status
$checks = [
    $mysqlStatus,
    $pythonStatus,
    $modelStatus,
    $videoStatus,
    $uploadStatus,
    $zipStatus,
    $gdStatus,
    $fileinfoStatus,
    $sessionStatus
];

$overallStatus = !in_array(false, $checks, true);

function showRow($name, $status, $details) {
    $color = statusColor($status);

    echo "<tr>";
    echo "<td>" . htmlspecialchars($name) . "</td>";
    echo "<td style='color:$color;font-weight:bold;'>"
        . htmlspecialchars($status) . "</td>";
    echo "<td>" . htmlspecialchars($details) . "</td>";
    echo "</tr>";
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>TruthLens System Health</title>

<style>
* {
    box-sizing: border-box;
}

body {
    margin: 0;
    padding: 25px;
    font-family: Arial, sans-serif;
    background: #0f172a;
    color: white;
}

.container {
    max-width: 1000px;
    margin: auto;
}

h1 {
    color: #38bdf8;
}

.card {
    background: #1e293b;
    padding: 22px;
    border-radius: 12px;
    margin: 20px 0;
}

table {
    width: 100%;
    border-collapse: collapse;
    background: #1e293b;
    border-radius: 10px;
    overflow: hidden;
}

th, td {
    padding: 14px;
    border-bottom: 1px solid #334155;
    text-align: left;
}

th {
    background: #334155;
    color: #38bdf8;
}

tr:hover {
    background: #273449;
}

button {
    padding: 12px 20px;
    background: #0284c7;
    color: white;
    border: none;
    border-radius: 7px;
    cursor: pointer;
    margin-top: 20px;
}

button:hover {
    background: #0369a1;
}

.success {
    color: #22c55e;
    font-weight: bold;
}

.error {
    color: #ef4444;
    font-weight: bold;
}

@media(max-width:600px) {
    body {
        padding: 12px;
    }

    th, td {
        padding: 9px;
        font-size: 13px;
    }
}
</style>
</head>

<body>

<div class="container">

<h1>TruthLens System Health Check</h1>

<div class="card">
    <h2>Overall System Status</h2>

    <?php if ($overallStatus): ?>
        <h2 class="success">ALL CHECKS ONLINE</h2>
    <?php else: ?>
        <h2 class="error">SOME CHECKS NEED ATTENTION</h2>
    <?php endif; ?>

    <p>PHP Version: <?php echo htmlspecialchars($phpVersion); ?></p>
    <p>Upload Maximum Size: <?php echo htmlspecialchars($uploadLimit); ?></p>
    <p>POST Maximum Size: <?php echo htmlspecialchars($postLimit); ?></p>
</div>

<div class="card">

<h2>System Components</h2>

<table>
<thead>
<tr>
    <th>Component</th>
    <th>Status</th>
    <th>Details</th>
</tr>
</thead>

<tbody>

<?php
showRow(
    "MySQL Database",
    checkStatus($mysqlStatus),
    $mysqlStatus ? "Database connected" : "Database connection failed"
);

showRow(
    "Python",
    checkStatus($pythonStatus),
    $pythonStatus ? "Python executable found" : "Python executable not found"
);

showRow(
    "ONNX Model",
    checkStatus($modelStatus),
    $modelStatus ? "Image model found" : "Model file missing"
);

showRow(
    "Video Detector Folder",
    checkStatus($videoStatus),
    $videoStatus ? "Folder found (dedicated video model not verified)" : "Folder missing"
);

showRow(
    "Uploads Folder",
    checkStatus($uploadStatus),
    $uploadStatus ? "Writable" : "Missing or not writable"
);

showRow(
    "PHP ZIP",
    checkStatus($zipStatus),
    $zipStatus ? "Enabled" : "Disabled"
);

showRow(
    "PHP GD",
    checkStatus($gdStatus),
    $gdStatus ? "Enabled" : "Disabled"
);

showRow(
    "PHP Fileinfo",
    checkStatus($fileinfoStatus),
    $fileinfoStatus ? "Enabled" : "Disabled"
);

showRow(
    "PHP Session",
    checkStatus($sessionStatus),
    $sessionStatus ? "Session started successfully" : "Session not started"
);
?>

</tbody>
</table>

<button onclick="window.location.href='admin.php'">
    Back to Admin Dashboard
</button>

<button onclick="window.location.reload()">
    Refresh Status
</button>

</div>
</div>

</body>
</html>
