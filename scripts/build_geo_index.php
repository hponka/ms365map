<?php
// Rakentaa SQLite-geoindeksin CSV-lähteistä: jokainen lähde säilytetään erillisenä
if (PHP_SAPI !== 'cli') exit("Aja komentoriviltä.\n");
if (!extension_loaded('gmp') || !extension_loaded('pdo_sqlite')) exit("Tarvitaan laajennukset gmp ja pdo_sqlite.\n");

require __DIR__ . '/../lib/GeoLookup.php';
set_time_limit(0);

$geoDir  = __DIR__ . "/../data/geo/";
$outFile = $geoDir . "geo.sqlite";
$tmpFile = $outFile . ".tmp";

// IP2Location antaa osoitteet desimaalilukuina
function decToBin(string $dec, int $bytes): string {
    return str_pad(gmp_export(gmp_init($dec, 10)), $bytes, "\0", STR_PAD_LEFT);
}

// lähde, tiedosto, muunnos: CSV-rivi → [alku, loppu] binäärinä tai null
$files = [
    ['ip2location', 'ip2location.csv', fn($r) => ctype_digit($r[0]) && ctype_digit($r[1])
        ? [decToBin($r[0], 4), decToBin($r[1], 4)] : null],
    ['ip2location', 'ip2location-ipv6.csv', fn($r) => ctype_digit($r[0]) && ctype_digit($r[1])
        ? [decToBin($r[0], 16), decToBin($r[1], 16)] : null],
    ['dbip', 'dbip.csv', function ($r) {
        $s = @inet_pton($r[0]);
        $e = @inet_pton($r[1]);
        return $s !== false && $e !== false && strlen($s) === strlen($e) ? [$s, $e] : null;
    }],
];

// Puuttuva lähde keskeyttää: vanhaa indeksiä ei korvata vajaalla
foreach ($files as [, $name]) {
    if (!is_readable($geoDir . $name)) exit("Lähdetiedosto puuttuu: {$geoDir}{$name}\n");
}

if (file_exists($tmpFile)) unlink($tmpFile);
$db = new PDO('sqlite:' . $tmpFile);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('PRAGMA journal_mode = OFF');
$db->exec('PRAGMA synchronous = OFF');
GeoLookup::createSchema($db);

$insert = $db->prepare('INSERT INTO ranges (source, family, start, stop, cc) VALUES (?, ?, ?, ?, ?)');
$meta = [];

$db->beginTransaction();
foreach ($files as [$source, $name, $convert]) {
    $f = fopen($geoDir . $name, "r");
    $rows = 0;
    while (($r = fgetcsv($f)) !== false) {
        if (!isset($r[0], $r[1], $r[2])) continue;
        $range = $convert($r);
        if ($range === null) continue;

        $insert->bindValue(1, $source);
        $insert->bindValue(2, strlen($range[0]) === 4 ? 4 : 6, PDO::PARAM_INT);
        $insert->bindValue(3, $range[0], PDO::PARAM_LOB);
        $insert->bindValue(4, $range[1], PDO::PARAM_LOB);
        $insert->bindValue(5, strtoupper(trim($r[2])));
        $insert->execute();
        $rows++;
    }
    fclose($f);
    if (!$rows) exit("Yhtään kelvollista riviä: $name\n");

    $meta[$source]['rows'] = ($meta[$source]['rows'] ?? 0) + $rows;
    $meta[$source]['date'] = max($meta[$source]['date'] ?? '', date('Y-m-d', filemtime($geoDir . $name)));
    echo "$name: $rows riviä\n";
}

$metaInsert = $db->prepare('INSERT INTO meta (source, file_date, rows, built) VALUES (?, ?, ?, ?)');
foreach ($meta as $source => $m) $metaInsert->execute([$source, $m['date'], $m['rows'], date('c')]);
$db->commit();

// Haku olettaa, etteivät saman lähteen alueet mene päällekkäin
foreach (array_keys($meta) as $source) {
    foreach ([4, 6] as $family) {
        $q = $db->query("SELECT start, stop FROM ranges WHERE source = " . $db->quote($source)
            . " AND family = $family ORDER BY start");
        $prev = null;
        while ($r = $q->fetch(PDO::FETCH_NUM)) {
            if (strcmp($r[1], $r[0]) < 0 || ($prev !== null && strcmp($r[0], $prev) <= 0)) {
                exit("Päällekkäinen tai virheellinen alue: $source IPv$family " . inet_ntop($r[0]) . "\n");
            }
            $prev = $r[1];
        }
        $q->closeCursor();
    }
}

$q = $insert = $metaInsert = $db = null; // suljetaan ennen uudelleennimeämistä (Windows)
if (!rename($tmpFile, $outFile)) exit("Indeksin korvaaminen epäonnistui, uusi indeksi: $tmpFile\n");

echo "Index built successfully: $outFile\n";
