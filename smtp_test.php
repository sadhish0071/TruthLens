<?php
header("Content-Type: text/plain; charset=UTF-8");

$host = "smtp-relay.brevo.com";
$port = 587;

$user = getenv("BREVO_SMTP_USER");
$pass = getenv("BREVO_SMTP_PASS");

if (!$user || !$pass) {
    exit("ERROR: Brevo SMTP environment variables missing.");
}

if (!function_exists("curl_init")) {
    exit("ERROR: PHP cURL extension is not enabled.");
}

echo "SMTP credentials found.\n";
echo "Host: " . $host . "\n";
echo "Port: " . $port . "\n";
echo "Next: SMTP email connection test required.\n";
