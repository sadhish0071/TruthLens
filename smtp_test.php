<?php
header("Content-Type: text/plain; charset=UTF-8");

$apiKey = getenv("BREVO_API_KEY");
$from = getenv("BREVO_SENDER_EMAIL");
$to = getenv("SMTP_TEST_RECIPIENT");

if (!$apiKey || !$from || !$to) {
    exit("ERROR: Required environment variables are missing.");
}

if (!function_exists("curl_init")) {
    exit("ERROR: PHP cURL is not enabled.");
}

$data = [
    "sender" => [
        "name" => "TruthLens",
        "email" => $from
    ],
    "to" => [
        ["email" => $to]
    ],
    "subject" => "TruthLens Email Test",
    "textContent" => "Success! TruthLens Brevo API email connection is working."
];

$ch = curl_init("https://api.brevo.com/v3/smtp/email");

curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => [
        "accept: application/json",
        "api-key: " . $apiKey,
        "content-type: application/json"
    ],
    CURLOPT_POSTFIELDS => json_encode($data),
    CURLOPT_TIMEOUT => 30
]);

$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$error = curl_error($ch);

curl_close($ch);

if ($response === false) {
    exit("ERROR: " . $error);
}

if ($httpCode >= 200 && $httpCode < 300) {
    echo "SUCCESS: Email accepted by Brevo API.";
} else {
    echo "ERROR: HTTP " . $httpCode . "\n";
    echo $response;
}
