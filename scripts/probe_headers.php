<?php
// Kerää HTTP-vastausotsakkeista Microsoftin antamat sijaintivihjeet endpoint-domaineille.
// Tulos kuvaa vain tätä konetta palvelleen pisteen, ei datan säilytyspaikkaa.
if (PHP_SAPI !== 'cli') exit("Aja komentoriviltä.\n");

$rawDir  = __DIR__ . "/../data/raw/";
$outFile = __DIR__ . "/../data/cache/header_probe.json";

// otsake => näytettävä nimi; muita otsakkeita (pyyntötunnisteet ym.) ei tallenneta
$wanted = [
    'x-msedge-ref'        => 'edge',
    'x-firsthopcafeefz'   => 'firstHop',
    'x-feserver'          => 'frontend',
    'x-ms-ests-server'    => 'loginServer',
    'x-ms-ags-diagnostic' => 'dataCenter',
    'x-ms-region'         => 'region',
];

// Poimii otsakkeen arvosta vain sijaintiin viittaavan osan
function parseHint(string $name, string $value): ?string {
    if ($name === 'x-msedge-ref') {
        // "Ref B: HEL02EDGE0308" -> koodi; muussa muodossa ("MIRA: <guid> <palvelin> <aika>") ei käytetä
        return preg_match('/Ref B:\s*([A-Z0-9]+)/', $value, $m) ? $m[1] : null;
    }
    if ($name === 'x-ms-ags-diagnostic') {
        $d = json_decode($value, true);
        return $d['ServerInfo']['DataCenter'] ?? null;
    }
    if ($name === 'x-ms-ests-server') {
        // "2.1.x - WEULR1 ProdSlices" -> "WEULR1"
        return preg_match('/-\s*(\S+)/', $value, $m) ? $m[1] : null;
    }
    return $value !== '' ? $value : null;
}

// Kaikki domainit ilman jokerimerkkiä
$hosts = [];
foreach (glob($rawDir . "*.json") as $file) {
    foreach (json_decode(file_get_contents($file), true) ?: [] as $row) {
        foreach ($row['urls'] ?? [] as $host) {
            if (preg_match('/^[a-z0-9.\-]+$/i', $host)) $hosts[strtolower($host)] = true;
        }
    }
}
$hosts = array_keys($hosts);
echo count($hosts) . " domainia\n";

$result = [];

foreach (array_chunk($hosts, 20) as $chunk) {
    $multi = curl_multi_init();
    $handles = [];
    $hints = [];

    foreach ($chunk as $host) {
        $ch = curl_init("https://$host/");
        curl_setopt($ch, CURLOPT_NOBODY, true);            // HEAD
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch, CURLOPT_USERAGENT, "PHP-cURL");
        if (defined('CURLSSLOPT_NATIVE_CA')) curl_setopt($ch, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
        curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($ch, $line) use ($host, $wanted, &$hints) {
            $parts = explode(':', $line, 2);
            $name = strtolower(trim($parts[0]));
            if (count($parts) === 2 && isset($wanted[$name])) {
                $hint = parseHint($name, trim($parts[1]));
                if ($hint !== null) $hints[$host][$wanted[$name]] = $hint;
            }
            return strlen($line);
        });
        curl_multi_add_handle($multi, $ch);
        $handles[$host] = $ch;
    }

    do {
        $status = curl_multi_exec($multi, $running);
        if ($running) curl_multi_select($multi, 1.0);
    } while ($running && $status === CURLM_OK);

    foreach ($handles as $host => $ch) {
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($code > 0) {
            $result[$host] = [
                'ip'     => curl_getinfo($ch, CURLINFO_PRIMARY_IP),
                'status' => $code,
                'hints'  => (object)($hints[$host] ?? []),
            ];
        }
        curl_multi_remove_handle($multi, $ch);
        curl_close($ch);
    }
    curl_multi_close($multi);
    echo ".";
}

if (!$result) exit("\nYhtään vastausta ei saatu, vanhaa tiedostoa ei korvattu.\n");

if (!is_dir(dirname($outFile))) mkdir(dirname($outFile), 0755, true);
file_put_contents($outFile, json_encode(["generated" => date("c"), "hosts" => $result], JSON_PRETTY_PRINT));

$withHints = count(array_filter($result, fn($r) => (array)$r['hints']));
echo "\nVastasi: " . count($result) . ", vihjeitä: $withHints -> $outFile\n";
