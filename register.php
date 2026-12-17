<?php
session_start();
require_once "db.php";

$message = "";
$success = false;

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $name = trim($_POST["name"] ?? "");
    $email = strtolower(trim($_POST["email"] ?? ""));
    $password = $_POST["password"] ?? "";

    if ($name === "" || $email === "" || $password === "") {
        $message = "All fields are required.";
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $message = "Enter a valid email address.";
    } elseif (strlen($password) < 8) {
        $message = "Password must contain at least 8 characters.";
    } else {

        $check = $conn->prepare(
            "SELECT id FROM users WHERE email = ? LIMIT 1"
        );

        if (!$check) {
            $message = "Database query failed.";
        } else {
            $check->bind_param("s", $email);
            $check->execute();
            $result = $check->get_result();

            if ($result->num_rows > 0) {
                $message = "Email already registered.";
            } else {
                $hash = password_hash($password, PASSWORD_DEFAULT);

                $stmt = $conn->prepare(
                    "INSERT INTO users (name, email, password_hash)
                     VALUES (?, ?, ?)"
                );

                if ($stmt) {
                    $stmt->bind_param("sss", $name, $email, $hash);

                    if ($stmt->execute()) {
                        $success = true;
                        $message = "Registration successful! You can login now.";
                    } else {
                        $message = "Registration failed. Please try again.";
                    }

                    $stmt->close();
                } else {
                    $message = "Database query failed.";
                }
            }

            $check->close();
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>TruthLens - Register</title>
<style>
*{box-sizing:border-box}
body{
    margin:0;
    min-height:100vh;
    display:flex;
    justify-content:center;
    align-items:center;
    background:#080d1c;
    font-family:Arial,sans-serif;
    color:white;
}
.card{
    width:90%;
    max-width:420px;
    padding:35px;
    background:#101a33;
    border-radius:18px;
    box-shadow:0 15px 40px #0008;
}
h1{text-align:center;color:#42d392}
p{text-align:center;color:#aab5ce}
input{
    width:100%;
    padding:14px;
    margin:10px 0;
    border:1px solid #34415f;
    border-radius:8px;
    background:#080d1c;
    color:white;
}
button{
    width:100%;
    padding:14px;
    margin-top:15px;
    border:0;
    border-radius:8px;
    background:#42d392;
    font-weight:bold;
    cursor:pointer;
}
.message{
    text-align:center;
    color:#42d392;
    margin:15px 0;
}
.error{color:#ff7070}
a{color:#42d392}
</style>
</head>
<body>
<div class="card">
    <h1>TruthLens.</h1>
    <p>Create Your Account</p>

    <?php if ($message !== ""): ?>
        <div class="message <?= $success ? "" : "error" ?>">
            <?= htmlspecialchars($message) ?>
        </div>
    <?php endif; ?>

    <?php if (!$success): ?>
    <form method="POST">
        <input type="text" name="name"
               placeholder="Full Name" maxlength="120" required>

        <input type="email" name="email"
               placeholder="Email Address" maxlength="190" required>

        <input type="password" name="password"
               placeholder="Password (minimum 8 characters)"
               minlength="8" required>

        <button type="submit">Create Account</button>
    </form>
    <?php endif; ?>

    <p>Already have an account?
       <a href="login.php">Login</a>
    </p>
</div>
</body>
</html>
