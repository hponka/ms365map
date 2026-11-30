<?php
// Hakee uusimman Azure IP Ranges and Service Tags (Public Cloud) -tiedoston
$page = "https://www.microsoft.com/en-us/download/details.aspx?id=56519";
$dir  = __DIR__ . "/../data/azure/";
$out  = $dir . "ServiceTags_Public.json";

if (PHP_SAPI !== 'cli') exit("Aja komentoriviltä.\n");
if (!is_dir($dir)) mkdir($dir, 0755, true);

function httpGet(string $url): string {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 120);
    curl_setopt($ch, CURLOPT_USERAGENT, "PHP-cURL");
    // Käytetään Windowsin varmennesäilöä, jos PHP:llä ei ole CA-bundlea
    if (defined('CURLSSLOPT_NATIVE_CA')) curl_setopt($ch, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);

    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($body === false || $code != 200) {
        exit("Haku epäonnistui (HTTP $code): " . curl_error($ch) . "\n$url\n");
    }
    curl_close($ch);
    return $body;
}

$pattern = '~https://download\.microsoft\.com/[^"\'\\\\ ]*ServiceTags_Public_\d+\.json~';
if (!preg_match($pattern, httpGet($page), $m)) exit("Latauslinkkiä ei löytynyt sivulta: $page\n");

$json = httpGet($m[0]);
$data = json_decode($json, true);
if (empty($data['values'])) exit("Tiedosto ei ole odotettua muotoa, vanhaa ei korvattu.\n");

file_put_contents($out, $json);
echo "Updated: " . basename($m[0]) . " (" . count($data['values']) . " service tags)\n";
