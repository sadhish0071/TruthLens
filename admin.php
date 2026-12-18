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

require_once "db.php";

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

if (!isset($_SESSION["created_at"])) {
    $_SESSION["created_at"] = time();
} elseif (time() - $_SESSION["created_at"] > 900) {
    session_regenerate_id(true);
    $_SESSION["created_at"] = time();
}

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

// Dashboard statistics
$totalUsers = 0;
$totalUploads = 0;
$totalImages = 0;
$totalVideos = 0;

$result = $conn->query("SELECT COUNT(*) AS total FROM users");
if ($result) {
    $row = $result->fetch_assoc();
    $totalUsers = (int)($row["total"] ?? 0);
    $result->free();
}

$result = $conn->query("SELECT COUNT(*) AS total FROM uploads");
if ($result) {
    $row = $result->fetch_assoc();
    $totalUploads = (int)($row["total"] ?? 0);
    $result->free();
}

$result = $conn->query(
    "SELECT
        SUM(CASE WHEN LOWER(file_type) LIKE '%image%' THEN 1 ELSE 0 END) AS images,
        SUM(CASE WHEN LOWER(file_type) LIKE '%video%' THEN 1 ELSE 0 END) AS videos
     FROM uploads"
);

if ($result) {
    $row = $result->fetch_assoc();
    $totalImages = (int)($row["images"] ?? 0);
    $totalVideos = (int)($row["videos"] ?? 0);
    $result->free();
}

// Recent uploads
$recentUploads = [];
$result = $conn->query(
    "SELECT * FROM uploads ORDER BY id DESC LIMIT 10"
);

if ($result) {
    while ($row = $result->fetch_assoc()) {
        $recentUploads[] = $row;
    }
    $result->free();
}

$adminName = $_SESSION["admin_username"] ?? "Admin";
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>TruthLens - Admin Dashboard</title>

<style>
* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
}

body {
    font-family: Arial, sans-serif;
    background: #f3f6fb;
    color: #1e293b;
}

.navbar {
    background: #111827;
    color: white;
    padding: 18px 5%;
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 15px;
}

.logo {
    font-size: 23px;
    font-weight: bold;
}

.logo span {
    color: #38bdf8;
}

.nav-links {
    display: flex;
    gap: 18px;
    flex-wrap: wrap;
}

.nav-links a {
    color: white;
    text-decoration: none;
    font-size: 14px;
}

.nav-links a:hover {
    color: #38bdf8;
}

.container {
    width: 90%;
    max-width: 1250px;
    margin: 35px auto;
}

.welcome {
    margin-bottom: 25px;
}

.welcome h1 {
    font-size: 29px;
    margin-bottom: 8px;
}

.welcome p {
    color: #64748b;
}

.stats {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
    gap: 20px;
    margin-bottom: 30px;
}

.card {
    background: white;
    padding: 25px;
    border-radius: 13px;
    box-shadow: 0 4px 15px rgba(0,0,0,.05);
}

.card h3 {
    color: #64748b;
    font-size: 15px;
    margin-bottom: 15px;
}

.card .number {
    font-size: 30px;
    font-weight: bold;
    color: #2563eb;
}

.section {
    background: white;
    padding: 25px;
    border-radius: 13px;
    box-shadow: 0 4px 15px rgba(0,0,0,.05);
    margin-bottom: 25px;
}

.section h2 {
    margin-bottom: 20px;
}

.actions {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));
    gap: 15px;
}

.action {
    display: block;
    padding: 18px;
    background: #eff6ff;
    color: #1d4ed8;
    border-radius: 9px;
    text-decoration: none;
    font-weight: bold;
    text-align: center;
}

.action:hover {
    background: #dbeafe;
}

.table-wrap {
    overflow-x: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 650px;
}

th, td {
    padding: 14px;
    text-align: left;
    border-bottom: 1px solid #e2e8f0;
    font-size: 14px;
}

th {
    background: #f8fafc;
}

.empty {
    text-align: center;
    color: #64748b;
    padding: 25px;
}

.footer {
    text-align: center;
    color: #64748b;
    padding: 25px;
}

@media(max-width: 600px) {
    .navbar {
        align-items: flex-start;
    }

    .nav-links {
        gap: 12px;
    }

    .container {
        width: 94%;
    }

    .welcome h1 {
        font-size: 23px;
    }
}
</style>
</head>

<body>

<header class="navbar">
    <div class="logo">Truth<span>Lens.</span> Admin</div>

    <nav class="nav-links">
        <a href="index.html">Home</a>
        <a href="admin.php">Dashboard</a>
        <a href="manage_users.php">Manage Users</a>
        <a href="admin_activity.php">Upload History</a>
        <a href="admin_settings.php">Admin Settings</a>
        <a href="change_password.php">Change Password</a>
        <a href="system_health.php">System Health</a>
        <a href="logout.php">Logout</a>
    </nav>
</header>

<main class="container">

    <div class="welcome">
        <h1>Admin Dashboard</h1>
        <p>Welcome, <?php echo e($adminName); ?>!</p>
    </div>

    <div class="stats">

        <div class="card">
            <h3>Total Registered Users</h3>
            <div class="number"><?php echo $totalUsers; ?></div>
        </div>

        <div class="card">
            <h3>Total Uploads</h3>
            <div class="number"><?php echo $totalUploads; ?></div>
        </div>

        <div class="card">
            <h3>Total Images</h3>
            <div class="number"><?php echo $totalImages; ?></div>
        </div>

        <div class="card">
            <h3>Total Videos</h3>
            <div class="number"><?php echo $totalVideos; ?></div>
        </div>

    </div>

    <section class="section">
        <h2>Admin Management</h2>

        <div class="actions">
            <a class="action" href="manage_users.php">Manage Users</a>
            <a class="action" href="admin_activity.php">Upload History</a>
            <a class="action" href="admin_settings.php">Admin Settings</a>
            <a class="action" href="change_password.php">Change Password</a>
            <a class="action" href="system_health.php">System Health Check</a>
            <a class="action" href="logout.php">Logout</a>
        </div>
    </section>

    <section class="section">
        <h2>Recent Uploads</h2>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>User ID</th>
                        <th>File Name</th>
                        <th>File Type</th>
                        <th>Upload Date</th>
                    </tr>
                </thead>

                <tbody>
                <?php if (count($recentUploads) > 0): ?>

                    <?php foreach ($recentUploads as $upload): ?>
                    <tr>
                        <td><?php echo e($upload["id"] ?? ""); ?></td>
                        <td><?php echo e($upload["user_id"] ?? ""); ?></td>
                        <td><?php echo e($upload["file_name"] ?? ""); ?></td>
                        <td><?php echo e($upload["file_type"] ?? ""); ?></td>
                        <td><?php echo e($upload["created_at"] ?? ""); ?></td>
                    </tr>
                    <?php endforeach; ?>

                <?php else: ?>

                    <tr>
                        <td colspan="5" class="empty">
                            No upload records found.
                        </td>
                    </tr>

                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

</main>

<footer class="footer">
    TruthLens Admin Dashboard
</footer>

</body>
</html>

<?php
$conn->close();
?>
