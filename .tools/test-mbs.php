<?php
require_once __DIR__ . '/i18n-test-support.php';
require_once __DIR__ . '/ref/harness.php';
/**
 * Prüfstand für MHUB_MbsProfessionalDriver (EMU Professional 3/75 TCP), 0.42.9.
 *
 *   php .tools/test-mbs.php
 *
 * Anlass: Forum #23 (21.12.2026). Die Wirkenergie steht beim EMU Professional als INT64 (vier Register, Wh); der Treiber las bis
 * 0.42.8 nur 32 Bit und bekam die obere Hälfte, also immer 0. Dieser Prüfstand arbeitet mit den echten Zahlen aus dem Beitrag
 * (Bezug 10 428 430 Wh, Lieferung 22 039 100 Wh, Wirkleistung −41 W) und einem Wert über 2^32, der nur mit 64 Bit stimmt.
 * Die Registerwerte kommen aus einer festen Tabelle statt aus den Mustern der Referenzläufe.
 */

/** Gateway-Client mit fester Registertabelle (Adresse => 16-Bit-Wert); fehlende Adressen antworten mit 0. */
function mbsClient(array $regs, array &$requests, bool $silent = false, array $failAt = []): MHUB_ModbusGatewayClient
{
    return new MHUB_ModbusGatewayClient(1, function (string $json) use ($regs, &$requests, $silent, $failAt): string {
        $req = json_decode($json, true);
        $requests[] = [$req['Function'], $req['Address'], $req['Quantity']];
        if ($silent || in_array($req['Address'], $failAt, true)) { return ''; }
        $data = '';
        for ($i = 0; $i < $req['Quantity']; $i++) { $data .= pack('n', $regs[$req['Address'] + $i] ?? 0); }
        return chr($req['Function']) . chr(strlen($data)) . $data;
    });
}
/** Ganzzahl (auch negativ) als n Register, höchstwertiges zuerst, ab $addr. */
function put(array &$regs, int $addr, int $value, int $words): void
{
    for ($i = 0; $i < $words; $i++) {
        $regs[$addr + $i] = ($value >> (16 * ($words - 1 - $i))) & 0xFFFF;
    }
}
function run(array $regs, array $groups = [], array $failAt = []): array
{
    $drv = new MHUB_MbsProfessionalDriver();
    $hub = new RefHub();
    $hub->groups = $groups;
    $req = [];
    $mb = mbsClient($regs, $req, false, $failAt);
    $fast = $drv->readFast($mb, $hub);
    $drv->readSlow($mb, $hub);
    $v = [];
    foreach ($hub->vars as $k => $x) { $v[$k] = $x[1]; }
    return ['fast' => $fast, 'vars' => $v, 'req' => array_map(fn($r) => implode('/', $r), $req)];
}
// Der Hub-Aufzeichner rundet auf neun gültige Stellen: relativer Vergleich.
function near($a, float $b): bool { return abs((float)$a - $b) <= max(1e-6, abs($b) * 1e-8); }

// ---------------------------------------------------------------------------
echo "1) Werte aus dem Forum (Björn, #23)\n";
$regs = [];
put($regs, 4201, 10428430, 4);     // Bezug, Wh
put($regs, 4281, 22039100, 4);     // Lieferung, Wh
put($regs, 4527, -41, 2);          // Wirkleistung gesamt, W
put($regs, 4567, 2301, 1); put($regs, 4568, 2312, 1); put($regs, 4569, 2294, 1);  // V/10
put($regs, 4626, 500, 1);          // Hz/10
$r = run($regs);
check('Lesen gelingt', $r['fast'] === true);
check('Bezug = 10428,43 kWh', near($r['vars']['energy_import'] ?? null, 10428.43), json_encode($r['vars']['energy_import'] ?? null));
check('Lieferung = 22039,10 kWh', near($r['vars']['energy_export'] ?? null, 22039.10), json_encode($r['vars']['energy_export'] ?? null));
check('Wirkleistung −41 W (Vorzeichen bleibt)', near($r['vars']['power_total'] ?? null, -41.0));
check('Mittlere Spannung aus drei Phasen', near($r['vars']['voltage_avg'] ?? null, (230.1 + 231.2 + 229.4) / 3));
check('Frequenz 50,0 Hz', near($r['vars']['frequency'] ?? null, 50.0));
check('Je Phase: Spannungen einzeln', near($r['vars']['u_l1_n'] ?? null, 230.1) && near($r['vars']['u_l2_n'] ?? null, 231.2) && near($r['vars']['u_l3_n'] ?? null, 229.4));
check('Energie wird mit VIER Registern je Zähler angefragt (Adresse 4201 und 4281)', in_array('3/4201/4', $r['req'], true) && in_array('3/4281/4', $r['req'], true), implode(' ', $r['req']));
check('Leistung und Spannung: Adressen 4527 (2 Register), 4567 (3), 4626 (1)', in_array('3/4527/2', $r['req'], true) && in_array('3/4567/3', $r['req'], true) && in_array('3/4626/1', $r['req'], true));

echo "\n2) Wert über 2^32 (nur mit 64 Bit richtig)\n";
$regs2 = $regs; put($regs2, 4201, 5000000000, 4);   // 5 000 000 kWh
$r = run($regs2);
check('5 000 000 000 Wh = 5 000 000 kWh', near($r['vars']['energy_import'] ?? null, 5000000.0), json_encode($r['vars']['energy_import'] ?? null));
$regs3 = $regs; put($regs3, 4201, 0x0001000000000000, 4);
$r = run($regs3);
check('Höchstes Wort wird nicht abgeschnitten (2^48 Wh)', near($r['vars']['energy_import'] ?? null, 281474976710.656), json_encode($r['vars']['energy_import'] ?? null));

echo "\n3) „Nicht vorhanden“ = kleinster Wert des Typs: nichts schreiben\n";
$regs4 = $regs;
put($regs4, 4201, PHP_INT_MIN, 4);
put($regs4, 4527, -2147483648, 2);
put($regs4, 4567, 0x8000, 1);
put($regs4, 4626, 0x8000, 1);
$r = run($regs4);
check('Energie Bezug fehlt: nicht geschrieben, Lieferung weiter geschrieben', !isset($r['vars']['energy_import']) && near($r['vars']['energy_export'] ?? null, 22039.10));
$regs5 = $regs; put($regs5, 4281, PHP_INT_MIN, 4);
$r5 = run($regs5);
check('Energie Lieferung fehlt: nicht geschrieben, Bezug weiter geschrieben', !isset($r5['vars']['energy_export']) && near($r5['vars']['energy_import'] ?? null, 10428.43));
check('Wirkleistung fehlt: nicht geschrieben (kein −2 147 483 648 W)', !isset($r['vars']['power_total']));
check('Spannung L1 fehlt: Mittelwert und L1 nicht geschrieben, L2/L3 weiter', !isset($r['vars']['voltage_avg']) && !isset($r['vars']['u_l1_n']) && isset($r['vars']['u_l2_n']) && isset($r['vars']['u_l3_n']));
check('Frequenz fehlt: nicht geschrieben', !isset($r['vars']['frequency']));
check('Die Verbindung gilt trotzdem als gut (das Gerät hat geantwortet)', ($r['vars']['connected'] ?? null) === true);

echo "\n4) Gruppen und Ausfall\n";
$r = run($regs, ['GroupVoltagePhase' => false]);
check('Gruppe „Spannung je Phase“ aus: keine Phasenspannungen', !isset($r['vars']['u_l1_n']) && !isset($r['vars']['u_l2_n']) && !isset($r['vars']['u_l3_n']));
$drv = new MHUB_MbsProfessionalDriver(); $hub = new RefHub(); $req = [];
$ok = $drv->readFast(mbsClient([], $req, true), $hub);
check('Keine Antwort: readFast meldet false, „Verbindung“ false, nichts sonst geschrieben', $ok === false && ($hub->vars['connected'][1] ?? null) === false && count($hub->vars) === 1);
$drv->readSlow(mbsClient([], $req, true), $hub);
check('Keine Antwort: readSlow schreibt keine Energie', !isset($hub->vars['energy_import']) && !isset($hub->vars['energy_export']));

echo "\n5) Strom und Wirkleistung je Phase (0.42.11)\n";
$regs6 = $regs;
put($regs6, 4521, 3900, 2); put($regs6, 4523, -1200, 2); put($regs6, 4525, 70000, 2);   // W, Leistung je Phase
put($regs6, 4591, 17345, 2); put($regs6, 4593, -5200, 2); put($regs6, 4595, 70000, 2);  // mA, Strom je Phase
$r = run($regs6);
check('Wirkleistung je Phase: Vorzeichen und Werte über 16 Bit bleiben', near($r['vars']['p_l1'] ?? null, 3900) && near($r['vars']['p_l2'] ?? null, -1200) && near($r['vars']['p_l3'] ?? null, 70000), json_encode($r['vars']));
check('Strom je Phase: mA werden zu A', near($r['vars']['i_l1'] ?? null, 17.345) && near($r['vars']['i_l2'] ?? null, -5.2) && near($r['vars']['i_l3'] ?? null, 70.0));
check('Anfragen: 4521 und 4591 mit je 6 Registern', in_array('3/4521/6', $r['req'], true) && in_array('3/4591/6', $r['req'], true), implode(' ', $r['req']));
$regs7 = $regs6; put($regs7, 4523, -2147483648, 2); put($regs7, 4591, -2147483648, 2);
$r = run($regs7);
check('„Nicht vorhanden“ je Phase: nur diese Phase bleibt ungeschrieben', !isset($r['vars']['p_l2']) && isset($r['vars']['p_l1'], $r['vars']['p_l3']) && !isset($r['vars']['i_l1']) && isset($r['vars']['i_l2'], $r['vars']['i_l3']));
$r = run($regs6, ['GroupCurrentPhase' => false]);
check('Gruppe „Strom je Phase“ aus: keine Ströme, keine Anfrage an 4591, Leistung je Phase bleibt', !isset($r['vars']['i_l1']) && !in_array('3/4591/6', $r['req'], true) && isset($r['vars']['p_l1']));
$r = run($regs6, ['GroupPowerPhase' => false]);
check('Gruppe „Wirkleistung je Phase“ aus: keine Phasenleistung, keine Anfrage an 4521, Ströme bleiben', !isset($r['vars']['p_l1']) && !in_array('3/4521/6', $r['req'], true) && isset($r['vars']['i_l1']));
$r = run($regs6, [], [4591, 4521]);
check('Antwortet nur der Phasenblock nicht: Lesen gilt, Verbindung gut, Gesamtwerte da, keine Phasenwerte', $r['fast'] === true && ($r['vars']['connected'] ?? null) === true && isset($r['vars']['power_total']) && !isset($r['vars']['i_l1']) && !isset($r['vars']['p_l1']));

echo "\n" . ($fails === 0 ? "ALLE PRÜFUNGEN BESTANDEN\n" : "$fails PRÜFUNG(EN) FEHLGESCHLAGEN\n");
exit($fails === 0 ? 0 : 1);
