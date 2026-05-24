<?php

include("passwd.php");

// plik z ciastkami do sesji
$cookie_file_path = "cookies.txt";
file_put_contents($cookie_file_path, "# Netscape HTTP Cookie File\n");

// inicjalizacja curla
$ch = curl_init();
curl_setopt($ch, CURLOPT_COOKIEFILE, $cookie_file_path);
curl_setopt($ch, CURLOPT_COOKIEJAR, $cookie_file_path);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
curl_setopt($ch, CURLOPT_HEADER, 1);
curl_setopt($ch, CURLOPT_USERAGENT, "Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:150.0) Gecko/20100101 Firefox/150.0");

// start logowania - strona glowna
$startUrl = "https://synergia.librus.pl/loguj/portalRodzina";
sendGET($startUrl, "", true);

// wysylanie danych logowania do api
$authUrl = "https://api.librus.pl/OAuth/Authorization?client_id=46";
$login = sendPOST($authUrl, array(
    "action" => "login",
    "login" => $user,
    "pass" => $passwd
), $authUrl);

$loginData = json_decode($login["body"], true);
if (!isset($loginData["goTo"])) showError("Logowanie nie zwrocilo goTo", $login);

// proces autoryzacji oAuth
$goTo = absoluteUrl("https://api.librus.pl", $loginData["goTo"]);

$twoFa = sendPOST($goTo, array(
    "command" => "open_synergia_window",
    "commandPayload" => array("url" => "https://synergia.librus.pl/uczen/index")
), $authUrl);

if (!$twoFa["location"]) showError("2FA nie zwrocilo Location", $twoFa);

$performLoginUrl = absoluteUrl("https://api.librus.pl", $twoFa["location"]);
$performLogin = sendGET($performLoginUrl, $goTo, false);
if (!$performLogin["location"]) showError("PerformLogin nie zwrocil Location", $performLogin);

$grantUrl = absoluteUrl($performLoginUrl, $performLogin["location"]);
$grant = sendGET($grantUrl, $performLoginUrl, false);
if (!$grant["location"]) showError("Grant nie zwrocil Location", $grant);

$synergiaLoginUrl = absoluteUrl($grantUrl, $grant["location"]);
sendGET($synergiaLoginUrl, $grantUrl, false);

// pobieranie strony z ocenami
$page = sendGET("https://synergia.librus.pl/przegladaj_oceny/uczen", $synergiaLoginUrl, true);
$res = $page["body"];

// ===== WYCIAGANIE NUMERKA =====
$numerekRegex = '/<span[^>]*class=["\'][^"\']*luckyNumber[^"\']*["\'][^>]*>(.*?)<\/span>/is';
$szczesliwyNumerek = "brak";

if (preg_match($numerekRegex, $res, $match)) {
    $czystyNumerek = strip_tags($match[1]);
    if (preg_match('/\d+/', $czystyNumerek, $numerekMatch)) {
        $szczesliwyNumerek = $numerekMatch[0];
    }
}
// ===== XPATH - OBLICZANIE SREDNICH =====
libxml_use_internal_errors(true);
$dom = new DOMDocument();
$dom->loadHTML('<?xml encoding="UTF-8">' . $res);
$xpath = new DOMXPath($dom);

// SREDNIE OCEN ZWYKLYCH
$przedmiotyNodes = $xpath->query('//tr[contains(@id,"przedmioty_") and not(contains(@id,"_node")) and not(contains(@id,"OP_")) and not(@id="przedmioty_zachowanie")]');

foreach ($przedmiotyNodes as $przedmiotRow) {
    $id = $przedmiotRow->getAttribute("id");
    $detailRows = $xpath->query('.//tr[contains(@class,"detail-grades")]', $przedmiotRow);

    $sumaWazona1 = 0; $sumaWag1 = 0;
    $sumaWazona2 = 0; $sumaWag2 = 0;

    foreach ($detailRows as $row) {
        $ocenaTd = $xpath->query('.//td[@class="center"][1]', $row);
        if ($ocenaTd->length == 0) continue;
        $ocenaVal = trim($ocenaTd->item(0)->textContent);

        $imgAktywne = $xpath->query('.//img[contains(@src,"aktywne.png")]', $row);
        $imgNieaktywne = $xpath->query('.//img[contains(@src,"nieaktywne.png")]', $row);
        $licz = $imgAktywne->length > 0 && $imgNieaktywne->length == 0;
        if (!$licz) continue;

        $wagaTd = $xpath->query('.//td[@class="right"]', $row);
        $waga = 1;
        if ($wagaTd->length > 0) {
            $wagaVal = trim($wagaTd->item(0)->textContent);
            if (is_numeric($wagaVal)) $waga = (float)$wagaVal;
        }

        $ocenaNum = ocenaToNum($ocenaVal);
        if ($ocenaNum === null) continue;

        $prevRows = $xpath->query('preceding-sibling::tr', $row);
        $biezacyOkres = 0;
        foreach ($prevRows as $prev) {
            if (strpos($prev->getAttribute("class"), "bolded") !== false) {
                $tekst = trim($prev->textContent);
                if (strpos($tekst, "Okres 1") !== false) $biezacyOkres = 1;
                if (strpos($tekst, "Okres 2") !== false) $biezacyOkres = 2;
            }
        }

        if ($biezacyOkres == 1) { $sumaWazona1 += $ocenaNum * $waga; $sumaWag1 += $waga; }
        elseif ($biezacyOkres == 2) { $sumaWazona2 += $ocenaNum * $waga; $sumaWag2 += $waga; }
    }

    $sr1 = $sumaWag1 > 0 ? round($sumaWazona1 / $sumaWag1, 2) : null;
    $sr2 = $sumaWag2 > 0 ? round($sumaWazona2 / $sumaWag2, 2) : null;
    $srR = null;
    if ($sr1 !== null && $sr2 !== null) {
        $srR = round(($sr1 + $sr2) / 2, 2);
    } elseif ($sr1 !== null) {
        $srR = $sr1;
    } elseif ($sr2 !== null) {
        $srR = $sr2;
    }

    $glownyWiersz = $xpath->query('//tr[@id="' . $id . '"]/preceding-sibling::tr[1]');
    if ($glownyWiersz->length == 0) continue;
    $glowny = $glownyWiersz->item(0);
    $tds = $xpath->query('.//td|.//th', $glowny);

    if ($tds->length > 3 && $sr1 !== null) {
        $tdSr1 = $tds->item(3);
        while ($tdSr1->firstChild) $tdSr1->removeChild($tdSr1->firstChild);
        $tdSr1->appendChild($dom->createTextNode($sr1));
    }
    if ($tds->length > 7 && $sr2 !== null) {
        $tdSr2 = $tds->item(7);
        while ($tdSr2->firstChild) $tdSr2->removeChild($tdSr2->firstChild);
        $tdSr2->appendChild($dom->createTextNode($sr2));
    }
    if ($tds->length > 9 && $srR !== null) {
        $tdSrR = $tds->item(9);
        while ($tdSrR->firstChild) $tdSrR->removeChild($tdSrR->firstChild);
        $tdSrR->appendChild($dom->createTextNode($srR));
    }
}

// SREDNIE OCEN PUNKTOWYCH - TABELA
$tabelaOP = $xpath->query('//h3[contains(text(),"Oceny punktowe")]/following-sibling::table[1]');
if ($tabelaOP->length > 0) {
    $tabela = $tabelaOP->item(0);

    $trHead2 = $xpath->query('.//thead/tr[2]', $tabela);
    if ($trHead2->length > 0) {
        $tr = $trHead2->item(0);
        $tds = $xpath->query('.//td', $tr);

        $tdSrI = $dom->createElement("td");
        $tdSrI->setAttribute("class", "center");
        $tdSrI->appendChild($dom->createTextNode("Śr.I %"));
        $tdSrII = $dom->createElement("td");
        $tdSrII->setAttribute("class", "center");
        $tdSrII->appendChild($dom->createTextNode("Śr.II %"));
        $tdSrR = $dom->createElement("td");
        $tdSrR->setAttribute("class", "center");
        $tdSrR->appendChild($dom->createTextNode("Śr.R %"));

        if ($tds->length >= 4) {
            $tr->insertBefore($tdSrI, $tds->item(1));
            $tds2 = $xpath->query('.//td', $tr);
            $tr->insertBefore($tdSrII, $tds2->item(5));
            $tds3 = $xpath->query('.//td', $tr);
            if ($tds3->length >= 9) {
                $tr->insertBefore($tdSrR, $tds3->item(9));
            } else {
                $tr->appendChild($tdSrR);
            }
        }
    }

    $trHead1 = $xpath->query('.//thead/tr[1]', $tabela);
    if ($trHead1->length > 0) {
        $tdsH1 = $xpath->query('.//td|.//th', $trHead1->item(0));
        foreach ($tdsH1 as $tdH) {
            $txt = trim($tdH->textContent);
            if (strpos($txt, "Okres 1") !== false) {
                $tdH->setAttribute("colspan", (int)$tdH->getAttribute("colspan") + 1);
            }
            if (strpos($txt, "Okres 2") !== false) {
                $tdH->setAttribute("colspan", (int)$tdH->getAttribute("colspan") + 1);
            }
            if (strpos($txt, "Koniec roku") !== false) {
                $tdH->setAttribute("colspan", (int)$tdH->getAttribute("colspan") + 1);
            }
        }
    }
}

// OBLICZANIE SREDNIEJ PUNKTOWEJ
$przedmiotyOP = $xpath->query('//tr[contains(@id,"przedmioty_OP_") and not(contains(@id,"_node")) and not(@id="przedmioty_OP_zachowanie")]');

function calculatePointAverageFromCell($cell) {
    if (!$cell) return "-";
    $text = trim($cell->textContent);
    if (!preg_match_all('/(\d+(?:\.\d+)?)\/(\d+(?:\.\d+)?)/', $text, $matches)) {
        return "-";
    }

    $sum = 0;
    $pool = 0;
    foreach ($matches[1] as $index => $value) {
        $zdobyte = (float)$value;
        $max = (float)$matches[2][$index];
        if ($max > 0) {
            $sum += $zdobyte;
            $pool += $max;
        }
    }

    return $pool > 0 ? round($sum / $pool * 100, 1) . "%" : "-";
}

foreach ($przedmiotyOP as $przedmiotRow) {
    $id = $przedmiotRow->getAttribute("id");
    $glownyRes = $xpath->query('//tr[@id="' . $id . '"]/preceding-sibling::tr[1]');
    $glowny = $glownyRes->length ? $glownyRes->item(0) : $przedmiotRow;
    $tds = $xpath->query('.//td', $glowny);

    $srOP1 = "-";
    $srOP2 = "-";
    $srOPR = "-";
    if ($tds->length >= 6) {
        $srOP1 = calculatePointAverageFromCell($tds->item(2));
        $srOP2 = calculatePointAverageFromCell($tds->item(5));
        
        if ($srOP1 !== "-" && $srOP2 !== "-") {
            $val1 = (float)str_replace('%', '', $srOP1);
            $val2 = (float)str_replace('%', '', $srOP2);
            $srOPR = round(($val1 + $val2) / 2, 1) . "%";
        } elseif ($srOP1 !== "-") {
            $srOPR = $srOP1;
        } elseif ($srOP2 !== "-") {
            $srOPR = $srOP2;
        }
    }

    $tdNew1 = $dom->createElement("td");
    $tdNew1->setAttribute("class", "center");
    $tdNew1->appendChild($dom->createTextNode($srOP1));

    $tdNew2 = $dom->createElement("td");
    $tdNew2->setAttribute("class", "center");
    $tdNew2->appendChild($dom->createTextNode($srOP2));
    
    $tdNewR = $dom->createElement("td");
    $tdNewR->setAttribute("class", "center");
    $tdNewR->appendChild($dom->createTextNode($srOPR));

    if ($tds->length >= 3) {
        $glowny->insertBefore($tdNew1, $tds->item(3));
        $tds2 = $xpath->query('.//td', $glowny);
        if ($tds2->length >= 8) {
            $glowny->insertBefore($tdNew2, $tds2->item(7));
        } else {
            $glowny->appendChild($tdNew2);
        }
        $tds3 = $xpath->query('.//td', $glowny);
        if ($tds3->length >= 10) {
            $glowny->insertBefore($tdNewR, $tds3->item(10));
        } else {
            $glowny->appendChild($tdNewR);
        }
    }
}

$res = $dom->saveHTML();

// zamiana sciezek na pelne adresy
$res = str_ireplace("<head>", '<head><base href="https://synergia.librus.pl/">', $res);
$res = str_replace('href="/', 'href="https://synergia.librus.pl/', $res);
$res = str_replace('src="/', 'src="https://synergia.librus.pl/', $res);
$res = str_replace('src="images/', 'src="https://synergia.librus.pl/images/', $res);
$res = str_replace("src='images/", "src='https://synergia.librus.pl/images/", $res);
$res = str_replace('"images/', '"https://synergia.librus.pl/images/', $res);
$res = str_replace("'images/", "'https://synergia.librus.pl/images/", $res);
$res = str_replace('url(images/', 'url(https://synergia.librus.pl/images/', $res);



// CSS DO WIDOKU TYLKO Z TABELKAMI
$cssTylkoTabele = '
<style>
    #header,
    #main-navigation-container,
    #top-banner-container,
    #user-section,
    #left-widgets-container,
    #missing-2fa-warning,
    form[name="PrzegladajOceny"] > .container > h2.inside,
    form[name="PrzegladajOceny"] > .container > .fold,
    form[name="PrzegladajOceny"] .container-icon,
    form[name="PrzegladajOceny"] .sort_box,
    #footer {
        display: none !important;
    }

    #body {
        margin-top: 0 !important;
        padding-top: 15px !important;
    }

    form[name="PrzegladajOceny"] .container-background {
        padding-top: 5px !important;
    }
</style>
';

$res = str_ireplace("</head>", $cssTylkoTabele . "</head>", $res);
// JS DO NAPRAWY WYSWIETLANIA I SORTOWANIA
$js = '
<script>
window.addEventListener("load", function () {
    // funkcja usuwa sortowanie i napisy "sortuj"
    function fixSort() {
        var selects = document.getElementsByTagName("select");
        for (var i = 0; i < selects.length; i++) {
            var txt = selects[i].textContent.toLowerCase();
            if (txt.includes("wg daty")) {
                selects[i].style.display = "none";
            }
        }
        
        var allTags = document.getElementsByTagName("*");
        for (var j = 0; j < allTags.length; j++) {
            if (allTags[j].children.length === 0) {
                var content = allTags[j].textContent.trim().toLowerCase();
                if (content === "sortuj") {
                    allTags[j].textContent = "";
                }
            }
        }
    }

    // naprawia sciezki do obrazkow
    function fixImages() {
        var imgs = document.getElementsByTagName("img");
        for (var i = 0; i < imgs.length; i++) {
            var src = imgs[i].getAttribute("src");
            if (src && src.indexOf("images/") === 0) {
                imgs[i].src = "https://synergia.librus.pl/" + src;
            }
        }
    }

    // zamienia znaki zapytania na myslniki
    function fixQuestions() {
        var tds = document.getElementsByTagName("td");
        for (var i = 0; i < tds.length; i++) {
            if (tds[i].textContent.includes("?")) {
                tds[i].textContent = tds[i].textContent.replace(/\?/g, "-");
            }
        }
    }

    // wywolanie naprawy na poczatku
    fixSort(); 
    fixImages(); 
    fixQuestions();

    // naprawianie przy kliknieciu (np. rozwijanie wierszy)
    document.addEventListener("click", function() {
        setTimeout(fixSort, 200);
        setTimeout(fixImages, 200);
        setTimeout(fixQuestions, 200);
    });

    // co sekunde sprawdzaj grafiki i znaki
    setInterval(function() {
        fixImages();
        fixQuestions();
    }, 1000);
});
</script>
';

// dodanie js i ukrytego numerka na koniec body
$res = str_ireplace("</body>", $js . "</body>", $res);

// numerek dla mailera, zeby cron mial co wyciagnac
$res .= "\n<!-- szczesliwy_numerek: " . $szczesliwyNumerek . " -->";

echo $res;

// FUNKCJE POMOCNICZE
function ocenaToNum($ocena) {
    $mapa = array(
        "1-" => 0.75, "1" => 1, "1+" => 1.5,
        "2-" => 1.75, "2" => 2, "2+" => 2.5,
        "3-" => 2.75, "3" => 3, "3+" => 3.5,
        "4-" => 3.75, "4" => 4, "4+" => 4.5,
        "5-" => 4.75, "5" => 5, "5+" => 5.5,
        "6-" => 5.75, "6" => 6
    );
    return isset($mapa[trim($ocena)]) ? $mapa[trim($ocena)] : null;
}

function sendGET($url, $referer = "", $follow = false) {
    global $ch;
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_REFERER, $referer);
    curl_setopt($ch, CURLOPT_HTTPGET, 1);
    curl_setopt($ch, CURLOPT_POST, 0);
    curl_setopt($ch, CURLOPT_POSTFIELDS, null);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, $follow ? 1 : 0);
    curl_setopt($ch, CURLOPT_HTTPHEADER, array(
        "Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8",
        "Accept-Language: pl,en-US;q=0.9,en;q=0.8",
        "Connection: keep-alive",
        "Upgrade-Insecure-Requests: 1"
    ));
    return parseResponse(curl_exec($ch), $url);
}

function sendPOST($url, $fields, $referer = "") {
    global $ch;
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_REFERER, $referer);
    curl_setopt($ch, CURLOPT_POST, 1);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($fields));
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, 0);
    curl_setopt($ch, CURLOPT_HTTPHEADER, array(
        "Accept: application/json, text/javascript, */*; q=0.01",
        "Accept-Language: pl,en-US;q=0.9,en;q=0.8",
        "Content-Type: application/x-www-form-urlencoded; charset=UTF-8",
        "Origin: https://api.librus.pl",
        "Connection: keep-alive",
        "X-Requested-With: XMLHttpRequest"
    ));
    return parseResponse(curl_exec($ch), $url);
}

function parseResponse($response, $url) {
    global $ch;
    if ($response === false) return array("http" => 0, "url" => $url, "location" => null, "body" => curl_error($ch));
    $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    return array(
        "http" => curl_getinfo($ch, CURLINFO_HTTP_CODE),
        "url" => curl_getinfo($ch, CURLINFO_EFFECTIVE_URL),
        "location" => getLocation(substr($response, 0, $headerSize)),
        "body" => substr($response, $headerSize)
    );
}

function getLocation($headers) {
    if (preg_match_all('/^Location:\s*(.+)$/mi', $headers, $matches)) return trim(end($matches[1]));
    return null;
}

function absoluteUrl($base, $location) {
    if (strpos($location, "http://") === 0 || strpos($location, "https://") === 0) return $location;
    $parts = parse_url($base);
    return (isset($parts["scheme"]) ? $parts["scheme"] : "https") . "://" . (isset($parts["host"]) ? $parts["host"] : "api.librus.pl") . "/" . ltrim($location, "/");
}

function showError($message, $data) {
    echo "<pre>" . $message . "\n\nHTTP: " . $data["http"] . "\nURL: " . htmlspecialchars($data["url"]) . "\nLOCATION: " . htmlspecialchars((string)$data["location"]) . "\n\n" . htmlspecialchars(substr(strip_tags($data["body"]), 0, 1000)) . "</pre>";
    exit;
}

echo "";