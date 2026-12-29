<?php
require_once __DIR__ . '/i18n-test-support.php';
/**
 * Prüfstand SMA Speedwire (experimentell): MeterHubSpeedwireBridge (Zerleger, Empfang) + MHUB_SmaSpeedwireClient/-Driver
 * + Statuszeile und Bereitschaft im Hauptmodul.
 *
 *   php .tools/test-sma-speedwire.php    # 0 = alle Prüfungen bestanden
 *
 * Block 1 nutzt das Beispieltelegramm aus SMA „EMETER-Protocol-TI-en-10", Kapitel 4, Byte für Byte. Alle anderen
 * Telegramme sind nach der Beschreibung gebaut — NICHT von einem Gerät aufgezeichnet.
 * Widerspruch in der SMA-Beschreibung: Kapitel 3.3 nennt 0,1 W Auflösung, das Beispiel liest 0x2CBB aber als 11451 W.
 * Umgesetzt ist 0,1 W (so rechnet auch das Store-Modul von bumaas); am Gerät zu bestätigen.
 */
const VARIABLETYPE_BOOLEAN = 0; const VARIABLETYPE_INTEGER = 1; const VARIABLETYPE_FLOAT = 2; const VARIABLETYPE_STRING = 3;
const KR_READY = 10103; const IPS_KERNELMESSAGE = 10100; const IM_CHANGESTATUS = 10505;

class IPSModule
{
    use I18nStub;
    public $InstanceID;
    public $status = 0;
    public $uff = [];
    protected $defs = [];
    public function __construct($id = 0) { $this->InstanceID = $id; }
    public function Create() {}
    public function ApplyChanges() {}
    public function SetStatus($s) { $this->status = $s; }
    public function SendDebug($a, $b, $c) {}
    public function RegisterMessage($sender, $msg) {}
    public function UnregisterMessage($sender, $msg) {}
    public function RegisterTimer($n, $i, $s) {}
    public function SetVisualizationType($t) {}
    public function UpdateFormField($f, $p, $v) { $this->uff[$f][$p] = $v; }
    public function RegisterPropertyString($n, $v)  { $this->defs[$n] = $v; }
    public function RegisterPropertyInteger($n, $v) { $this->defs[$n] = $v; }
    public function RegisterPropertyBoolean($n, $v) { $this->defs[$n] = $v; }
    public function RegisterPropertyFloat($n, $v)   { $this->defs[$n] = $v; }
    public function ReadPropertyString($n)  { return (string)($GLOBALS['PROP'][$this->InstanceID][$n] ?? $this->defs[$n] ?? ''); }
    public function ReadPropertyInteger($n) { return (int)($GLOBALS['PROP'][$this->InstanceID][$n] ?? $this->defs[$n] ?? 0); }
    public function ReadPropertyBoolean($n) { return (bool)($GLOBALS['PROP'][$this->InstanceID][$n] ?? $this->defs[$n] ?? false); }
    public function ReadPropertyFloat($n)   { return (float)($GLOBALS['PROP'][$this->InstanceID][$n] ?? $this->defs[$n] ?? 0.0); }
    public function RegisterAttributeString($n, $v)  { $this->defs['@' . $n] = $v; }
    public function RegisterAttributeInteger($n, $v) { $this->defs['@' . $n] = $v; }
    public function RegisterAttributeBoolean($n, $v) { $this->defs['@' . $n] = $v; }
    public function ReadAttributeString($n)  { return (string)($GLOBALS['ATTR'][$this->InstanceID][$n] ?? $this->defs['@' . $n] ?? ''); }
    public function ReadAttributeInteger($n) { return (int)($GLOBALS['ATTR'][$this->InstanceID][$n] ?? $this->defs['@' . $n] ?? 0); }
    public function WriteAttributeString($n, $v)  { $GLOBALS['ATTR'][$this->InstanceID][$n] = $v; }
    public function WriteAttributeInteger($n, $v) { $GLOBALS['ATTR'][$this->InstanceID][$n] = $v; }
    public function GetBuffer($k) { return $GLOBALS['BUF'][$this->InstanceID][$k] ?? ''; }
    public function SetBuffer($k, $v) { $GLOBALS['BUF'][$this->InstanceID][$k] = $v; }
}
$GLOBALS['BUF'] = []; $GLOBALS['INST'] = []; $GLOBALS['PROP'] = []; $GLOBALS['ATTR'] = [];
function IPS_GetInstance($id) { return $GLOBALS['INST'][$id]; }
function IPS_InstanceExists($id) { return isset($GLOBALS['INST'][$id]); }
function IPS_GetInstanceListByModuleID($g) { return array_keys(array_filter($GLOBALS['INST'], fn($i) => ($i['module'] ?? '') === $g)); }
function IPS_GetName($id) { return 'Instanz ' . $id; }
function IPS_SemaphoreEnter($n, $t) { return true; }
function IPS_SemaphoreLeave($n) { return true; }
function IPS_GetChildrenIDs($id) { return []; }  // keine Variablen: die Werte selbst prüft Block 4

require_once dirname(__DIR__) . '/MeterHub/module.php';
require_once getenv('MHUBS_MODULE') ?: dirname(__DIR__) . '/MeterHubSpeedwireBridge/module.php';
MHUB_Text::set(function (string $t): string { return i18n_tr($t); });
function MHUBS_GetDevice($id, $serial) { return $GLOBALS['BRIDGES'][$id]->GetDevice($serial); }

$fails = 0;
function check($label, $cond, $detail = '')
{
    global $fails;
    if ($cond) { echo "  ok    $label\n"; } else { $fails++; echo "  FEHLT $label" . ($detail !== '' ? "  ($detail)" : '') . "\n"; }
}
$near = fn($a, $b) => $a !== null && abs($a - $b) < 0.001;

/** Telegramm nach Beschreibung: $values = ['<Kanal>.<Größe>.<Art>' => Rohwert]. */
function telegram(array $values, int $serial = 3001234567, int $protocol = 0x6069): string
{
    $data = '';
    foreach ($values as $key => $raw) {
        [$ch, $idx, $type] = array_map('intval', explode('.', $key));
        $data .= pack('CCCC', $ch, $idx, $type, 0) . ($type === 8 ? pack('J', $raw) : pack('N', $raw));
    }
    $body = pack('nnNN', $protocol, 372, $serial, 12345) . $data;
    return "SMA\0" . pack('nnNnn', 4, 0x02A0, 1, strlen($body), 0x0010) . $body . pack('N', 0);
}
$full = [
    '0.1.4' => 0, '0.1.8' => 3600000 * 1000 + 1800000, '0.2.4' => 23456, '0.2.8' => 3600000 * 250,
    '0.3.4' => 100, '0.4.4' => 0, '0.13.4' => 987, '0.14.4' => 49987,
    '0.21.4' => 0, '0.22.4' => 10000, '0.21.8' => 3600000 * 100, '0.22.8' => 3600000 * 20, '0.31.4' => 4567, '0.32.4' => 230100,
    '0.41.4' => 5000, '0.42.4' => 0, '0.51.4' => 2000, '0.52.4' => 231200, '0.61.4' => 0, '0.62.4' => 18456, '0.71.4' => 8000, '0.72.4' => 229300,
    '144.0.0' => 0x02030452,
];

echo "1) Beispieltelegramm aus der SMA-Beschreibung (Kapitel 4)\n";
$example = hex2bin('534d4100' . '000402a0' . '00000001' . '002c0010' . '6069' . '010e' . '00000102' . '0034a87d'
    . '01010800' . '000000478daca560' . '01020800' . '0000005d5c5a1810' . '01020400' . '00002cbb' . '00000000');
$p = MHUBS_Emeter::parse($example);
check('erkannt', $p !== null);
check('SUSy-ID 270, Seriennummer 258', ($p['susy'] ?? 0) === 270 && ($p['serial'] ?? 0) === 258, json_encode($p));
check('Zähler Bezug 85366,55 kWh', $near($p['values']['1.8'] ?? null, 85366.55), json_encode($p['values'] ?? null));
check('Zähler Einspeisung 111383,713 kWh', $near($p['values']['2.8'] ?? null, 111383.713));
check('Leistung Einspeisung 0x2CBB bei 0,1 W = 1145,1 W', $near($p['values']['2.4'] ?? null, 1145.1));

echo "\n2) Vollständiges Telegramm: Skalierung, Phasen, Software-Version mittendrin, fremde Telegramme\n";
$mid = array_slice($full, 0, 6, true) + ['144.0.0' => 0x02030452] + array_slice($full, 6, null, true);
$p = MHUBS_Emeter::parse(telegram($mid));
$v = $p['values'] ?? [];
check('Seriennummer > 2^31 bleibt positiv', ($p['serial'] ?? 0) === 3001234567, (string)($p['serial'] ?? 0));
check('Leistungen in W', $near($v['2.4'] ?? null, 2345.6) && $near($v['22.4'] ?? null, 1000.0) && $near($v['41.4'] ?? null, 500.0) && $near($v['62.4'] ?? null, 1845.6), json_encode($v));
check('Zähler in kWh', $near($v['1.8'] ?? null, 1000.5) && $near($v['2.8'] ?? null, 250.0) && $near($v['21.8'] ?? null, 100.0));
check('Spannung/Strom je Phase in V/A', $near($v['32.4'] ?? null, 230.1) && $near($v['52.4'] ?? null, 231.2) && $near($v['72.4'] ?? null, 229.3) && $near($v['31.4'] ?? null, 4.567) && $near($v['71.4'] ?? null, 8.0));
check('Leistungsfaktor und Frequenz in Tausendsteln, auch nach der Software-Version', $near($v['13.4'] ?? null, 0.987) && $near($v['14.4'] ?? null, 49.987));
check('Blindleistung in 0,1 var', $near($v['3.4'] ?? null, 10.0));
check('anderes Protokoll (0x6065) → null', MHUBS_Emeter::head(telegram($full, 1, 0x6065)) === null);
check('Müll und zu kurz → null', MHUBS_Emeter::parse('SMA') === null && MHUBS_Emeter::parse(str_repeat("\0", 60)) === null);
check('leeres Telegramm (nur Absender) → null', MHUBS_Emeter::parse(telegram([])) === null);
check('abgeschnittenes Telegramm wirft nicht und liefert nur Vollständiges', ($x = MHUBS_Emeter::parse(substr(telegram($full), 0, 58))) !== null && !isset($x['values']['2.8']), json_encode($x));
$other = MHUBS_Emeter::parse(telegram(['0.1.4' => 10, '1.1.4' => 99990]));
check('Kanal 0 gewinnt, ein zusätzlicher Kanal wird nicht untergemischt', $near($other['values']['1.4'] ?? null, 1.0), json_encode($other['values'] ?? null));

echo "\n3) Brücke: Empfang (UTF-8-kodiert und hexadezimal), Geräteauswahl, Fehlerfälle\n";
$BG = '{1D59CF46-3386-4A9D-A707-19742E592081}';
$GLOBALS['INST'][700] = ['module' => $BG, 'ConnectionID' => 701, 'InstanceStatus' => 102];
$GLOBALS['INST'][701] = ['module' => 'mcast', 'ConnectionID' => 0, 'InstanceStatus' => 102];
$bridge = new MeterHubSpeedwireBridge(700);
$bridge->Create();
$bridge->ApplyChanges();
$GLOBALS['BRIDGES'][700] = $bridge;
check('Status aktiv', $bridge->status === 102);
$cfg = json_decode($bridge->GetConfigurationForParent(), true);
check('Vorgaben für den Socket: Port 9522, Multicast 239.12.255.254', $cfg['BindPort'] === 9522 && $cfg['MulticastIP'] === '239.12.255.254');
$dev = fn(string $s = '') => json_decode($bridge->GetDevice($s), true);
check('noch nichts empfangen → no_message', $dev()['error'] === 'no_message');
$utf8 = fn(string $raw) => json_encode(['DataID' => '{7A1272A4-CBDB-46EF-BFC6-DCF4A53D2FC7}', 'Buffer' => mb_convert_encoding($raw, 'UTF-8', 'ISO-8859-1')]);
$bridge->ReceiveData($utf8(telegram($full)));
$d = $dev();
check('UTF-8-kodiertes Paket angekommen', ($d['ok'] ?? false) && $d['serial'] === 3001234567 && $near($d['values']['32.4'], 230.1), json_encode($d));
$bridge->ReceiveData(json_encode(['Buffer' => bin2hex(telegram(['0.1.4' => 5000, '0.2.4' => 0], 42))]));
$d = $dev('42');
check('hexadezimales Paket eines zweiten Geräts angekommen', ($d['ok'] ?? false) && $near($d['values']['1.4'], 500.0), json_encode($d));
$d = $dev();
check('zwei Geräte ohne Seriennummer → several samt Liste', ($d['error'] ?? '') === 'several' && $d['serials'] === [3001234567, 42], json_encode($d));
check('unbekannte Seriennummer', $dev('999')['error'] === 'unknown_serial');
$GLOBALS['INST'][701]['InstanceStatus'] = 104;
check('Socket inaktiv → parent_inactive', $dev('42')['error'] === 'parent_inactive');
$GLOBALS['INST'][701]['InstanceStatus'] = 102;
$GLOBALS['INST'][700]['ConnectionID'] = 0;
check('nicht verbunden → not_connected', $dev('42')['error'] === 'not_connected');
$GLOBALS['INST'][700]['ConnectionID'] = 701;
$form = json_decode($bridge->GetConfigurationForm(), true);
check('Formular listet beide Geräte', count($form['elements'][2]['values']) === 2);

echo "\n4) Treiber: Werte, Vorzeichen, Gruppen, Zählerstände\n";
class FakeHub
{
    public $v = [];
    public $groups = [];
    public function GroupActive(string $g): bool { return in_array($g, $this->groups, true); }
    public function SetVarFloat($id, $x) { $this->v[$id] = (float)$x; }
    public function SetVarBool($id, $x) { $this->v[$id] = (bool)$x; }
    public function SetVarEnergykWh($id, $x) { $this->v[$id] = (float)$x; }
}
$driver = new MHUB_SmaSpeedwireDriver();
$client = new MHUB_SmaSpeedwireClient(700, '3001234567');
$hub = new FakeHub();
check('readFast gelingt', $driver->readFast($client, $hub) === true && $hub->v['connected'] === true);
check('Einspeisung ist negativ', $near($hub->v['power_total'] ?? null, -2345.6), json_encode($hub->v));
check('ohne Gruppen keine Zusatzwerte', !isset($hub->v['p_l1'], $hub->v['u_l1_n'], $hub->v['voltage_avg']));
$driver->readSlow($client, $hub);
check('Zählerstände Bezug/Einspeisung', $near($hub->v['energy_import'] ?? null, 1000.5) && $near($hub->v['energy_export'] ?? null, 250.0));
check('ohne Gruppe keine Zähler je Phase', !isset($hub->v['energy_import_l1']));
$hub = new FakeHub();
$hub->groups = array_keys($driver->getOptionalGroups());
$driver->readFast($client, $hub);
$driver->readSlow($client, $hub);
check('Leistung je Phase mit Vorzeichen', $near($hub->v['p_l1'] ?? null, -1000.0) && $near($hub->v['p_l2'] ?? null, 500.0) && $near($hub->v['p_l3'] ?? null, -1845.6), json_encode($hub->v));
check('Spannung/Strom je Phase und Mittelwerte', $near($hub->v['u_l2_n'] ?? null, 231.2) && $near($hub->v['i_l3'] ?? null, 8.0) && $near($hub->v['voltage_avg'] ?? null, 230.2) && $near($hub->v['current_avg'] ?? null, (4.567 + 2.0 + 8.0) / 3));
check('Frequenz und Leistungsfaktor', $near($hub->v['frequency'] ?? null, 49.987) && $near($hub->v['pf_total'] ?? null, 0.987));
check('Zähler je Phase (nur was gesendet wurde)', $near($hub->v['energy_import_l1'] ?? null, 100.0) && $near($hub->v['energy_export_l1'] ?? null, 20.0) && !isset($hub->v['energy_import_l2']));
$idents = array_column($driver->getBaseVars(), 0);
foreach ($driver->getOptionalGroups() as $g) { $idents = array_merge($idents, array_column($g['vars'], 0)); }
check('jeder geschriebene Wert ist als Variable definiert', array_diff(array_keys($hub->v), $idents) === [], implode(',', array_diff(array_keys($hub->v), $idents)));
$GLOBALS['BUF'][700]['dev_3001234567'] = json_encode(['rx' => time() - 61, 'susy' => 372, 'values' => ['1.4' => 1.0]]);
$hub = new FakeHub();
check('61 s ohne Telegramm → nicht verbunden', $driver->readFast($client, $hub) === false && $hub->v === ['connected' => false] && str_contains($client->getLastError(), '61'), $client->getLastError());

echo "\n5) Hauptmodul: Brücke selbst finden, Statuszeile, Bereitschaft\n";
$call = fn($o, string $m, ...$a) => (new ReflectionMethod($o, $m))->invoke($o, ...$a);
$HUB = '{BAB8E05C-9150-43B9-9F2B-E5215FA54F0A}';
$GLOBALS['INST'][800] = ['module' => $HUB, 'ConnectionID' => 0, 'InstanceStatus' => 102];
$GLOBALS['PROP'][800] = ['Meter' => 'sma_speedwire'];
$mh = new MeterHub(800);
$mh->Create();
check('ohne Auswahl wird die einzige Brücke genommen', $call($mh, 'SpeedwireBridgeID', 0) === 700 && $call($mh, 'ConnectionConfigured') === true);
check('keine IP-Adresse, kein Modbus', $call($mh, 'UsesIpAddress') === false && $call($mh, 'UsesModbus') === false);
$line = $call($mh, 'SpeedwireStatusLine', 0, '42');
check('Statuszeile ✅ mit Seriennummer', str_contains($line, '✅') && str_contains($line, '42') && str_contains($line, 'Instanz 700'), $line);
$line = $call($mh, 'SpeedwireStatusLine', 0, '');
check('mehrere Geräte: Statuszeile nennt die Seriennummern', str_contains($line, '⚠️') && str_contains($line, '3001234567, 42'), $line);
check('TestConnection-Client ist der Speedwire-Client', $call($mh, 'GetTransport') instanceof MHUB_SmaSpeedwireClient);
$GLOBALS['INST'][702] = ['module' => $BG, 'ConnectionID' => 0, 'InstanceStatus' => 104];
check('zwei Brücken ohne Auswahl → nicht bereit, ⛔', $call($mh, 'ConnectionConfigured') === false && str_contains($call($mh, 'SpeedwireStatusLine', 0, ''), '⛔'));
check('mit Auswahl wieder bereit', $call($mh, 'SpeedwireBridgeID', 700) === 700);
check('gelöschte Brücke → ⛔ mit Nummer', str_contains($line = $call($mh, 'SpeedwireStatusLine', 999, ''), '⛔') && str_contains($line, '999'), $line);
$mh->OnChangeSpeedwire(700, '42');
check('Eingabe im Formular aktualisiert die Zeile', str_contains((string)($mh->uff['SmaStatusLine']['caption'] ?? ''), '✅'));
$GLOBALS['PROP'][800] = ['Meter' => 'sma_speedwire', 'Active' => true, 'SmaBridgeID' => 700, 'SmaSerial' => '999'];
$msg = (string)$mh->TestConnection();
check('Verbindungstest nennt den Grund statt IP/Port/Unit-ID', str_contains($msg, '999') && !str_contains($msg, 'Unit-ID') && !str_contains($msg, 'Port'), $msg);
$mh->uff = [];
$mh->OnChangeMeter('sma_speedwire');
check('Zählerwahl: SMA-Felder sichtbar, IP/Port/Unit-ID/MQTT verborgen', ($mh->uff['SmaBridgeID']['visible'] ?? null) === true && $mh->uff['SmaStatusLine']['visible'] === true
    && $mh->uff['Host']['visible'] === false && $mh->uff['Host']['validate'] === '' && $mh->uff['Port']['visible'] === false && $mh->uff['UnitId']['visible'] === false && $mh->uff['MqttTopic']['visible'] === false);
$mh->OnChangeMeter('siemens_pac2200');
check('zurück auf Modbus: SMA-Felder verborgen', ($mh->uff['SmaBridgeID']['visible'] ?? null) === false && $mh->uff['Host']['visible'] === true);

echo "\n" . ($fails === 0 ? "ALLE PRÜFUNGEN BESTANDEN\n" : "$fails PRÜFUNG(EN) FEHLGESCHLAGEN\n");
exit($fails === 0 ? 0 : 1);
