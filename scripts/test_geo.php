<?php
// GeoLookupin testit keinotekoisella datalla: php scripts/test_geo.php
if (PHP_SAPI !== 'cli') exit("Aja komentoriviltä.\n");
require __DIR__ . '/../lib/GeoLookup.php';

$file = tempnam(sys_get_temp_dir(), 'geo');
$db = new PDO('sqlite:' . $file);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
GeoLookup::createSchema($db);

$insert = $db->prepare('INSERT INTO ranges VALUES (?, ?, ?, ?, ?)');
foreach ([
    ['ip2location', '10.0.0.0', '10.0.0.127', 'FI'],
    ['ip2location', '10.0.0.128', '10.0.0.191', 'SE'],
    ['ip2location', '10.0.0.192', '10.0.0.255', '-'],
    ['ip2location', '10.0.1.0', '10.0.1.255', '-'],
    ['dbip',        '10.0.0.0', '10.0.0.255', 'NO'],
    ['dbip',        '10.0.1.0', '10.0.1.255', 'DK'],
    ['dbip',        '10.0.2.0', '10.0.2.255', 'ZZ'],
    ['ip2location', '2001:db8::', '2001:db8:0:ffff:ffff:ffff:ffff:ffff', 'IE'],
    ['ip2location', '2001:db8:1::', '2001:db8:1:ffff:ffff:ffff:ffff:ffff', 'NL'],
    ['dbip',        '2001:db8::', '2001:db8:ffff:ffff:ffff:ffff:ffff:ffff', 'FR'],
] as [$source, $from, $to, $cc]) {
    $insert->bindValue(1, $source);
    $insert->bindValue(2, strpos($from, ':') === false ? 4 : 6, PDO::PARAM_INT);
    $insert->bindValue(3, inet_pton($from), PDO::PARAM_LOB);
    $insert->bindValue(4, inet_pton($to), PDO::PARAM_LOB);
    $insert->bindValue(5, $cc);
    $insert->execute();
}
$insert = $db = null;

$geo = new GeoLookup($file);
$failed = 0;

function check(string $name, $expected, $actual): void {
    global $failed;
    if ($expected === $actual) { echo "ok   $name\n"; return; }
    $failed++;
    echo "FAIL $name\n  odotettu: " . json_encode($expected) . "\n  saatu:    " . json_encode($actual) . "\n";
}

function summary(?array $r): ?array {
    if ($r === null) return null;
    return [$r['source'], array_column($r['countries'], 'share', 'cc')];
}

check('yksittäinen osoite', ['ip2location', ['FI' => 1.0]], summary($geo->find('10.0.0.5')));
check('alueen viimeinen osoite', ['ip2location', ['FI' => 1.0]], summary($geo->find('10.0.0.127')));
check('seuraavan alueen ensimmäinen', ['ip2location', ['SE' => 1.0]], summary($geo->find('10.0.0.128')));
check('CIDR usealla maalla ja tuntemattomalla osalla', ['ip2location', ['FI' => 0.5, 'SE' => 0.25]], summary($geo->find('10.0.0.0/24')));
check('CIDR alkaa alueen keskeltä', ['ip2location', ['FI' => 1.0]], summary($geo->find('10.0.0.64/26')));
check('isäntäbitit nollataan', ['ip2location', ['FI' => 0.5, 'SE' => 0.25]], summary($geo->find('10.0.0.200/24')));
check('varalähde, kun ensisijainen ei tunne', ['dbip', ['DK' => 1.0]], summary($geo->find('10.0.1.7')));
check('ZZ ja puuttuva ovat tuntemattomia', null, summary($geo->find('10.0.2.1')));
check('osoite alueiden ulkopuolella', null, summary($geo->find('192.0.2.1')));
check('IPv4 ei osu IPv6-alueisiin', null, summary($geo->find('32.1.13.184')));
check('IPv6-osoite', ['ip2location', ['IE' => 1.0]], summary($geo->find('2001:db8::1')));
check('IPv6-CIDR kahdella maalla', ['ip2location', ['IE' => 0.5, 'NL' => 0.5]], summary($geo->find('2001:db8::/47')));
check('IPv6-varalähde', ['dbip', ['FR' => 1.0]], summary($geo->find('2001:db8:5::1')));
check('lähteet erikseen', ['ip2location' => ['FI' => 1.0], 'dbip' => ['NO' => 1.0]], $geo->lookupSources('10.0.0.1'));
check('virheellinen syöte', null, $geo->find('ei-osoite'));
check('virheellinen prefiksi', null, $geo->find('10.0.0.0/33'));

$geo = null;
gc_collect_cycles();
@unlink($file);

echo $failed ? "$failed testi(ä) epäonnistui\n" : "Kaikki testit läpi\n";
exit($failed ? 1 : 0);
