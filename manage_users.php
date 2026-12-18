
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

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

$message = "";
$error = "";

// Delete user
if ($_SERVER["REQUEST_METHOD"] === "POST" &&
    isset($_POST["delete_user"])) {

    if (
        !isset($_POST["csrf_token"]) ||
        !hash_equals($_SESSION["csrf_token"], $_POST["csrf_token"])
    ) {
        $error = "Invalid security token.";
    } else {
        $userId = filter_input(INPUT_POST, "user_id", FILTER_VALIDATE_INT);

        if ($userId && $userId > 0) {
            $stmt = $conn->prepare("DELETE FROM users WHERE id = ?");

            if ($stmt) {
                $stmt->bind_param("i", $userId);

                if ($stmt->execute() && $stmt->affected_rows > 0) {
                    $message = "User deleted successfully.";
                } else {
                    $error = "User not found or could not be deleted.";
                }

                $stmt->close();
            } else {
                $error = "Database error.";
            }
        } else {
            $error = "Invalid user ID.";
        }
    }
}

$search = trim($_GET["search"] ?? "");
$page = max(1, (int)($_GET["page"] ?? 1));
$limit = 10;
$offset = ($page - 1) * $limit;

// Total users
if ($search !== "") {
    $countStmt = $conn->prepare(
        "SELECT COUNT(*) AS total
         FROM users
         WHERE name LIKE ? OR email LIKE ?"
    );

    $term = "%" . $search . "%";
    $countStmt->bind_param("ss", $term, $term);
} else {
    $countStmt = $conn->prepare(
        "SELECT COUNT(*) AS total FROM users"
    );
}

$countStmt->execute();
$totalUsers = (int)$countStmt->get_result()->fetch_assoc()["total"];
$countStmt->close();

$totalPages = max(1, (int)ceil($totalUsers / $limit));
$page = min($page, $totalPages);
$offset = ($page - 1) * $limit;

// Fetch users
if ($search !== "") {
    $stmt = $conn->prepare(
        "SELECT id, name, email, created_at
         FROM users
         WHERE name LIKE ? OR email LIKE ?
         ORDER BY id DESC
         LIMIT ? OFFSET ?"
    );

    $term = "%" . $search . "%";
    $stmt->bind_param("ssii", $term, $term, $limit, $offset);
} else {
    $stmt = $conn->prepare(
        "SELECT id, name, email, created_at
         FROM users
         ORDER BY id DESC
         LIMIT ? OFFSET ?"
    );

    $stmt->bind_param("ii", $limit, $offset);
}

$stmt->execute();
$users = $stmt->get_result();

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}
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
    font-family: Arial, sans-serif;
    background: #101426;
    color: #fff;
}

.navbar {
    padding: 18px 7%;
    background: #1c2340;
    border-bottom: 1px solid #39405c;
    display: flex;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 12px;
}

.logo {
    font-size: 23px;
    font-weight: bold;
    color: #a99aff;
}

.navbar a {
    color: #d8d9ed;
    text-decoration: none;
    margin-left: 15px;
    font-size: 14px;
}

.container {
    width: 92%;
    max-width: 1150px;
    margin: 35px auto;
}

h1 {
    color: #a99aff;
}

.card {
    background: #1c2340;
    border: 1px solid #39405c;
    border-radius: 12px;
    padding: 22px;
    margin-bottom: 22px;
}

.total {
    font-size: 30px;
    font-weight: bold;
    color: #a99aff;
}

.search {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
}

input {
    padding: 12px;
    border: 1px solid #39405c;
    border-radius: 7px;
    background: #101426;
    color: white;
    flex: 1;
    min-width: 180px;
}

button, .btn {
    border: none;
    padding: 11px 16px;
    border-radius: 7px;
    cursor: pointer;
    text-decoration: none;
    color: white;
    background: #6547d9;
}

.delete {
    background: #d94355;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 700px;
}

th, td {
    padding: 14px;
    text-align: left;
    border-bottom: 1px solid #39405c;
}

th {
    color: #a99aff;
}

.table-wrap {
    overflow-x: auto;
}

.message {
    color: #67e5a2;
    margin-bottom: 15px;
}

.error {
    color: #ff7777;
    margin-bottom: 15px;
}

.pagination {
    display: flex;
    gap: 10px;
    justify-content: center;
    margin-top: 22px;
}

.pagination a {
    color: white;
    padding: 10px 15px;
    background: #343d60;
    border-radius: 6px;
    text-decoration: none;
}

.pagination .active {
    background: #6547d9;
}

.empty {
    text-align: center;
    padding: 25px;
    color: #aab2cc;
}

@media(max-width:600px) {
    .navbar {
        flex-direction: column;
    }

    .navbar a {
        display: inline-block;
        margin: 8px 8px 0 0;
    }
}
</style>
</head>

<body>

<header class="navbar">
    <div class="logo">TruthLens.</div>
    <nav>
        <a href="admin.php">Dashboard</a>
        <a href="index.php">Home</a>
        <a href="admin_logout.php">Logout</a>
    </nav>
</header>

<main class="container">

<h1>Manage Users</h1>
<p>View, search and manage registered users.</p>

<?php if ($message): ?>
<div class="message"><?php echo e($message); ?></div>
<?php endif; ?>

<?php if ($error): ?>
<div class="error"><?php echo e($error); ?></div>
<?php endif; ?>

<div class="card">
    <p>Total Registered Users</p>
    <div class="total"><?php echo $totalUsers; ?></div>
</div>

<div class="card">
    <form method="GET" class="search">
        <input
            type="text"
            name="search"
            placeholder="Search name or email..."
            value="<?php echo e($search); ?>"
        >
        <button type="submit">Search</button>
        <a class="btn" href="manage_users.php">Reset</a>
    </form>
</div>

<div class="card">
<div class="table-wrap">
<table>
<thead>
<tr>
    <th>ID</th>
    <th>Name</th>
    <th>Email</th>
    <th>Registered Date</th>
    <th>Action</th>
</tr>
</thead>

<tbody>

<?php if ($users->num_rows > 0): ?>

<?php while ($user = $users->fetch_assoc()): ?>
<tr>
    <td><?php echo (int)$user["id"]; ?></td>
    <td><?php echo e($user["name"]); ?></td>
    <td><?php echo e($user["email"]); ?></td>
    <td><?php echo e($user["created_at"] ?? "N/A"); ?></td>
    <td>
        <form method="POST"
              onsubmit="return confirm('Are you sure you want to delete this user?');">
            <input type="hidden" name="user_id"
                   value="<?php echo (int)$user["id"]; ?>">
            <input type="hidden" name="csrf_token"
                   value="<?php echo e($_SESSION["csrf_token"]); ?>">
            <button type="submit" name="delete_user" class="delete">
                Delete
            </button>
        </form>
    </td>
</tr>
<?php endwhile; ?>

<?php else: ?>
<tr>
    <td colspan="5" class="empty">No users found.</td>
</tr>
<?php endif; ?>

</tbody>
</table>
</div>

<div class="pagination">
<?php if ($page > 1): ?>
<a href="?search=<?php echo urlencode($search); ?>&page=<?php echo $page - 1; ?>">Previous</a>
<?php endif; ?>

<span class="active" style="padding:10px 15px;border-radius:6px;">
Page <?php echo $page; ?> / <?php echo $totalPages; ?>
</span>

<?php if ($page < $totalPages): ?>
<a href="?search=<?php echo urlencode($search); ?>&page=<?php echo $page + 1; ?>">Next</a>
<?php endif; ?>
</div>

</div>

</main>

</body>
</html>

<?php
$stmt->close();
$conn->close();
?>
