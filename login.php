<?php
session_start();
require_once "db.php";

$message = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $email = strtolower(trim($_POST["email"] ?? ""));
    $password = $_POST["password"] ?? "";

    if ($email === "" || $password === "") {
        $message = "Enter email and password.";
    } else {

        $stmt = $conn->prepare(
            "SELECT id, name, email, password_hash
             FROM users WHERE email = ? LIMIT 1"
        );

        if ($stmt) {
            $stmt->bind_param("s", $email);
            $stmt->execute();

            $result = $stmt->get_result();
            $user = $result->fetch_assoc();

            if ($user && password_verify($password, $user["password_hash"])) {

                session_regenerate_id(true);

                $_SESSION["user_id"] = (int)$user["id"];
                $_SESSION["user_name"] = $user["name"];
                $_SESSION["user_email"] = $user["email"];

                header("Location: history.php");
                exit;

            } else {
                $message = "Invalid email or password.";
            }

            $stmt->close();

        } else {
            $message = "Database query failed.";
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>TruthLens - Login</title>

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
    margin:12px 0;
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
    color:#ff7070;
    text-align:center;
    margin:15px 0;
}

a{color:#42d392}
</style>
</head>

<body>

<div class="card">

    <h1>TruthLens.</h1>
    <p>Login to Your Account</p>

    <?php if ($message !== ""): ?>
        <div class="message">
            <?= htmlspecialchars($message) ?>
        </div>
    <?php endif; ?>

    <form method="POST">

        <input type="email"
               name="email"
               placeholder="Email Address"
               required>

        <input type="password"
               name="password"
               placeholder="Password"
               required>

        <button type="submit">Login</button>

    </form>

    <p>Don't have an account?
       <a href="register.php">Register</a>
    </p>

    <p><a href="index.php">Back to Home</a></p>

</div>

</body>
</html>
