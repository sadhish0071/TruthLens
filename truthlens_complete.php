<?php
/* TruthLens single-file application.
   Keep db.php, image_test.py, video_test.py and models folder in the same project.
*/
ini_set("session.use_strict_mode", "1");
session_set_cookie_params([
    "httponly" => true,
    "secure" => !empty($_SERVER["HTTPS"]) && $_SERVER["HTTPS"] !== "off",
    "samesite" => "Strict"
]);
if (session_status() !== PHP_SESSION_ACTIVE) session_start();

require_once __DIR__ . "/db.php";
$conn->set_charset("utf8mb4");

const TL_PYTHON = "/opt/truthlens-venv/bin/python";
const TL_MAX = 524288000;
const TL_UPLOADS = __DIR__ . "/uploads/";

function e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, "UTF-8"); }
function csrf(): string {
    if (empty($_SESSION["tl_csrf"])) $_SESSION["tl_csrf"] = bin2hex(random_bytes(32));
    return $_SESSION["tl_csrf"];
}
function valid_csrf(): bool {
    return isset($_POST["csrf_token"], $_SESSION["tl_csrf"]) &&
        is_string($_POST["csrf_token"]) && hash_equals($_SESSION["tl_csrf"], $_POST["csrf_token"]);
}
function reply(array $data, int $status=200): void {
    http_response_code($status);
    header("Content-Type: application/json; charset=utf-8");
    echo json_encode($data);
    exit;
}
function user_ok(): bool { return !empty($_SESSION["tl_user_id"]); }
function admin_ok(): bool { return !empty($_SESSION["truthlens_admin"]); }
function get_setting(mysqli $db, string $key, string $default=""): string {
    $s=$db->prepare("SELECT setting_value FROM site_settings WHERE setting_key=? LIMIT 1");
    if(!$s) return $default;
    $s->bind_param("s",$key); $s->execute(); $r=$s->get_result()->fetch_assoc(); $s->close();
    return $r ? (string)$r["setting_value"] : $default;
}
function admin_required(): void {
    if (!admin_ok()) { http_response_code(403); exit("Admin access required."); }
}
function pdf_escape(string $v): string {
    $v = iconv("UTF-8", "Windows-1252//TRANSLIT//IGNORE", $v) ?: $v;
    return str_replace(["\\", "(", ")", "\r", "\n"], ["\\\\", "\\(", "\\)", " ", " "], $v);
}
function simple_pdf(array $lines): string {
    $content = "BT\n/F1 10 Tf\n50 790 Td\n14 TL\n";
    foreach ($lines as $line) {
        $chunks = str_split((string)$line, 92);
        foreach ($chunks as $chunk) $content .= "(".pdf_escape($chunk).") Tj\nT*\n";
    }
    $content .= "ET";
    $objects = [];
    $objects[] = "<< /Type /Catalog /Pages 2 0 R >>";
    $objects[] = "<< /Type /Pages /Kids [3 0 R] /Count 1 >>";
    $objects[] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>";
    $objects[] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>";
    $objects[] = "<< /Length ".strlen($content)." >>\nstream\n".$content."\nendstream";
    $pdf = "%PDF-1.4\n"; $offsets = [0];
    foreach ($objects as $i=>$obj) { $offsets[] = strlen($pdf); $pdf .= ($i+1)." 0 obj\n".$obj."\nendobj\n"; }
    $xref = strlen($pdf); $pdf .= "xref\n0 ".(count($objects)+1)."\n0000000000 65535 f \n";
    for ($i=1;$i<count($offsets);$i++) $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
    $pdf .= "trailer\n<< /Size ".(count($objects)+1)." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF";
    return $pdf;
}

/* Tables and compatibility column */
$conn->query("CREATE TABLE IF NOT EXISTS users(
 id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(120) NOT NULL,
 email VARCHAR(190) NOT NULL UNIQUE, password_hash VARCHAR(255) NOT NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$conn->query("CREATE TABLE IF NOT EXISTS site_settings(
 id INT AUTO_INCREMENT PRIMARY KEY, setting_key VARCHAR(100) NOT NULL UNIQUE,
 setting_value TEXT NOT NULL,
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$conn->query("INSERT IGNORE INTO site_settings(setting_key,setting_value)
 VALUES('website_name','TruthLens'),('maintenance_mode','0')");
$conn->query("CREATE TABLE IF NOT EXISTS admin_users(
 id INT AUTO_INCREMENT PRIMARY KEY, username VARCHAR(100) NOT NULL UNIQUE,
 password_hash VARCHAR(255) NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$col=$conn->query("SHOW COLUMNS FROM media LIKE 'user_id'");
if($col && $col->num_rows===0) $conn->query("ALTER TABLE media ADD user_id INT NULL");
if(!is_dir(TL_UPLOADS)) mkdir(TL_UPLOADS,0755,true);

$site=get_setting($conn,"website_name","TruthLens");
$maintenance=get_setting($conn,"maintenance_mode","0")==="1";
$action=$_GET["action"]??"";
$page=$_GET["page"]??"";

/* Upload and analyse: media type is detected automatically from MIME type. */
if($_SERVER["REQUEST_METHOD"]==="POST" && $action==="upload"){
    if(!user_ok()) reply(["success"=>false,"message"=>"Please login before uploading."],401);
    if(!valid_csrf()) reply(["success"=>false,"message"=>"Security token expired. Refresh the page."],403);
    if($maintenance && !admin_ok()) reply(["success"=>false,"message"=>"Website is under maintenance."],503);
    if(!isset($_FILES["media"])) reply(["success"=>false,"message"=>"Choose an image or video file."],400);
    $f=$_FILES["media"];
    if($f["error"]!==UPLOAD_ERR_OK) reply(["success"=>false,"message"=>"Upload failed. Check PHP upload limits and try again."],400);
    if($f["size"]<1 || $f["size"]>TL_MAX) reply(["success"=>false,"message"=>"Maximum file size is 500 MB."],400);

    $mime=(new finfo(FILEINFO_MIME_TYPE))->file($f["tmp_name"]);
    $types=[
      "image/jpeg"=>["ext"=>"jpg","kind"=>"image"],
      "image/png"=>["ext"=>"png","kind"=>"image"],
      "image/webp"=>["ext"=>"webp","kind"=>"image"],
      "video/mp4"=>["ext"=>"mp4","kind"=>"video"],
      "video/webm"=>["ext"=>"webm","kind"=>"video"]
    ];
    if(!isset($types[$mime])) reply(["success"=>false,"message"=>"Allowed formats: JPG, PNG, WEBP, MP4 and WEBM."],415);

    $kind=$types[$mime]["kind"];
    $stored=bin2hex(random_bytes(16)).".".$types[$mime]["ext"];
    $abs=TL_UPLOADS.$stored;
    $rel="uploads/".$stored;
    if(!move_uploaded_file($f["tmp_name"],$abs)) reply(["success"=>false,"message"=>"Unable to save uploaded file."],500);

    $script=__DIR__.DIRECTORY_SEPARATOR.($kind==="image"?"image_test.py":"video_test.py");
    $prob=null; $detection="Analysis Failed"; $message="File saved, but AI analysis failed."; $frames=null;

    if(is_file(TL_PYTHON) && is_file($script)){
        $cmd=escapeshellarg(TL_PYTHON)." ".escapeshellarg($script)." ".escapeshellarg($abs)." 2>&1";
        $out=[]; $rc=1; exec($cmd,$out,$rc);
        $data=json_decode(trim(implode("\n",$out)),true);
        if($rc===0 && is_array($data) && !empty($data["success"]) &&
           isset($data["ai_probability"]) && is_numeric($data["ai_probability"])){
            $prob=max(0,min(100,(float)$data["ai_probability"]));
            if($prob>=65){
                $detection="AI-generated ".ucfirst($kind);
                $message="The model estimates that this media may be AI-generated. This is not definitive proof.";
            }elseif($prob<=35){
                $detection="Original ".ucfirst($kind);
                $message="The model estimates that this media is likely authentic. This is not definitive proof.";
            }else{
                $detection="Inconclusive ".ucfirst($kind);
                $message="The model result is uncertain. Additional verification may be needed.";
            }
            $frames=$data["frames_analyzed"]??null;
        }else{
            $message="File saved, but analysis failed. Check Python output, model path and dependencies.";
        }
    }else{
        $message="File saved, but Python executable or detector script was not found.";
    }

    $filename=basename($f["name"]);
    $uid=(int)$_SESSION["tl_user_id"];
    $stmt=$conn->prepare("INSERT INTO media(file_name,file_type,file_path,detection_result,ai_probability,user_id) VALUES(?,?,?,?,?,?)");
    if(!$stmt){ @unlink($abs); reply(["success"=>false,"message"=>"Database insert preparation failed."],500); }
    $stmt->bind_param("ssssdi",$filename,$kind,$rel,$detection,$prob,$uid);
    if(!$stmt->execute()){ $stmt->close(); @unlink($abs); reply(["success"=>false,"message"=>"Could not save analysis record."],500); }
    $id=$stmt->insert_id; $stmt->close();

    $resultScore=null; $scoreLabel="AI Probability"; $color="yellow";
    if($prob!==null){
        if($prob<=35){
            $resultScore=round(100-$prob,2);
            $scoreLabel="Original Confidence";
            $color="green";
        }elseif($prob>=65){
            $resultScore=round($prob,2);
            $scoreLabel="AI Confidence";
            $color="red";
        }else{
            $resultScore=round($prob,2);
            $scoreLabel="AI Probability";
            $color="yellow";
        }
    }

    reply([
      "success"=>true,
      "id"=>$id,
      "file_name"=>$filename,
      "file_type"=>$mime,
      "media_type"=>$kind,
      "file_path"=>$rel,
      "detection_result"=>$detection,
      "title"=>$detection,
      "message"=>$message,
      "ai_probability"=>$prob,
      "authenticity_score"=>$prob===null?null:round(100-$prob,2),
      "result_score"=>$resultScore,
      "score_label"=>$scoreLabel,
      "result_color"=>$color,
      "frames_analyzed"=>$frames
    ]);
}

/* Standard POST actions */
if($_SERVER["REQUEST_METHOD"]==="POST" && $action!=="upload"){
    if(!valid_csrf()){ $_SESSION["tl_flash"]="Security token expired. Please try again."; header("Location: ".basename(__FILE__)); exit; }

    if($action==="register"){
        $name=trim($_POST["name"]??""); $email=strtolower(trim($_POST["email"]??"")); $pw=$_POST["password"]??"";
        if($name==="" || !filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($pw)<8){
            $_SESSION["tl_flash"]="Enter valid details. Password must be at least 8 characters."; header("Location: ?page=register"); exit;
        }
        $hash=password_hash($pw,PASSWORD_DEFAULT);
        $s=$conn->prepare("INSERT INTO users(name,email,password_hash) VALUES(?,?,?)");
        $s->bind_param("sss",$name,$email,$hash);
        if($s->execute()){ $_SESSION["tl_flash"]="Registration successful. Please login."; header("Location: ?page=login"); exit; }
        $_SESSION["tl_flash"]="Email already registered or database error."; header("Location: ?page=register"); exit;
    }

    if($action==="login"){
        $email=strtolower(trim($_POST["email"]??"")); $pw=$_POST["password"]??"";
        $s=$conn->prepare("SELECT id,name,email,password_hash FROM users WHERE email=? LIMIT 1");
        $s->bind_param("s",$email); $s->execute(); $u=$s->get_result()->fetch_assoc(); $s->close();
        if($u && password_verify($pw,$u["password_hash"])){
            session_regenerate_id(true); $_SESSION["tl_user_id"]=(int)$u["id"];
            $_SESSION["tl_user_name"]=$u["name"]; $_SESSION["tl_user_email"]=$u["email"];
            $_SESSION["tl_csrf"]=bin2hex(random_bytes(32)); header("Location: ".basename(__FILE__)); exit;
        }
        $_SESSION["tl_flash"]="Incorrect email or password."; header("Location: ?page=login"); exit;
    }

    if($action==="admin_login"){
        $un=trim($_POST["username"]??""); $pw=$_POST["password"]??"";
        $s=$conn->prepare("SELECT id,username,password_hash FROM admin_users WHERE username=? LIMIT 1");
        $s->bind_param("s",$un); $s->execute(); $a=$s->get_result()->fetch_assoc(); $s->close();
        if($a && password_verify($pw,$a["password_hash"])){
            session_regenerate_id(true); $_SESSION["truthlens_admin"]=true;
            $_SESSION["admin_id"]=(int)$a["id"]; $_SESSION["admin_username"]=$a["username"];
            $_SESSION["tl_csrf"]=bin2hex(random_bytes(32)); header("Location: ?page=admin"); exit;
        }
        $_SESSION["tl_flash"]="Invalid admin login."; header("Location: ?page=admin_login"); exit;
    }

    if($action==="logout"){
        unset($_SESSION["tl_user_id"],$_SESSION["tl_user_name"],$_SESSION["tl_user_email"]);
        session_regenerate_id(true); header("Location: ".basename(__FILE__)); exit;
    }
    if($action==="admin_logout"){
        unset($_SESSION["truthlens_admin"],$_SESSION["admin_id"],$_SESSION["admin_username"]);
        session_regenerate_id(true); header("Location: ?page=admin_login"); exit;
    }

    if($action==="save_settings" && admin_ok()){
        $nm=trim($_POST["website_name"]??"TruthLens"); $mm=isset($_POST["maintenance_mode"])?"1":"0";
        foreach(["website_name"=>$nm,"maintenance_mode"=>$mm] as $k=>$v){
            $s=$conn->prepare("INSERT INTO site_settings(setting_key,setting_value) VALUES(?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
            $s->bind_param("ss",$k,$v); $s->execute(); $s->close();
        }
        $_SESSION["tl_flash"]="Settings saved."; header("Location: ?page=settings"); exit;
    }

    if($action==="delete_media" && admin_ok()){
        $id=(int)($_POST["id"]??0); $s=$conn->prepare("SELECT file_path FROM media WHERE id=?");
        $s->bind_param("i",$id); $s->execute(); $r=$s->get_result()->fetch_assoc(); $s->close();
        if($r){
            $path=realpath(__DIR__."/".$r["file_path"]); $root=realpath(TL_UPLOADS);
            if($path && $root && strpos($path,$root.DIRECTORY_SEPARATOR)===0) @unlink($path);
            $d=$conn->prepare("DELETE FROM media WHERE id=?"); $d->bind_param("i",$id); $d->execute(); $d->close();
        }
        $_SESSION["tl_flash"]="Record deleted."; header("Location: ?page=admin"); exit;
    }
    if($action==="change_admin_password" && admin_ok()){
        $current=$_POST["current_password"]??""; $new=$_POST["new_password"]??""; $confirm=$_POST["confirm_password"]??"";
        $aid=(int)($_SESSION["admin_id"]??0);
        $s=$conn->prepare("SELECT password_hash FROM admin_users WHERE id=? LIMIT 1"); $s->bind_param("i",$aid); $s->execute(); $row=$s->get_result()->fetch_assoc(); $s->close();
        if(!$row || !password_verify($current,$row["password_hash"])) $_SESSION["tl_flash"]="Current password is incorrect.";
        elseif(strlen($new)<10) $_SESSION["tl_flash"]="New password must contain at least 10 characters.";
        elseif($new!==$confirm) $_SESSION["tl_flash"]="New passwords do not match.";
        else { $hash=password_hash($new,PASSWORD_DEFAULT); $u=$conn->prepare("UPDATE admin_users SET password_hash=? WHERE id=?"); $u->bind_param("si",$hash,$aid); $u->execute(); $u->close(); $_SESSION["tl_flash"]="Admin password changed successfully."; }
        header("Location: ?page=change_password"); exit;
    }
}

/* Admin exports and backups */
if(in_array($action,["export_pdf","backup_database","backup_media","health_check"],true)) admin_required();

if($action==="export_pdf"){
    $rows=$conn->query("SELECT id,file_name,file_type,detection_result,ai_probability,upload_date FROM media ORDER BY upload_date DESC");
    $lines=["TruthLens - Media Analysis Report", "Generated: ".date("Y-m-d H:i:s"), "", "ID | Filename | Type | Result | AI % | Upload date", str_repeat("-",90)];
    while($r=$rows->fetch_assoc()) $lines[]=implode(" | ",[ $r["id"],$r["file_name"],$r["file_type"],$r["detection_result"],$r["ai_probability"]===null?"N/A":$r["ai_probability"]."%",$r["upload_date"] ]);
    $pdf=simple_pdf($lines); header("Content-Type: application/pdf"); header("Content-Disposition: attachment; filename=truthlens_report.pdf"); header("Content-Length: ".strlen($pdf)); echo $pdf; exit;
}

if($action==="backup_database"){
    $tables=[]; $tr=$conn->query("SHOW TABLES"); while($t=$tr->fetch_row()) $tables[]=$t[0];
    $dump="-- TruthLens database backup\n-- Generated: ".date("Y-m-d H:i:s")."\nSET FOREIGN_KEY_CHECKS=0;\n";
    foreach($tables as $table){
        $safe="`".$conn->real_escape_string($table)."`";
        $cr=$conn->query("SHOW CREATE TABLE $safe")->fetch_row();
        $dump.="\nDROP TABLE IF EXISTS $safe;\n".$cr[1].";\n";
        $data=$conn->query("SELECT * FROM $safe");
        while($row=$data->fetch_assoc()){
            $cols=array_map(fn($c)=>"`".$conn->real_escape_string($c)."`",array_keys($row));
            $vals=[]; foreach($row as $v) $vals[]=$v===null?"NULL":"'".$conn->real_escape_string((string)$v)."'";
            $dump.="INSERT INTO $safe (".implode(",",$cols).") VALUES (".implode(",",$vals).");\n";
        }
    }
    $dump.="SET FOREIGN_KEY_CHECKS=1;\n";
    header("Content-Type: application/sql; charset=utf-8"); header("Content-Disposition: attachment; filename=truthlens_database_backup.sql"); echo $dump; exit;
}

if($action==="backup_media"){
    if(!class_exists("ZipArchive")) { http_response_code(500); exit("PHP ZIP extension is not enabled. Enable extension=zip in php.ini and restart Apache."); }
    $zipPath=tempnam(sys_get_temp_dir(),"tlbackup_"); $zip=new ZipArchive();
    if($zip->open($zipPath,ZipArchive::OVERWRITE)!==true){ @unlink($zipPath); http_response_code(500); exit("Unable to create ZIP backup."); }
    $zip->addFromString("README.txt","TruthLens media backup generated ".date("Y-m-d H:i:s")."\n");
    $rs=$conn->query("SELECT file_path FROM media"); $root=realpath(TL_UPLOADS);
    while($r=$rs->fetch_assoc()){
        $candidate=realpath(__DIR__."/".$r["file_path"]);
        if($candidate && $root && strpos($candidate,$root.DIRECTORY_SEPARATOR)===0 && is_file($candidate)) $zip->addFile($candidate,"uploads/".basename($candidate));
    }
    $zip->close(); header("Content-Type: application/zip"); header("Content-Disposition: attachment; filename=truthlens_media_backup.zip"); header("Content-Length: ".filesize($zipPath)); readfile($zipPath); @unlink($zipPath); exit;
}

if($action==="health_check"){
    $checks=["Database connection"=>$conn->ping(),"PHP version"=>version_compare(PHP_VERSION,"8.0.0",">="),"MySQLi extension"=>extension_loaded("mysqli"),"ZIP extension"=>class_exists("ZipArchive"),"Python executable"=>is_file(TL_PYTHON),"Image detector"=>is_file(__DIR__."/image_test.py"),"Video detector"=>is_file(__DIR__."/video_test.py"),"ONNX model"=>is_file(__DIR__."/models/image_detector/model.onnx"),"Uploads folder writable"=>is_dir(TL_UPLOADS)&&is_writable(TL_UPLOADS)];
    ?><!doctype html><html><head><meta charset="utf-8"><title>TruthLens Health Check</title><style>body{font:16px Arial;background:#08111f;color:#edf5ff;padding:30px}table{border-collapse:collapse;width:100%;max-width:850px}td,th{padding:12px;border-bottom:1px solid #345}a{color:#43dfd0}</style></head><body><h1>TruthLens System Health Check</h1><table><tr><th>Component</th><th>Status</th></tr><?php foreach($checks as $name=>$ok): ?><tr><td><?=e($name)?></td><td style="color:<?=$ok?'#22c55e':'#ff7777'?>"><?=$ok?'OK':'CHECK REQUIRED'?></td></tr><?php endforeach; ?></table><p><a href="?page=admin">Back to Admin Dashboard</a></p></body></html><?php exit;
}

/* CSV export with basic filters */
if($action==="export_csv" && admin_ok()){
    $search=trim($_GET["search"]??""); $type=$_GET["type"]??""; $res=$_GET["result"]??"";
    $sql="SELECT id,file_name,file_type,detection_result,ai_probability,upload_date FROM media WHERE 1=1";
    $t=""; $p=[];
    if($search!==""){ $sql.=" AND file_name LIKE ?"; $t.="s"; $p[]="%".$search."%"; }
    if(in_array($type,["image","video"],true)){ $sql.=" AND file_type=?"; $t.="s"; $p[]=$type; }
    if($res!==""){ $sql.=" AND detection_result=?"; $t.="s"; $p[]=$res; }
    $sql.=" ORDER BY upload_date DESC"; $s=$conn->prepare($sql);
    if($t!=="") $s->bind_param($t,...$p); $s->execute(); $rows=$s->get_result();
    header("Content-Type: text/csv; charset=utf-8"); header("Content-Disposition: attachment; filename=truthlens_records.csv");
    $fp=fopen("php://output","w"); fputcsv($fp,["ID","Filename","Type","Result","AI probability","Upload date"]);
    while($r=$rows->fetch_assoc()) fputcsv($fp,$r); fclose($fp); $s->close(); exit;
}

$flash=$_SESSION["tl_flash"]??""; unset($_SESSION["tl_flash"]);
$token=csrf();
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?=e($site)?> | AI Media Detection</title>
<style>
:root{--bg:#08111f;--panel:#111f33;--panel2:#182a43;--line:#2a405d;--txt:#edf5ff;--muted:#a9bad0;--cyan:#43dfd0;--blue:#58a8ff;--red:#ff7777}
*{box-sizing:border-box}body{margin:0;background:radial-gradient(circle at 80% 0,#17375a 0,#08111f 48%);color:var(--txt);font:15px Arial,sans-serif;line-height:1.6}
a{color:var(--cyan);text-decoration:none}a:hover{text-decoration:underline}.wrap{width:min(1120px,92%);margin:auto}
header{position:sticky;top:0;background:#08111fee;border-bottom:1px solid var(--line);z-index:5;backdrop-filter:blur(12px)}
.nav{min-height:68px;display:flex;align-items:center;justify-content:space-between;gap:15px}.logo{font-size:23px;font-weight:800;color:white}.logo span{color:var(--cyan)}.navlinks{display:flex;gap:15px;flex-wrap:wrap;align-items:center}.navlinks a{color:var(--muted);font-size:14px}
.hero{text-align:center;padding:68px 0 42px}.tag{color:var(--cyan);font-weight:bold;letter-spacing:2px;font-size:12px}.hero h1{font-size:clamp(34px,6vw,58px);line-height:1.12;margin:12px 0}.hero h1 span{color:var(--cyan)}.hero p{max-width:700px;margin:15px auto;color:var(--muted)}
.panel{background:linear-gradient(145deg,var(--panel),#0e1a2b);border:1px solid var(--line);border-radius:18px;padding:25px;margin:22px 0;box-shadow:0 15px 45px #0003}.panel h2{margin-top:0}.muted{color:var(--muted)}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:15px}.field{margin:13px 0}.field label{display:block;margin-bottom:6px;color:#cbd8e8}.field input,.field select{width:100%;padding:12px;border:1px solid var(--line);border-radius:10px;background:#0a1728;color:white}
button,.btn{border:0;border-radius:10px;padding:11px 17px;background:linear-gradient(90deg,#277fe0,#22bdb5);color:#041321;font-weight:700;cursor:pointer;display:inline-block}.btn.secondary,button.secondary{background:#243a56;color:white;border:1px solid #3a5271}.btn.danger,button.danger{background:#8b303b;color:white}.btn:disabled{opacity:.55;cursor:not-allowed}
.notice{padding:12px 15px;border-radius:10px;background:#163a3d;border:1px solid #277b76;margin:15px 0}.error{background:#421f2a;border-color:#9a4454}
.preview{max-width:100%;max-height:360px;border-radius:12px;margin-top:14px;display:block}.progress{height:12px;background:#263a53;border-radius:20px;overflow:hidden;margin:10px 0}.progress>div{height:100%;width:0;background:linear-gradient(90deg,var(--blue),var(--cyan));transition:width .2s}
.spinner{width:22px;height:22px;border:3px solid #45617d;border-top-color:var(--cyan);border-radius:50%;animation:spin .8s linear infinite;display:inline-block;vertical-align:middle;margin-right:8px}@keyframes spin{to{transform:rotate(360deg)}}
.hidden{display:none!important}.result{border:1px solid var(--line);border-radius:14px;padding:18px;margin-top:20px;background:#0b192b}
.score-card{padding:22px;margin-top:20px;border-radius:15px;background:#102238;border:1px solid var(--line);text-align:center}
.score{font-size:48px;font-weight:800;margin:10px 0}
.score-progress{width:100%;height:16px;background:#263a53;border-radius:20px;overflow:hidden}
#scoreBar{width:0%;height:100%;border-radius:20px;transition:width .6s ease}
.score-green{color:#22c55e}.score-red{color:#ef4444}.score-yellow{color:#eab308}
table{width:100%;border-collapse:collapse;min-width:650px}th,td{text-align:left;padding:11px;border-bottom:1px solid var(--line);font-size:13px}th{color:var(--cyan)}.tablewrap{overflow:auto}.stat{padding:17px;background:var(--panel2);border:1px solid var(--line);border-radius:13px}.stat strong{display:block;font-size:27px}.small{font-size:12px;color:var(--muted)}footer{text-align:center;color:var(--muted);padding:35px 0}
@media(max-width:650px){.nav{padding:12px 0;align-items:flex-start;flex-direction:column}.hero{padding-top:42px}.panel{padding:17px}}
/* Original standalone admin.php visual theme */
body.admin-mode{background:#101426;color:#f4f6ff;font-family:Arial,sans-serif}
body.admin-mode header{display:none}
body.admin-mode main.wrap{width:min(1400px,94%);max-width:1400px;margin:0 auto}
.admin-shell{padding:28px 0 55px}
.admin-topbar{display:flex;justify-content:space-between;align-items:center;gap:18px;flex-wrap:wrap;margin-bottom:28px}
.admin-heading h1{margin:0;color:#62d9ff;font-size:30px}
.admin-heading p{margin:5px 0 0;color:#aeb8d0}
.admin-nav{display:flex;gap:10px;flex-wrap:wrap}
.admin-nav a,.admin-btn{display:inline-block;padding:10px 15px;border-radius:8px;background:#6547d9;color:#fff;text-decoration:none;font-weight:700;border:0;cursor:pointer}
.admin-nav a:hover,.admin-btn:hover{background:#765ce8;text-decoration:none}
.admin-stats{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:18px;margin:22px 0}
.admin-stat{background:#1c2340;border:1px solid #303a60;border-radius:12px;padding:22px;box-shadow:0 8px 24px #0002;transition:.2s}
.admin-stat:hover{transform:translateY(-3px);border-color:#6547d9}
.admin-stat h3{margin:0 0 10px;color:#b9c4e0;font-size:15px;font-weight:600}
.admin-stat strong{font-size:32px;color:#62d9ff}
.admin-section{background:#1c2340;border:1px solid #303a60;border-radius:12px;padding:22px;margin:22px 0;box-shadow:0 8px 24px #0002}
.admin-section h2{margin:0 0 18px;color:#62d9ff;font-size:21px}
.admin-filters{display:grid;grid-template-columns:repeat(5,minmax(130px,1fr));gap:12px;align-items:end;margin:15px 0 20px}
.admin-filters label{display:block;color:#cbd3e8;font-size:13px;margin-bottom:6px}
.admin-filters input,.admin-filters select{width:100%;padding:10px;border:1px solid #414c70;border-radius:7px;background:#101426;color:#fff}
.admin-table-wrap{overflow-x:auto}
.admin-table{width:100%;min-width:1080px;border-collapse:collapse}
.admin-table th{background:#6547d9;color:#fff;padding:13px 11px;text-align:left;font-size:13px}
.admin-table td{padding:12px 11px;border-bottom:1px solid #343d5e;color:#e8ecfa;font-size:13px;vertical-align:middle}
.admin-table tr:hover td{background:#252d4d}
.admin-preview{width:100px;height:85px;max-height:85px;object-fit:cover;border-radius:6px;display:block;background:#000}
.admin-actions{display:flex;gap:7px;align-items:center;flex-wrap:wrap;min-width:245px}
.admin-actions form{margin:0}
.admin-actions a,.admin-actions button{padding:8px 10px;font-size:12px;white-space:nowrap}
.admin-actions .danger{background:#b8324a;color:white}
.admin-pagination{display:flex;gap:7px;flex-wrap:wrap;margin-top:18px}
.admin-pagination a{padding:8px 12px;background:#30395d;border-radius:7px;color:#fff}
.admin-pagination a.active{background:#6547d9}
.admin-tools{display:flex;gap:9px;flex-wrap:wrap;margin:15px 0}
.admin-tools a{font-size:12px}
.admin-empty{text-align:center;padding:25px;color:#aeb8d0}
@media(max-width:850px){.admin-stats{grid-template-columns:repeat(2,minmax(0,1fr))}.admin-filters{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:520px){.admin-stats{grid-template-columns:1fr}.admin-filters{grid-template-columns:1fr}.admin-heading h1{font-size:24px}.admin-section{padding:14px}}
</style>
</head>
<body class="<?=($page === "admin" && admin_ok()) ? "admin-mode" : ""?>">
<header><div class="wrap nav">
<a class="logo" href="<?=e(basename(__FILE__))?>">Truth<span>Lens.</span></a>
<nav class="navlinks">
<a href="<?=e(basename(__FILE__))?>">Home</a>
<?php if(user_ok()): ?>
<a href="?page=history">My History</a><a href="?page=profile">Profile</a><a href="?action=logout">Logout</a>
<?php else: ?><a href="?page=login">Login</a><a href="?page=register">Register</a><?php endif; ?>
<?php if(admin_ok()): ?><a href="?page=admin">Admin</a><a href="?page=settings">Settings</a><a href="?page=change_password">Change Password</a><a href="?action=admin_logout">Admin Logout</a>
<?php else: ?><a href="?page=admin_login">Admin</a><?php endif; ?>
</nav></div></header>
<main class="wrap">
<?php if($flash!==""): ?><div class="notice"><?=e($flash)?></div><?php endif; ?>

<?php if($page==="register"): ?>
<section class="panel" style="max-width:520px;margin:55px auto"><h2>Create Account</h2>
<form method="post" action="?action=register"><input type="hidden" name="csrf_token" value="<?=e($token)?>">
<div class="field"><label>Name</label><input name="name" required maxlength="120"></div>
<div class="field"><label>Email</label><input type="email" name="email" required></div>
<div class="field"><label>Password (minimum 8 characters)</label><input type="password" name="password" minlength="8" required></div>
<button>Create Account</button></form><p>Already registered? <a href="?page=login">Login</a></p></section>

<?php elseif($page==="login"): ?>
<section class="panel" style="max-width:520px;margin:55px auto"><h2>User Login</h2>
<form method="post" action="?action=login"><input type="hidden" name="csrf_token" value="<?=e($token)?>">
<div class="field"><label>Email</label><input type="email" name="email" required></div>
<div class="field"><label>Password</label><input type="password" name="password" required></div>
<button>Login</button></form><p>New user? <a href="?page=register">Create account</a></p></section>

<?php elseif($page==="admin_login"): ?>
<section class="panel" style="max-width:520px;margin:55px auto"><h2>Admin Login</h2>
<form method="post" action="?action=admin_login"><input type="hidden" name="csrf_token" value="<?=e($token)?>">
<div class="field"><label>Username</label><input name="username" required></div>
<div class="field"><label>Password</label><input type="password" name="password" required></div>
<button>Admin Login</button></form></section>

<?php elseif($page==="history"): ?>
<section class="panel"><h2>My Upload History</h2>
<?php if(!user_ok()): ?><p>Please <a href="?page=login">login</a> to view your history.</p>
<?php else:
$uid=(int)$_SESSION["tl_user_id"];
$s=$conn->prepare("SELECT * FROM media WHERE user_id=? ORDER BY upload_date DESC LIMIT 200");
$s->bind_param("i",$uid);$s->execute();$rows=$s->get_result(); ?>
<div class="tablewrap"><table><tr><th>Media</th><th>File</th><th>Result</th><th>AI %</th><th>Date</th><th>Open</th></tr>
<?php while($r=$rows->fetch_assoc()): ?><tr>
<td><?=e(ucfirst($r["file_type"]))?></td><td><?=e($r["file_name"])?></td><td><?=e($r["detection_result"])?></td>
<td><?= $r["ai_probability"]===null?"N/A":e($r["ai_probability"])."%" ?></td><td><?=e($r["upload_date"])?></td>
<td><a href="<?=e($r["file_path"])?>" target="_blank" rel="noopener">View media</a></td></tr><?php endwhile; ?>
</table></div><?php $s->close(); endif; ?>
<p><a class="btn secondary" href="<?=e(basename(__FILE__))?>">Back to Home</a></p></section>

<?php elseif($page==="profile"): ?>
<section class="panel"><h2>My Profile</h2><?php if(user_ok()): ?>
<p>Name: <?=e($_SESSION["tl_user_name"]??"")?></p><p>Email: <?=e($_SESSION["tl_user_email"]??"")?></p>
<?php else: ?><p>Please <a href="?page=login">login</a>.</p><?php endif; ?>
<a class="btn secondary" href="<?=e(basename(__FILE__))?>">Back to Home</a></section>

<?php elseif($page==="settings" && admin_ok()): ?>
<section class="panel"><h2>Website Settings</h2>
<form method="post" action="?action=save_settings"><input type="hidden" name="csrf_token" value="<?=e($token)?>">
<div class="field"><label>Website name</label><input name="website_name" value="<?=e($site)?>" required></div>
<label><input type="checkbox" name="maintenance_mode" value="1" <?=$maintenance?"checked":""?>> Enable maintenance mode</label><p><button>Save Settings</button></p></form>
<a class="btn secondary" href="?page=admin">Back to Admin</a></section>

<?php elseif($page==="change_password" && admin_ok()): ?>
<section class="panel" style="max-width:560px;margin:45px auto"><h2>Change Admin Password</h2><form method="post" action="?action=change_admin_password"><input type="hidden" name="csrf_token" value="<?=e($token)?>"><div class="field"><label>Current password</label><input type="password" name="current_password" required></div><div class="field"><label>New password (minimum 10 characters)</label><input type="password" name="new_password" minlength="10" required></div><div class="field"><label>Confirm new password</label><input type="password" name="confirm_password" minlength="10" required></div><button>Update Password</button></form><p><a class="btn secondary" href="?page=admin">Back to Admin</a></p></section>


<style>
/* Admin preview sizing and action layout follow the original admin.php table. */
.admin-preview{width:100px;max-height:85px;object-fit:cover;border-radius:6px;display:block;background:#000}
.admin-action-row{display:flex;flex-wrap:wrap;align-items:center;gap:7px;min-width:245px}
.admin-action-row .btn,.admin-action-row button{padding:8px 11px;font-size:12px;white-space:nowrap}
.admin-action-row form{margin:0}
.admin-table{min-width:1100px}
.admin-table th,.admin-table td{vertical-align:middle}
.admin-file-name{max-width:220px;overflow-wrap:anywhere}
</style>

<?php elseif($page==="admin" && admin_ok()): ?>
<?php
$countQuery = $conn->query("     SELECT         COUNT(*) AS total,         SUM(file_type='image') AS images,         SUM(file_type='video') AS videos,         SUM(detection_result LIKE 'AI-generated%' OR detection_result LIKE 'AI %') AS ai,         SUM(detection_result LIKE 'Original%') AS authentic,         SUM(detection_result LIKE 'Inconclusive%') AS inconclusive     FROM media ");  if ($countQuery === false) {     error_log("TruthLens Admin Count Query Error: " . $conn->error);     die("Admin Dashboard Database Error: " . e($conn->error)); }  $counts = $countQuery->fetch_assoc();
$search=trim($_GET["search"]??"");$type=$_GET["type"]??"";$res=$_GET["result"]??"";
$dateFrom=trim($_GET["date_from"]??"");$dateTo=trim($_GET["date_to"]??"");
$per=10;$p=max(1,(int)($_GET["p"]??1));$where=" WHERE 1=1";$bt="";$bp=[];
if($search!==""){$where.=" AND file_name LIKE ?";$bt.="s";$bp[]="%".$search."%";}
if(in_array($type,["image","video"],true)){$where.=" AND file_type=?";$bt.="s";$bp[]=$type;}
if($res!==""){$where.=" AND detection_result=?";$bt.="s";$bp[]=$res;}
if($dateFrom!=="" && preg_match('/^\d{4}-\d{2}-\d{2}$/',$dateFrom)){$where.=" AND DATE(upload_date)>=?";$bt.="s";$bp[]=$dateFrom;}
if($dateTo!=="" && preg_match('/^\d{4}-\d{2}-\d{2}$/',$dateTo)){$where.=" AND DATE(upload_date)<=?";$bt.="s";$bp[]=$dateTo;}
$c=$conn->prepare("SELECT COUNT(*) n FROM media".$where);if($bt!=="")$c->bind_param($bt,...$bp);$c->execute();$total=(int)$c->get_result()->fetch_assoc()["n"];$c->close();
$pages=max(1,(int)ceil($total/$per));$p=min($p,$pages);$offset=($p-1)*$per;
$q=$conn->prepare("SELECT * FROM media".$where." ORDER BY upload_date DESC LIMIT ? OFFSET ?");
$bt2=$bt."ii";$bp2=$bp;$bp2[]=$per;$bp2[]=$offset;$q->bind_param($bt2,...$bp2);$q->execute();$records=$q->get_result();
$chartRows=$conn->query("SELECT DATE_FORMAT(upload_date,'%Y-%m-%d') day, COUNT(*) uploads, SUM(detection_result LIKE 'AI-generated%' OR detection_result LIKE 'AI %') ai_count, SUM(detection_result LIKE 'Original%') original_count, SUM(detection_result LIKE 'Inconclusive%') uncertain_count FROM media WHERE upload_date >= DATE_SUB(CURDATE(),INTERVAL 6 DAY) GROUP BY DATE(upload_date) ORDER BY DATE(upload_date)");
$chartLabels=[];$chartUploads=[];$chartAI=[];$chartOriginal=[];$chartUncertain=[];
while($cr=$chartRows->fetch_assoc()){$chartLabels[]=$cr['day'];$chartUploads[]=(int)$cr['uploads'];$chartAI[]=(int)$cr['ai_count'];$chartOriginal[]=(int)$cr['original_count'];$chartUncertain[]=(int)$cr['uncertain_count'];}
?>
<div class="admin-shell">
 <div class="admin-topbar">
  <div class="admin-heading"><h1>TruthLens Admin Dashboard</h1><p>Website Analytics and Media Management</p></div>
  <nav class="admin-nav"><a href="<?=e(basename(__FILE__))?>">Home Page</a><a href="?page=history">Upload History</a><a href="?action=admin_logout">Logout</a></nav>
 </div>
 <div class="admin-stats">
  <div class="admin-stat"><h3>Total Uploads</h3><strong><?=e($counts["total"]??0)?></strong></div>
  <div class="admin-stat"><h3>Total Images</h3><strong><?=e($counts["images"]??0)?></strong></div>
  <div class="admin-stat"><h3>Total Videos</h3><strong><?=e($counts["videos"]??0)?></strong></div>
  <div class="admin-stat"><h3>AI Generated</h3><strong><?=e($counts["ai"]??0)?></strong></div>
  <div class="admin-stat"><h3>Likely Authentic</h3><strong><?=e($counts["authentic"]??0)?></strong></div>
  <div class="admin-stat"><h3>Inconclusive</h3><strong><?=e($counts["inconclusive"]??0)?></strong></div>
 </div>
 <section class="admin-section"><h2>Detection Analytics</h2><canvas id="truthLensAnalytics" height="105"></canvas></section>
 <section class="admin-section">
  <h2>Media Management &amp; Preview</h2>
  <div class="admin-tools">
   <a class="admin-btn" href="?action=export_csv&amp;search=<?=urlencode($search)?>&amp;type=<?=urlencode($type)?>&amp;result=<?=urlencode($res)?>">Export CSV</a>
   <a class="admin-btn" href="?action=export_pdf">Export PDF</a>
   <a class="admin-btn" href="?action=backup_database">Database Backup</a>
   <a class="admin-btn" href="?action=backup_media">Media Backup ZIP</a>
   <a class="admin-btn" href="?action=health_check">System Health Check</a>
   <a class="admin-btn" href="?page=settings">Website Settings</a>
   <a class="admin-btn" href="?page=change_password">Change Password</a>
  </div>
  <form method="get" class="admin-filters">
   <input type="hidden" name="page" value="admin">
   <div><label>Search filename</label><input name="search" value="<?=e($search)?>" placeholder="Search file name"></div>
   <div><label>Media Type</label><select name="type"><option value="">All Media</option><option value="image" <?=$type==="image"?"selected":""?>>Image</option><option value="video" <?=$type==="video"?"selected":""?>>Video</option></select></div>
   <div><label>Detection Result</label><select name="result"><option value="">All Results</option><?php foreach(["AI-generated Image","Original Image","Inconclusive Image","AI-generated Video","Original Video","Inconclusive Video","AI Image","AI Video","Inconclusive","Analysis Failed"] as $v): ?><option value="<?=e($v)?>" <?=$res===$v?"selected":""?>><?=e($v)?></option><?php endforeach; ?></select></div>
   <div><label>From Date</label><input type="date" name="date_from" value="<?=e($dateFrom)?>"></div>
   <div><label>To Date</label><input type="date" name="date_to" value="<?=e($dateTo)?>"></div>
   <div><button class="admin-btn" type="submit">Apply Filters</button> <a class="admin-btn" href="?page=admin">Reset</a></div>
  </form>
  <div class="admin-table-wrap"><table class="admin-table">
   <thead><tr><th>ID</th><th>Preview</th><th>File Name</th><th>File Type</th><th>Detection Result</th><th>Upload Date</th><th>Actions</th></tr></thead><tbody>
   <?php if($records->num_rows>0): while($r=$records->fetch_assoc()): ?>
   <?php $mediaUrl=(string)$r["file_path"];$mediaType=strtolower((string)$r["file_type"]);$mediaExt=strtolower(pathinfo(parse_url($mediaUrl,PHP_URL_PATH) ?: $mediaUrl,PATHINFO_EXTENSION));$isImage=($mediaType==="image" || strpos($mediaType,"image/")===0 || in_array($mediaExt,["jpg","jpeg","png","webp","gif","bmp"],true));$isVideo=($mediaType==="video" || strpos($mediaType,"video/")===0 || in_array($mediaExt,["mp4","webm","mov","avi","mkv"],true)); ?>
   <tr><td><?=e($r["id"])?></td><td><?php if($isImage): ?><a href="<?=e($mediaUrl)?>" target="_blank" rel="noopener"><img src="<?=e($mediaUrl)?>" class="admin-preview" alt="Uploaded image" loading="lazy"></a><?php elseif($isVideo): ?><video class="admin-preview" controls preload="metadata"><source src="<?=e($mediaUrl)?>"></video><?php else: ?><span>Preview unavailable</span><?php endif; ?></td>
   <td><?=e($r["file_name"])?></td><td><?=e(ucfirst($r["file_type"]))?></td><td><?=e($r["detection_result"])?></td><td><?=e($r["upload_date"])?></td>
   <td><div class="admin-actions"><a class="admin-btn" href="<?=e($mediaUrl)?>" target="_blank" rel="noopener">View Media</a><a class="admin-btn" href="?page=admin_result&amp;id=<?=e($r["id"])?>">View Result</a><form method="post" action="?action=delete_media" onsubmit="return confirm('Are you sure you want to delete this media?');"><input type="hidden" name="csrf_token" value="<?=e($token)?>"><input type="hidden" name="id" value="<?=e($r["id"])?>"><button class="admin-btn danger" type="submit">Delete</button></form></div></td></tr>
   <?php endwhile; else: ?><tr><td colspan="7" class="admin-empty">No media records found.</td></tr><?php endif; ?>
   </tbody></table></div>
  <p>Showing page <?=e($p)?> of <?=e($pages)?> — <?=e($total)?> records</p>
  <div class="admin-pagination"><?php for($i=1;$i<=$pages;$i++): ?><a class="<?=$i===$p?'active':''?>" href="?page=admin&amp;p=<?=$i?>&amp;search=<?=urlencode($search)?>&amp;type=<?=urlencode($type)?>&amp;result=<?=urlencode($res)?>&amp;date_from=<?=urlencode($dateFrom)?>&amp;date_to=<?=urlencode($dateTo)?>"><?=$i?></a><?php endfor; ?></div>
 </section>
</div>
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
(function(){const el=document.getElementById('truthLensAnalytics');if(!el||typeof Chart==='undefined')return;
new Chart(el,{type:'bar',data:{labels:<?=json_encode($chartLabels)?>,datasets:[
{label:'Total Uploads',data:<?=json_encode($chartUploads)?>,backgroundColor:'#6547d9'},
{label:'AI Generated',data:<?=json_encode($chartAI)?>,backgroundColor:'#e05b78'},
{label:'Likely Authentic',data:<?=json_encode($chartOriginal)?>,backgroundColor:'#36b78a'},
{label:'Inconclusive',data:<?=json_encode($chartUncertain)?>,backgroundColor:'#e0ad4d'}]},options:{responsive:true,plugins:{legend:{labels:{color:'#f4f6ff'}}},scales:{x:{ticks:{color:'#cbd3e8'},grid:{color:'#303a60'}},y:{beginAtZero:true,ticks:{precision:0,color:'#cbd3e8'},grid:{color:'#303a60'}}}}});})();
</script>
<?php $q->close(); ?>

<?php elseif($page==="admin_result" && admin_ok()): ?>
<?php
$rid=max(0,(int)($_GET["id"]??0));
$rs=$conn->prepare("SELECT * FROM media WHERE id=? LIMIT 1");
$rs->bind_param("i",$rid);$rs->execute();$detail=$rs->get_result()->fetch_assoc();$rs->close();
?>
<section class="panel">
<h2>Media Analysis Result</h2>
<?php if(!$detail): ?><p class="muted">Record not found.</p><?php else: ?>
<p><strong>File:</strong> <?=e($detail["file_name"])?></p>
<p><strong>Media type:</strong> <?=e($detail["file_type"])?></p>
<p><strong>Detection result:</strong> <?=e($detail["detection_result"])?></p>
<p><strong>AI probability:</strong> <?=$detail["ai_probability"]===null?"N/A":e($detail["ai_probability"])."%"?></p>
<p><strong>Upload date:</strong> <?=e($detail["upload_date"])?></p>
<?php $detailType=strtolower((string)$detail["file_type"]);$detailUrl=(string)$detail["file_path"];if($detailType==="image"): ?><img src="<?=e($detailUrl)?>" class="preview" alt="Uploaded media"><?php elseif($detailType==="video"): ?><video class="preview" controls preload="metadata"><source src="<?=e($detailUrl)?>"></video><?php endif; ?>
<?php endif; ?>
<p><a class="btn secondary" href="?page=admin">Back to Admin Dashboard</a></p>
</section>

<?php else: ?>
<section class="hero"><div class="tag">AI MEDIA ANALYSIS</div><h1>Discover the truth behind<br><span>every image & video.</span></h1>
<p>Upload an image or video and let the AI model estimate whether it may be AI-generated or likely authentic.</p>
<?php if(!user_ok()): ?><a class="btn" href="?page=register">Get Started</a> <a class="btn secondary" href="?page=login">Login</a><?php else: ?><a class="btn" href="#upload">Start Analysis</a><?php endif; ?></section>
<?php if($maintenance && !admin_ok()): ?><div class="notice error">TruthLens is temporarily under maintenance. Please visit again later.</div>
<?php elseif(user_ok()): ?>
<section class="panel" id="upload"><h2>Upload Image or Video</h2><p class="muted">Supported: JPG, PNG, WEBP, MP4, WEBM. Maximum size: 500 MB. Media type is detected automatically.</p>
<form id="uploadForm" enctype="multipart/form-data">
<input type="hidden" name="csrf_token" value="<?=e($token)?>">
<div class="field"><label>Select image or video</label><input type="file" id="mediaFile" name="media" accept="image/jpeg,image/png,image/webp,video/mp4,video/webm" required></div>
<div id="fileName" class="muted"></div><div id="previewArea"></div>
<button type="submit" id="analyzeBtn">Upload & Analyze</button>
</form>
<div id="uploadStatus" class="result hidden"><div id="statusLine">Uploading...</div><div class="progress"><div id="uploadProgress"></div></div><div id="progressText" class="small">0%</div><div id="processingLine" class="hidden"><span class="spinner"></span>AI model is processing your media. Please wait...</div></div>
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
<p class="small">AI detection is an estimate and cannot guarantee whether media is authentic or AI-generated.</p>
<a class="btn secondary" href="<?=e(basename(__FILE__))?>">Back to Home</a>
<a class="btn secondary" href="?page=history">View History</a>
<button type="button" class="secondary" id="newUploadBtn">Upload Another Media</button>
</div></section>
<?php else: ?><section class="panel"><h2>Login required</h2><p>Create an account or login to upload and analyze media.</p><a class="btn" href="?page=login">Login</a> <a class="btn secondary" href="?page=register">Register</a></section><?php endif; ?>
<section class="grid"><div class="panel"><h2>Image Detection</h2><p class="muted">Analyzes supported image files using the configured ONNX model.</p></div><div class="panel"><h2>Video Detection</h2><p class="muted">Samples selected frames from a video and estimates the result using the image detector.</p></div><div class="panel"><h2>Upload History</h2><p class="muted">Signed-in users can view their previous uploads and analysis results.</p></div></section>
<?php endif; ?>
</main>
<footer>TruthLens · AI media analysis is an estimate and should not be treated as definitive proof.</footer>
<script>
(function(){
 const form=document.getElementById('uploadForm');
 if(!form) return;
 const file=document.getElementById('mediaFile');
 const fileName=document.getElementById('fileName');
 const preview=document.getElementById('previewArea');
 const status=document.getElementById('uploadStatus');
 const bar=document.getElementById('uploadProgress');
 const progressText=document.getElementById('progressText');
 const statusLine=document.getElementById('statusLine');
 const processing=document.getElementById('processingLine');
 const button=document.getElementById('analyzeBtn');
 const error=document.getElementById('errorMessage');
 const result=document.getElementById('resultBox');
 let previewUrl=null;

 file.addEventListener('change',function(){
   preview.innerHTML='';
   fileName.textContent='';
   result.classList.add('hidden');
   error.classList.add('hidden');
   if(previewUrl){URL.revokeObjectURL(previewUrl);previewUrl=null;}
   const f=file.files[0];
   if(!f)return;
   if(f.size>500*1024*1024){
     file.value='';
     error.textContent='Maximum file size is 500 MB.';
     error.classList.remove('hidden');
     return;
   }
   const isImage=f.type.startsWith('image/');
   const isVideo=f.type.startsWith('video/');
   if(!isImage&&!isVideo){
     file.value='';
     error.textContent='Unsupported file type.';
     error.classList.remove('hidden');
     return;
   }
   fileName.textContent=f.name+' ('+(f.size/1024/1024).toFixed(2)+' MB)';
   previewUrl=URL.createObjectURL(f);
   const el=document.createElement(isImage?'img':'video');
   el.src=previewUrl;
   el.className='preview';
   if(isVideo){el.controls=true;el.preload='metadata';}
   preview.appendChild(el);
 });

 form.addEventListener('submit',function(ev){
   ev.preventDefault();
   error.classList.add('hidden');
   result.classList.add('hidden');
   const f=file.files[0];
   if(!f){
     error.textContent='Choose an image or video file first.';
     error.classList.remove('hidden');
     return;
   }
   const data=new FormData(form);
   const xhr=new XMLHttpRequest();
   button.disabled=true;
   status.classList.remove('hidden');
   processing.classList.add('hidden');
   statusLine.textContent='Uploading media...';
   bar.style.width='0%';
   progressText.textContent='0%';
   xhr.open('POST','<?=e(basename(__FILE__))?>?action=upload',true);
   xhr.upload.addEventListener('progress',function(ev){
     if(ev.lengthComputable){
       const pct=Math.round(ev.loaded/ev.total*100);
       bar.style.width=pct+'%';
       progressText.textContent=pct+'%';
       if(pct>=100){
         statusLine.textContent='Upload complete. AI analysis is running...';
         processing.classList.remove('hidden');
       }
     }
   });
   xhr.addEventListener('load',function(){
     button.disabled=false;
     status.classList.add('hidden');
     processing.classList.add('hidden');
     let response;
     try{response=JSON.parse(xhr.responseText);}
     catch(e){
       error.textContent='Server returned an invalid response. Check PHP error logs.';
       error.classList.remove('hidden');
       return;
     }
     if(!response.success){
       error.textContent=response.message||'Analysis failed.';
       error.classList.remove('hidden');
       return;
     }

     document.getElementById('resultTitle').textContent=response.title||response.detection_result;
     document.getElementById('aiProbability').textContent=response.ai_probability===null?'Unavailable':response.ai_probability+'%';
     document.getElementById('authenticityScore').textContent=response.authenticity_score===null?'Unavailable':response.authenticity_score+'%';
     document.getElementById('resultScore').textContent=response.result_score===null?'Unavailable':response.result_score+'%';
     document.getElementById('scoreLabel').textContent=response.score_label||'Detection Confidence';

     const card=document.getElementById('scoreCard');
     const scoreText=document.getElementById('resultScore');
     const scoreBar=document.getElementById('scoreBar');
     const color=response.result_color||'yellow';
     card.classList.remove('score-green','score-red','score-yellow');
     scoreText.classList.remove('score-green','score-red','score-yellow');
     card.classList.add('score-'+color);
     scoreText.classList.add('score-'+color);

     const colors={green:'#22c55e',red:'#ef4444',yellow:'#eab308'};
     const score=Number(response.result_score||0);
     scoreBar.style.width=Math.max(0,Math.min(100,score))+'%';
     scoreBar.style.background=colors[color]||colors.yellow;

     document.getElementById('resultStatus').textContent=response.detection_result||'Analysis complete';
     document.getElementById('resultMessage').textContent=response.message||'';

     const box=document.getElementById('resultPreview');
     box.innerHTML='';
     const media=document.createElement(response.media_type==='image'?'img':'video');
     media.src=response.file_path;
     media.className='preview';
     if(response.media_type==='video'){media.controls=true;media.preload='metadata';}
     box.appendChild(media);

     result.classList.remove('hidden');
     result.scrollIntoView({behavior:'smooth'});
   });
   xhr.addEventListener('error',function(){
     button.disabled=false;
     status.classList.add('hidden');
     error.textContent='Network error. Check your connection and try again.';
     error.classList.remove('hidden');
   });
   xhr.send(data);
 });

 document.getElementById('newUploadBtn').addEventListener('click',function(){
   form.reset();
   preview.innerHTML='';
   fileName.textContent='';
   result.classList.add('hidden');
   error.classList.add('hidden');
   if(previewUrl){URL.revokeObjectURL(previewUrl);previewUrl=null;}
   document.getElementById('upload').scrollIntoView({behavior:'smooth'});
 });
})();
</script>
</body>
</html>
