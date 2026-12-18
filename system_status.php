<?php
ini_set("session.use_strict_mode", "1");

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        "httponly" => true,
        "secure" => true,
        "samesite" => "Strict"
    ]);
    session_start();
}

if (
    !isset($_SESSION["truthlens_admin"]) ||
    $_SESSION["truthlens_admin"] !== true
) {
    header("Location: admin_login.php");
    exit;
}

require_once "db.php";

function checkStatus($condition) {
    return $condition ? "ONLINE" : "OFFLINE";
}

function statusColor($status) {
    return $status === "ONLINE" ? "#16a34a" : "#dc2626";
}

function showRow($name, $status, $details) {
    echo "<tr>";
    echo "<td>" . htmlspecialchars($name) . "</td>";
    echo "<td style='color:" . statusColor($status) . ";font-weight:bold;'>"
        . htmlspecialchars($status) . "</td>";
    echo "<td>" . htmlspecialchars($details) . "</td>";
    echo "</tr>";
}

// Database
$mysqlStatus = isset($conn) &&
    $conn instanceof mysqli &&
    $conn->connect_errno === 0;

// Python: Render Linux path or configured environment path
$pythonPath = getenv("PYTHON_EXECUTABLE") ?: "/opt/truthlens-venv/bin/python";
$pythonStatus = is_file($pythonPath) && is_executable($pythonPath);

// ONNX model
$modelCandidates = [
    __DIR__ . "/models/image_detector/model.onnx",
    __DIR__ . "/models/model.onnx"
];

$modelPath = "";
foreach ($modelCandidates as $candidate) {
    if (is_file($candidate)) {
        $modelPath = $candidate;
        break;
    }
}
$modelStatus = $modelPath !== "";

// Video detector folder
$videoCandidates = [
    __DIR__ . "/models/video_detector",
    __DIR__ . "/video_detector",
    __DIR__ . "/models"
];

$videoFolder = "";
foreach ($videoCandidates as $candidate) {
    if (is_dir($candidate)) {
        $videoFolder = $candidate;
        break;
    }
}
$videoStatus = $videoFolder !== "";

// Upload folder
$uploadFolder = __DIR__ . "/uploads";
$uploadStatus = is_dir($uploadFolder) && is_writable($uploadFolder);

// PHP extensions
$zipStatus = extension_loaded("zip");
$gdStatus = extension_loaded("gd");
$fileinfoStatus = extension_loaded("fileinfo");

// Session
$sessionStatus = session_status() === PHP_SESSION_ACTIVE;

// Limits and version
$uploadLimit = ini_get("upload_max_filesize");
$postLimit = ini_get("post_max_size");
$phpVersion = PHP_VERSION;

// Overall status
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
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>TruthLens System Health</title>
<style>
*{box-sizing:border-box}
body{margin:0;padding:25px;font-family:Arial,sans-serif;background:#0f172a;color:white}
.container{max-width:1000px;margin:auto}
h1{color:#38bdf8}
.card{background:#1e293b;padding:22px;border-radius:12px;margin:20px 0}
table{width:100%;border-collapse:collapse;background:#1e293b}
th,td{padding:14px;border-bottom:1px solid #334155;text-align:left}
th{background:#334155;color:#38bdf8}
button{padding:12px 20px;background:#0284c7;color:white;border:0;border-radius:7px;cursor:pointer;margin:10px 8px 0 0}
.success{color:#22c55e}
.error{color:#ef4444}
@media(max-width:600px){body{padding:12px}th,td{padding:9px;font-size:13px}}
</style>
</head>
<body>
<div class="container">
<h1>TruthLens System Health Check</h1>

<div class="card">
<h2>Overall System Status</h2>
<h2 class="<?php echo $overallStatus ? 'success' : 'error'; ?>">
<?php echo $overallStatus ? 'ALL CHECKS ONLINE' : 'SOME CHECKS NEED ATTENTION'; ?>
</h2>
<p>PHP Version: <?php echo htmlspecialchars($phpVersion); ?></p>
<p>Upload Maximum Size: <?php echo htmlspecialchars($uploadLimit); ?></p>
<p>POST Maximum Size: <?php echo htmlspecialchars($postLimit); ?></p>
</div>

<div class="card">
<h2>System Components</h2>
<table>
<thead><tr><th>Component</th><th>Status</th><th>Details</th></tr></thead>
<tbody>
<?php
showRow("MySQL Database",checkStatus($mysqlStatus),$mysqlStatus?"Database connected":"Database connection failed");
showRow("Python",checkStatus($pythonStatus),$pythonStatus?"Python executable found":"Python executable not found: ".$pythonPath);
showRow("ONNX Model",checkStatus($modelStatus),$modelStatus?"Image model found":"Model file missing");
showRow("Video Detector Folder",checkStatus($videoStatus),$videoStatus?"Folder found: ".$videoFolder:"Video detector folder not found");
showRow("Uploads Folder",checkStatus($uploadStatus),$uploadStatus?"Writable":"Missing or not writable");
showRow("PHP ZIP",checkStatus($zipStatus),$zipStatus?"Enabled":"Disabled");
showRow("PHP GD",checkStatus($gdStatus),$gdStatus?"Enabled":"Disabled by hosting configuration");
showRow("PHP Fileinfo",checkStatus($fileinfoStatus),$fileinfoStatus?"Enabled":"Disabled");
showRow("PHP Session",checkStatus($sessionStatus),$sessionStatus?"Session started successfully":"Session not started");
?>
</tbody>
</table>

<button onclick="location.href='admin.php'">Back to Admin Dashboard</button>
<button onclick="location.reload()">Refresh Status</button>
</div>
</div>
</body>
</html>
