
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

// HTML output protection
function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

// Search
$search = trim($_GET["search"] ?? "");

// Pagination
$limit = 10;
$page = max(1, (int)($_GET["p"] ?? 1));

$where = "";
$types = "";
$params = [];

if ($search !== "") {
    $where = " WHERE name LIKE ? OR email LIKE ?";
    $types = "ss";
    $params[] = "%" . $search . "%";
    $params[] = "%" . $search . "%";
}

// Count users
$count = $conn->prepare(
    "SELECT COUNT(*) AS total FROM users" . $where
);

if (!$count) {
    die("Database query failed.");
}

if ($types !== "") {
    $count->bind_param($types, ...$params);
}

$count->execute();

$countResult = $count->get_result();
$total = (int)$countResult->fetch_assoc()["total"];

$count->close();

// Pagination calculation
$pages = max(1, (int)ceil($total / $limit));
$page = min($page, $pages);
$offset = ($page - 1) * $limit;

// Fetch registered users
$sql = "SELECT id, name, email, created_at
        FROM users" . $where .
        " ORDER BY created_at DESC LIMIT ? OFFSET ?";

$stmt = $conn->prepare($sql);

if (!$stmt) {
    die("Unable to load users.");
}

$types2 = $types . "ii";
$params2 = $params;
$params2[] = $limit;
$params2[] = $offset;

$stmt->bind_param($types2, ...$params2);
$stmt->execute();

$result = $stmt->get_result();

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>TruthLens - Manage Users</title>

<style>

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    padding: 25px;
    background: #0b1220;
    color: #ffffff;
    font-family: Arial, sans-serif;
}

.container {
    max-width: 1100px;
    margin: auto;
}

h1 {
    color: #22d3ee;
    text-align: center;
}

.panel {
    background: #172235;
    padding: 25px;
    border-radius: 12px;
    margin-top: 25px;
    border: 1px solid #334155;
}

h2 {
    color: #67e8f9;
}

.info {
    color: #67e8f9;
    font-weight: bold;
    margin: 20px 0;
}

input {
    padding: 12px;
    width: 70%;
    max-width: 400px;
    border: 1px solid #475569;
    border-radius: 6px;
    background: #0b1220;
    color: white;
    margin: 5px 0;
}

button,
.btn {
    display: inline-block;
    padding: 11px 16px;
    background: #0891b2;
    color: white;
    border: none;
    border-radius: 6px;
    text-decoration: none;
    cursor: pointer;
    margin: 5px 3px;
}

button:hover,
.btn:hover {
    background: #0e7490;
}

.table-wrap {
    overflow-x: auto;
    margin-top: 25px;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 650px;
}

th,
td {
    padding: 14px;
    border-bottom: 1px solid #334155;
    text-align: left;
}

th {
    background: #0e7490;
    color: white;
}

tr:hover {
    background: #243449;
}

.pagination {
    margin-top: 20px;
}

.current {
    background: #164e63;
    border: 1px solid #22d3ee;
}

.empty {
    text-align: center;
    color: #fca5a5;
    padding: 20px;
}

@media(max-width: 600px) {

    body {
        padding: 12px;
    }

    .panel {
        padding: 15px;
    }

    input {
        width: 100%;
        max-width: none;
    }

}

</style>

</head>

<body>

<div class="container">

<h1>TruthLens - Manage Users</h1>

<div class="panel">

<h2>Registered Users</h2>

<p class="info">
Total Registered Users: <?=e($total)?>
</p>

<form method="GET" action="manage_users.php">

<input
    type="text"
    name="search"
    placeholder="Search name or email"
    value="<?=e($search)?>"
>

<button type="submit">Search</button>

<a class="btn" href="manage_users.php">
    Reset
</a>

</form>

<div class="table-wrap">

<table>

<thead>

<tr>
    <th>User ID</th>
    <th>Name</th>
    <th>Email</th>
    <th>Registration Date</th>
</tr>

</thead>

<tbody>

<?php if ($result->num_rows > 0): ?>

    <?php while ($user = $result->fetch_assoc()): ?>

    <tr>

        <td><?=e($user["id"])?></td>

        <td><?=e($user["name"])?></td>

        <td><?=e($user["email"])?></td>

        <td><?=e($user["created_at"])?></td>

    </tr>

    <?php endwhile; ?>

<?php else: ?>

    <tr>
        <td colspan="4" class="empty">
            No registered users found.
        </td>
    </tr>

<?php endif; ?>

</tbody>

</table>

</div>

<div class="pagination">

<p>
Page <?=e($page)?> of <?=e($pages)?>
</p>

<?php for ($i = 1; $i <= $pages; $i++): ?>

<a
    class="btn <?=$i === $page ? 'current' : ''?>"
    href="?p=<?=$i?>&search=<?=urlencode($search)?>"
>
    <?=$i?>
</a>

<?php endfor; ?>

</div>

<br>

<a class="btn" href="admin.php">
    Back to Admin Dashboard
</a>

</div>

</div>

</body>

</html>

<?php

$stmt->close();
$conn->close();

?>
