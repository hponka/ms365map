<?php
// IP-osoite → Azure Service Tag ja alue (pisin osuva prefiksi)
class ServiceTags {

    private array $index = [];   // [tavupituus][prefiksin pituus][verkko-osoite] => osuma

    public function __construct(?string $file = null) {
        $file = $file ?? __DIR__ . "/../data/azure/ServiceTags_Public.json";
        if (!file_exists($file)) return; // valinnainen lisätieto

        $data = json_decode(file_get_contents($file), true);

        foreach ($data['values'] ?? [] as $tag) {
            $region = $tag['properties']['region'] ?? '';

            foreach ($tag['properties']['addressPrefixes'] ?? [] as $prefix) {
                [$ip, $len] = explode('/', $prefix);
                $bin = inet_pton($ip);
                if ($bin === false) continue;

                $size = strlen($bin);
                $net = $this->mask($bin, (int)$len);

                $this->index[$size][(int)$len][$net]['tags'][$tag['name']] = true;
                if ($region !== '') $this->index[$size][(int)$len][$net]['regions'][$region] = true;
            }
        }

        foreach ($this->index as &$lengths) krsort($lengths);
    }

    private function mask(string $bin, int $len): string {
        $full = intdiv($len, 8);
        $out = substr($bin, 0, $full);
        if ($len % 8) $out .= chr(ord($bin[$full]) & (0xFF << (8 - $len % 8) & 0xFF));
        return str_pad($out, strlen($bin), "\0");
    }

    // Palauttaa ['regions'=>[], 'tags'=>[]] tai null. Alue haetaan tarkimmasta prefiksistä, jolla se on.
    public function find(string $ip): ?array {
        $bin = @inet_pton(explode('/', $ip)[0]);
        if ($bin === false) return null;

        $tags = [];
        $regions = [];

        foreach ($this->index[strlen($bin)] ?? [] as $len => $nets) {
            $hit = $nets[$this->mask($bin, $len)] ?? null;
            if (!$hit) continue;
            $tags += $hit['tags'];
            if (!$regions) $regions = $hit['regions'] ?? [];
        }

        if (!$tags) return null;

        return ['regions' => array_keys($regions), 'tags' => array_keys($tags)];
    }
}
