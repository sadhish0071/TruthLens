
<?php

// Session configuration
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

// CSRF token
if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

$message = "";
$error = "";

// Fetch settings
$settings = [];

$result = $conn->query(
    "SELECT setting_key, setting_value FROM site_settings"
);

if (!$result) {
    die("Database Error: " . htmlspecialchars($conn->error));
}

while ($row = $result->fetch_assoc()) {
    $settings[$row["setting_key"]] = $row["setting_value"];
}

$websiteName = $settings["website_name"] ?? "TruthLens";
$maintenanceMode = $settings["maintenance_mode"] ?? "0";

// Save settings
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $token = $_POST["csrf_token"] ?? "";

    if (
        !is_string($token) ||
        !hash_equals($_SESSION["csrf_token"], $token)
    ) {
        $error = "Invalid security token. Please refresh and try again.";

    } else {

        $newWebsiteName = trim($_POST["website_name"] ?? "");

        $newMaintenanceMode =
            isset($_POST["maintenance_mode"]) ? "1" : "0";

        if (
            $newWebsiteName === "" ||
            strlen($newWebsiteName) > 100
        ) {
            $error = "Website name must contain 1 to 100 characters.";

        } else {

            $conn->begin_transaction();

            try {

                $stmt = $conn->prepare(
                    "INSERT INTO site_settings
                    (setting_key, setting_value)
                    VALUES (?, ?)
                    ON DUPLICATE KEY UPDATE
                    setting_value = VALUES(setting_value)"
                );

                if (!$stmt) {
                    throw new Exception($conn->error);
                }

                $key = "website_name";
                $value = $newWebsiteName;

                $stmt->bind_param("ss", $key, $value);

                if (!$stmt->execute()) {
                    throw new Exception($stmt->error);
                }

                $key = "maintenance_mode";
                $value = $newMaintenanceMode;

                $stmt->bind_param("ss", $key, $value);

                if (!$stmt->execute()) {
                    throw new Exception($stmt->error);
                }

                $stmt->close();

                $conn->commit();

                $websiteName = $newWebsiteName;
                $maintenanceMode = $newMaintenanceMode;

                $message = "Settings saved successfully!";

            } catch (Throwable $e) {

                $conn->rollback();

                $error = "Unable to save settings. Please check database.";

            }
        }
    }
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">

<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>TruthLens Admin Settings</title>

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
    max-width: 750px;
    margin: auto;
}

h1 {
    color: #38bdf8;
}

.card {
    background: #1e293b;
    padding: 25px;
    border-radius: 12px;
    margin-top: 25px;
    border: 1px solid #334155;
}

label {
    display: block;
    margin: 18px 0 8px;
    font-weight: bold;
}

input[type="text"] {
    width: 100%;
    padding: 13px;
    border: 1px solid #475569;
    border-radius: 7px;
    background: #0f172a;
    color: white;
}

.checkbox-row {
    display: flex;
    align-items: center;
    gap: 10px;
}

.checkbox-row label {
    margin: 0;
}

input[type="checkbox"] {
    width: 18px;
    height: 18px;
}

button,
.back {
    display: inline-block;
    padding: 12px 20px;
    margin-top: 22px;
    border: none;
    border-radius: 7px;
    background: #0284c7;
    color: white;
    text-decoration: none;
    cursor: pointer;
    font-size: 15px;
}

button:hover,
.back:hover {
    background: #0369a1;
}

.success {
    padding: 12px;
    background: #14532d;
    color: #bbf7d0;
    border-radius: 7px;
}

.error {
    padding: 12px;
    background: #7f1d1d;
    color: #fecaca;
    border-radius: 7px;
}

</style>

</head>

<body>

<div class="container">

<h1>TruthLens Admin Settings</h1>

<p>Manage your website settings.</p>

<div class="card">

<h2>General Settings</h2>

<?php if ($message !== ""): ?>

<p class="success">
    <?php echo htmlspecialchars($message, ENT_QUOTES, "UTF-8"); ?>
</p>

<?php endif; ?>

<?php if ($error !== ""): ?>

<p class="error">
    <?php echo htmlspecialchars($error, ENT_QUOTES, "UTF-8"); ?>
</p>

<?php endif; ?>

<form method="POST">

<input
    type="hidden"
    name="csrf_token"
    value="<?php echo htmlspecialchars($_SESSION["csrf_token"], ENT_QUOTES, "UTF-8"); ?>"
>

<label for="website_name">Website Name</label>

<input
    type="text"
    id="website_name"
    name="website_name"
    maxlength="100"
    value="<?php echo htmlspecialchars($websiteName, ENT_QUOTES, "UTF-8"); ?>"
    required
>

<label>Maintenance Mode</label>

<div class="checkbox-row">

<input
    type="checkbox"
    id="maintenance_mode"
    name="maintenance_mode"
    value="1"
    <?php echo $maintenanceMode === "1" ? "checked" : ""; ?>
>

<label for="maintenance_mode">
    Enable Maintenance Mode
</label>

</div>

<button type="submit">Save Settings</button>

</form>

<a href="admin.php" class="back">
    Back to Dashboard
</a>

</div>

</div>

</body>
</html>
