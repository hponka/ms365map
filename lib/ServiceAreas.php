<?php
// Koostaa palvelualueittain mahdolliset sijainnit DNS-havainnoista (scripts/collect_dns.php)
class ServiceAreas {

    private array $hosts = [];    // host => havaintorivit
    private array $regions = [];  // Azure-alue => maakoodi
    private array $located = [];  // ip => [[cc|null, näyttö], ...]
    private GeoLookup $geo;
    private ServiceTags $tags;

    public function __construct(GeoLookup $geo, ServiceTags $tags, int $maxAgeDays = 90, ?string $dbFile = null) {
        $this->geo = $geo;
        $this->tags = $tags;

        $regionFile = __DIR__ . "/../data/geo/azure_regions.json";
        if (file_exists($regionFile)) {
            $this->regions = json_decode(file_get_contents($regionFile), true)['regions'] ?? [];
        }

        $dbFile = $dbFile ?? __DIR__ . "/../data/obs/dns.sqlite";
        if (!file_exists($dbFile)) return; // valinnainen lisätieto

        $db = new PDO('sqlite:' . $dbFile);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        // Aikaleimat ovat samassa muodossa (date('c'), sama aikavyöhyke), joten merkkijonovertailu riittää
        $stmt = $db->prepare("SELECT host, cc, ip, base_only, last_seen FROM obs WHERE last_seen >= ?");
        $stmt->execute([date('c', time() - $maxAgeDays * 86400)]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $this->hosts[$row['host']][] = $row;
    }

    // IP:n sijainti ja näytön tyyppi: global, microsoft_region, geo_estimate tai unknown
    private function locateIp(string $ip): array {
        if (isset($this->located[$ip])) return $this->located[$ip];

        $tag = $this->tags->find($ip);
        if ($tag && in_array('AzureFrontDoor.Frontend', $tag['tags'])) {
            return $this->located[$ip] = [[null, 'global']];
        }

        $found = [];
        foreach ($tag['regions'] ?? [] as $region) {
            if (isset($this->regions[$region])) $found[$this->regions[$region]] = [$this->regions[$region], 'microsoft_region'];
        }
        if (!$found) {
            foreach ($this->geo->find($ip)['countries'] ?? [] as $c) $found[] = [$c['cc'], 'geo_estimate'];
        }

        return $this->located[$ip] = array_values($found) ?: [[null, 'unknown']];
    }

    /**
     * @param array $endpoints yhden datasetin tulosrivit (display, urls, ips)
     * @param array $countries ylätason maataulu, johon lisätään käytetyt maat
     */
    public function build(array $endpoints, array &$countries): array {
        $areas = [];

        foreach ($endpoints as $ep) {
            $name = $ep['display'] !== '' ? $ep['display'] : $ep['service'];
            $areas[$name] ??= ['published' => [], 'locations' => []];

            // Microsoftin julkaisemat IP-alueet pidetään erillään DNS-havainnoista
            foreach ($ep['ips'] as $ip) {
                if (strpos($ip['cidr'], '/') === false) continue;
                foreach ($ip['countries'] as $c) $areas[$name]['published'][$c['cc']] = true;
            }

            foreach ($ep['urls'] as $url) {
                $host = strtolower(preg_replace('/^\*\./', '', $url));
                foreach ($this->hosts[$host] ?? [] as $obs) {
                    foreach ($this->locateIp($obs['ip']) as [$cc, $evidence]) {
                        $loc = &$areas[$name]['locations']["$cc|$evidence"];
                        $loc ??= ['cc' => $cc, 'evidence' => $evidence, 'seenFrom' => [], 'unspecific' => false,
                                  'hosts' => [], 'baseOnly' => true, 'lastSeen' => ''];

                        if ($obs['cc'] === '') $loc['unspecific'] = true;
                        else $loc['seenFrom'][$obs['cc']] = true;
                        // host => käyttäjämaat, joille juuri tämä host tarjosi tämän sijainnin
                        $loc['hosts'][$host] ??= [];
                        if ($obs['cc'] !== '') $loc['hosts'][$host][$obs['cc']] = true;
                        if (!$obs['base_only']) $loc['baseOnly'] = false;
                        if ($obs['last_seen'] > $loc['lastSeen']) $loc['lastSeen'] = $obs['last_seen'];
                        unset($loc);
                    }
                }
            }
        }

        $result = [];
        foreach ($areas as $name => $area) {
            if (!$area['locations']) continue;

            $locations = [];
            foreach ($area['locations'] as $loc) {
                $loc['seenFrom'] = array_keys($loc['seenFrom']);
                sort($loc['seenFrom']);
                $loc['hostSeen'] = (object)array_map('array_keys', $loc['hosts']);
                $loc['hosts'] = array_keys($loc['hosts']);
                foreach (array_merge($loc['seenFrom'], [$loc['cc']]) as $cc) {
                    if ($cc !== null) $countries[$cc] ??= $this->geo->country($cc);
                }
                $locations[] = $loc;
            }

            $published = array_keys($area['published']);
            foreach ($published as $cc) $countries[$cc] ??= $this->geo->country($cc);

            $result[] = ['service' => (string)$name, 'locations' => $locations, 'publishedCountries' => $published];
        }

        return $result;
    }
}
