<?php
/*
 * TRUTHLENS COMPLETE APPLICATION
 * Cloudinary + TiDB Cloud + AI Detection
 * Keep db.php, image_test.py, video_test.py and models folder.
 */

require_once __DIR__ . "/brevo_mailer.php";
ini_set("session.use_strict_mode", "1");
session_set_cookie_params([
    "httponly" => true,
    "secure" => !empty($_SERVER["HTTPS"]) && $_SERVER["HTTPS"] !== "off",
    "samesite" => "Strict"
]);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

require_once __DIR__ . "/db.php";
$conn->set_charset("utf8mb4");

const TL_MAX = 67108864;
const TL_UPLOADS = __DIR__ . "/uploads/";

/* =========================
   PYTHON
========================= */

function tl_python(): ?string {
    $candidates = [];

    $env = getenv("TRUTHLENS_PYTHON");
    if ($env) $candidates[] = $env;

    $candidates[] = "/opt/truthlens-venv/bin/python";
    $candidates[] = __DIR__ . "/ai_env313/Scripts/python.exe";
    $candidates[] = __DIR__ . "/venv/bin/python";

    foreach ($candidates as $candidate) {
        if (is_file($candidate) &&
            (DIRECTORY_SEPARATOR === "\\" || is_executable($candidate))) {
            return $candidate;
        }
    }

    foreach (["python3", "python"] as $command) {
        $which = @shell_exec(
            (DIRECTORY_SEPARATOR === "\\" ? "where " : "command -v ") .
            escapeshellarg($command) . " 2>/dev/null"
        );

        if (is_string($which) && trim($which) !== "") {
            return trim(explode("\n", trim($which))[0]);
        }
    }

    return null;
}

/* =========================
   CLOUDINARY CONFIGURATION
========================= */

function tl_cloudinary_config(): array {
    return [
        "cloud_name" => trim((string)getenv("CLOUDINARY_CLOUD_NAME")),
        "api_key" => trim((string)getenv("CLOUDINARY_API_KEY")),
        "api_secret" => trim((string)getenv("CLOUDINARY_API_SECRET"))
    ];
}

function tl_cloudinary_ready(): bool {
    $c = tl_cloudinary_config();

    return $c["cloud_name"] !== "" &&
           $c["api_key"] !== "" &&
           $c["api_secret"] !== "" &&
           function_exists("curl_init");
}

function tl_cloudinary_upload(
    string $tmpPath,
    string $mime,
    string $publicId,
    string $kind
): array {

    if (!tl_cloudinary_ready()) {
        return ["success" => false, "message" => "Cloudinary configuration or PHP cURL is missing."];
    }

    if (!is_file($tmpPath)) {
        return ["success" => false, "message" => "Temporary upload file is missing."];
    }

    $config = tl_cloudinary_config();

    $resourceType = $kind === "video" ? "video" : "image";
    $timestamp = time();
    $folder = "truthlens";

    $signatureString =
        "folder=" . $folder .
        "&public_id=" . $publicId .
        "&timestamp=" . $timestamp .
        $config["api_secret"];

    $signature = sha1($signatureString);

    $url = "https://api.cloudinary.com/v1_1/" .
           rawurlencode($config["cloud_name"]) .
           "/" . $resourceType . "/upload";

    $postFields = [
        "file" => new CURLFile($tmpPath, $mime, basename($tmpPath)),
        "api_key" => $config["api_key"],
        "timestamp" => $timestamp,
        "folder" => $folder,
        "public_id" => $publicId,
        "signature" => $signature
    ];

    $ch = curl_init($url);

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $postFields,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 30,
        CURLOPT_TIMEOUT => 300,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2
    ]);

    $response = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);

    curl_close($ch);

    if ($response === false || $curlError !== "") {
        return ["success" => false, "message" => "Cloudinary connection failed."];
    }

    $data = json_decode($response, true);

    if ($httpCode < 200 || $httpCode >= 300 ||
        !is_array($data) ||
        empty($data["secure_url"])) {
        return ["success" => false, "message" => "Cloudinary upload failed. Check Cloudinary settings and upload limits."];
    }

    return [
        "success" => true,
        "secure_url" => $data["secure_url"],
        "public_id" => $data["public_id"] ?? "",
        "resource_type" => $data["resource_type"] ?? $resourceType
    ];
}

/* Accept only this application's Cloudinary media URLs. */
function tl_is_cloudinary_url(string $url): bool {
    if (!filter_var($url, FILTER_VALIDATE_URL)) return false;

    $parts = parse_url($url);
    if (!$parts || strtolower($parts["scheme"] ?? "") !== "https") return false;

    $config = tl_cloudinary_config();
    $host = strtolower($parts["host"] ?? "");

    if ($host !== "res.cloudinary.com") return false;

    $path = $parts["path"] ?? "";
    $prefix = "/" . $config["cloud_name"] . "/";

    return $config["cloud_name"] !== "" &&
           strpos($path, $prefix) === 0;
}

/* =========================
   MEDIA HELPERS
========================= */

function tl_media_url($storedPath): string {
    $path = trim((string)$storedPath);

    if (tl_is_cloudinary_url($path)) {
        return $path;
    }

    $path = str_replace("\\", "/", $path);
    $path = ltrim($path, "/");

    if (strpos($path, "uploads/") !== 0) return "";

    $name = basename($path);

    if ($name === "" || $name === "." || $name === "..") return "";

    return "uploads/" . rawurlencode($name);
}

function tl_media_kind(array $row): string {
    $type = strtolower((string)($row["file_type"] ?? ""));
    $path = (string)($row["file_path"] ?? "");

    $ext = strtolower(
        pathinfo(parse_url($path, PHP_URL_PATH) ?: $path, PATHINFO_EXTENSION)
    );

    if (
        strpos($type, "image") !== false ||
        in_array($ext, ["jpg", "jpeg", "png", "webp", "gif", "bmp"], true)
    ) {
        return "image";
    }

    if (
        strpos($type, "video") !== false ||
        in_array($ext, ["mp4", "webm", "mov", "avi", "mkv"], true)
    ) {
        return "video";
    }

    return "file";
}

function e($v): string {
    return htmlspecialchars((string)$v, ENT_QUOTES, "UTF-8");
}

function csrf(): string {
    if (empty($_SESSION["tl_csrf"])) {
        $_SESSION["tl_csrf"] = bin2hex(random_bytes(32));
    }

    return $_SESSION["tl_csrf"];
}

function valid_csrf(): bool {
    return isset($_POST["csrf_token"], $_SESSION["tl_csrf"]) &&
        is_string($_POST["csrf_token"]) &&
        hash_equals($_SESSION["tl_csrf"], $_POST["csrf_token"]);
}

function reply(array $data, int $status = 200): void {
    http_response_code($status);
    header("Content-Type: application/json; charset=utf-8");
    echo json_encode($data);
    exit;
}

function user_ok(): bool {
    return !empty($_SESSION["tl_user_id"]);
}

function admin_ok(): bool {
    return !empty($_SESSION["truthlens_admin"]);
}

function get_setting(mysqli $db, string $key, string $default = ""): string {
    $s = $db->prepare(
        "SELECT setting_value FROM site_settings WHERE setting_key=? LIMIT 1"
    );

    if (!$s) return $default;

    $s->bind_param("s", $key);
    $s->execute();

    $r = $s->get_result()->fetch_assoc();
    $s->close();

    return $r ? (string)$r["setting_value"] : $default;
}

function admin_required(): void {
    if (!admin_ok()) {
        http_response_code(403);
        exit("Admin access required.");
    }
}

function pdf_escape(string $v): string {
    $v = iconv("UTF-8", "Windows-1252//TRANSLIT//IGNORE", $v) ?: $v;

    return str_replace(
        ["\\", "(", ")", "\r", "\n"],
        ["\\\\", "\\(", "\\)", " ", " "],
        $v
    );
}

function simple_pdf(array $lines): string {
    $content = "BT\n/F1 10 Tf\n50 790 Td\n14 TL\n";

    foreach ($lines as $line) {
        $chunks = str_split((string)$line, 92);

        foreach ($chunks as $chunk) {
            $content .= "(" . pdf_escape($chunk) . ") Tj\nT*\n";
        }
    }

    $content .= "ET";

    $objects = [];
    $objects[] = "<< /Type /Catalog /Pages 2 0 R >>";
    $objects[] = "<< /Type /Pages /Kids [3 0 R] /Count 1 >>";
    $objects[] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>";
    $objects[] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>";
    $objects[] = "<< /Length " . strlen($content) . " >>\nstream\n" . $content . "\nendstream";

    $pdf = "%PDF-1.4\n";
    $offsets = [0];

    foreach ($objects as $i => $obj) {
        $offsets[] = strlen($pdf);
        $pdf .= ($i + 1) . " 0 obj\n" . $obj . "\nendobj\n";
    }

    $xref = strlen($pdf);

    $pdf .= "xref\n0 " . (count($objects) + 1) . "\n";
    $pdf .= "0000000000 65535 f \n";

    for ($i = 1; $i < count($offsets); $i++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
    }

    $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\n";
    $pdf .= "startxref\n" . $xref . "\n%%EOF";

    return $pdf;
}

/* =========================
   DATABASE TABLES
========================= */

$conn->query("CREATE TABLE IF NOT EXISTS users(
 id INT AUTO_INCREMENT PRIMARY KEY,
 name VARCHAR(120) NOT NULL,
 email VARCHAR(190) NOT NULL UNIQUE,
 password_hash VARCHAR(255) NOT NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$conn->query("CREATE TABLE IF NOT EXISTS site_settings(
 id INT AUTO_INCREMENT PRIMARY KEY,
 setting_key VARCHAR(100) NOT NULL UNIQUE,
 setting_value TEXT NOT NULL,
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$conn->query("
 INSERT IGNORE INTO site_settings(setting_key,setting_value)
 VALUES('website_name','TruthLens'),('maintenance_mode','0')
");

$conn->query("CREATE TABLE IF NOT EXISTS admin_users(
 id INT AUTO_INCREMENT PRIMARY KEY,
 username VARCHAR(100) NOT NULL UNIQUE,
 password_hash VARCHAR(255) NOT NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$mediaCreate = "CREATE TABLE IF NOT EXISTS media (
 id INT AUTO_INCREMENT PRIMARY KEY,
 file_name VARCHAR(255) NOT NULL DEFAULT '',
 file_type VARCHAR(30) NOT NULL DEFAULT '',
 file_path TEXT NULL,
 detection_result VARCHAR(120) NOT NULL DEFAULT 'Analysis Failed',
 ai_probability DECIMAL(6,2) NULL,
 user_id INT NULL,
 upload_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

if (!$conn->query($mediaCreate)) {
    http_response_code(500);
    exit("TruthLens database setup failed while creating media table: " . e($conn->error));
}

$requiredMediaColumns = [
    "file_name" => "ALTER TABLE media ADD COLUMN file_name VARCHAR(255) NOT NULL DEFAULT ''",
    "file_type" => "ALTER TABLE media ADD COLUMN file_type VARCHAR(30) NOT NULL DEFAULT ''",
    "file_path" => "ALTER TABLE media ADD COLUMN file_path TEXT NULL",
    "detection_result" => "ALTER TABLE media ADD COLUMN detection_result VARCHAR(120) NOT NULL DEFAULT 'Analysis Failed'",
    "ai_probability" => "ALTER TABLE media ADD COLUMN ai_probability DECIMAL(6,2) NULL",
    "user_id" => "ALTER TABLE media ADD COLUMN user_id INT NULL",
    "upload_date" => "ALTER TABLE media ADD COLUMN upload_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP"
];

foreach ($requiredMediaColumns as $columnName => $alterSql) {
    $check = $conn->query(
        "SHOW COLUMNS FROM media LIKE '" .
        $conn->real_escape_string($columnName) . "'"
    );

    if ($check && $check->num_rows === 0 && !$conn->query($alterSql)) {
        http_response_code(500);
        exit("TruthLens database setup failed for media." . e($columnName) . ": " . e($conn->error));
    }
}

if (!is_dir(TL_UPLOADS) &&
    !mkdir(TL_UPLOADS, 0755, true) &&
    !is_dir(TL_UPLOADS)) {
    http_response_code(500);
    exit("Unable to create uploads folder.");
}

$site = get_setting($conn, "website_name", "TruthLens");
$maintenance = get_setting($conn, "maintenance_mode", "0") === "1";

$action = $_GET["action"] ?? "";
$page = $_GET["page"] ?? "";

/* =========================
   VIEW MEDIA
   Supports Cloudinary and old local uploads.
========================= */

if ($action === "view_media") {
    $mediaId = max(0, (int)($_GET["id"] ?? 0));

    if ($mediaId < 1) {
        http_response_code(404);
        exit("Media not found.");
    }

    $mediaStmt = $conn->prepare(
        "SELECT file_path, file_name, user_id FROM media WHERE id=? LIMIT 1"
    );

    if (!$mediaStmt) {
        http_response_code(500);
        exit("Unable to load media record.");
    }

    $mediaStmt->bind_param("i", $mediaId);
    $mediaStmt->execute();

    $mediaRow = $mediaStmt->get_result()->fetch_assoc();
    $mediaStmt->close();

    if (
        !$mediaRow ||
        (!admin_ok() &&
        (!user_ok() || (int)$mediaRow["user_id"] !== (int)$_SESSION["tl_user_id"]))
    ) {
        http_response_code(404);
        exit("Media not found.");
    }

    $stored = trim((string)$mediaRow["file_path"]);

    /* Cloudinary media */
    if (tl_is_cloudinary_url($stored)) {
        header("Cache-Control: private, max-age=300");
        header("Location: " . $stored, true, 302);
        exit;
    }

    /* Old local uploads */
    $stored = str_replace("\\", "/", $stored);
    $stored = ltrim($stored, "/");

    if (strpos($stored, "uploads/") !== 0) {
        http_response_code(404);
        exit("Media not found.");
    }

    $base = realpath(TL_UPLOADS);
    $file = realpath(__DIR__ . "/" . $stored);

    if (
        !$base || !$file ||
        strpos($file, $base . DIRECTORY_SEPARATOR) !== 0 ||
        !is_file($file)
    ) {
        http_response_code(404);
        exit("Uploaded file is missing from server storage.");
    }

    $mime = "application/octet-stream";

    if (class_exists("finfo")) {
        $fi = new finfo(FILEINFO_MIME_TYPE);
        $detected = $fi->file($file);

        if (is_string($detected) && $detected !== "") {
            $mime = $detected;
        }
    }

    $allowedInline = [
        "image/jpeg", "image/png", "image/webp", "image/gif",
        "video/mp4", "video/webm"
    ];

    if (!in_array($mime, $allowedInline, true)) {
        $mime = "application/octet-stream";
    }

    header("Content-Type: " . $mime);
    header("Content-Length: " . filesize($file));
    header("Content-Disposition: inline; filename*=UTF-8''" .
        rawurlencode(basename((string)$mediaRow["file_name"])));
    header("X-Content-Type-Options: nosniff");
    header("Cache-Control: private, max-age=300");

    readfile($file);
    exit;
}

/* =========================
   UPLOAD AND AI ANALYSIS
   Cloudinary stores the media.
   Python analyses the temporary upload.
========================= */

if ($_SERVER["REQUEST_METHOD"] === "POST" && $action === "upload") {

    if (!user_ok()) {
        reply(["success" => false, "message" => "Please login before uploading."], 401);
    }

    if (!valid_csrf()) {
        reply(["success" => false, "message" => "Security token expired. Refresh the page."], 403);
    }

    if ($maintenance && !admin_ok()) {
        reply(["success" => false, "message" => "Website is under maintenance."], 503);
    }

    if (!isset($_FILES["media"])) {
        reply(["success" => false, "message" => "Choose an image or video file."], 400);
    }

    $f = $_FILES["media"];

    if ($f["error"] !== UPLOAD_ERR_OK) {
        reply(["success" => false, "message" => "Upload failed. Check PHP upload limits and try again."], 400);
    }

    if ($f["size"] < 1 || $f["size"] > TL_MAX) {
        reply(["success" => false, "message" => "Maximum file size is 64 MB."], 400);
    }

    if (!is_uploaded_file($f["tmp_name"])) {
        reply(["success" => false, "message" => "Invalid uploaded file."], 400);
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($f["tmp_name"]);

    $types = [
        "image/jpeg" => ["ext" => "jpg", "kind" => "image"],
        "image/png" => ["ext" => "png", "kind" => "image"],
        "image/webp" => ["ext" => "webp", "kind" => "image"],
        "video/mp4" => ["ext" => "mp4", "kind" => "video"],
        "video/webm" => ["ext" => "webm", "kind" => "video"]
    ];

    if (!isset($types[$mime])) {
        reply([
            "success" => false,
            "message" => "Allowed formats: JPG, PNG, WEBP, MP4 and WEBM."
        ], 415);
    }

    if (!tl_cloudinary_ready()) {
        reply([
            "success" => false,
            "message" => "Cloudinary is not configured. Check Render environment variables and PHP cURL."
        ], 500);
    }

    $kind = $types[$mime]["kind"];
    $stored = bin2hex(random_bytes(16));
    $publicId = $stored;

    /* Upload media to Cloudinary */
    $cloud = tl_cloudinary_upload(
        $f["tmp_name"],
        $mime,
        $publicId,
        $kind
    );

    if (empty($cloud["success"])) {
        reply([
            "success" => false,
            "message" => $cloud["message"] ?? "Cloudinary upload failed."
        ], 502);
    }

    $cloudUrl = $cloud["secure_url"];

    if (!tl_is_cloudinary_url($cloudUrl)) {
        reply([
            "success" => false,
            "message" => "Cloudinary returned an unexpected media URL."
        ], 502);
    }

    /* AI analysis using the temporary uploaded file */
    $script = __DIR__ . DIRECTORY_SEPARATOR .
        ($kind === "image" ? "image_test.py" : "video_test.py");

    $prob = null;
    $detection = "Analysis Failed";
    $message = "Media uploaded to Cloudinary, but AI analysis failed.";
    $frames = null;

    $pythonBin = tl_python();

    if ($pythonBin && is_file($script) && function_exists("exec")) {

        $errorLog = sys_get_temp_dir() .
            DIRECTORY_SEPARATOR . "tl_analysis_" .
            bin2hex(random_bytes(6)) . ".log";

        $cmd = escapeshellarg($pythonBin) . " " .
            escapeshellarg($script) . " " .
            escapeshellarg($f["tmp_name"]) .
            " 2>" . escapeshellarg($errorLog);

        $out = [];
        $rc = 1;

        @exec($cmd, $out, $rc);

        if (is_file($errorLog)) {
            @unlink($errorLog);
        }

        $data = json_decode(trim(implode("\n", $out)), true);

        if (
            $rc === 0 &&
            is_array($data) &&
            !empty($data["success"]) &&
            isset($data["ai_probability"]) &&
            is_numeric($data["ai_probability"])
        ) {
            $prob = max(0, min(100, (float)$data["ai_probability"]));

            if ($prob >= 65) {
                $detection = "AI-generated " . ucfirst($kind);
                $message = "The model estimates that this media may be AI-generated. This is not definitive proof.";
            } elseif ($prob <= 35) {
                $detection = "Original " . ucfirst($kind);
                $message = "The model estimates that this media is likely authentic. This is not definitive proof.";
            } else {
                $detection = "Inconclusive " . ucfirst($kind);
                $message = "The model result is uncertain. Additional verification may be needed.";
            }

            $frames = $data["frames_analyzed"] ?? null;

        } else {
            $message = "Media uploaded successfully, but AI analysis failed. Check Python output, model path and dependencies.";
        }

    } else {
        $message = "Media uploaded successfully, but Python executable or detector script was not found.";
    }

    $filename = basename($f["name"]);
    $uid = (int)$_SESSION["tl_user_id"];

    /* Store Cloudinary URL in TiDB */
    $stmt = $conn->prepare(
        "INSERT INTO media
        (file_name,file_type,file_path,detection_result,ai_probability,user_id)
        VALUES(?,?,?,?,?,?)"
    );

    if (!$stmt) {
        reply([
            "success" => false,
            "message" => "Database insert preparation failed."
        ], 500);
    }

    $stmt->bind_param(
        "ssssdi",
        $filename,
        $kind,
        $cloudUrl,
        $detection,
        $prob,
        $uid
    );

    if (!$stmt->execute()) {
        $stmt->close();

        reply([
            "success" => false,
            "message" => "Could not save analysis record in database."
        ], 500);
    }

    $id = $stmt->insert_id;
    $stmt->close();

    $resultScore = null;
    $scoreLabel = "AI Probability";
    $color = "yellow";

    if ($prob !== null) {
        if ($prob <= 35) {
            $resultScore = round(100 - $prob, 2);
            $scoreLabel = "Original Confidence";
            $color = "green";
        } elseif ($prob >= 65) {
            $resultScore = round($prob, 2);
            $scoreLabel = "AI Confidence";
            $color = "red";
        } else {
            $resultScore = round($prob, 2);
            $scoreLabel = "AI Probability";
            $color = "yellow";
        }
    }

    reply([
        "success" => true,
        "id" => $id,
        "file_name" => $filename,
        "file_type" => $mime,
        "media_type" => $kind,
        "file_path" => $cloudUrl,
        "detection_result" => $detection,
        "title" => $detection,
        "message" => $message,
        "ai_probability" => $prob,
        "authenticity_score" => $prob === null ? null : round(100 - $prob, 2),
        "result_score" => $resultScore,
        "score_label" => $scoreLabel,
        "result_color" => $color,
        "frames_analyzed" => $frames
    ]);
}

/* =========================
   STANDARD POST ACTIONS
========================= */

if ($_SERVER["REQUEST_METHOD"] === "POST" && $action !== "upload") {

    if (!valid_csrf()) {
        $_SESSION["tl_flash"] = "Security token expired. Please try again.";
        header("Location: " . basename(__FILE__));
        exit;
    }

    
if ($action === "verify_register") {

    $email = $_SESSION["tl_pending_register_email"] ?? "";
    $otp = trim($_POST["otp"] ?? "");

    if (
        !$email ||
        !filter_var($email, FILTER_VALIDATE_EMAIL) ||
        !preg_match('/^[0-9]{6}$/', $otp)
    ) {
        $_SESSION["tl_flash"] = "Enter the valid 6-digit OTP.";
        header("Location: ?page=verify_register");
        exit;
    }

    $s = $conn->prepare(
        "SELECT id, otp_hash, expires_at, attempts,
                pending_name, pending_password_hash
         FROM email_otps
         WHERE email=? AND purpose='register'
         LIMIT 1"
    );

    $s->bind_param("s", $email);
    $s->execute();
    $record = $s->get_result()->fetch_assoc();
    $s->close();

    if (!$record) {
        $_SESSION["tl_flash"] = "OTP expired. Please register again.";
        unset($_SESSION["tl_pending_register_email"]);
        header("Location: ?page=register");
        exit;
    }

    if (
        (int)$record["attempts"] >= 5 ||
        strtotime($record["expires_at"]) <= time()
    ) {
        $_SESSION["tl_flash"] = "OTP expired or attempt limit reached. Please register again.";
        unset($_SESSION["tl_pending_register_email"]);
        header("Location: ?page=register");
        exit;
    }

    if (!password_verify($otp, $record["otp_hash"])) {

        $update = $conn->prepare(
            "UPDATE email_otps SET attempts=attempts+1 WHERE id=?"
        );
        $update->bind_param("i", $record["id"]);
        $update->execute();
        $update->close();

        $_SESSION["tl_flash"] = "Incorrect OTP. Please try again.";
        header("Location: ?page=verify_register");
        exit;
    }

    $name = $record["pending_name"];
    $passwordHash = $record["pending_password_hash"];

    $insert = $conn->prepare(
        "INSERT INTO users(name,email,password_hash) VALUES(?,?,?)"
    );

    $insert->bind_param("sss", $name, $email, $passwordHash);

    if (!$insert->execute()) {
        $insert->close();
        $_SESSION["tl_flash"] = "Account creation failed. Please try again.";
        header("Location: ?page=register");
        exit;
    }

    $insert->close();

    $delete = $conn->prepare(
        "DELETE FROM email_otps WHERE id=?"
    );
    $delete->bind_param("i", $record["id"]);
    $delete->execute();
    $delete->close();

    unset($_SESSION["tl_pending_register_email"]);

    $_SESSION["tl_flash"] = "Registration successful. Please login.";
    header("Location: ?page=login");
    exit;
}

    
if ($action === "verify_login") {

    $email = $_SESSION["tl_pending_login_email"] ?? "";
    $otp = trim($_POST["otp"] ?? "");

    if (
        !$email ||
        !filter_var($email, FILTER_VALIDATE_EMAIL) ||
        !preg_match('/^[0-9]{6}$/', $otp)
    ) {
        $_SESSION["tl_flash"] = "Enter the valid 6-digit OTP.";
        header("Location: ?page=verify_login");
        exit;
    }

    $s = $conn->prepare(
        "SELECT id, otp_hash, expires_at, attempts
         FROM email_otps
         WHERE email=? AND purpose='login'
         LIMIT 1"
    );

    $s->bind_param("s", $email);
    $s->execute();
    $record = $s->get_result()->fetch_assoc();
    $s->close();

    if (!$record) {
        unset($_SESSION["tl_pending_login_email"]);
        $_SESSION["tl_flash"] = "OTP expired. Please login again.";
        header("Location: ?page=login");
        exit;
    }

    if (
        (int)$record["attempts"] >= 5 ||
        strtotime($record["expires_at"]) <= time()
    ) {
        $del = $conn->prepare(
            "DELETE FROM email_otps WHERE id=?"
        );
        $del->bind_param("i", $record["id"]);
        $del->execute();
        $del->close();

        unset($_SESSION["tl_pending_login_email"]);
        $_SESSION["tl_flash"] = "OTP expired or attempt limit reached. Please login again.";
        header("Location: ?page=login");
        exit;
    }

    if (!password_verify($otp, $record["otp_hash"])) {

        $update = $conn->prepare(
            "UPDATE email_otps SET attempts=attempts+1 WHERE id=?"
        );
        $update->bind_param("i", $record["id"]);
        $update->execute();
        $update->close();

        $_SESSION["tl_flash"] = "Incorrect OTP. Please try again.";
        header("Location: ?page=verify_login");
        exit;
    }

    $userQuery = $conn->prepare(
        "SELECT id,name,email FROM users WHERE email=? LIMIT 1"
    );

    $userQuery->bind_param("s", $email);
    $userQuery->execute();
    $user = $userQuery->get_result()->fetch_assoc();
    $userQuery->close();

    if (!$user) {
        unset($_SESSION["tl_pending_login_email"]);
        $_SESSION["tl_flash"] = "Account not found. Please login again.";
        header("Location: ?page=login");
        exit;
    }

    $delete = $conn->prepare(
        "DELETE FROM email_otps WHERE id=?"
    );
    $delete->bind_param("i", $record["id"]);
    $delete->execute();
    $delete->close();

    unset($_SESSION["tl_pending_login_email"]);

    session_regenerate_id(true);

    $_SESSION["tl_user_id"] = (int)$user["id"];
    $_SESSION["tl_user_name"] = $user["name"];
    $_SESSION["tl_user_email"] = $user["email"];
    $_SESSION["tl_csrf"] = bin2hex(random_bytes(32));

    header("Location: " . basename(__FILE__));
    exit;
}

  
    if ($action === "register") {

    $name = trim($_POST["name"] ?? "");
    $email = strtolower(trim($_POST["email"] ?? ""));
    $pw = $_POST["password"] ?? "";

    if (
        $name === "" ||
        !filter_var($email, FILTER_VALIDATE_EMAIL) ||
        strlen($pw) < 8
    ) {
        $_SESSION["tl_flash"] = "Enter valid details. Password must be at least 8 characters.";
        header("Location: ?page=register");
        exit;
    }

    $check = $conn->prepare(
        "SELECT id FROM users WHERE email=? LIMIT 1"
    );

    $check->bind_param("s", $email);
    $check->execute();
    $existing = $check->get_result()->fetch_assoc();
    $check->close();

    if ($existing) {
        $_SESSION["tl_flash"] = "Email already registered. Please login.";
        header("Location: ?page=login");
        exit;
    }

    $otp = (string)random_int(100000, 999999);
    $otpHash = password_hash($otp, PASSWORD_DEFAULT);
    $passwordHash = password_hash($pw, PASSWORD_DEFAULT);

    $expires = date("Y-m-d H:i:s", time() + 300);
    $now = date("Y-m-d H:i:s");

    $del = $conn->prepare(
        "DELETE FROM email_otps WHERE email=? AND purpose='register'"
    );
    $del->bind_param("s", $email);
    $del->execute();
    $del->close();

    $stmt = $conn->prepare(
        "INSERT INTO email_otps
        (email, purpose, otp_hash, expires_at, attempts,
         last_sent_at, pending_name, pending_password_hash)
        VALUES (?, 'register', ?, ?, 0, ?, ?, ?)"
    );

    if (!$stmt) {
        $_SESSION["tl_flash"] = "Unable to start registration.";
        header("Location: ?page=register");
        exit;
    }

    $stmt->bind_param(
        "ssssss",
        $email,
        $otpHash,
        $expires,
        $now,
        $name,
        $passwordHash
    );

    if (!$stmt->execute()) {
        $stmt->close();
        $_SESSION["tl_flash"] = "Unable to start registration.";
        header("Location: ?page=register");
        exit;
    }

    $stmt->close();

    $message = "Your TruthLens registration OTP is: " .
        $otp . "\n\nThis OTP expires in 5 minutes.";

    if (!truthlens_send_email(
        $email,
        "TruthLens Registration OTP",
        $message
    )) {
        $del = $conn->prepare(
            "DELETE FROM email_otps WHERE email=? AND purpose='register'"
        );
        $del->bind_param("s", $email);
        $del->execute();
        $del->close();

        $_SESSION["tl_flash"] = "Unable to send OTP. Please try again later.";
        header("Location: ?page=register");
        exit;
    }

    $_SESSION["tl_pending_register_email"] = $email;
    $_SESSION["tl_flash"] = "OTP sent to your email. Please verify it.";

    header("Location: ?page=verify_register");
    exit;
}

   
if ($action === "login") {

    $email = strtolower(trim($_POST["email"] ?? ""));
    $pw = $_POST["password"] ?? "";

    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $pw === "") {
        $_SESSION["tl_flash"] = "Enter valid email and password.";
        header("Location: ?page=login");
        exit;
    }

    $s = $conn->prepare(
        "SELECT id,name,email,password_hash FROM users WHERE email=? LIMIT 1"
    );

    $s->bind_param("s", $email);
    $s->execute();
    $u = $s->get_result()->fetch_assoc();
    $s->close();

    if (!$u || !password_verify($pw, $u["password_hash"])) {
        $_SESSION["tl_flash"] = "Incorrect email or password.";
        header("Location: ?page=login");
        exit;
    }

    // Check existing OTP and resend cooldown
    $check = $conn->prepare(
        "SELECT id,last_sent_at,expires_at,attempts
         FROM email_otps
         WHERE email=? AND purpose='login'
         LIMIT 1"
    );

    $check->bind_param("s", $email);
    $check->execute();
    $oldOtp = $check->get_result()->fetch_assoc();
    $check->close();

    if ($oldOtp) {

        $elapsed = time() - strtotime($oldOtp["last_sent_at"]);

        if (
            (int)$oldOtp["attempts"] < 5 &&
            strtotime($oldOtp["expires_at"]) > time() &&
            $elapsed < 60
        ) {
            $_SESSION["tl_pending_login_email"] = $email;
            $_SESSION["tl_flash"] = "OTP already sent. Please verify your email.";
            header("Location: ?page=verify_login");
            exit;
        }

        $del = $conn->prepare(
            "DELETE FROM email_otps WHERE id=?"
        );
        $del->bind_param("i", $oldOtp["id"]);
        $del->execute();
        $del->close();
    }

    // Generate secure OTP
    $otp = (string)random_int(100000, 999999);
    $otpHash = password_hash($otp, PASSWORD_DEFAULT);

    $expires = date("Y-m-d H:i:s", time() + 300);
    $now = date("Y-m-d H:i:s");

    $stmt = $conn->prepare(
        "INSERT INTO email_otps
        (email,purpose,otp_hash,expires_at,attempts,last_sent_at)
        VALUES (?, 'login', ?, ?, 0, ?)"
    );

    if (!$stmt) {
        $_SESSION["tl_flash"] = "Unable to start login verification.";
        header("Location: ?page=login");
        exit;
    }

    $stmt->bind_param(
        "ssss",
        $email,
        $otpHash,
        $expires,
        $now
    );

    if (!$stmt->execute()) {
        $stmt->close();
        $_SESSION["tl_flash"] = "Unable to start login verification.";
        header("Location: ?page=login");
        exit;
    }

    $stmt->close();

    $message = "Your TruthLens login OTP is: " .
        $otp . "\n\nThis OTP expires in 5 minutes.";

    if (!truthlens_send_email(
        $email,
        "TruthLens Login OTP",
        $message
    )) {
        $del = $conn->prepare(
            "DELETE FROM email_otps WHERE email=? AND purpose='login'"
        );
        $del->bind_param("s", $email);
        $del->execute();
        $del->close();

        $_SESSION["tl_flash"] = "Unable to send login OTP. Please try again later.";
        header("Location: ?page=login");
        exit;
    }

    $_SESSION["tl_pending_login_email"] = $email;
    $_SESSION["tl_flash"] = "Login OTP sent to your email.";

    header("Location: ?page=verify_login");
    exit;
}


if ($action === "forgot_password") {

    $email = strtolower(trim($_POST["email"] ?? ""));

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $_SESSION["tl_flash"] = "Enter a valid email address.";
        header("Location: ?page=forgot_password");
        exit;
    }

    $s = $conn->prepare(
        "SELECT id FROM users WHERE email=? LIMIT 1"
    );
    $s->bind_param("s", $email);
    $s->execute();
    $user = $s->get_result()->fetch_assoc();
    $s->close();

    // Same response whether account exists or not.
    $_SESSION["tl_flash"] =
        "If the account exists, a password reset OTP will be sent.";

    if ($user) {

        $otp = (string)random_int(100000, 999999);
        $otpHash = password_hash($otp, PASSWORD_DEFAULT);
        $expires = date("Y-m-d H:i:s", time() + 300);
        $now = date("Y-m-d H:i:s");

        $check = $conn->prepare(
            "SELECT id,last_sent_at FROM email_otps
             WHERE email=? AND purpose='reset' LIMIT 1"
        );
        $check->bind_param("s", $email);
        $check->execute();
        $old = $check->get_result()->fetch_assoc();
        $check->close();

        if ($old && time() - strtotime($old["last_sent_at"]) < 60) {
            $_SESSION["tl_pending_reset_email"] = $email;
            header("Location: ?page=verify_reset");
            exit;
        }

        $del = $conn->prepare(
            "DELETE FROM email_otps WHERE email=? AND purpose='reset'"
        );
        $del->bind_param("s", $email);
        $del->execute();
        $del->close();

        $stmt = $conn->prepare(
            "INSERT INTO email_otps
             (email,purpose,otp_hash,expires_at,attempts,last_sent_at)
             VALUES (?, 'reset', ?, ?, 0, ?)"
        );

        if ($stmt) {
            $stmt->bind_param("ssss", $email, $otpHash, $expires, $now);

            if ($stmt->execute()) {
                $message = "Your TruthLens password reset OTP is: "
                    . $otp . "\n\nThis OTP expires in 5 minutes.";

                if (truthlens_send_email(
                    $email,
                    "TruthLens Password Reset OTP",
                    $message
                )) {
                    $_SESSION["tl_pending_reset_email"] = $email;
                } else {
                    $del = $conn->prepare(
                        "DELETE FROM email_otps WHERE email=? AND purpose='reset'"
                    );
                    $del->bind_param("s", $email);
                    $del->execute();
                    $del->close();
                }
            }

            $stmt->close();
        }
    }

    header("Location: ?page=verify_reset");
    exit;
}

    
// Verify password reset OTP
if ($action === "verify_reset") {

    $email = $_SESSION["tl_pending_reset_email"] ?? "";
    $otp = trim($_POST["otp"] ?? "");

    if (
        !$email ||
        !filter_var($email, FILTER_VALIDATE_EMAIL) ||
        !preg_match('/^[0-9]{6}$/', $otp)
    ) {
        $_SESSION["tl_flash"] = "Invalid OTP request. Please try again.";
        header("Location: ?page=forgot_password");
        exit;
    }

    $s = $conn->prepare(
        "SELECT id,otp_hash,expires_at,attempts
         FROM email_otps
         WHERE email=? AND purpose='reset'
         LIMIT 1"
    );
    $s->bind_param("s", $email);
    $s->execute();
    $record = $s->get_result()->fetch_assoc();
    $s->close();

    if (
        !$record ||
        (int)$record["attempts"] >= 5 ||
        strtotime($record["expires_at"]) <= time()
    ) {
        unset($_SESSION["tl_pending_reset_email"]);
        $_SESSION["tl_flash"] = "OTP expired. Please request a new one.";
        header("Location: ?page=forgot_password");
        exit;
    }

    if (!password_verify($otp, $record["otp_hash"])) {

        $update = $conn->prepare(
            "UPDATE email_otps SET attempts=attempts+1 WHERE id=?"
        );
        $update->bind_param("i", $record["id"]);
        $update->execute();
        $update->close();

        $_SESSION["tl_flash"] = "Incorrect OTP. Please try again.";
        header("Location: ?page=verify_reset");
        exit;
    }

    $verified = $conn->prepare(
        "UPDATE email_otps SET verified_at=NOW() WHERE id=?"
    );
    $verified->bind_param("i", $record["id"]);
    $verified->execute();
    $verified->close();

    $_SESSION["tl_reset_verified_email"] = $email;
    unset($_SESSION["tl_pending_reset_email"]);

    header("Location: ?page=reset_password");
    exit;
}


// Update password after OTP verification
if ($action === "reset_password") {

    $email = $_SESSION["tl_reset_verified_email"] ?? "";
    $password = $_POST["password"] ?? "";
    $confirm = $_POST["confirm_password"] ?? "";

    if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $_SESSION["tl_flash"] = "Please verify your email OTP first.";
        header("Location: ?page=forgot_password");
        exit;
    }

    if (strlen($password) < 8 || $password !== $confirm) {
        $_SESSION["tl_flash"] =
            "Passwords must match and contain at least 8 characters.";
        header("Location: ?page=reset_password");
        exit;
    }

    $check = $conn->prepare(
        "SELECT id FROM email_otps
         WHERE email=? AND purpose='reset'
         AND verified_at IS NOT NULL
         AND expires_at > NOW()
         LIMIT 1"
    );
    $check->bind_param("s", $email);
    $check->execute();
    $verifiedOtp = $check->get_result()->fetch_assoc();
    $check->close();

    if (!$verifiedOtp) {
        unset($_SESSION["tl_reset_verified_email"]);
        $_SESSION["tl_flash"] = "OTP verification expired. Please try again.";
        header("Location: ?page=forgot_password");
        exit;
    }

    $hash = password_hash($password, PASSWORD_DEFAULT);

    $update = $conn->prepare(
        "UPDATE users SET password_hash=? WHERE email=?"
    );
    $update->bind_param("ss", $hash, $email);

    if (!$update->execute() || $update->affected_rows !== 1) {
        $update->close();
        $_SESSION["tl_flash"] = "Password update failed. Please try again.";
        header("Location: ?page=reset_password");
        exit;
    }

    $update->close();

    $delete = $conn->prepare(
        "DELETE FROM email_otps WHERE email=? AND purpose='reset'"
    );
    $delete->bind_param("s", $email);
    $delete->execute();
    $delete->close();

    unset($_SESSION["tl_reset_verified_email"]);

    $_SESSION["tl_flash"] = "Password changed successfully. Please login.";
    header("Location: ?page=login");
    exit;
}

    
    if ($action === "admin_login") {
        $un = trim($_POST["username"] ?? "");
        $pw = $_POST["password"] ?? "";

        $s = $conn->prepare(
            "SELECT id,username,password_hash FROM admin_users WHERE username=? LIMIT 1"
        );

        $s->bind_param("s", $un);
        $s->execute();

        $a = $s->get_result()->fetch_assoc();
        $s->close();

        if ($a && password_verify($pw, $a["password_hash"])) {
            session_regenerate_id(true);

            $_SESSION["truthlens_admin"] = true;
            $_SESSION["admin_id"] = (int)$a["id"];
            $_SESSION["admin_username"] = $a["username"];
            $_SESSION["tl_csrf"] = bin2hex(random_bytes(32));

            header("Location: ?page=admin");
            exit;
        }

        $_SESSION["tl_flash"] = "Invalid admin login.";
        header("Location: ?page=admin_login");
        exit;
    }

    if ($action === "logout") {
        unset(
            $_SESSION["tl_user_id"],
            $_SESSION["tl_user_name"],
            $_SESSION["tl_user_email"]
        );

        session_regenerate_id(true);
        header("Location: " . basename(__FILE__));
        exit;
    }

    if ($action === "admin_logout") {
        unset(
            $_SESSION["truthlens_admin"],
            $_SESSION["admin_id"],
            $_SESSION["admin_username"]
        );

        session_regenerate_id(true);
        header("Location: ?page=admin_login");
        exit;
    }

    if ($action === "save_settings" && admin_ok()) {
        $nm = trim($_POST["website_name"] ?? "TruthLens");
        $mm = isset($_POST["maintenance_mode"]) ? "1" : "0";

        foreach (["website_name" => $nm, "maintenance_mode" => $mm] as $k => $v) {
            $s = $conn->prepare(
                "INSERT INTO site_settings(setting_key,setting_value)
                 VALUES(?,?)
                 ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)"
            );

            $s->bind_param("ss", $k, $v);
            $s->execute();
            $s->close();
        }

        $_SESSION["tl_flash"] = "Settings saved.";
        header("Location: ?page=settings");
        exit;
    }

    if ($action === "delete_media" && admin_ok()) {
        $id = (int)($_POST["id"] ?? 0);

        $s = $conn->prepare("SELECT file_path FROM media WHERE id=?");
        $s->bind_param("i", $id);
        $s->execute();

        $r = $s->get_result()->fetch_assoc();
        $s->close();

        if ($r) {
            $stored = trim((string)$r["file_path"]);

            /* Delete old local file if present.
               Cloudinary asset remains in Cloudinary. */
            if (strpos($stored, "uploads/") === 0) {
                $path = realpath(__DIR__ . "/" . $stored);
                $root = realpath(TL_UPLOADS);

                if (
                    $path && $root &&
                    strpos($path, $root . DIRECTORY_SEPARATOR) === 0
                ) {
                    @unlink($path);
                }
            }

            $d = $conn->prepare("DELETE FROM media WHERE id=?");
            $d->bind_param("i", $id);
            $d->execute();
            $d->close();
        }

        $_SESSION["tl_flash"] = "Record deleted.";
        header("Location: ?page=admin");
        exit;
    }

    if ($action === "change_admin_password" && admin_ok()) {
        $current = $_POST["current_password"] ?? "";
        $new = $_POST["new_password"] ?? "";
        $confirm = $_POST["confirm_password"] ?? "";

        $aid = (int)($_SESSION["admin_id"] ?? 0);

        $s = $conn->prepare(
            "SELECT password_hash FROM admin_users WHERE id=? LIMIT 1"
        );

        $s->bind_param("i", $aid);
        $s->execute();

        $row = $s->get_result()->fetch_assoc();
        $s->close();

        if (!$row || !password_verify($current, $row["password_hash"])) {
            $_SESSION["tl_flash"] = "Current password is incorrect.";
        } elseif (strlen($new) < 10) {
            $_SESSION["tl_flash"] = "New password must contain at least 10 characters.";
        } elseif ($new !== $confirm) {
            $_SESSION["tl_flash"] = "New passwords do not match.";
        } else {
            $hash = password_hash($new, PASSWORD_DEFAULT);

            $u = $conn->prepare(
                "UPDATE admin_users SET password_hash=? WHERE id=?"
            );

            $u->bind_param("si", $hash, $aid);
            $u->execute();
            $u->close();

            $_SESSION["tl_flash"] = "Admin password changed successfully.";
        }

        header("Location: ?page=change_password");
        exit;
    }
}

/* =========================
   ADMIN EXPORTS AND BACKUPS
========================= */

if (in_array($action, [
    "export_pdf",
    "backup_database",
    "backup_media",
    "health_check"
], true)) {
    admin_required();
}

if ($action === "export_pdf") {
    $rows = $conn->query(
        "SELECT id,file_name,file_type,detection_result,ai_probability,upload_date
         FROM media ORDER BY upload_date DESC"
    );

    $lines = [
        "TruthLens - Media Analysis Report",
        "Generated: " . date("Y-m-d H:i:s"),
        "",
        "ID | Filename | Type | Result | AI % | Upload date",
        str_repeat("-", 90)
    ];

    while ($r = $rows->fetch_assoc()) {
        $lines[] = implode(" | ", [
            $r["id"],
            $r["file_name"],
            $r["file_type"],
            $r["detection_result"],
            $r["ai_probability"] === null ? "N/A" : $r["ai_probability"] . "%",
            $r["upload_date"]
        ]);
    }

    $pdf = simple_pdf($lines);

    header("Content-Type: application/pdf");
    header("Content-Disposition: attachment; filename=truthlens_report.pdf");
    header("Content-Length: " . strlen($pdf));

    echo $pdf;
    exit;
}

if ($action === "backup_database") {
    $tables = [];
    $tr = $conn->query("SHOW TABLES");

    while ($t = $tr->fetch_row()) {
        $tables[] = $t[0];
    }

    $dump = "-- TruthLens database backup\n";
    $dump .= "-- Generated: " . date("Y-m-d H:i:s") . "\n";
    $dump .= "SET FOREIGN_KEY_CHECKS=0;\n";

    foreach ($tables as $table) {
        $safe = "`" . $conn->real_escape_string($table) . "`";

        $cr = $conn->query("SHOW CREATE TABLE $safe")->fetch_row();

        $dump .= "\nDROP TABLE IF EXISTS $safe;\n";
        $dump .= $cr[1] . ";\n";

        $data = $conn->query("SELECT * FROM $safe");

        while ($row = $data->fetch_assoc()) {
            $cols = array_map(
                fn($c) => "`" . $conn->real_escape_string($c) . "`",
                array_keys($row)
            );

            $vals = [];

            foreach ($row as $v) {
                $vals[] = $v === null
                    ? "NULL"
                    : "'" . $conn->real_escape_string((string)$v) . "'";
            }

            $dump .= "INSERT INTO $safe (" .
                implode(",", $cols) . ") VALUES (" .
                implode(",", $vals) . ");\n";
        }
    }

    $dump .= "SET FOREIGN_KEY_CHECKS=1;\n";

    header("Content-Type: application/sql; charset=utf-8");
    header("Content-Disposition: attachment; filename=truthlens_database_backup.sql");

    echo $dump;
    exit;
}

/* ZIP backup: includes local files and Cloudinary files */
if ($action === "backup_media") {

    if (!class_exists("ZipArchive")) {
        http_response_code(500);
        exit("PHP ZIP extension is not enabled.");
    }

    if (!function_exists("curl_init")) {
        http_response_code(500);
        exit("PHP cURL extension is not enabled.");
    }

    $zipPath = tempnam(sys_get_temp_dir(), "tlbackup_");
    $zip = new ZipArchive();

    if ($zip->open($zipPath, ZipArchive::OVERWRITE) !== true) {
        @unlink($zipPath);
        http_response_code(500);
        exit("Unable to create ZIP backup.");
    }

    $zip->addFromString(
        "README.txt",
        "TruthLens media backup generated " . date("Y-m-d H:i:s") . "\n"
    );

    $rs = $conn->query("SELECT id,file_name,file_path FROM media");
    $root = realpath(TL_UPLOADS);

    while ($r = $rs->fetch_assoc()) {
        $stored = trim((string)$r["file_path"]);
        $filename = basename((string)$r["file_name"]);
        $zipName = "media/" . (int)$r["id"] . "_" . $filename;

        /* Existing local media */
        if (strpos($stored, "uploads/") === 0) {
            $candidate = realpath(__DIR__ . "/" . $stored);

            if (
                $candidate && $root &&
                strpos($candidate, $root . DIRECTORY_SEPARATOR) === 0 &&
                is_file($candidate)
            ) {
                $zip->addFile($candidate, $zipName);
            }

            continue;
        }

        /* Cloudinary media */
        if (tl_is_cloudinary_url($stored)) {
            $tmp = tempnam(sys_get_temp_dir(), "tlmedia_");

            if ($tmp !== false) {
                $fp = fopen($tmp, "wb");

                if ($fp) {
                    $ch = curl_init($stored);

                    curl_setopt_array($ch, [
                        CURLOPT_FILE => $fp,
                        CURLOPT_FOLLOWLOCATION => false,
                        CURLOPT_CONNECTTIMEOUT => 20,
                        CURLOPT_TIMEOUT => 120,
                        CURLOPT_SSL_VERIFYPEER => true,
                        CURLOPT_SSL_VERIFYHOST => 2
                    ]);

                    $ok = curl_exec($ch);
                    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);

                    curl_close($ch);
                    fclose($fp);

                    if ($ok && $status >= 200 && $status < 300 &&
                        is_file($tmp) && filesize($tmp) <= TL_MAX) {
                        $zip->addFile($tmp, $zipName);
                    } else {
                        @unlink($tmp);
                    }
                } else {
                    @unlink($tmp);
                }
            }
        }
    }

    $zip->close();

    header("Content-Type: application/zip");
    header("Content-Disposition: attachment; filename=truthlens_media_backup.zip");
    header("Content-Length: " . filesize($zipPath));

    readfile($zipPath);
    @unlink($zipPath);
    exit;
}

/* =========================
   HEALTH CHECK
========================= */

if ($action === "health_check") {

    $checks = [
        "Database connection" => $conn->ping(),
        "PHP version" => version_compare(PHP_VERSION, "8.0.0", ">="),
        "MySQLi extension" => extension_loaded("mysqli"),
        "ZIP extension" => class_exists("ZipArchive"),
        "PHP cURL extension" => function_exists("curl_init"),
        "Cloudinary configuration" => tl_cloudinary_ready(),
        "Python executable" => (tl_python() !== null),
        "Image detector" => is_file(__DIR__ . "/image_test.py"),
        "Video detector" => is_file(__DIR__ . "/video_test.py"),
        "ONNX model" => is_file(__DIR__ . "/models/image_detector/model.onnx"),
        "Uploads folder writable" => is_dir(TL_UPLOADS) && is_writable(TL_UPLOADS)
    ];

    ?>
    <!doctype html>
    <html>
    <head>
        <meta charset="utf-8">
        <title>TruthLens - Free AI Image & Video Detection</title>
<meta name="description" content="TruthLens helps you analyze images and videos to check whether media may be AI-generated or manipulated. Upload your media and view the detection results online.">
        <style>
            body{font:16px Arial;background:#08111f;color:#edf5ff;padding:30px}
            table{border-collapse:collapse;width:100%;max-width:850px}
            td,th{padding:12px;border-bottom:1px solid #345}
            a{color:#43dfd0}
        </style>
    </head>
    <body>
        <h1>TruthLens System Health Check</h1>
        <table>
            <tr><th>Component</th><th>Status</th></tr>
            <?php foreach ($checks as $name => $ok): ?>
            <tr>
                <td><?=e($name)?></td>
                <td style="color:<?=$ok ? '#22c55e' : '#ff7777'?>">
                    <?=$ok ? 'OK' : 'CHECK REQUIRED'?>
                </td>
            </tr>
            <?php endforeach; ?>
        </table>
        <p><a href="?page=admin">Back to Admin Dashboard</a></p>
    </body>
    </html>
    <?php
    exit;
}

/* =========================
   CSV EXPORT
========================= */

if ($action === "export_csv" && admin_ok()) {

    $search = trim($_GET["search"] ?? "");
    $type = $_GET["type"] ?? "";
    $res = $_GET["result"] ?? "";

    $sql = "SELECT id,file_name,file_type,detection_result,ai_probability,upload_date
            FROM media WHERE 1=1";

    $t = "";
    $p = [];

    if ($search !== "") {
        $sql .= " AND file_name LIKE ?";
        $t .= "s";
        $p[] = "%" . $search . "%";
    }

    if (in_array($type, ["image", "video"], true)) {
        $sql .= " AND file_type=?";
        $t .= "s";
        $p[] = $type;
    }

    if ($res !== "") {
        $sql .= " AND detection_result=?";
        $t .= "s";
        $p[] = $res;
    }

    $sql .= " ORDER BY upload_date DESC";

    $s = $conn->prepare($sql);

    if ($t !== "") {
        $s->bind_param($t, ...$p);
    }

    $s->execute();
    $rows = $s->get_result();

    header("Content-Type: text/csv; charset=utf-8");
    header("Content-Disposition: attachment; filename=truthlens_records.csv");

    $fp = fopen("php://output", "w");

    fputcsv($fp, [
        "ID", "Filename", "Type", "Result",
        "AI probability", "Upload date"
    ]);

    while ($r = $rows->fetch_assoc()) {
        fputcsv($fp, $r);
    }

    fclose($fp);
    $s->close();
    exit;
}

/* =========================
   PAGE CONTENT
========================= */

$flash = $_SESSION["tl_flash"] ?? "";
unset($_SESSION["tl_flash"]);

$token = csrf();

?>
<!doctype html>
<html lang="en">
<head>
    <meta name="google-site-verification" content="BqmOXbfdQFBEHYBDhgYzev9PGf0qFLPTx50453Fka44" />
    <link rel="icon" type="image/png" href="truthlens-logo.png?v=2">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>TruthLens - Free AI Image & Video Detection</title>
    <meta name="description" content="TruthLens helps you analyze images and videos to check whether media may be AI-generated or manipulated. Upload your media and view the detection results online.">
    <link rel="canonical" href="https://truthlens-cys1.onrender.com/">
    <script async src="https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js?client=ca-pub-5960619750361753"
     crossorigin="anonymous"></script>

<meta property="og:title" content="TruthLens - Free AI Image & Video Detection">
<meta property="og:description" content="Analyze images and videos to check whether media may be AI-generated or manipulated with TruthLens.">
<meta property="og:type" content="website">
<meta property="og:url" content="https://truthlens-cys1.onrender.com/">
<meta property="og:image" content="https://truthlens-cys1.onrender.com/truthlens-logo.png">
<meta property="og:image:alt" content="TruthLens AI Media Detection Logo">
<meta name="twitter:image" content="https://truthlens-cys1.onrender.com/truthlens-logo.png">

<meta name="twitter:card" content="summary">
<meta name="twitter:title" content="TruthLens - Free AI Image & Video Detection">
<meta name="twitter:description" content="Analyze images and videos with TruthLens AI Media Detection.">
<meta name="description" content="TruthLens helps you analyze images and videos to check whether media may be AI-generated or manipulated. Upload your media and view the detection results online.">

<style>
:root{
--bg:#08111f;
--panel:#111f33;
--panel2:#182a43;
--line:#2a405d;
--txt:#edf5ff;
--muted:#a9bad0;
--cyan:#43dfd0;
--blue:#58a8ff;
--red:#ff7777
}

*{box-sizing:border-box}

body{
margin:0;
background:radial-gradient(circle at 80% 0,#17375a 0,#08111f 48%);
color:var(--txt);
font:15px Arial,sans-serif;
line-height:1.6
}

a{color:var(--cyan);text-decoration:none}
a:hover{text-decoration:underline}

.wrap{width:min(1120px,92%);margin:auto}

header{
position:sticky;
top:0;
background:#08111fee;
border-bottom:1px solid var(--line);
z-index:5;
backdrop-filter:blur(12px)
}

.nav{
min-height:68px;
display:flex;
align-items:center;
justify-content:space-between;
gap:15px
}

.logo{font-size:23px;font-weight:800;color:white}
.logo span{color:var(--cyan)}

.navlinks{
display:flex;
gap:15px;
flex-wrap:wrap;
align-items:center
}

.navlinks a{color:var(--muted);font-size:14px}

.hero{text-align:center;padding:68px 0 42px}
.tag{color:var(--cyan);font-weight:bold;letter-spacing:2px;font-size:12px}

.hero h1{
font-size:clamp(34px,6vw,58px);
line-height:1.12;
margin:12px 0
}

.hero h1 span{color:var(--cyan)}

.hero p{max-width:700px;margin:15px auto;color:var(--muted)}

.panel{
background:linear-gradient(145deg,var(--panel),#0e1a2b);
border:1px solid var(--line);
border-radius:18px;
padding:25px;
margin:22px 0;
box-shadow:0 15px 45px #0003
}

.panel h2{margin-top:0}
.muted{color:var(--muted)}

.grid{
display:grid;
grid-template-columns:repeat(auto-fit,minmax(210px,1fr));
gap:15px
}

.field{margin:13px 0}

.field label{
display:block;
margin-bottom:6px;
color:#cbd8e8
}

.field input,.field select{
width:100%;
padding:12px;
border:1px solid var(--line);
border-radius:10px;
background:#0a1728;
color:white
}

button,.btn{
border:0;
border-radius:10px;
padding:11px 17px;
background:linear-gradient(90deg,#277fe0,#22bdb5);
color:#041321;
font-weight:700;
cursor:pointer;
display:inline-block
}

.btn.secondary,button.secondary{
background:#243a56;
color:white;
border:1px solid #3a5271
}

.btn.danger,button.danger{
background:#8b303b;
color:white
}

.btn:disabled{opacity:.55;cursor:not-allowed}

.notice{
padding:12px 15px;
border-radius:10px;
background:#163a3d;
border:1px solid #277b76;
margin:15px 0
}

.error{background:#421f2a;border-color:#9a4454}

.preview{
max-width:100%;
max-height:360px;
border-radius:12px;
margin-top:14px;
display:block
}

.progress{
height:12px;
background:#263a53;
border-radius:20px;
overflow:hidden;
margin:10px 0
}

.progress>div{
height:100%;
width:0;
background:linear-gradient(90deg,var(--blue),var(--cyan));
transition:width .2s
}

.spinner{
width:22px;
height:22px;
border:3px solid #45617d;
border-top-color:var(--cyan);
border-radius:50%;
animation:spin .8s linear infinite;
display:inline-block;
vertical-align:middle;
margin-right:8px
}

@keyframes spin{to{transform:rotate(360deg)}}

.hidden{display:none!important}

.result{
border:1px solid var(--line);
border-radius:14px;
padding:18px;
margin-top:20px;
background:#0b192b
}

.score-card{
padding:22px;
margin-top:20px;
border-radius:15px;
background:#102238;
border:1px solid var(--line);
text-align:center
}

.score{font-size:48px;font-weight:800;margin:10px 0}

.score-progress{
width:100%;
height:16px;
background:#263a53;
border-radius:20px;
overflow:hidden
}

#scoreBar{
width:0%;
height:100%;
border-radius:20px;
transition:width .6s ease
}

.score-green{color:#22c55e}
.score-red{color:#ef4444}
.score-yellow{color:#eab308}

table{width:100%;border-collapse:collapse;min-width:650px}
th,td{text-align:left;padding:11px;border-bottom:1px solid var(--line);font-size:13px}
th{color:var(--cyan)}
.tablewrap{overflow:auto}

.stat{
padding:17px;
background:var(--panel2);
border:1px solid var(--line);
border-radius:13px
}

.stat strong{display:block;font-size:27px}
.small{font-size:12px;color:var(--muted)}
footer{text-align:center;color:var(--muted);padding:35px 0}

@media(max-width:650px){
.nav{padding:12px 0;align-items:flex-start;flex-direction:column}
.hero{padding-top:42px}
.panel{padding:17px}
}
</style>
</head>

<body>

<header>
<div class="wrap nav">
<a class="logo" href="<?=e(basename(__FILE__))?>">
    Truth<span>Lens.</span>
</a>

<nav class="navlinks">
<a href="<?=e(basename(__FILE__))?>">Home</a>

<?php if(user_ok()): ?>
<a href="?page=history">My History</a>
<a href="?page=profile">Profile</a>
<a href="?action=logout">Logout</a>
<?php else: ?>
<a href="?page=login">Login</a>
<a href="?page=register">Register</a>
<?php endif; ?>

<?php if(admin_ok()): ?>
<a href="?page=admin">Admin</a>
<a href="?page=settings">Settings</a>
<a href="?page=change_password">Change Password</a>
<a href="?action=admin_logout">Admin Logout</a>
<?php else: ?>
<a href="?page=admin_login">Admin</a>
<?php endif; ?>

</nav>
</div>
</header>

<main class="wrap">

<?php if($flash !== ""): ?>
<div class="notice"><?=e($flash)?></div>
<?php endif; ?>

<?php if($page === "register"): ?>

<section class="panel" style="max-width:520px;margin:55px auto">
<h2>Create Account</h2>

<form method="post" action="?action=register">
<input type="hidden" name="csrf_token" value="<?=e($token)?>">

<div class="field">
<label>Name</label>
<input name="name" required maxlength="120">
</div>

<div class="field">
<label>Email</label>
<input type="email" name="email" required>
</div>

<div class="field">
<label>Password (minimum 8 characters)</label>
<input type="password" name="password" minlength="8" required>
</div>

<button>Create Account</button>
</form>

<p>Already registered? <a href="?page=login">Login</a></p>
</section>


<?php elseif($page === "verify_register"): ?>

<section class="panel" style="max-width:520px;margin:55px auto">
    <h2>Verify Your Email</h2>

    <p>Enter the 6-digit OTP sent to your registered email.</p>

    <form method="post" action="?action=verify_register">
        <input type="hidden" name="csrf_token" value="<?=e($token)?>">

        <div class="field">
            <label>Email OTP</label>
            <input
                type="text"
                name="otp"
                inputmode="numeric"
                pattern="[0-9]{6}"
                maxlength="6"
                minlength="6"
                placeholder="Enter 6-digit OTP"
                required
            >
        </div>

        <button type="submit">Verify OTP</button>
    </form>

    <p>
        <a href="?page=register">Back to Registration</a>
    </p>
</section>


<?php elseif($page === "verify_login"): ?>

<section class="panel" style="max-width:520px;margin:55px auto">
    <h2>Verify Login OTP</h2>

    <p>Enter the 6-digit OTP sent to your registered email.</p>

    <form method="post" action="?action=verify_login">
        <input type="hidden" name="csrf_token" value="<?=e($token)?>">

        <div class="field">
            <label>Email OTP</label>
            <input
                type="text"
                name="otp"
                inputmode="numeric"
                pattern="[0-9]{6}"
                maxlength="6"
                minlength="6"
                placeholder="Enter 6-digit OTP"
                required
            >
        </div>

        <button type="submit">Verify Login OTP</button>
    </form>

    <p>
        <a href="?page=login">Back to Login</a>
    </p>
</section>

    
<?php elseif($page === "login"): ?>

<section class="panel" style="max-width:520px;margin:55px auto">
<h2>User Login</h2>

<form method="post" action="?action=login">
<input type="hidden" name="csrf_token" value="<?=e($token)?>">

<div class="field">
<label>Email</label>
<input type="email" name="email" required>
</div>

<div class="field">
<label>Password</label>
<input type="password" name="password" required>
</div>

<button>Login</button>
</form>

<p>
    <a href="?page=forgot_password">Forgot Password?</a>
</p>
    
<p>New user? <a href="?page=register">Create account</a></p>
</section>


<?php elseif($page === "forgot_password"): ?>

<section class="panel" style="max-width:520px;margin:55px auto">
    <h2>Forgot Password</h2>
    <p>Enter your registered email to receive a password reset OTP.</p>

    <form method="post" action="?action=forgot_password">
        <input type="hidden" name="csrf_token" value="<?=e($token)?>">

        <div class="field">
            <label>Email</label>
            <input type="email" name="email" required>
        </div>

        <button type="submit">Send Reset OTP</button>
    </form>

    <p><a href="?page=login">Back to Login</a></p>
</section>


<?php elseif($page === "verify_reset"): ?>

<section class="panel" style="max-width:520px;margin:55px auto">
    <h2>Verify Reset OTP</h2>
    <p>Enter the 6-digit OTP sent to your email.</p>

    <form method="post" action="?action=verify_reset">
        <input type="hidden" name="csrf_token" value="<?=e($token)?>">

        <div class="field">
            <label>Email OTP</label>
            <input
                type="text"
                name="otp"
                inputmode="numeric"
                pattern="[0-9]{6}"
                maxlength="6"
                minlength="6"
                placeholder="Enter 6-digit OTP"
                required
            >
        </div>

        <button type="submit">Verify OTP</button>
    </form>

    <p><a href="?page=forgot_password">Back</a></p>
</section>


<?php elseif($page === "reset_password"): ?>

<section class="panel" style="max-width:520px;margin:55px auto">
    <h2>Reset New Password</h2>
    <p>Enter your new password.</p>

    <form method="post" action="?action=reset_password">
        <input type="hidden" name="csrf_token" value="<?=e($token)?>">

        <div class="field">
            <label>New Password</label>
            <input type="password" name="password" minlength="8" required>
        </div>

        <div class="field">
            <label>Confirm New Password</label>
            <input type="password" name="confirm_password" minlength="8" required>
        </div>

        <button type="submit">Update Password</button>
    </form>
</section>

    
<?php elseif($page === "admin_login"): ?>

<section class="panel" style="max-width:520px;margin:55px auto">
<h2>Admin Login</h2>

<form method="post" action="?action=admin_login">
<input type="hidden" name="csrf_token" value="<?=e($token)?>">

<div class="field">
<label>Username</label>
<input name="username" required>
</div>

<div class="field">
<label>Password</label>
<input type="password" name="password" required>
</div>

<button>Admin Login</button>
</form>
</section>

<?php elseif($page === "history"): ?>

<section class="panel">
<h2>My Upload History</h2>

<?php if(!user_ok()): ?>
<p>Please <a href="?page=login">login</a> to view your history.</p>

<?php else:
$uid = (int)$_SESSION["tl_user_id"];

$s = $conn->prepare(
    "SELECT * FROM media WHERE user_id=? ORDER BY upload_date DESC LIMIT 200"
);

$s->bind_param("i", $uid);
$s->execute();
$rows = $s->get_result();
?>

<div class="tablewrap">
<table>
<tr>
<th>Media</th>
<th>File</th>
<th>Result</th>
<th>AI %</th>
<th>Date</th>
<th>Open</th>
</tr>

<?php while($r = $rows->fetch_assoc()): ?>
<tr>
<td><?=e(ucfirst($r["file_type"]))?></td>
<td><?=e($r["file_name"])?></td>
<td><?=e($r["detection_result"])?></td>
<td><?=$r["ai_probability"] === null ? "N/A" : e($r["ai_probability"]) . "%"?></td>
<td><?=e($r["upload_date"])?></td>
<td>
<a href="?action=view_media&amp;id=<?=e($r["id"])?>" target="_blank" rel="noopener">View media</a>
</td>
</tr>
<?php endwhile; ?>

</table>
</div>

<?php $s->close(); endif; ?>

<p><a class="btn secondary" href="<?=e(basename(__FILE__))?>">Back to Home</a></p>
</section>

<?php elseif($page === "profile"): ?>

<section class="panel">
<h2>My Profile</h2>

<?php if(user_ok()): ?>
<p>Name: <?=e($_SESSION["tl_user_name"] ?? "")?></p>
<p>Email: <?=e($_SESSION["tl_user_email"] ?? "")?></p>
<?php else: ?>
<p>Please <a href="?page=login">login</a>.</p>
<?php endif; ?>

<a class="btn secondary" href="<?=e(basename(__FILE__))?>">Back to Home</a>
</section>

<?php elseif($page === "settings" && admin_ok()): ?>

<section class="panel">
<h2>Website Settings</h2>

<form method="post" action="?action=save_settings">
<input type="hidden" name="csrf_token" value="<?=e($token)?>">

<div class="field">
<label>Website name</label>
<input name="website_name" value="<?=e($site)?>" required>
</div>

<label>
<input type="checkbox" name="maintenance_mode" value="1" <?=$maintenance ? "checked" : ""?>>
Enable maintenance mode
</label>

<p><button>Save Settings</button></p>
</form>

<a class="btn secondary" href="?page=admin">Back to Admin</a>
</section>

<?php elseif($page === "change_password" && admin_ok()): ?>

<section class="panel" style="max-width:560px;margin:45px auto">
<h2>Change Admin Password</h2>

<form method="post" action="?action=change_admin_password">
<input type="hidden" name="csrf_token" value="<?=e($token)?>">

<div class="field">
<label>Current password</label>
<input type="password" name="current_password" required>
</div>

<div class="field">
<label>New password (minimum 10 characters)</label>
<input type="password" name="new_password" minlength="10" required>
</div>

<div class="field">
<label>Confirm new password</label>
<input type="password" name="confirm_password" minlength="10" required>
</div>

<button>Update Password</button>
</form>

<p><a class="btn secondary" href="?page=admin">Back to Admin</a></p>
</section>

<?php elseif($page === "admin_result" && admin_ok()): ?>

<?php
$rid = max(0, (int)($_GET["id"] ?? 0));

$detailStmt = $conn->prepare(
    "SELECT * FROM media WHERE id=? LIMIT 1"
);

if (!$detailStmt) {
    http_response_code(500);
    exit("Unable to prepare result query: " . e($conn->error));
}

$detailStmt->bind_param("i", $rid);
$detailStmt->execute();

$detail = $detailStmt->get_result()->fetch_assoc();
$detailStmt->close();
?>

<section class="panel">
<h2>Media Analysis Result</h2>

<?php if (!$detail): ?>
<p class="muted">Record not found.</p>

<?php else: ?>

<p><strong>File:</strong> <?=e($detail["file_name"] ?? "")?></p>
<p><strong>Media type:</strong> <?=e($detail["file_type"] ?? "")?></p>
<p><strong>Detection result:</strong> <?=e($detail["detection_result"] ?? "")?></p>
<p><strong>AI probability:</strong> <?=$detail["ai_probability"] === null ? "N/A" : e($detail["ai_probability"]) . "%"?></p>
<p><strong>Upload date:</strong> <?=e($detail["upload_date"] ?? "")?></p>

<?php
$detailKind = tl_media_kind($detail);
$detailUrl = "?action=view_media&id=" . (int)$rid;
?>

<?php if ($detailKind === "image"): ?>
<img src="<?=e($detailUrl)?>" class="preview" alt="Uploaded media">
<?php elseif ($detailKind === "video"): ?>
<video class="preview" controls preload="metadata">
<source src="<?=e($detailUrl)?>">
</video>
<?php else: ?>
<p class="muted">Preview is unavailable for this record.</p>
<?php endif; ?>

<?php endif; ?>

<p><a class="btn secondary" href="?page=admin">Back to Admin Dashboard</a></p>
</section>

<?php elseif($page === "admin" && admin_ok()): ?>

<?php

$countsQuery = $conn->query("
SELECT
 COUNT(*) AS total,
 COALESCE(SUM(CASE WHEN LOWER(file_type) LIKE '%image%' THEN 1 ELSE 0 END),0) AS images,
 COALESCE(SUM(CASE WHEN LOWER(file_type) LIKE '%video%' THEN 1 ELSE 0 END),0) AS videos,
 COALESCE(SUM(CASE WHEN detection_result LIKE 'AI-generated%' OR detection_result LIKE 'AI %' THEN 1 ELSE 0 END),0) AS ai,
 COALESCE(SUM(CASE WHEN detection_result LIKE 'Original%' THEN 1 ELSE 0 END),0) AS authentic,
 COALESCE(SUM(CASE WHEN detection_result LIKE 'Inconclusive%' THEN 1 ELSE 0 END),0) AS inconclusive
 FROM media
");

if (!$countsQuery) {
    http_response_code(500);
    exit("Admin dashboard database query failed: " . e($conn->error));
}

$counts = $countsQuery->fetch_assoc() ?: [
    "total"=>0,
    "images"=>0,
    "videos"=>0,
    "ai"=>0,
    "authentic"=>0,
    "inconclusive"=>0
];

$search = trim($_GET["search"] ?? "");
$type = $_GET["type"] ?? "";
$res = $_GET["result"] ?? "";

$per = 10;
$p = max(1, (int)($_GET["p"] ?? 1));

$where = " WHERE 1=1";
$bt = "";
$bp = [];

if ($search !== "") {
    $where .= " AND file_name LIKE ?";
    $bt .= "s";
    $bp[] = "%" . $search . "%";
}

if (in_array($type, ["image", "video"], true)) {
    $where .= " AND file_type=?";
    $bt .= "s";
    $bp[] = $type;
}

if ($res !== "") {
    $where .= " AND detection_result=?";
    $bt .= "s";
    $bp[] = $res;
}

$c = $conn->prepare("SELECT COUNT(*) n FROM media" . $where);

if ($bt !== "") {
    $c->bind_param($bt, ...$bp);
}

$c->execute();
$total = (int)$c->get_result()->fetch_assoc()["n"];
$c->close();

$pages = max(1, (int)ceil($total / $per));
$p = min($p, $pages);
$offset = ($p - 1) * $per;

$q = $conn->prepare(
    "SELECT * FROM media" . $where .
    " ORDER BY upload_date DESC LIMIT ? OFFSET ?"
);

$bt2 = $bt . "ii";
$bp2 = $bp;
$bp2[] = $per;
$bp2[] = $offset;

$q->bind_param($bt2, ...$bp2);
$q->execute();

$records = $q->get_result();

?>

<section class="panel">
<h2>Admin Dashboard</h2>

<div class="grid">
<div class="stat"><strong><?=e($counts["total"] ?? 0)?></strong>Total uploads</div>
<div class="stat"><strong><?=e($counts["images"] ?? 0)?></strong>Images</div>
<div class="stat"><strong><?=e($counts["videos"] ?? 0)?></strong>Videos</div>
<div class="stat"><strong><?=e($counts["ai"] ?? 0)?></strong>AI-generated</div>
<div class="stat"><strong><?=e($counts["authentic"] ?? 0)?></strong>Original</div>
<div class="stat"><strong><?=e($counts["inconclusive"] ?? 0)?></strong>Inconclusive</div>
</div>

<p class="grid">
<a class="btn secondary" href="?page=settings">Website Settings</a>
<a class="btn secondary" href="?page=change_password">Change Password</a>
<a class="btn secondary" href="?action=export_csv&amp;search=<?=urlencode($search)?>&amp;type=<?=urlencode($type)?>&amp;result=<?=urlencode($res)?>">Export CSV</a>
<a class="btn secondary" href="?action=export_pdf">Export PDF</a>
<a class="btn secondary" href="?action=backup_database">Database Backup</a>
<a class="btn secondary" href="?action=backup_media">Media Backup ZIP</a>
<a class="btn secondary" href="?action=health_check">System Health Check</a>
</p>

<form method="get" class="grid">
<input type="hidden" name="page" value="admin">

<div class="field">
<label>Search filename</label>
<input name="search" value="<?=e($search)?>">
</div>

<div class="field">
<label>Media type</label>
<select name="type">
<option value="">All</option>
<option value="image" <?=$type === "image" ? "selected" : ""?>>Image</option>
<option value="video" <?=$type === "video" ? "selected" : ""?>>Video</option>
</select>
</div>

<div class="field">
<label>Detection</label>
<select name="result">
<option value="">All</option>
<?php foreach([
"AI-generated Image",
"Original Image",
"Inconclusive Image",
"AI-generated Video",
"Original Video",
"Inconclusive Video",
"AI Image",
"AI Video",
"Inconclusive",
"Analysis Failed"
] as $v): ?>
<option value="<?=e($v)?>" <?=$res === $v ? "selected" : ""?>><?=e($v)?></option>
<?php endforeach; ?>
</select>
</div>

<div class="field">
<label>&nbsp;</label>
<button>Apply Filter</button>
</div>
</form>

<div class="tablewrap">
<table>
<tr>
<th>ID</th>
<th>Preview</th>
<th>File Name</th>
<th>Type</th>
<th>Result</th>
<th>AI %</th>
<th>Date</th>
<th>Actions</th>
</tr>

<?php while($r = $records->fetch_assoc()):
$mediaUrl = "?action=view_media&id=" . (int)$r["id"];
$mediaKind = tl_media_kind($r);
?>

<tr>
<td><?=e($r["id"])?></td>

<td>
<?php if($mediaKind === "image"): ?>
<a href="<?=e($mediaUrl)?>" target="_blank" rel="noopener">
<img src="<?=e($mediaUrl)?>" alt="Preview"
style="width:100px;height:85px;object-fit:cover;border-radius:9px;border:1px solid #40506d"
loading="lazy">
</a>
<?php elseif($mediaKind === "video"): ?>
<video style="width:100px;height:85px;object-fit:cover;border-radius:9px"
muted preload="metadata">
<source src="<?=e($mediaUrl)?>">
</video>
<?php else: ?>
<span class="muted">No preview</span>
<?php endif; ?>
</td>

<td>
<?=e($r["file_name"])?><br>
<a href="<?=e($mediaUrl)?>" target="_blank" rel="noopener">View Media</a>
</td>

<td><?=e($r["file_type"])?></td>
<td><?=e($r["detection_result"])?></td>
<td><?=$r["ai_probability"] === null ? "N/A" : e($r["ai_probability"]) . "%"?></td>
<td><?=e($r["upload_date"])?></td>

<td>
<a class="btn secondary" href="?page=admin_result&amp;id=<?=e($r["id"])?>">View Result</a>

<form method="post" action="?action=delete_media"
onsubmit="return confirm('Delete this record and its uploaded file?')">

<input type="hidden" name="csrf_token" value="<?=e($token)?>">
<input type="hidden" name="id" value="<?=e($r["id"])?>">
<button class="danger">Delete</button>
</form>
</td>
</tr>

<?php endwhile; ?>

</table>
</div>

<p>Page <?=e($p)?> of <?=e($pages)?> — <?=e($total)?> records</p>

<?php for($i = 1; $i <= $pages; $i++): ?>
<a class="btn secondary"
href="?page=admin&amp;p=<?=$i?>&amp;search=<?=urlencode($search)?>&amp;type=<?=urlencode($type)?>&amp;result=<?=urlencode($res)?>">
<?=$i?>
</a>
<?php endfor; ?>

</section>

<?php $q->close(); ?>

<?php else: ?>

<section class="hero">
<div class="tag">AI MEDIA ANALYSIS</div>

<h1>
Discover the truth behind<br>
<span>every image & video.</span>
</h1>

<p>
Upload an image or video and let the AI model estimate whether it may be AI-generated or likely authentic.
</p>

<?php if(!user_ok()): ?>
<a class="btn" href="?page=register">Get Started</a>
<a class="btn secondary" href="?page=login">Login</a>
<?php else: ?>
<a class="btn" href="#upload">Start Analysis</a>
<?php endif; ?>
</section>

<?php if($maintenance && !admin_ok()): ?>

<div class="notice error">
TruthLens is temporarily under maintenance. Please visit again later.
</div>

<?php elseif(user_ok()): ?>

<section class="panel" id="upload">
<h2>Upload Image or Video</h2>

<p class="muted">
Supported: JPG, PNG, WEBP, MP4, WEBM.
Maximum size: 64 MB.
Media type is detected automatically.
</p>

<form id="uploadForm" enctype="multipart/form-data">

<input type="hidden" name="csrf_token" value="<?=e($token)?>">

<div class="field">
<label>Select image or video</label>
<input type="file" id="mediaFile" name="media"
accept="image/jpeg,image/png,image/webp,video/mp4,video/webm" required>
</div>

<div id="fileName" class="muted"></div>
<div id="previewArea"></div>

<button type="submit" id="analyzeBtn">Upload & Analyze</button>

</form>

<div id="uploadStatus" class="result hidden">
<div id="statusLine">Uploading...</div>
<div class="progress"><div id="uploadProgress"></div></div>
<div id="progressText" class="small">0%</div>

<div id="processingLine" class="hidden">
<span class="spinner"></span>
AI model is processing your media. Please wait...
</div>
</div>

<div id="errorMessage" class="notice error hidden"></div>

<div id="resultBox" class="result hidden">

<h2 id="resultTitle">Analysis Result</h2>
<div id="resultPreview"></div>

<div class="score-card" id="scoreCard">
<h3 id="scoreLabel">Detection Confidence</h3>
<div class="score" id="resultScore">0%</div>
<div class="score-progress"><div id="scoreBar"></div></div>
<p id="resultStatus"></p>
</div>

<p>AI Probability: <strong id="aiProbability">N/A</strong></p>
<p>Estimated Authenticity Score: <strong id="authenticityScore">N/A</strong></p>
<p id="resultMessage" class="muted"></p>

<p class="small">
AI detection is an estimate and cannot guarantee whether media is authentic or AI-generated.
</p>

<a class="btn secondary" href="<?=e(basename(__FILE__))?>">Back to Home</a>
<a class="btn secondary" href="?page=history">View History</a>
<button type="button" class="secondary" id="newUploadBtn">Upload Another Media</button>

</div>
</section>

<?php else: ?>

<section class="panel">
<h2>Login required</h2>
<p>Create an account or login to upload and analyze media.</p>
<a class="btn" href="?page=login">Login</a>
<a class="btn secondary" href="?page=register">Register</a>
</section>

<?php endif; ?>

<section class="grid">

<div class="panel">
<h2>Image Detection</h2>
<p class="muted">Analyzes supported image files using the configured ONNX model.</p>
</div>

<div class="panel">
<h2>Video Detection</h2>
<p class="muted">Samples selected frames from a video and estimates the result using the image detector.</p>
</div>

<div class="panel">
<h2>Upload History</h2>
<p class="muted">Signed-in users can view their previous uploads and analysis results.</p>
</div>

</section>

<?php endif; ?>

</main>

<footer>
TruthLens · AI media analysis is an estimate and should not be treated as definitive proof.
</footer>

<script>
(function(){

 const form = document.getElementById('uploadForm');
 if(!form) return;

 const file = document.getElementById('mediaFile');
 const fileName = document.getElementById('fileName');
 const preview = document.getElementById('previewArea');
 const status = document.getElementById('uploadStatus');
 const bar = document.getElementById('uploadProgress');
 const progressText = document.getElementById('progressText');
 const statusLine = document.getElementById('statusLine');
 const processing = document.getElementById('processingLine');
 const button = document.getElementById('analyzeBtn');
 const error = document.getElementById('errorMessage');
 const result = document.getElementById('resultBox');

 let previewUrl = null;

 file.addEventListener('change', function(){

   preview.innerHTML = '';
   fileName.textContent = '';
   result.classList.add('hidden');
   error.classList.add('hidden');

   if(previewUrl){
     URL.revokeObjectURL(previewUrl);
     previewUrl = null;
   }

   const f = file.files[0];
   if(!f) return;

   if(f.size > 64 * 1024 * 1024){
     file.value = '';
     error.textContent = 'Maximum file size is 64 MB.';
     error.classList.remove('hidden');
     return;
   }

   const isImage = f.type.startsWith('image/');
   const isVideo = f.type.startsWith('video/');

   if(!isImage && !isVideo){
     file.value = '';
     error.textContent = 'Unsupported file type.';
     error.classList.remove('hidden');
     return;
   }

   fileName.textContent =
     f.name + ' (' + (f.size / 1024 / 1024).toFixed(2) + ' MB)';

   previewUrl = URL.createObjectURL(f);

   const el = document.createElement(isImage ? 'img' : 'video');
   el.src = previewUrl;
   el.className = 'preview';

   if(isVideo){
     el.controls = true;
     el.preload = 'metadata';
   }

   preview.appendChild(el);
 });

 form.addEventListener('submit', function(ev){

   ev.preventDefault();

   error.classList.add('hidden');
   result.classList.add('hidden');

   const f = file.files[0];

   if(!f){
     error.textContent = 'Choose an image or video file first.';
     error.classList.remove('hidden');
     return;
   }

   const data = new FormData(form);
   const xhr = new XMLHttpRequest();

   button.disabled = true;
   status.classList.remove('hidden');
   processing.classList.add('hidden');

   statusLine.textContent = 'Uploading media...';
   bar.style.width = '0%';
   progressText.textContent = '0%';

   xhr.open(
     'POST',
     '<?=e(basename(__FILE__))?>?action=upload',
     true
   );

   xhr.upload.addEventListener('progress', function(ev){

     if(ev.lengthComputable){

       const pct = Math.round(ev.loaded / ev.total * 100);

       bar.style.width = pct + '%';
       progressText.textContent = pct + '%';

       if(pct >= 100){
         statusLine.textContent =
           'Upload complete. AI analysis is running...';

         processing.classList.remove('hidden');
       }
     }
   });

   xhr.addEventListener('load', function(){

     button.disabled = false;
     status.classList.add('hidden');
     processing.classList.add('hidden');

     let response;

     try{
       response = JSON.parse(xhr.responseText);
     }catch(e){
       error.textContent =
         'Server returned an invalid response. Check PHP error logs.';

       error.classList.remove('hidden');
       return;
     }

     if(!response.success){
       error.textContent = response.message || 'Analysis failed.';
       error.classList.remove('hidden');
       return;
     }

     document.getElementById('resultTitle').textContent =
       response.title || response.detection_result;

     document.getElementById('aiProbability').textContent =
       response.ai_probability === null
       ? 'Unavailable'
       : response.ai_probability + '%';

     document.getElementById('authenticityScore').textContent =
       response.authenticity_score === null
       ? 'Unavailable'
       : response.authenticity_score + '%';

     document.getElementById('resultScore').textContent =
       response.result_score === null
       ? 'Unavailable'
       : response.result_score + '%';

     document.getElementById('scoreLabel').textContent =
       response.score_label || 'Detection Confidence';

     const card = document.getElementById('scoreCard');
     const scoreText = document.getElementById('resultScore');
     const scoreBar = document.getElementById('scoreBar');

     const color = response.result_color || 'yellow';

     card.classList.remove('score-green','score-red','score-yellow');
     scoreText.classList.remove('score-green','score-red','score-yellow');

     card.classList.add('score-' + color);
     scoreText.classList.add('score-' + color);

     const colors = {
       green:'#22c55e',
       red:'#ef4444',
       yellow:'#eab308'
     };

     const score = Number(response.result_score || 0);

     scoreBar.style.width =
       Math.max(0, Math.min(100, score)) + '%';

     scoreBar.style.background = colors[color] || colors.yellow;

     document.getElementById('resultStatus').textContent =
       response.detection_result || 'Analysis complete';

     document.getElementById('resultMessage').textContent =
       response.message || '';

     const box = document.getElementById('resultPreview');
     box.innerHTML = '';

     const media = document.createElement(
       response.media_type === 'image' ? 'img' : 'video'
     );

     media.src = response.file_path;
     media.className = 'preview';

     if(response.media_type === 'video'){
       media.controls = true;
       media.preload = 'metadata';
     }

     box.appendChild(media);

     result.classList.remove('hidden');
     result.scrollIntoView({behavior:'smooth'});
   });

   xhr.addEventListener('error', function(){

     button.disabled = false;
     status.classList.add('hidden');

     error.textContent =
       'Network error. Check your connection and try again.';

     error.classList.remove('hidden');
   });

   xhr.send(data);
 });

 document.getElementById('newUploadBtn').addEventListener('click', function(){

   form.reset();
   preview.innerHTML = '';
   fileName.textContent = '';

   result.classList.add('hidden');
   error.classList.add('hidden');

   if(previewUrl){
     URL.revokeObjectURL(previewUrl);
     previewUrl = null;
   }

   document.getElementById('upload').scrollIntoView({behavior:'smooth'});
 });

})();
</script>

</body>
</html>
