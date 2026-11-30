<?php
// IP-osoite tai CIDR-alue → maat lähteittäin (SQLite-indeksi, scripts/build_geo_index.php)
class GeoLookup {

    // Etusijajärjestys: ensimmäinen lähde, joka tuntee alueelta jonkin maan
    const SOURCES = ['ip2location', 'dbip'];

    private PDOStatement $before;
    private PDOStatement $inside;
    private array $centroids = [];

    public function __construct(?string $file = null, ?string $centroidsFile = null) {
        $file = $file ?? __DIR__ . "/../data/geo/geo.sqlite";
        if (!file_exists($file)) {
            throw new Exception("Geo index file not found: {$file}");
        }

        $db = new PDO('sqlite:' . $file);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec('PRAGMA query_only = ON');

        // Viimeinen alue, joka alkaa ennen haettavaa aluetta tai sen alusta
        $this->before = $db->prepare('SELECT start, stop, cc FROM ranges
            WHERE source = ? AND family = ? AND start <= ? ORDER BY start DESC LIMIT 1');
        // Haettavan alueen sisällä alkavat alueet
        $this->inside = $db->prepare('SELECT start, stop, cc FROM ranges
            WHERE source = ? AND family = ? AND start > ? AND start <= ?');

        $centroidsFile = $centroidsFile ?? __DIR__ . '/../data/geo/country_centroids.json';
        $this->centroids = file_exists($centroidsFile)
            ? (json_decode(file_get_contents($centroidsFile), true) ?: [])
            : [];
    }

    public static function createSchema(PDO $db): void {
        // IPv4 (4 tavua) ja IPv6 (16 tavua) samassa taulussa, erotellaan family-sarakkeella
        $db->exec('CREATE TABLE ranges (
            source TEXT NOT NULL, family INTEGER NOT NULL,
            start BLOB NOT NULL, stop BLOB NOT NULL, cc TEXT NOT NULL,
            PRIMARY KEY (source, family, start)) WITHOUT ROWID');
        $db->exec('CREATE TABLE meta (source TEXT PRIMARY KEY, file_date TEXT, rows INTEGER, built TEXT)');
    }

    // "1.2.3.0/24" tai yksittäinen osoite → [alku, loppu] binäärinä
    public static function bounds(string $cidr): ?array {
        $parts = explode('/', $cidr);
        $bin = @inet_pton($parts[0]);
        if ($bin === false) return null;

        $bits = strlen($bin) * 8;
        $len = isset($parts[1]) ? (int)$parts[1] : $bits;
        if ($len < 0 || $len > $bits) return null;

        $start = $end = $bin;
        for ($i = 0; $i < strlen($bin); $i++) {
            $keep = max(0, min(8, $len - $i * 8));
            $mask = (0xFF << (8 - $keep)) & 0xFF;
            $start[$i] = chr(ord($bin[$i]) & $mask);
            $end[$i]   = chr(ord($bin[$i]) & $mask | (~$mask & 0xFF));
        }
        return [$start, $end];
    }

    // Osoitteiden määrä välillä [a, b]; liukulukuna, koska IPv6-alueet eivät mahdu kokonaislukuun
    private static function size(string $a, string $b): float {
        $borrow = 0;
        $diff = [];
        for ($i = strlen($a) - 1; $i >= 0; $i--) {
            $d = ord($b[$i]) - ord($a[$i]) - $borrow;
            $borrow = $d < 0 ? 1 : 0;
            $diff[$i] = $d & 0xFF;
        }
        $n = 0.0;
        for ($i = 0; $i < strlen($a); $i++) $n = $n * 256 + $diff[$i];
        return $n + 1;
    }

    private static function isCountry(string $cc): bool {
        return $cc !== 'ZZ' && preg_match('/^[A-Z]{2}$/', $cc) === 1;
    }

    private function ranges(string $source, string $start, string $end): array {
        $family = strlen($start) === 4 ? 4 : 6;
        $rows = [];

        $this->before->bindValue(1, $source);
        $this->before->bindValue(2, $family, PDO::PARAM_INT);
        $this->before->bindValue(3, $start, PDO::PARAM_LOB);
        $this->before->execute();
        $first = $this->before->fetch(PDO::FETCH_ASSOC);
        $this->before->closeCursor();
        if ($first && strcmp($first['stop'], $start) >= 0) $rows[] = $first;

        $this->inside->bindValue(1, $source);
        $this->inside->bindValue(2, $family, PDO::PARAM_INT);
        $this->inside->bindValue(3, $start, PDO::PARAM_LOB);
        $this->inside->bindValue(4, $end, PDO::PARAM_LOB);
        $this->inside->execute();

        return array_merge($rows, $this->inside->fetchAll(PDO::FETCH_ASSOC));
    }

    // [lähde => [maakoodi => osuus alueen osoitteista]], suurin osuus ensin.
    // Tuntemattomat osat jätetään pois, joten osuuksien summa voi olla alle 1.
    public function lookupSources(string $cidr): array {
        $bounds = self::bounds($cidr);
        if ($bounds === null) return [];
        [$start, $end] = $bounds;
        $total = self::size($start, $end);

        $result = [];
        foreach (self::SOURCES as $source) {
            $sizes = [];
            foreach ($this->ranges($source, $start, $end) as $r) {
                if (!self::isCountry($r['cc'])) continue;
                $from = strcmp($r['start'], $start) > 0 ? $r['start'] : $start;
                $to   = strcmp($r['stop'], $end) < 0 ? $r['stop'] : $end;
                $sizes[$r['cc']] = ($sizes[$r['cc']] ?? 0) + self::size($from, $to);
            }
            arsort($sizes);
            $result[$source] = array_map(fn($n) => $n / $total, $sizes);
        }
        return $result;
    }

    public function country(string $cc): array {
        return [
            'lat'     => $this->centroids[$cc][0] ?? null,
            'lon'     => $this->centroids[$cc][1] ?? null,
            'cc'      => $cc,
            'country' => $this->centroids[$cc][2] ?? null,
            'gdpr'    => $this->centroids[$cc][3] ?? null
        ];
    }

    // ['source' => lähde, 'countries' => [['cc', 'share'], ...]] tai null, jos mikään lähde ei tunne aluetta
    public function find(string $cidr): ?array {
        foreach ($this->lookupSources($cidr) as $source => $shares) {
            if (!$shares) continue;

            $countries = [];
            foreach ($shares as $cc => $share) {
                // Kuusi merkitsevää numeroa: pienikään osuus ei pyöristy nollaksi
                $countries[] = ['cc' => $cc, 'share' => (float)sprintf('%.6g', $share)];
            }
            return ['source' => $source, 'countries' => $countries];
        }
        return null;
    }
}
