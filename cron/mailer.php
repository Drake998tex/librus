<?php

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

// import bibliotek
require 'PHPMailer-master/src/Exception.php';
require 'PHPMailer-master/src/PHPMailer.php';
require 'PHPMailer-master/src/SMTP.php';

// obsługa htpasswd (podaj swoje dane)
$context = stream_context_create([
    'http' => [
        'header' => "Authorization: Basic " . base64_encode("librus:haslo123")
    ]
]);

// pobieranie wygenerowanego htmla z index.php
$html = file_get_contents("http://localhost/librus/index.php", false, $context);

$numer = "brak";

// szukanie numerka w komentarzu wystawionym przez index.php
if (preg_match('/szczesliwy_numerek:\s*([0-9]+)/', $html, $match)) {
    $numer = $match[1];
}

// konfig mailera
$mail = new PHPMailer(true);

try {
    $mail->isSMTP();
    $mail->Host = 'smtp.gmail.com';
    $mail->SMTPAuth = true;

    // dane do konta (placeholder)
    $mail->Username = 'jasiu.kumiszczak@gmail.com';
    $mail->Password = 'lmca xpnq fnht khqm';

    $mail->SMTPSecure = 'tls';
    $mail->Port = 587;

    $mail->CharSet = 'UTF-8';

    // adresy
    $mail->setFrom('jasiu.kumiszczak@gmail.com', 'Librus System');
    $mail->addAddress('jasiu.kumiszczak@gmail.com');

    // tresc
    $mail->Subject = 'Szczesliwy numerek - Raport';

$mail->Body =
    "Dzisiejszy szczesliwy numerek: " . $numer . "\n" .
    "Data raportu: " . date('Y-m-d H:i:s') . "\n\n" .
    "Pozdrawiamy,\nSystem Librus Scraper";

    // wysylka
    $mail->send();
    echo "OK - Mail wyslany, numerek: " . $numer;

} catch (Exception $e) {
    echo "Blad: " . $mail->ErrorInfo;
}