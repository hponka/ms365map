<?php
// Kerää DNS-vastauksia eri maiden aliverkkojen näkökulmasta (Google Public DNS, EDNS Client Subnet).
// Havainnot kertyvät: php scripts/collect_dns.php [--limit=N] [--db=polku]
if (PHP_SAPI !== 'cli') exit("Aja komentoriviltä.\n");

require __DIR__ . "/../lib/GeoLookup.php";

const BATCH = 20;                              // rinnakkaisia kyselyjä
const PAUSE_US = 100000;                       // tauko erien välissä
const TYPES = ['A' => 1, 'AAAA' => 28];
const PROBE_COUNTRIES = ['FI', 'BR', 'JP'];    // jos näiden scope on aina 0, muita maita ei kysytä

$opt = getopt('', ['limit:', 'db:']);
$dbFile = $opt['db'] ?? __DIR__ . "/../data/obs/dns.sqlite";

// --- Aliverkot, joiden maa vastaa geokantaa ---
$config = json_decode(file_get_contents(__DIR__ . "/../data/ecs_subnets.json"), true);
$geo = new GeoLookup();
$nets = [];
foreach ($config['countries'] ?? [] as $cc => $list) {
    foreach ($list as $subnet) {
        $found = array_column($geo->find($subnet)['countries'] ?? [], 'cc');
        if ($found !== [$cc]) {
            echo "Ohitetaan $subnet: odotettu $cc, geokanta " . (implode('+', $found) ?: '-') . "\n";
            continue;
        }
        $nets[$cc][] = $subnet;
    }
}
if (!$nets) exit("Ei yhtään kelvollista aliverkkoa.\n");

// --- Domainit: täsmälliset sekä *.x-muodon pääosa x (base_only) ---
$hosts = []; // host => base_only
foreach (glob(__DIR__ . "/../data/raw/*.json") as $file) {
    foreach (json_decode(file_get_contents($file), true) ?: [] as $row) {
        foreach ($row['urls'] ?? [] as $url) {
            $host = strtolower(preg_replace('/^\*\./', '', $url, -1, $wildcard));
            if (!preg_match('/^[a-z0-9\-]+(\.[a-z0-9\-]+)+$/', $host)) continue;
            // täsmällinen esiintymä kumoaa base_only-merkinnän
            $hosts[$host] = ($hosts[$host] ?? true) && $wildcard > 0;
        }
    }
}
ksort($hosts);
if (isset($opt['limit'])) $hosts = array_slice($hosts, 0, (int)$opt['limit'], true);

// --- Tietokanta ---
if (!is_dir(dirname($dbFile))) mkdir(dirname($dbFile), 0755, true);
$db = new PDO('sqlite:' . $dbFile);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
// cc ja subnet ovat tyhjiä, kun vastaus ei ole aliverkkokohtainen (scope 0)
$db->exec("CREATE TABLE IF NOT EXISTS obs (
    host TEXT NOT NULL, cc TEXT NOT NULL, subnet TEXT NOT NULL, ip TEXT NOT NULL,
    cname TEXT NOT NULL, scope INTEGER NOT NULL, base_only INTEGER NOT NULL,
    first_seen TEXT NOT NULL, last_seen TEXT NOT NULL, hits INTEGER NOT NULL,
    PRIMARY KEY (host, cc, subnet, ip))");
$db->exec("CREATE TABLE IF NOT EXISTS runs (
    started TEXT NOT NULL, finished TEXT NOT NULL, hosts INTEGER, queries INTEGER, errors INTEGER)");

$insert = $db->prepare("INSERT OR IGNORE INTO obs VALUES (?,?,?,?,?,?,?,?,?,0)");
$update = $db->prepare("UPDATE obs SET cname=?, scope=?, base_only=?, last_seen=?, hits=hits+1
    WHERE host=? AND cc=? AND subnet=? AND ip=?");

$started = date('c');
$queries = 0;
$errors = 0;

// Ajaa kyselyt [host, cc, subnet, tyyppi] erissä ja tallentaa vastaukset; palauttaa aliverkkokohtaisen vastauksen saaneet hostit
function run(array $jobs, array $hosts): array {
    global $db, $insert, $update, $queries, $errors;
    $specific = [];

    foreach (array_chunk($jobs, BATCH) as $batch) {
        $multi = curl_multi_init();
        $handles = [];
        foreach ($batch as $job) {
            [$host, , $subnet, $type] = $job;
            $ch = curl_init("https://dns.google/resolve?" . http_build_query(
                ['name' => $host, 'type' => $type, 'edns_client_subnet' => $subnet]));
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 15);
            if (defined('CURLSSLOPT_NATIVE_CA')) curl_setopt($ch, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
            curl_multi_add_handle($multi, $ch);
            $handles[] = [$job, $ch];
        }
        do {
            $status = curl_multi_exec($multi, $running);
            if ($running) curl_multi_select($multi, 1.0);
        } while ($running && $status === CURLM_OK);

        $db->beginTransaction();
        foreach ($handles as [[$host, $cc, $subnet, $type], $ch]) {
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $json = json_decode((string)curl_multi_getcontent($ch), true);
            curl_multi_remove_handle($multi, $ch);
            curl_close($ch);
            $queries++;

            // 0 = NOERROR, 3 = NXDOMAIN; muut ovat virheitä eivätkä muuta havaintoja
            if ($code !== 200 || !in_array($json['Status'] ?? null, [0, 3], true)) {
                $errors++;
                continue;
            }

            $scope = (int)(explode('/', $json['edns_client_subnet'] ?? '')[1] ?? 0);
            if ($scope > 0) $specific[$host] = true;
            else $cc = $subnet = '';

            $cname = $host;
            $ips = [];
            foreach ($json['Answer'] ?? [] as $a) {
                if ($a['type'] === 5) $cname = rtrim($a['data'], '.');
                if ($a['type'] === TYPES[$type] && filter_var($a['data'], FILTER_VALIDATE_IP)) $ips[] = $a['data'];
            }

            $now = date('c');
            $base = (int)$hosts[$host];
            foreach (array_unique($ips) as $ip) {
                $insert->execute([$host, $cc, $subnet, $ip, $cname, $scope, $base, $now, $now]);
                $update->execute([$cname, $scope, $base, $now, $host, $cc, $subnet, $ip]);
            }
        }
        $db->commit();
        curl_multi_close($multi);
        usleep(PAUSE_US);
    }

    return $specific;
}

function jobs(array $hostNames, array $nets): array {
    $jobs = [];
    foreach ($hostNames as $host) {
        foreach ($nets as $cc => $subnets) {
            foreach ($subnets as $subnet) {
                foreach (array_keys(TYPES) as $type) $jobs[] = [(string)$host, $cc, $subnet, $type];
            }
        }
    }
    return $jobs;
}

$probeNets = array_intersect_key($nets, array_flip(PROBE_COUNTRIES)) ?: $nets;
$otherNets = array_diff_key($nets, $probeNets);

echo count($hosts) . " domainia, " . count($nets) . " maata\n";
$specific = run(jobs(array_keys($hosts), $probeNets), $hosts);
echo "Maakohtaisia: " . count($specific) . ", kysytään muut maat\n";
if ($otherNets) run(jobs(array_keys($specific), $otherNets), $hosts);

$db->prepare("INSERT INTO runs VALUES (?,?,?,?,?)")->execute([$started, date('c'), count($hosts), $queries, $errors]);
echo "Kyselyjä $queries, virheitä $errors, havaintorivejä " . $db->query("SELECT COUNT(*) FROM obs")->fetchColumn() . "\n";
