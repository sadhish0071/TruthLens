<?php
header("Content-Type: text/plain; charset=UTF-8");

$host = "smtp-relay.brevo.com";
$port = 587;

$user = getenv("BREVO_SMTP_USER");
$pass = getenv("BREVO_SMTP_PASS");
$from = getenv("BREVO_SENDER_EMAIL");
$to = getenv("SMTP_TEST_RECIPIENT");

if (!$user || !$pass || !$from || !$to) {
    exit("ERROR: Required environment variables are missing.");
}

function smtpRead($socket) {
    $response = "";
    do {
        $line = fgets($socket, 515);
        if ($line === false) {
            throw new Exception("SMTP server connection lost.");
        }
        $response .= $line;
    } while (isset($line[3]) && $line[3] === "-");

    return $response;
}

function smtpCommand($socket, $command, $expected) {
    fwrite($socket, $command . "\r\n");
    $response = smtpRead($socket);

    if (substr($response, 0, 3) != $expected) {
        throw new Exception("SMTP error: " . trim($response));
    }
    return $response;
}

$socket = false;

try {
    $socket = stream_socket_client(
        "tcp://" . $host . ":" . $port,
        $errno,
        $errstr,
        20
    );

    if (!$socket) {
        throw new Exception("Connection failed: " . $errstr);
    }

    stream_set_timeout($socket, 20);

    $response = smtpRead($socket);
    if (substr($response, 0, 3) != "220") {
        throw new Exception("SMTP greeting failed.");
    }

    smtpCommand($socket, "EHLO truthlens.com", "250");
    smtpCommand($socket, "STARTTLS", "220");

    if (!stream_socket_enable_crypto(
        $socket,
        true,
        STREAM_CRYPTO_METHOD_TLS_CLIENT
    )) {
        throw new Exception("TLS encryption failed.");
    }

    smtpCommand($socket, "EHLO truthlens.com", "250");
    smtpCommand($socket, "AUTH LOGIN", "334");
    smtpCommand($socket, base64_encode($user), "334");
    smtpCommand($socket, base64_encode($pass), "235");

    smtpCommand($socket, "MAIL FROM:<" . $from . ">", "250");
    smtpCommand($socket, "RCPT TO:<" . $to . ">", "250");
    smtpCommand($socket, "DATA", "354");

    $subject = "TruthLens SMTP Test";
    $body = "Congratulations! TruthLens SMTP email connection is working.";

    $message =
        "From: TruthLens <" . $from . ">\r\n" .
        "To: " . $to . "\r\n" .
        "Subject: " . $subject . "\r\n" .
        "MIME-Version: 1.0\r\n" .
        "Content-Type: text/plain; charset=UTF-8\r\n" .
        "\r\n" . $body . "\r\n.";

    fwrite($socket, $message . "\r\n");
    $response = smtpRead($socket);

    if (substr($response, 0, 3) != "250") {
        throw new Exception("Email sending failed: " . trim($response));
    }

    smtpCommand($socket, "QUIT", "221");

    echo "SUCCESS: Test email accepted by Brevo.";

} catch (Throwable $e) {
    echo "ERROR: " . $e->getMessage();
} finally {
    if (is_resource($socket)) {
        fclose($socket);
    }
}
