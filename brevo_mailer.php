<?php
/**
 * TruthLens - Brevo Email Helper
 * Uses Brevo Transactional Email API.
 */

function truthlens_send_email($to, $subject, $message)
{
    $apiKey = getenv("BREVO_API_KEY");
    $senderEmail = getenv("BREVO_SENDER_EMAIL");

    if (!$apiKey || !$senderEmail) {
        error_log("TruthLens: Brevo environment configuration missing.");
        return false;
    }

    if (!filter_var($to, FILTER_VALIDATE_EMAIL) ||
        !filter_var($senderEmail, FILTER_VALIDATE_EMAIL)) {
        error_log("TruthLens: Invalid email address.");
        return false;
    }

    if (!function_exists("curl_init")) {
        error_log("TruthLens: PHP cURL extension unavailable.");
        return false;
    }

    $data = [
        "sender" => [
            "name" => "TruthLens",
            "email" => $senderEmail
        ],
        "to" => [
            ["email" => $to]
        ],
        "subject" => $subject,
        "textContent" => $message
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
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    if ($response === false) {
        error_log("TruthLens Brevo connection error: " . curl_error($ch));
        curl_close($ch);
        return false;
    }

    curl_close($ch);

    if ($httpCode >= 200 && $httpCode < 300) {
        return true;
    }

    error_log("TruthLens Brevo API error HTTP " . $httpCode);
    return false;
}
