<?php
// Vertaa kahta result_cache.json-tiedostoa: php scripts/compare_results.php <vanha> <uusi>
if (PHP_SAPI !== 'cli') exit("Aja komentoriviltä.\n");
if ($argc < 3) exit("Käyttö: php scripts/compare_results.php <vanha.json> <uusi.json>\n");
ini_set('memory_limit', '512M');

// [datasetti][cidr] => ['primary' => maakoodi, 'all' => maakoodit]
function loadResult(string $file): array {
    $data = json_decode(@file_get_contents($file), true);
    if (empty($data['datasets'])) exit("Tiedostoa ei voitu lukea tulokseksi: $file\n");

    $out = [];
    foreach ($data['datasets'] as $ds) {
        foreach ($ds['endpoints'] as $ep) {
            foreach ($ep['ips'] as $ip) {
                $cc = $ip['geo']['cc'] ?? null;
                if ($cc !== null && !preg_match('/^(?!ZZ)[A-Z]{2}$/', $cc)) $cc = null;

                // Vanhassa muodossa ei ole countries-kenttää
                $all = isset($ip['countries'])
                    ? array_column($ip['countries'], 'cc')
                    : ($cc !== null ? [$cc] : []);

                $out[$ds['file']][$ip['cidr']] = ['primary' => $cc, 'all' => $all];
            }
        }
    }
    return $out;
}

$old = loadResult($argv[1]);
$new = loadResult($argv[2]);

foreach (array_unique(array_merge(array_keys($old), array_keys($new))) as $file) {
    $a = $old[$file] ?? [];
    $b = $new[$file] ?? [];
    $common = array_intersect_key($a, $b);

    $changed = [];
    $multi = 0;
    $oldSet = $newSet = [];
    foreach ($common as $cidr => $row) {
        if ($row['primary'] !== $b[$cidr]['primary']) {
            $changed[] = "$cidr " . ($row['primary'] ?? '?') . " -> " . ($b[$cidr]['primary'] ?? '?');
        }
        if (count($b[$cidr]['all']) > 1) $multi++;
        foreach ($row['all'] as $cc) $oldSet[$cc] = true;
        foreach ($b[$cidr]['all'] as $cc) $newSet[$cc] = true;
    }

    echo "== $file\n";
    echo "  osoitteita: vanha " . count($a) . ", uusi " . count($b) . ", yhteisiä " . count($common) . "\n";
    echo "  ensisijainen maa muuttunut: " . count($changed) . ", useita maita: $multi\n";
    echo "  maita (yhteiset osoitteet): " . count($oldSet) . " -> " . count($newSet) . "\n";

    $added = array_keys(array_diff_key($newSet, $oldSet));
    $removed = array_keys(array_diff_key($oldSet, $newSet));
    if ($added)   echo "  uudet maat: " . implode(',', $added) . "\n";
    if ($removed) echo "  poistuneet maat: " . implode(',', $removed) . "\n";
    foreach (array_slice($changed, 0, 8) as $line) echo "    $line\n";
}
