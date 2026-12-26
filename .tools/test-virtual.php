<?php
require_once __DIR__ . '/i18n-test-support.php';
/**
 * Prüfstand für die Brücke MeterHub → MeterHubVirtual.
 * Bildet so viel IP-Symcon nach, dass CreateVirtual() und ScanMeters() wirklich
 * laufen — ein Syntaxcheck hätte den letzten Laufzeitfehler hier nicht gefunden.
 */

const VARIABLETYPE_BOOLEAN = 0;
const VARIABLETYPE_INTEGER = 1;
const VARIABLETYPE_FLOAT = 2;
const VARIABLETYPE_STRING = 3;
const KR_READY = 104;
const VARIABLE_PRESENTATION_LEGACY = '{4153A8D4-5C33-C65F-C1F3-7B61AAF99B1C}';
const IPS_KERNELMESSAGE = 10603;
$GLOBALS['RUNLEVEL'] = KR_READY;
function IPS_GetKernelRunlevel() { return $GLOBALS['RUNLEVEL']; }

$GLOBALS['OBJ'] = [];      // id => ObjectType/ObjectIdent/ObjectName/ParentID
$GLOBALS['VAR'] = [];      // id => VariableType/Profile/Updated
$GLOBALS['VAL'] = [];
$GLOBALS['PROP'] = [];     // iid => name => wert
$GLOBALS['INSTMOD'] = [];  // iid => GUID
$GLOBALS['MODOBJ'] = [];   // iid => PHP-Objekt
$GLOBALS['NEXTID'] = 9000;
$GLOBALS['FORMFIELDS'] = [];

function obj($id, $type, $name, $parent, $ident = '') {
    $GLOBALS['OBJ'][$id] = ['ObjectType' => $type, 'ObjectIdent' => $ident, 'ObjectName' => $name, 'ParentID' => $parent, 'ObjectPosition' => 0];
    return $id;
}

// Objektbaum-Modus (0.25.0): Meldungs-Konstanten live an Dietmars Anlage
// abgelesen (11.09.2026), Links als ObjectType 6.
const OM_UNREGISTER = 10402;
const OM_CHANGENAME = 10404;
const OM_CHANGEPOSITION = 10408;
const OM_CHILDADDED = 10412;
const OM_CHILDREMOVED = 10413;
const LM_CHANGETARGET = 11003;
$GLOBALS['LINKS'] = [];
function IPS_CreateLink() {
    $id = $GLOBALS['NEXTID']++;
    obj($id, 6, 'Verknüpfung', 0);
    $GLOBALS['LINKS'][$id] = 0;
    return $id;
}
function IPS_SetLinkTargetID($id, $t) { $GLOBALS['LINKS'][$id] = $t; return true; }
function IPS_GetLink($id) { return isset($GLOBALS['LINKS'][$id]) ? ['TargetID' => $GLOBALS['LINKS'][$id]] : false; }
function IPS_DeleteLink($id) { unset($GLOBALS['OBJ'][$id], $GLOBALS['LINKS'][$id]); return true; }
// Bisherige Blöcke 1–34 prüfen die Tabellen-Mitglieder. Seit 0.25.0 startet
// eine Instanz ohne Tabellenzeilen im Objektbaum-Modus — die alten Blöcke
// halten deshalb ausdrücklich an der Tabelle fest (MemberSource='list');
// Block 35 schaltet das ab und prüft den echten Standard.
$GLOBALS['LEGACY_LIST'] = true;
function vari($id, $name, $parent, $ident, $profile, $value, $age = 0, $type = 2, $action = 0) {
    obj($id, 2, $name, $parent, $ident);
    // $type: 0=Bool 1=Int 2=Float; $action > 0 = Variable hat eine Aktion
    // (Schaltaktor) — beides für die Schaltgruppen-Prüfungen (Block 34).
    $GLOBALS['VAR'][$id] = ['VariableType' => $type, 'VariableProfile' => $profile,
                            'VariableCustomProfile' => '', 'VariableUpdated' => time() - $age,
                            'VariableAction' => $action, 'VariableCustomAction' => 0];
    $GLOBALS['VAL'][$id] = $value;
    return $id;
}

function IPS_ObjectExists($id)    { return isset($GLOBALS['OBJ'][$id]); }
function IPS_InstanceExists($id)  { return isset($GLOBALS['INSTMOD'][$id]); }
function IPS_VariableExists($id)  { return isset($GLOBALS['VAR'][$id]); }
function IPS_GetObject($id)       { return $GLOBALS['OBJ'][$id] ?? null; }
function IPS_GetVariable($id)     { return $GLOBALS['VAR'][$id] ?? false; }
function IPS_GetName($id)         { return $GLOBALS['OBJ'][$id]['ObjectName'] ?? ('#' . $id); }
function IPS_GetParent($id)       { return $GLOBALS['OBJ'][$id]['ParentID'] ?? 0; }
function IPS_SetName($id, $n)     { $GLOBALS['OBJ'][$id]['ObjectName'] = $n; }
function IPS_SetParent($id, $p)   { $GLOBALS['OBJ'][$id]['ParentID'] = $p; }
function IPS_SetIdent($id, $i)    { $GLOBALS['OBJ'][$id]['ObjectIdent'] = $i; }
function IPS_SetPosition($id, $p) { $GLOBALS['OBJ'][$id]['ObjectPosition'] = $p; }
function IPS_SetInfo($id, $text)  { $GLOBALS['OBJ'][$id]['ObjectInfo'] = $text; }
function IPS_GetVariableList()    { return array_keys($GLOBALS['VAR']); }
function IPS_GetVariablePresentation($id) {
    if (!empty($GLOBALS['PRES_THROWS'])) { throw new \Error('Funktion nicht verfügbar'); }
    $GLOBALS['PRES_CALLS'] = ($GLOBALS['PRES_CALLS'] ?? 0) + 1;
    return $GLOBALS['PRES_RESOLVED'][$id] ?? [];
}
function GetValue($id)            { return $GLOBALS['VAL'][$id] ?? 0; }
function SetValueFloat($id, $v)   { $GLOBALS['VAL'][$id] = $v; }
function SetValueInteger($id, $v) { $GLOBALS['VAL'][$id] = (int)$v; }
function SetValueBoolean($id, $v) { $GLOBALS['VAL'][$id] = (bool)$v; }
// Globale Aktions-Auslösung (Symcon-Kernfunktion): schaltet die Ziel-
// variable eines Aktors — im Prüfstand schlicht der Wert.
function RequestAction($id, $v)   { $GLOBALS['VAL'][$id] = $v; $GLOBALS['REQUESTED'][] = [$id, $v]; return true; }

function IPS_GetChildrenIDs($id) {
    $out = [];
    foreach ($GLOBALS['OBJ'] as $k => $o) { if ($o['ParentID'] == $id) { $out[] = $k; } }
    return $out;
}
function IPS_GetObjectIDByIdent($ident, $parent) {
    foreach (IPS_GetChildrenIDs($parent) as $c) {
        if ($GLOBALS['OBJ'][$c]['ObjectIdent'] === $ident) { return $c; }
    }
    return false;
}
function IPS_CreateVariable($t) {
    $id = $GLOBALS['NEXTID']++;
    obj($id, 2, 'neu', 0);
    $GLOBALS['VAR'][$id] = ['VariableType' => $t, 'VariableProfile' => '', 'VariableCustomProfile' => '', 'VariableUpdated' => time()];
    $GLOBALS['VAL'][$id] = 0;
    return $id;
}
function IPS_SetVariableCustomProfile($id, $p) { $GLOBALS['VAR'][$id]['VariableCustomProfile'] = $p; }
function IPS_DeleteVariable($id) { unset($GLOBALS['OBJ'][$id], $GLOBALS['VAR'][$id]); }
foreach (['KL_MESSAGE' => 101, 'KL_WARNING' => 104, 'KL_ERROR' => 103, 'KL_NOTIFY' => 102, 'KL_DEBUG' => 100, 'KL_CUSTOM' => 105] as $c => $v) { if (!defined($c)) { define($c, $v); } }
function IPS_CreateCategory() { $GLOBALS['CATEGORIES_CREATED']++; $id = $GLOBALS['NEXTID']++; obj($id, 0, 'neu', 0); return $id; }
function IPS_DeleteCategory($id) { unset($GLOBALS['OBJ'][$id]); }
$GLOBALS['CATEGORIES_CREATED'] = 0;
// Echte, zustandsbehaftete Profil-Registry (statt fixer Whitelist) — nötig,
// um zu verifizieren, dass ensureSharedProfile() ein bereits vorhandenes
// Profil NICHT überschreibt (Verbund-Konvention: kein Eigentümer-Modul).
$GLOBALS['PROFILES'] = [
    'MHB.W'   => ['Digits' => 0, 'Suffix' => ' W'],
    'MHB.kWh' => ['Digits' => 1, 'Suffix' => ' kWh'],
    'MHB.A'   => ['Digits' => 1, 'Suffix' => ' A'],
];
function IPS_VariableProfileExists($n) { return isset($GLOBALS['PROFILES'][$n]); }
function IPS_GetVariableProfile($n) { return $GLOBALS['PROFILES'][$n] ?? ['Suffix' => '']; }
function IPS_CreateVariableProfile($n, $t) { $GLOBALS['PROFILES'][$n] = $GLOBALS['PROFILES'][$n] ?? ['Digits' => 0, 'Suffix' => '']; }
function IPS_SetVariableProfileDigits($n, $d) { $GLOBALS['PROFILES'][$n]['Digits'] = $d; }
function IPS_SetVariableProfileText($n, $a, $b) { $GLOBALS['PROFILES'][$n]['Suffix'] = $b; }
function IPS_SetVariableProfileIcon($n, $i) { $GLOBALS['PROFILES'][$n]['Icon'] = $i; }
function IPS_SetVariableProfileAssociation($n, $v, $name, $icon, $color) { $GLOBALS['PROFILES'][$n]['Assoc'][$v] = $name; }
function IPS_GetInstanceListByModuleID($guid) {
    $out = [];
    foreach ($GLOBALS['INSTMOD'] as $iid => $g) { if ($g === $guid) { $out[] = $iid; } }
    return $out;
}
function IPS_GetInstance($iid) {
    return ['ModuleInfo' => ['ModuleID' => $GLOBALS['INSTMOD'][$iid] ?? ''], 'InstanceStatus' => $GLOBALS['INSTSTATUS'][$iid] ?? 102];
}
// Modul-Präfix für die Vertragserkennung (ContractMetersOf(), 0.26.1) plus
// ein ChargerHub-artiger Testvertrag.
$GLOBALS['MODULES'] = [];
function IPS_GetModule($guid) { return $GLOBALS['MODULES'][$guid] ?? ['ModuleID' => $guid, 'Prefix' => '']; }
function TESTCHUB_GetFunctions($iid) { return $GLOBALS['CONTRACT'][$iid] ?? []; }
function IPS_CreateInstance($guid) {
    $id = $GLOBALS['NEXTID']++;
    // Bestandsinstanzen: die Verdichtung steht gespeichert AN (so war der Standard seit 31.08.2026,
    // der Wert liegt in jeder Instanzkonfiguration). Neue Instanzen mit Standard „aus" bildet
    // Block 58 gesondert nach.
    $GLOBALS['PROP'][$id]['AutoCompactionPower'] = true;
    $GLOBALS['PROP'][$id]['AutoCompactionEnergy'] = true;
    obj($id, 1, 'neue Instanz', 0);
    $GLOBALS['INSTMOD'][$id] = $guid;
    return $id;
}
function IPS_SetProperty($iid, $n, $v) { $GLOBALS['PROP'][$iid][$n] = $v; }
function IPS_GetProperty($iid, $n)     { return $GLOBALS['PROP'][$iid][$n] ?? ''; }
function IPS_ApplyChanges($iid) {
    // Das ist der eigentliche Integrationstest: Die frisch erzeugte
    // Formel muss vom Zielmodul auch akzeptiert werden.
    if ($GLOBALS['INSTMOD'][$iid] === '{ADF18291-2E60-4354-92F5-B96863C127C8}') {
        $m = new MeterHubVirtual($iid);
        $m->Create();
        $GLOBALS['MODOBJ'][$iid] = $m;
        $m->ApplyChanges();
    }
}
function AC_SetLoggingStatus($a, $b, $c) { if ($c) { $GLOBALS['ARCHIVED'][$b] = true; } else { unset($GLOBALS['ARCHIVED'][$b]); } }
function AC_SetAggregationType($a, $vid, $type) { $GLOBALS['AGGTYPE'][$vid] = $type; }
function AC_GetAggregationType($a, $vid) { return $GLOBALS['AGGTYPE'][$vid] ?? 0; }
function AC_ReAggregateVariable($ac, $vid) { if (!empty($GLOBALS['AGG_FAIL'])) { return false; } $GLOBALS['REAGG'][] = $vid; return true; }
// Bildet Sepps zweiten Fund vom 01.09.2026 nach ("Verdichtungseinträge, die
// näher an der Gegenwart sind, müssen lockerer als die vorherigen sein"),
// live an Dietmars Archiv nachgestellt: der Verdichtungstyp darf mit
// wachsendem Monats-Offset nie wieder feiner werden. $GLOBALS['COMPACTION']
// bleibt als reines Aufruf-Protokoll bestehen (viele bestehende Prüfungen
// verlassen sich darauf) — $GLOBALS['COMPACTION_STATE'] bildet zusätzlich den
// tatsächlichen Archiv-Zustand je Variable nach, inkl. der beiden echten
// IPS-Warnungen als PHP-Warnung (durch @ im Modulcode unterdrückt).
function AC_SetCompaction($a, $vid, $offset, $type) {
    $GLOBALS['COMPACTION'][$vid][] = [$offset, $type];
    $state = $GLOBALS['COMPACTION_STATE'][$vid] ?? [];
    if ($type === -1) {
        if (!array_key_exists($offset, $state)) {
            trigger_error('Der zu löschende Verdichtungseintrag wurde nicht gefunden', E_USER_WARNING);
            return false;
        }
        unset($state[$offset]);
        $GLOBALS['COMPACTION_STATE'][$vid] = $state;
        return true;
    }
    foreach ($state as $existOffset => $existType) {
        if (($existOffset < $offset && $existType > $type) || ($existOffset > $offset && $existType < $type)) {
            trigger_error('Verdichtungseinträge, die näher an der Gegenwart sind, müssen lockerer als die vorherigen sein', E_USER_WARNING);
            return false;
        }
    }
    $state[$offset] = $type;
    $GLOBALS['COMPACTION_STATE'][$vid] = $state;
    return true;
}
function AC_GetCompaction($a, $vid) {
    $out = [];
    foreach (($GLOBALS['COMPACTION_STATE'][$vid] ?? []) as $offset => $type) {
        $out[] = ['MonthOffset' => $offset, 'CompactionType' => $type];
    }
    return $out;
}
function AC_GetLoggingStatus($a, $vid) { return isset($GLOBALS['ARCHIVED'][$vid]); }

class IPSModule
{
    use I18nStub;
    public $InstanceID;
    protected $defs = [];
    public function __construct($id) {
        $this->InstanceID = $id;
        if ($GLOBALS['LEGACY_LIST'] && !isset($GLOBALS['PROP'][$id]['MemberSource'])) {
            $GLOBALS['PROP'][$id]['MemberSource'] = 'list';
        }
    }
    public function Create() {}
    public function Destroy() {}
    public function ApplyChanges() {}
    protected function ConnectParent($guid) {}
    protected function RegisterPropertyString($n, $v)  { $this->defs[$n] = $v; }
    protected function RegisterPropertyInteger($n, $v) { $this->defs[$n] = $v; }
    protected function RegisterPropertyBoolean($n, $v) { $this->defs[$n] = $v; }
    protected function RegisterPropertyFloat($n, $v)   { $this->defs[$n] = $v; }
    public function ReadPropertyString($n)  { return (string)($GLOBALS['PROP'][$this->InstanceID][$n] ?? $this->defs[$n] ?? ''); }
    public function ReadPropertyInteger($n) { return (int)($GLOBALS['PROP'][$this->InstanceID][$n] ?? $this->defs[$n] ?? 0); }
    public function ReadPropertyBoolean($n) { return (bool)($GLOBALS['PROP'][$this->InstanceID][$n] ?? $this->defs[$n] ?? false); }
    public function ReadPropertyFloat($n)   { return (float)($GLOBALS['PROP'][$this->InstanceID][$n] ?? $this->defs[$n] ?? 0.0); }
    protected function RegisterTimer($n, $i, $s) {}
    protected function SetTimerInterval($n, $i) {}
    // RegisterVariable*()/UnregisterVariable() wie der Kern: Ident direkt unter der Instanz, bei vorhandener
    // Variable nur die Darstellung aktualisieren (Name/Position bleiben), bei anderem Typ neu anlegen.
    // $GLOBALS['PRELOGGED'] (Standard an) simuliert einen Benutzer, der das Logging schon eingeschaltet hat.
    private function t_reg($type, $ident, $name, $pres, $pos) {
        $vid = IPS_GetObjectIDByIdent($ident, $this->InstanceID);
        if ($vid && IPS_GetVariable($vid)['VariableType'] !== $type) { IPS_DeleteVariable($vid); $vid = false; }
        if (!$vid) {
            $vid = IPS_CreateVariable($type);
            IPS_SetIdent($vid, $ident); IPS_SetParent($vid, $this->InstanceID); IPS_SetName($vid, $name); IPS_SetPosition($vid, $pos);
            if ($GLOBALS['PRELOGGED'] ?? true) { $GLOBALS['ARCHIVED'][$vid] = true; }
        }
        $GLOBALS['VAR'][$vid]['VariablePresentation'] = is_array($pres) ? $pres : [];
        $GLOBALS['VAR'][$vid]['VariableProfile'] = is_array($pres) ? (string)($pres['PROFILE'] ?? '') : (string)$pres;
        return $vid;
    }
    protected function RegisterVariableFloat($i, $n, $p = '', $pos = 0)   { return $this->t_reg(VARIABLETYPE_FLOAT, $i, $n, $p, $pos); }
    protected function RegisterVariableInteger($i, $n, $p = '', $pos = 0) { return $this->t_reg(VARIABLETYPE_INTEGER, $i, $n, $p, $pos); }
    protected function RegisterVariableBoolean($i, $n, $p = '', $pos = 0) { return $this->t_reg(VARIABLETYPE_BOOLEAN, $i, $n, $p, $pos); }
    protected function RegisterVariableString($i, $n, $p = '', $pos = 0)  { return $this->t_reg(VARIABLETYPE_STRING, $i, $n, $p, $pos); }
    protected function UnregisterVariable($ident) {
        $vid = IPS_GetObjectIDByIdent($ident, $this->InstanceID);
        if (!$vid) { return false; }
        IPS_DeleteVariable($vid);
        return true;
    }
    protected function SetStatus($s) { $GLOBALS['STATUS'][$this->InstanceID] = $s; }
    public function GetStatus() { return $GLOBALS['STATUS'][$this->InstanceID] ?? 0; }
    protected function SetVisualizationType($t) {}
    protected function RegisterMessage($senderID, $message) { $GLOBALS['MSGS'][$this->InstanceID][$senderID . ':' . $message] = true; }
    protected function UnregisterMessage($senderID, $message) { unset($GLOBALS['MSGS'][$this->InstanceID][$senderID . ':' . $message]); }
    protected function EnableAction($ident) { $GLOBALS['ENABLED_ACTIONS'][$this->InstanceID][$ident] = true; }
    protected function SendDebug($sender, $msg, $format) {}
    public function UpdateFormField($f, $p, $v) { $GLOBALS['FORMFIELDS'][$f][$p] = (in_array($p, ['caption', 'label'], true) && is_string($v)) ? i18n_tr($v) : $v; }   // die Konsole übersetzt auch nachgeschobene Texte
    public function LogMessage($m, $type) { $GLOBALS['LOGMSG'][] = $m; }
    public function GetBuffer($n) { return $GLOBALS["BUFV"][$this->InstanceID][$n] ?? ""; }
    public function SetBuffer($n, $v) { $GLOBALS["BUFV"][$this->InstanceID][$n] = $v; }
    protected function ReloadForm() {}
    protected function RegisterAttributeString($n, $v) { $this->defs['@' . $n] = $v; }
    public function ReadAttributeString($n)  { return (string)($GLOBALS['ATTR'][$this->InstanceID][$n] ?? $this->defs['@' . $n] ?? ''); }
    public function WriteAttributeString($n, $v) { $GLOBALS['ATTR'][$this->InstanceID][$n] = $v; }
    protected function RegisterAttributeInteger($n, $v) { $this->defs['@' . $n] = $v; }
    public function ReadAttributeInteger($n)  { return (int)($GLOBALS['ATTR'][$this->InstanceID][$n] ?? $this->defs['@' . $n] ?? 0); }
    public function WriteAttributeInteger($n, $v) { $GLOBALS['ATTR'][$this->InstanceID][$n] = $v; }
    protected function RegisterAttributeBoolean($n, $v) { $this->defs['@' . $n] = $v; }
    public function ReadAttributeBoolean($n)  { return (bool)($GLOBALS['ATTR'][$this->InstanceID][$n] ?? $this->defs['@' . $n] ?? false); }
    public function WriteAttributeBoolean($n, $v) { $GLOBALS['ATTR'][$this->InstanceID][$n] = $v; }
}

require_once dirname(__DIR__) . '/MeterHub/module.php';
require_once dirname(__DIR__) . '/MeterHubVirtual/module.php';

// Kernel-generierte PREFIX_-Dispatchfunktionen (im echten Symcon von IPS
// selbst erzeugt, hier von Hand nachgebaut) — dispatcht anhand der Instanz-ID
// an das jeweils registrierte PHP-Objekt. Nur die hier tatsächlich per
// PREFIX_ aufgerufenen Methoden nachgebildet (OriginFunctionFor()).
function MHUB_GetFunctions($iid)  { return $GLOBALS['MODOBJ'][$iid]->GetFunctions(); }
function MHUBV_GetFunctions($iid) { return $GLOBALS['MODOBJ'][$iid]->GetFunctions(); }
function MHUBV_AddDeviceAs($iid, $deviceId, $factor) { return $GLOBALS['MODOBJ'][$iid]->AddDeviceAs($deviceId, $factor); }
// Geteiltes Ausblenden über Geschwister-Instanzen (0.29.1, Dietmar
// 14.09.2026) — die echten Kernel-Wrapper, die MHUBV_AdoptDismissState()/
// MHUBV_GetDismissState() auf die passende Instanz dispatchen.
function MHUBV_AdoptDismissState($iid, $what, $value) { return ($GLOBALS['MODOBJ'][$iid] ?? null)->AdoptDismissState($what, $value); }
function MHUBV_GetDismissState($iid) { return ($GLOBALS['MODOBJ'][$iid] ?? null)->GetDismissState(); }

// ---------------------------------------------------------------------------
// Anlage aufbauen: drei MeterHub-Instanzen mit je eigenen Kategorien
// ---------------------------------------------------------------------------
const G_METER = '{BAB8E05C-9150-43B9-9F2B-E5215FA54F0A}';
$root = obj(10, 0, 'Geräte', 0);
// Archive Control muss existieren, damit SetArchive() (Logging +
// Aggregationstyp) im Test überhaupt greift — sonst bleibt count($ids)===0
// und AC_SetAggregationType() wird nie aufgerufen, egal was der Code tut.
obj(50, 1, 'Archive Control', 0);
$GLOBALS['INSTMOD'][50] = '{43192F0B-135B-4CE7-A0A7-1475603F3060}';

function meter($iid, $name, $p, $imp, $exp = null) {
    obj($iid, 1, $name, 10);
    $GLOBALS['INSTMOD'][$iid] = G_METER;
    $GLOBALS['PROP'][$iid]['MeasureMode'] = 'combined';
    $cat = obj($iid + 1, 0, 'Summenwerte', $iid, 'cat_total');
    $cat2 = obj($iid + 2, 0, 'Energiezähler', $iid, 'cat_energy');
    vari($iid + 3, 'Wirkleistung gesamt', $cat, 'power_total', 'MHB.W', $p);
    vari($iid + 4, 'Bezug', $cat2, 'energy_import', 'MHB.kWh', $imp);
    if ($exp !== null) { vari($iid + 5, 'Einspeisung', $cat2, 'energy_export', 'MHB.kWh', $exp); }
}
meter(100, 'Hausanschluss', 5000.0, 40000.0, 8000.0);
meter(200, 'Wärmepumpe',   1200.0,  9000.0);
meter(300, 'Wallbox',      1800.0,  5000.0);

$fails = 0;
function check($label, $cond, $detail = '') {
    global $fails;
    if ($cond) { echo "  ok    $label\n"; }
    else { $fails++; echo "  FEHLT $label" . ($detail !== '' ? "  ($detail)" : '') . "\n"; }
}

// ---------------------------------------------------------------------------
echo "\n1) CreateVirtual, Rolle 'parent' — flache Formel statt Baum (seit 0.24.0)\n";
$hub = new MeterHub(100);
$hub->Create();
$new = $hub->CreateVirtual(json_encode([['InstanceID' => 200], ['InstanceID' => 300]]), 'parent');
check('neue Instanz angelegt', $new > 0, "Rückgabe=$new");
$nodes = json_decode(IPS_GetProperty($new, 'Nodes'), true);
check('drei Zeilen (kein Sammelknoten mehr nötig)', is_array($nodes) && count($nodes) === 3, 'count=' . (is_array($nodes) ? count($nodes) : '-'));
check('kein Kürzel/„hängt hinter" mehr im Datenmodell', !array_key_exists('Key', $nodes[0]) && !array_key_exists('Parent', $nodes[0]), json_encode($nodes[0]));
check('eigener Zähler bekommt Anteil 100', ($nodes[0]['Factor'] ?? null) === 100, json_encode($nodes[0]));
check('Partner bekommen Anteil −100 (Rest = eigener Zähler minus Partner)', ($nodes[1]['Factor'] ?? null) === -100 && ($nodes[2]['Factor'] ?? null) === -100, json_encode([$nodes[1], $nodes[2]]));
check('Umlaut im Namen unverändert übernommen', in_array('Wärmepumpe', array_column($nodes, 'Name'), true), json_encode(array_column($nodes, 'Name')));
check('Datenpunkte gefunden', ($nodes[0]['PowerID'] ?? 0) === 103 && ($nodes[0]['EnergyImportID'] ?? 0) === 104 && ($nodes[0]['EnergyExportID'] ?? 0) === 105);
check('Instanz sitzt neben dem Zähler', IPS_GetObject($new)['ParentID'] === 10);

echo "\n2) Zielmodul akzeptiert die erzeugte Formel und rechnet vorzeichenrichtig\n";
$virt = $GLOBALS['MODOBJ'][$new];
check('Status = aktiv (102)', ($GLOBALS['STATUS'][$new] ?? 0) === 102, 'Status=' . ($GLOBALS['STATUS'][$new] ?? '-'));
$outs = [];
foreach (IPS_GetChildrenIDs($new) as $c) { $outs[$GLOBALS['OBJ'][$c]['ObjectIdent']] = $c; }
check('genau eine Leistungs-, Bezugs- und Einspeisungs-Ausgabe (keine Zeilen-Idents mehr)', isset($outs['power']) && isset($outs['energy_import']) && isset($outs['energy_export']), implode(', ', array_keys($outs)));
$virt->Recalc();
check('Leistung = 5000 − 1200 − 1800', abs(GetValue($outs['power']) - 2000.0) < 0.01, 'ist ' . GetValue($outs['power']));
check('Bezug = 40000 − 9000 − 5000',   abs(GetValue($outs['energy_import']) - 26000.0) < 0.01, 'ist ' . GetValue($outs['energy_import']));
check('Einspeisung = 8000 (nur Hausanschluss hat einen Einspeisungszähler)', abs(GetValue($outs['energy_export']) - 8000.0) < 0.01, 'ist ' . GetValue($outs['energy_export']));
// Sepps Testerfund 31.08.2026: "Bei 'Bezug' ist der falsche Zähler Typ, ist
// Standard, muss Zähler sein" — Archiv-Aggregationstyp 1 (Zähler) für
// kumulative Werte, 0 (Standard) für die Momentanleistung. Live an Dietmars
// Anlage verifiziert (echte Wirkarbeit-Zähler stehen dort auf Typ 1).
check('Leistung bekommt Aggregationstyp "Standard" (0)', ($GLOBALS['AGGTYPE'][$outs['power']] ?? null) === 0, json_encode($GLOBALS['AGGTYPE'] ?? null));
check('Bezug bekommt Aggregationstyp "Zähler" (1)', ($GLOBALS['AGGTYPE'][$outs['energy_import']] ?? null) === 1, json_encode($GLOBALS['AGGTYPE'] ?? null));
check('Einspeisung bekommt Aggregationstyp "Zähler" (1)', ($GLOBALS['AGGTYPE'][$outs['energy_export']] ?? null) === 1, json_encode($GLOBALS['AGGTYPE'] ?? null));
// Dietmars Vorgabe 31.08.2026: bei Interval=10s (Standard, "richtig viele
// Werte") die volle Staffelung — direkt 1×/Minute, nach 1 Monat 1×/5 Min,
// nach 12 Monaten 1×/Stunde.
check('Verdichtungs-Staffelung bei Interval=10s vollständig gesetzt', ($GLOBALS['COMPACTION'][$outs['power']] ?? null) === [[-1, 0], [1, 1], [12, 2]], json_encode($GLOBALS['COMPACTION'][$outs['power']] ?? null));

// EMS-Hinweis 18.11.2026: nach einem Wechsel des Aggregationstyps muss die Archiv-Zusammenfassung neu gebildet werden, sonst bleibt sie
// leer. Nur bei echter Änderung — bei jedem „Übernehmen“ eine Neuberechnung des ganzen Archivs wäre unnötige Last.
$reagg = fn($v) => count(array_keys($GLOBALS['REAGG'] ?? [], $v, true));
check('2a Typwechsel Standard → Zähler: Bezug und Einspeisung werden neu aggregiert, die Leistung (bleibt Standard) nicht', $reagg($outs['energy_import']) >= 1 && $reagg($outs['energy_export']) >= 1 && $reagg($outs['power']) === 0, json_encode($GLOBALS['REAGG'] ?? null));
$before = [$reagg($outs['energy_import']), $reagg($outs['energy_export'])];
IPS_ApplyChanges($new);
check('2b erneutes Übernehmen ohne Typwechsel: keine neue Aggregation', [$reagg($outs['energy_import']), $reagg($outs['energy_export'])] === $before, json_encode($GLOBALS['REAGG'] ?? null));
$GLOBALS['AGGTYPE'][$outs['energy_import']] = 0;   // jemand hat den Typ von Hand zurückgestellt
IPS_ApplyChanges($new);
check('2c der Typ wird zurückgesetzt und genau diese Variable neu aggregiert', ($GLOBALS['AGGTYPE'][$outs['energy_import']] ?? null) === 1 && $reagg($outs['energy_import']) === $before[0] + 1 && $reagg($outs['energy_export']) === $before[1], json_encode($GLOBALS['REAGG'] ?? null));
$GLOBALS['AGG_FAIL'] = true;     // „Eine andere Aggregation wird aktuell durchgeführt“
$GLOBALS['AGGTYPE'][$outs['energy_export']] = 0;
IPS_ApplyChanges($new);
$queue = json_decode($virt->ReadAttributeString('ReAggQueue'), true);
check('2c2 Aggregation gerade belegt: die Variable kommt in die Warteschlange (nicht verloren)', $queue === [$outs['energy_export']], json_encode($queue));
$GLOBALS['AGG_FAIL'] = false;
$cnt = $reagg($outs['energy_export']);
$virt->Recalc();
check('2c3 der nächste Berechnungstakt arbeitet die Warteschlange ab', json_decode($virt->ReadAttributeString('ReAggQueue'), true) === [] && $reagg($outs['energy_export']) === $cnt + 1, json_encode($GLOBALS['REAGG'] ?? null));

// EMS-Fund 18.11.2026 (Privat „Außen“): ein Z-Wave-Zähler fiel jede Stunde von 0,01 auf 0 und zurück; die Summe folgte, das Archiv zählte daraus
// Verbrauch. Mitgliedszähler laufen nie rückwärts (Rückschrittschutz); bleibt ein Stand 6 Stunden lang niedriger, gilt er als Zählertausch.
echo "\n2d) Rückschrittschutz für Mitgliedszähler (MemberGuardStep, 0.40.0)\n";
$gs = new ReflectionMethod('MeterHubVirtual', 'MemberGuardStep');
$step = fn(?array $st, float $raw, int $now) => $gs->invoke(null, $st, $raw, $now);
[$v1, $st1, $e1] = $step(null, 100.0, 1000);
check('2d-1 erster Wert wird übernommen und gemerkt', $v1 === 100.0 && $st1 === ['a' => 100.0, 'o' => 0.0, 't' => 0] && $e1 === '');
[$v2, $st2, $e2] = $step($st1, 100.5, 1010);
check('2d-2 höherer Wert wird übernommen', $v2 === 100.5 && $st2['a'] === 100.5 && $st2['t'] === 0);
[$v3, $st3, $e3] = $step($st2, 0.0, 1020);
check('2d-3 niedrigerer Wert (Aussetzer auf 0): alter Stand wird gehalten, „niedriger seit“ gemerkt', $v3 === 100.5 && $st3['a'] === 100.5 && $st3['t'] === 1020 && $e3 === 'hold', json_encode([$v3, $st3, $e3]));
[$v4, $st4, $e4] = $step($st3, 0.0, 1020 + 21599);
check('2d-4 eine Sekunde vor Ablauf der Haltezeit: weiter gehalten', $v4 === 100.5 && $e4 === 'hold');
[$v5, $st5, $e5] = $step($st3, 0.0, 1020 + 21600);
check('2d-5 Haltezeit (6 h) abgelaufen: Zählertausch, die Summe läuft nahtlos weiter (Ausgleich)', $v5 === 100.5 && $st5 === ['a' => 0.0, 'o' => 100.5, 't' => 0] && $e5 === 'rebase', json_encode([$v5, $st5, $e5]));
[$v6, $st6, ] = $step($st5, 2.0, 30000);
check('2d-6 danach zählt der neue Zähler mit Ausgleich weiter', abs($v6 - 102.5) < 1e-9 && $st6['a'] === 2.0);
[$v7, $st7, $e7] = $step($st3, 100.5, 1500);
check('2d-7 der Stand kommt zurück (Aussetzer vorbei): „niedriger seit“ wird gelöscht, nichts gezählt', $v7 === 100.5 && $st7['t'] === 0 && $e7 === '');
[$vA, $stA, $eA] = $step($st2, 100.5, 1500);
check('2d-10 gleicher Stand ist kein Rückschritt', $vA === 100.5 && $stA['t'] === 0 && $eA === '');
[$v8b, $st8b, ] = $step($st2, NAN, 1500);
check('2d-8b nicht verfügbar bei unverändertem Stand: auch „niedriger seit“ bleibt unberührt', $v8b === 100.5 && $st8b === $st2, json_encode($st8b));
[$v8, $st8, ] = $step($st3, NAN, 1500);
check('2d-8 nicht verfügbar (NaN): alter Stand gehalten, Zustand unverändert', $v8 === 100.5 && $st8 === $st3);
[$v9, $st9, ] = $step(null, NAN, 1500);
check('2d-9 nicht verfügbar ohne Vorgeschichte: kein Zustand', is_nan($v9) && $st9 === null);

echo "\n2e) Rückschrittschutz im Durchlauf (Recalc), Bezug = 40000 − 9000 − 5000\n";
$memberImp = $nodes[0]['EnergyImportID'];
$bez = fn() => GetValue($outs['energy_import']);
SetValueFloat($memberImp, 40000.0); $virt->Recalc();
$base = $bez();
SetValueFloat($memberImp, 0.0); $virt->Recalc();
check('2e-1 Mitglied fällt auf 0: der Bezug fällt NICHT mit', abs($bez() - $base) < 1e-9, 'vorher ' . $base . ', jetzt ' . $bez());
SetValueFloat($memberImp, 40010.0); $virt->Recalc();
check('2e-2 Mitglied kommt zurück und zählt weiter: nur der echte Zuwachs (+10)', abs($bez() - ($base + 10.0)) < 1e-9, 'jetzt ' . $bez());
$GLOBALS['PROP_BACKUP'] = $GLOBALS['PROP'][$new]['MemberCounterGuard'] ?? null;
$GLOBALS['PROP'][$new]['MemberCounterGuard'] = false;
$GLOBALS['PROP'][$new]['MonotoneOutput'] = false;   // hier nur den Schutz der Mitglieder prüfen, nicht die monotone Ausgabe (2f)
SetValueFloat($memberImp, 39000.0); $virt->Recalc();
check('2e-3 Schalter aus: der Rückgang geht durch (altes Verhalten)', abs($bez() - ($base + 10.0 - 1010.0)) < 1e-9, 'jetzt ' . $bez());
$GLOBALS['PROP'][$new]['MemberCounterGuard'] = true;
$GLOBALS['PROP'][$new]['MonotoneOutput'] = true;
SetValueFloat($memberImp, 40010.0); $virt->Recalc();
$stored = json_decode($virt->ReadAttributeString('MemberGuard'), true);
check('2e-4 Zustand wird je Mitglied gespeichert', isset($stored[(string)$memberImp]) && (float)$stored[(string)$memberImp]['a'] === 40010.0, json_encode($stored));
$stored[(string)$memberImp] = ['a' => 40010.0, 'o' => 0.0, 't' => time() - 7 * 3600];
$virt->WriteAttributeString('MemberGuard', json_encode($stored));
$beforeRebase = $bez();
SetValueFloat($memberImp, 39000.0); $virt->Recalc();
check('2e-5 nach 6 Stunden niedriger: Zählertausch, die Summe springt nicht', abs($bez() - $beforeRebase) < 1e-9, 'vorher ' . $beforeRebase . ', jetzt ' . $bez());
SetValueFloat($memberImp, 39005.0); $virt->Recalc();
check('2e-6 der neue Zähler zählt weiter (+5)', abs($bez() - ($beforeRebase + 5.0)) < 1e-9, 'jetzt ' . $bez());
SetValueFloat($memberImp, 40000.0);
$pw = $nodes[0]['PowerID'];
$vorher = GetValue($pw); $pwOut = GetValue($outs['power']);
SetValueFloat($pw, $vorher - 1000.0); $virt->Recalc();
check('2e-7 Leistung wird nie geschützt: ein niedrigerer Leistungswert geht sofort durch', abs(GetValue($outs['power']) - ($pwOut - 1000.0)) < 1e-9, 'jetzt ' . GetValue($outs['power']));
SetValueFloat($pw, $vorher); $virt->Recalc();

// Privat 18.11.2026: „Hausverbrauch ohne Wallboxen“ (Haus minus Abzüge) wippte um wenige Wh, die Zähler-Aggregation zählte jeden Rückgang
// beim nächsten Anstieg erneut: Tageswert 16,9 statt 8,9 kWh. Die Ausgabe läuft deshalb nie rückwärts.
echo "\n2f) Monotone Ausgabe der Zählerstände (MonotoneStep, 0.40.2)\n";
$ms = new ReflectionMethod('MeterHubVirtual', 'MonotoneStep');
$mono = fn(bool $had, float $sum, float $prev) => $ms->invoke(null, $had, $sum, $prev);
check('2f-1 niedrigere Summe: alter Stand bleibt', $mono(true, 99.97, 100.0) === 100.0);
check('2f-2 höhere Summe: wird übernommen', $mono(true, 100.2, 100.0) === 100.2);
check('2f-3 gleiche Summe: unverändert', $mono(true, 100.0, 100.0) === 100.0);
check('2f-4 erster Lauf (kein Zustand): nichts gehalten, auch wenn der Ausgabewert noch 0 ist und die Summe negativ', $mono(false, -35584.0, 0.0) === -35584.0);
check('2f-5 ungültiger bisheriger Wert: Summe gilt', $mono(true, 50.0, NAN) === 50.0);
check('2f-6 negative Stände: der höhere (näher an 0) gilt', $mono(true, -35584.2, -35584.3) === -35584.2 && $mono(true, -35584.4, -35584.3) === -35584.3);

echo "\n2g) Monotone Ausgabe im Durchlauf (Recalc)\n";
$GLOBALS['PROP'][$new]['MemberCounterGuard'] = false;   // nur die monotone Ausgabe prüfen
$GLOBALS['PROP'][$new]['MonotoneOutput'] = true;
$base2 = GetValue($outs['energy_import']);
$m0 = $base2 + 14000.0 + 1.0;                     // Abzüge 9000 + 5000 sind konstant: Summe = Mitgliedsstand − 14000
SetValueFloat($memberImp, $m0); $virt->Recalc();
$hoch = GetValue($outs['energy_import']);
check('2g-0 Vorbereitung: die Summe liegt 1 kWh über dem bisherigen Stand und wird übernommen', abs($hoch - ($base2 + 1.0)) < 1e-9, 'vorher ' . $base2 . ', jetzt ' . $hoch);
SetValueFloat($memberImp, $m0 - 0.03); $virt->Recalc();
check('2g-1 die Summe wippt um 30 Wh nach unten: der Bezug bleibt stehen', abs(GetValue($outs['energy_import']) - $hoch) < 1e-9, 'vorher ' . $hoch . ', jetzt ' . GetValue($outs['energy_import']));
SetValueFloat($memberImp, $m0 + 0.02); $virt->Recalc();
check('2g-2 steigt die Summe über den gehaltenen Stand, folgt der Bezug wieder', abs(GetValue($outs['energy_import']) - ($hoch + 0.02)) < 1e-9, 'jetzt ' . GetValue($outs['energy_import']));
$GLOBALS['PROP'][$new]['MonotoneOutput'] = false;
SetValueFloat($memberImp, $m0 - 100.0); $virt->Recalc();
check('2g-3 Schalter aus: der Rückgang geht durch (rohe Differenz)', abs(GetValue($outs['energy_import']) - ($hoch - 100.0)) < 1e-9, 'jetzt ' . GetValue($outs['energy_import']));
$GLOBALS['PROP'][$new]['MonotoneOutput'] = true;
$GLOBALS['PROP'][$new]['MemberCounterGuard'] = true;
SetValueFloat($memberImp, 40000.0); $virt->Recalc();
$pwOut2 = GetValue($outs['power']); SetValueFloat($pw, $vorher - 500.0); $virt->Recalc();
$GLOBALS['PROP'][$new]['MemberCounterGuard'] = false;   // der Schutz der Mitglieder würde den niedrigen Mitgliedsstand halten
$virt->WriteAttributeString('EnergyContinuity', '{}');   // wie eine frisch angelegte Instanz: noch kein Zustand
SetValueFloat($outs['energy_import'], 0.0);
SetValueFloat($memberImp, 14000.0 - 5.0); $virt->Recalc();
check('2g-5 frische Instanz mit negativer Summe: der Anfangsstand wird nicht auf 0 gehalten', abs(GetValue($outs['energy_import']) - (-5.0)) < 1e-9, 'jetzt ' . GetValue($outs['energy_import']));
$GLOBALS['PROP'][$new]['MemberCounterGuard'] = true;
SetValueFloat($memberImp, 40000.0); $virt->Recalc();
check('2g-4 die Leistung wird nie gehalten (nur Zählerstände)', abs(GetValue($outs['power']) - ($pwOut2 - 500.0)) < 1e-9, 'jetzt ' . GetValue($outs['power']));
SetValueFloat($pw, $vorher); $virt->Recalc();

echo "\n3) Prüfung verhindert den zweiten virtuellen Zähler\n";
$GLOBALS['FORMFIELDS'] = [];
$again = $hub->CreateVirtual(json_encode([['InstanceID' => 200]]), 'parent');
check('nichts angelegt', $again === 0, "Rückgabe=$again");
check('Begründung genannt', str_contains($GLOBALS['FORMFIELDS']['VirtualResult']['caption'] ?? '', 'bereits Teil von'));

echo "\n4) Leere Auswahl\n";
$GLOBALS['FORMFIELDS'] = [];
$hub2 = new MeterHub(200); $hub2->Create();
check('ohne Partner nichts angelegt', $hub2->CreateVirtual('[]', 'parent') === 0);
check('Hinweis erklärt warum', str_contains($GLOBALS['FORMFIELDS']['VirtualResult']['caption'] ?? '', 'kein weiterer Zähler'));

echo "\n5) Rolle 'sibling' — reine Summe, alle Zeilen gleichrangig \"+\"\n";
// Frische Zähler — 100/200/300 stecken bereits im ersten virtuellen Zähler und
// werden von der Prüfung (zu Recht) abgelehnt.
meter(700, 'Wallbox 2', 1800.0, 5000.0);
meter(800, 'Garage',    1200.0, 9000.0);
$hub3 = new MeterHub(700); $hub3->Create();
$sib = $hub3->CreateVirtual(json_encode([['InstanceID' => 800]]), 'sibling');
$snodes = json_decode(IPS_GetProperty($sib, 'Nodes'), true);
check('zwei Zeilen — kein eigener Sammelknoten mehr nötig', count($snodes) === 2, json_encode($snodes));
check('beide Zeilen tragen ihren eigenen Zähler', (int)$snodes[0]['PowerID'] === 703 && (int)$snodes[1]['PowerID'] === 803, json_encode($snodes));
check('beide Zeilen Anteil 100', ($snodes[0]['Factor'] ?? null) === 100 && ($snodes[1]['Factor'] ?? null) === 100, json_encode($snodes));
$souts = [];
foreach (IPS_GetChildrenIDs($sib) as $c) { $souts[$GLOBALS['OBJ'][$c]['ObjectIdent']] = $c; }
check('nur "power"/"energy_import" (kein Einspeisungszähler vorhanden)', isset($souts['power']) && isset($souts['energy_import']) && !isset($souts['energy_export']), implode(', ', array_keys($souts)));
$GLOBALS['MODOBJ'][$sib]->Recalc();
check('Summe Leistung = 1800 + 1200', abs(GetValue($souts['power']) - 3000.0) < 0.01, 'ist ' . GetValue($souts['power']));
check('Summe Bezug = 5000 + 9000', abs(GetValue($souts['energy_import']) - 14000.0) < 0.01, 'ist ' . GetValue($souts['energy_import']));

echo "\n6) Suchlauf mit Filtern\n";
// Streuobst: eine Steckdose ohne Energie, eine Karteileiche, eine in anderem Ast
$plugs = obj(500, 0, 'Steckdosen', 10);
$p1 = obj(510, 0, 'Steckdose Küche', $plugs);   vari(511, 'Leistung', $p1, '', 'MHB.W', 42.0);
$p2 = obj(520, 0, 'Steckdose Keller', $plugs);  vari(521, 'Leistung', $p2, '', 'MHB.W', 7.0, 30 * 86400);
                                                 vari(522, 'Energie', $p2, '', 'MHB.kWh', 12.0, 30 * 86400);
$other = obj(600, 0, 'Sonstiges', 0);
$p3 = obj(610, 0, 'Steckdose Garten', $other);  vari(611, 'Leistung', $p3, '', 'MHB.W', 3.0);
                                                 vari(612, 'Energie', $p3, '', 'MHB.kWh', 5.0);

$fresh = new MeterHubVirtual(8000);
$GLOBALS['INSTMOD'][8000] = '{ADF18291-2E60-4354-92F5-B96863C127C8}';
obj(8000, 1, 'Virtuell leer', 10);
$fresh->Create();

// Seit 0.24.5 (Dietmars Rückmeldung "nicht wirklich intelligent") schreibt
// ScanMeters() nicht mehr in die Nodes-Liste — es ist reine Anzeige. Der
// Test liest deshalb den Ergebnistext (ScanResult) statt eines Live-Werts
// der Liste.
$run = function ($root, $filter, $needEnergy, $onlyActive, $onlyUsedElsewhere = false) use ($fresh) {
    $GLOBALS['FORMFIELDS'] = [];
    $fresh->ScanMetersEx($root, $filter, $needEnergy, $onlyActive, $onlyUsedElsewhere);
    return $GLOBALS['FORMFIELDS']['ScanResult']['caption'] ?? '';
};
$foundNames = function (string $caption): array {
    if (!preg_match('/gefunden: (.*?)\. Unten/', $caption, $m)) {
        return [];
    }
    return array_map('trim', explode(', ', $m[1]));
};

$allCap = $run(0, '', false, false);
$all = $foundNames($allCap);
// Nur die drei Steckdosen: Hausanschluss/Wärmepumpe/Wallbox/Wallbox 2/Garage
// stecken zu diesem Zeitpunkt bereits in den virtuellen Zählern aus Block 1
// und 5 und werden von der Kreuz-Instanz-Prüfung (Block 6d) korrekt aus dem
// Suchlauf ausgeblendet.
check('ungefiltert findet die drei noch unbenutzten Steckdosen', count($all) === 3, implode(' | ', $all));
check('Fundtext verweist auf "Fund auswählen", schreibt selbst nichts automatisch in die Tabelle', str_contains($allCap, 'Unten in „Fund auswählen" wählen und übernehmen'), $allCap);
check('Nodes-Formularfeld bleibt beim Suchlauf unberührt (kein automatisches Eintragen mehr)', !isset($GLOBALS['FORMFIELDS']['Nodes']));
check('ScanPick-Optionen werden mit den Funden befüllt', count(json_decode($GLOBALS['FORMFIELDS']['ScanPick']['options'] ?? '[]', true)) === 4, $GLOBALS['FORMFIELDS']['ScanPick']['options'] ?? 'fehlt'); // Platzhalter + 3 Steckdosen
$bereich = $foundNames($run(10, '', false, false));
check('Bereichsfilter schließt anderen Ast aus', !in_array('Steckdose Garten', $bereich, true), implode(' | ', $bereich));
$name = $foundNames($run(0, 'keller', false, false));
check('Namensfilter greift (auch ohne Groß/Klein)', $name === ['Steckdose Keller'], implode(' | ', $name));
$energie = $foundNames($run(0, '', true, false));
check('nur mit Energiezähler', !in_array('Steckdose Küche', $energie, true), implode(' | ', $energie));
$aktiv = $foundNames($run(0, '', false, true));
check('Karteileiche ausgeblendet', !in_array('Steckdose Keller', $aktiv, true), implode(' | ', $aktiv));

echo "\n6b) Ausschluss bekannter NRG-Stack-Module\n";
// Genau der Fall, der an Dietmars Installation den 197-Zeilen-Befund erzeugt
// hat: eine W-Variable, die innerhalb einer EMS-Instanz liegt (auch verschachtelt
// über eine Kategorie), darf nicht als "Fremdzähler" auftauchen — auch wenn
// Profil/Suffix technisch passen. Ein normales Gerät direkt daneben schon.
$emsRoot = obj(900, 1, 'Energy Management System', 10);
$GLOBALS['INSTMOD'][900] = '{31C61A7B-28C4-4F97-9651-1A64B3469E3C}'; // echte EMS-GUID
$emsCat  = obj(901, 0, 'Berechnete Werte', $emsRoot);
vari(902, 'Hauslast (berechnet)', $emsCat, '', 'MHB.W', 1234.0);
$realDevice = obj(910, 0, 'Kaffeemaschine', 10);
vari(911, 'Leistung', $realDevice, '', 'MHB.W', 800.0);

$afterEmsCap = $run(0, '', false, false);
$afterEms = $foundNames($afterEmsCap);
check('EMS-Variable NICHT im Suchlauf', !in_array('Energy Management System', $afterEms, true), implode(' | ', $afterEms));
check('echtes Gerät daneben weiter gefunden', in_array('Kaffeemaschine', $afterEms, true), implode(' | ', $afterEms));
check('Meldungstext nennt den Verbund-Ausschluss', str_contains($afterEmsCap, 'NRG-Stack-Modulen'), $afterEmsCap);

echo "\n6c) Neue Darstellungen (IPS 7+/8) statt Profile — Testerfund von Sepp, 30.08.2026\n";
// KNX-Watt-Variablen und Shellys mit Darstellung statt klassischem Profil
// fielen komplett durch den Suchlauf. Zwei reale Formen (live an Dietmars
// Anlage abgelesen): Darstellung mit direktem SUFFIX, und Darstellung, die
// ein Alt-Profil referenziert.
$presDev1 = obj(920, 0, 'KNX Aktor Neu', 10);
vari(921, 'Wirkleistung', $presDev1, '', '', 1500.0);
$GLOBALS['VAR'][921]['VariableCustomPresentation'] = ['SUFFIX' => ' W', 'PRESENTATION' => '{3319437D-7CDE-699D-750A-3C6A3841FA75}'];
$presDev2 = obj(930, 0, 'Shelly Neu', 10);
vari(931, 'Energie', $presDev2, '', '', 42.0);
$GLOBALS['VAR'][931]['VariablePresentation'] = ['PROFILE' => 'MHB.kWh', 'PRESENTATION' => '{3319437D-7CDE-699D-750A-3C6A3841FA75}'];
// Gegenprobe: Darstellung mit fremdem Suffix darf NICHT auftauchen.
$presDev3 = obj(940, 0, 'Thermostat Neu', 10);
vari(941, 'Temperatur', $presDev3, '', '', 21.5);
$GLOBALS['VAR'][941]['VariableCustomPresentation'] = ['SUFFIX' => ' °C', 'PRESENTATION' => '{3319437D-7CDE-699D-750A-3C6A3841FA75}'];

$presScan = $foundNames($run(0, '', false, false));
check('Darstellung mit SUFFIX " W" gefunden', in_array('KNX Aktor Neu', $presScan, true), implode(' | ', $presScan));
check('Darstellung mit PROFILE-Referenz (kWh) gefunden', in_array('Shelly Neu', $presScan, true), implode(' | ', $presScan));
check('Darstellung mit °C-Suffix NICHT gefunden', !in_array('Thermostat Neu', $presScan, true), implode(' | ', $presScan));

echo "\n6c2) Reine Vorlage (TEMPLATE) ohne SUFFIX — Einheit über IPS_GetVariablePresentation (0.42.4, EMS-Hinweis der Verschattung 23.11.2026)\n";
// Gemessen auf Privat (Symcon 9.1): 106 von 5201 Variablen tragen nur {"TEMPLATE":…,"PRESENTATION":…}; aufgelöst steht dort SUFFIX " W" / " kWh" …
$tplDev1 = obj(950, 0, 'KNX Vorlage Leistung', 10);
vari(951, 'Wirkleistung', $tplDev1, '', '', 800.0);
$GLOBALS['VAR'][951]['VariableCustomPresentation'] = ['TEMPLATE' => '{2FED3D39-073D-6037-901B-2586A1AB5569}', 'PRESENTATION' => '{3319437D-7CDE-699D-750A-3C6A3841FA75}'];
$GLOBALS['PRES_RESOLVED'][951] = ['SUFFIX' => ' W', 'DIGITS' => 0, 'PRESENTATION' => '{3319437D-7CDE-699D-750A-3C6A3841FA75}'];
$tplDev2 = obj(960, 0, 'Zähler Vorlage Energie', 10);
vari(961, 'Wirkarbeit', $tplDev2, '', '', 1234.5);
$GLOBALS['VAR'][961]['VariableCustomPresentation'] = ['TEMPLATE' => '{F712D804-7E47-481B-EC82-CEA89DF1DDC1}', 'PRESENTATION' => '{3319437D-7CDE-699D-750A-3C6A3841FA75}'];
$GLOBALS['PRES_RESOLVED'][961] = ['SUFFIX' => ' kWh', 'DIGITS' => 3, 'PRESENTATION' => '{3319437D-7CDE-699D-750A-3C6A3841FA75}'];
// Gegenproben: Vorlage mit fremder Einheit (°C) und Vorlage, die gar nichts auflöst (Aufzählung)
$tplDev3 = obj(970, 0, 'Thermostat Vorlage', 10);
vari(971, 'Temperatur', $tplDev3, '', '', 20.0);
$GLOBALS['VAR'][971]['VariableCustomPresentation'] = ['TEMPLATE' => '{3C00E3AD-5403-12D4-0C30-A41C85011C85}', 'PRESENTATION' => '{6B9CAEEC-5958-C223-30F7-BD36569FC57A}'];
$GLOBALS['PRES_RESOLVED'][971] = ['SUFFIX' => ' °C'];
$tplDev4 = obj(980, 0, 'Modus Vorlage', 10);
vari(981, 'Heizen/Kühlen', $tplDev4, '', '', 1.0);
$GLOBALS['VAR'][981]['VariableCustomPresentation'] = ['TEMPLATE' => '{2C9B3DBC-4CCD-4C03-097F-7E759D6DB234}', 'PRESENTATION' => '{52D9E126-D7D2-2CBB-5E62-4CF7BA7C5D82}'];
$GLOBALS['PRES_RESOLVED'][981] = ['OPTIONS' => '[]'];
$GLOBALS['PRES_CALLS'] = 0;
$tplScan = $foundNames($run(0, '', false, false));
check('Vorlage Leistung (aufgelöst " W") gefunden', in_array('KNX Vorlage Leistung', $tplScan, true), implode(' | ', $tplScan));
check('Vorlage Energie (aufgelöst " kWh") gefunden', in_array('Zähler Vorlage Energie', $tplScan, true), implode(' | ', $tplScan));
check('Vorlage mit °C NICHT gefunden', !in_array('Thermostat Vorlage', $tplScan, true), implode(' | ', $tplScan));
check('Vorlage ohne Einheit (Aufzählung) NICHT gefunden', !in_array('Modus Vorlage', $tplScan, true), implode(' | ', $tplScan));
check('IPS_GetVariablePresentation nur für Variablen mit Vorlage gefragt (nicht für alle)', ($GLOBALS['PRES_CALLS'] ?? 0) > 0 && $GLOBALS['PRES_CALLS'] <= 8, 'Aufrufe: ' . ($GLOBALS['PRES_CALLS'] ?? 0));
// Kern ohne die Funktion (oder Fehler beim Aufruf): keine Einheit, Suchlauf läuft trotzdem weiter und findet die klassischen Fälle
$GLOBALS['PRES_THROWS'] = true;
$tplScanOld = $foundNames($run(0, '', false, false));
$GLOBALS['PRES_THROWS'] = false;
check('Ohne auflösbare Vorlage: Vorlagen-Variable nicht gefunden, aber kein Absturz', !in_array('KNX Vorlage Leistung', $tplScanOld, true), implode(' | ', $tplScanOld));
check('Ohne auflösbare Vorlage: klassische Darstellung (SUFFIX) weiter gefunden', in_array('KNX Aktor Neu', $tplScanOld, true), implode(' | ', $tplScanOld));
// Variablen räumen, damit spätere Blöcke unverändert rechnen (der Suchlauf hätte sie sonst als Funde)
foreach ([950, 951, 960, 961, 970, 971, 980, 981] as $rid) { unset($GLOBALS['OBJ'][$rid], $GLOBALS['VAR'][$rid], $GLOBALS['VAL'][$rid]); }
$GLOBALS['PRES_RESOLVED'] = [];

echo "\n6d) Kreuz-Instanz-Prüfung: schon in einer ANDEREN virtuellen Instanz verwendete Datenpunkte (Dietmars Anregung 31.08.2026)\n";
// Ein zweiter, unabhängiger virtueller Zähler benutzt "Steckdose Küche" (Var.
// 511) als Term — die darf im Suchlauf einer DRITTEN Instanz nicht mehr als
// unbenutzt erscheinen, auch wenn sie in DEREN eigener Nodes-Liste nicht
// vorkommt. (Direkt über IPS_SetProperty verdrahtet, nicht über den
// Suchlauf — sonst würde der Suchlauf sich seinen eigenen Testzustand
// verändern, bevor er geprüft wird.)
$otherVirtIid = IPS_CreateInstance('{ADF18291-2E60-4354-92F5-B96863C127C8}');
obj($otherVirtIid, 1, 'Zweiter virtueller Zähler', 10);
IPS_SetProperty($otherVirtIid, 'Nodes', json_encode([
    ['Name' => 'Steckdose Küche', 'Factor' => 100, 'PowerID' => 511, 'EnergyImportID' => 0, 'EnergyExportID' => 0],
]));

$normalCap = $run(0, '', false, false);
$normalScan = $foundNames($normalCap);
check('Steckdose Keller (unbenutzt) normal sichtbar', in_array('Steckdose Keller', $normalScan, true), implode(' | ', $normalScan));
check('Steckdose Küche (in einer anderen Instanz verwendet) standardmäßig ausgeblendet', !in_array('Steckdose Küche', $normalScan, true), implode(' | ', $normalScan));
check('Übersprungen-Zähler nennt die andere Instanz', str_contains($normalCap, 'anderen virtuellen Zähler-Instanz'), $normalCap);
$onlyCrossCap = $run(0, '', false, false, true);
$onlyCross = $foundNames($onlyCrossCap);
// Zu diesem Zeitpunkt sind auch Hausanschluss/Wärmepumpe/Wallbox/Wallbox 2/
// Garage (aus Block 1 und 5) bereits in einer anderen Instanz verwendet —
// die gehören zu Recht mit in diese Liste. Geprüft wird hier nur, dass
// "Steckdose Küche" korrekt dazugehört und "Steckdose Keller" (nirgends
// verwendet) korrekt NICHT.
check('Schalter "nur schon verwendete" enthält "Steckdose Küche"', in_array('Steckdose Küche', $onlyCross, true), implode(' | ', $onlyCross));
check('Schalter "nur schon verwendete" lässt unbenutzte Steckdose Keller weg', !in_array('Steckdose Keller', $onlyCross, true), implode(' | ', $onlyCross));
check('Fund-Hinweis nennt den Instanznamen, in der der Zähler schon steckt', str_contains($onlyCrossCap, 'bereits verwendet in „Zweiter virtueller Zähler“'), $onlyCrossCap);

echo "\n7) Rückkopplungsschutz\n";
$feedback = $foundNames($run(0, '', false, false));
$virtOutNames = [];
foreach (IPS_GetChildrenIDs($new) as $c) { $virtOutNames[] = IPS_GetName($c); }
$overlap = array_intersect($feedback, $virtOutNames);
check('keine Ausgabe eines virtuellen Zählers als Quelle', $overlap === [], implode(' | ', $overlap));

echo "\n8) Vertragserweiterung MHUBV_GetFunctions — Funktion jetzt Instanz-Property statt Zeilen-Feld\n";
IPS_SetProperty($new, 'Function', 'house');
$GLOBALS['MODOBJ'][$new]->ApplyChanges();
$gf = json_decode($GLOBALS['MODOBJ'][$new]->GetFunctions(), true);
check('contractVersion = 1.6 (1.1 latency/authority/…, 1.2 archiveWatermarkTs, 1.3 members, 1.4 switchID/switchStateID, 1.5 energyMeasured, 1.6 contractType)', ($gf['contractVersion'] ?? '') === '1.6', json_encode($gf['contractVersion'] ?? null));
check('1.6: contractType = meter auf Instanz-Ebene UND in der Zuordnung, `meter` bleibt \'virtual\'', ($gf['contractType'] ?? '') === 'meter' && count($gf['assignments'] ?? []) === 1
    && ($gf['assignments'][0]['contractType'] ?? '') === 'meter' && ($gf['meter'] ?? '') === 'virtual', json_encode([$gf['contractType'] ?? null, $gf['assignments'][0]['contractType'] ?? null, $gf['meter'] ?? null]));
check('latency = realtime',   ($gf['latency'] ?? '') === 'realtime', json_encode($gf['latency'] ?? null));
check('authority = auxiliary', ($gf['authority'] ?? '') === 'auxiliary');
check('pollInterval gesetzt',  ($gf['pollInterval'] ?? 0) >= 2);
check('genau EINE Zuordnung (Instanz-Funktion statt Zeilen-Funktion)', count($gf['assignments'] ?? []) === 1, json_encode($gf['assignments'] ?? null));
$a0 = $gf['assignments'][0] ?? [];
check('energyKind = counter',  ($a0['energyKind'] ?? '') === 'counter');
check('sourceCount = 3 (alle Formel-Zeilen)', ($a0['sourceCount'] ?? -1) === 3, 'ist ' . ($a0['sourceCount'] ?? 'fehlt'));
// authority/latency MÜSSEN auch je Zuordnung stehen (InverterHub filtert dort).
check('authority je Zuordnung', ($a0['authority'] ?? '') === 'auxiliary');
check('latency je Zuordnung',   ($a0['latency'] ?? '') === 'realtime');

echo "\n9) NRG-Stack-Profile: gemeinsam, aber eigentümerlos\n";
check('NRG.Watt entstanden (0 Nachkommastellen, " W")',
    ($GLOBALS['PROFILES']['NRG.Watt'] ?? null) === ['Digits' => 0, 'Suffix' => ' W'],
    json_encode($GLOBALS['PROFILES']['NRG.Watt'] ?? null));
check('NRG.kWh entstanden (1 Nachkommastelle, " kWh")',
    ($GLOBALS['PROFILES']['NRG.kWh'] ?? null) === ['Digits' => 1, 'Suffix' => ' kWh'],
    json_encode($GLOBALS['PROFILES']['NRG.kWh'] ?? null));

// Die eigentliche Pointe der Konvention: Ein ANDERES NRG-Stack-Modul hat
// NRG.Watt bereits mit abweichenden Werten angelegt — MeterHub darf das
// beim nächsten ApplyChanges NICHT zurechtbiegen (kein Eigentümer-Modul).
$GLOBALS['PROFILES']['NRG.Watt'] = ['Digits' => 9, 'Suffix' => ' FREMD'];
$ensureShared = new ReflectionMethod('MeterHub', 'ensureSharedProfile');
$hubForProfile = new MeterHub(999);
$ensureShared->invoke($hubForProfile, 'NRG.Watt', ' W', 0, 'Electricity');
check('fremd angelegtes NRG.Watt bleibt unangetastet',
    $GLOBALS['PROFILES']['NRG.Watt'] === ['Digits' => 9, 'Suffix' => ' FREMD'],
    json_encode($GLOBALS['PROFILES']['NRG.Watt']));

// Gegenprobe: fehlt das Profil komplett, legt MeterHub es korrekt an.
unset($GLOBALS['PROFILES']['NRG.Ampere']);
$ensureShared->invoke($hubForProfile, 'NRG.Ampere', ' A', 1, 'Electricity');
check('fehlendes NRG.Ampere wird korrekt angelegt',
    ($GLOBALS['PROFILES']['NRG.Ampere'] ?? null) === ['Digits' => 1, 'Suffix' => ' A', 'Icon' => 'Electricity'],
    json_encode($GLOBALS['PROFILES']['NRG.Ampere'] ?? null));

// Modulspezifische (nicht geteilte) Profile bleiben im alten Verhalten:
// MeterHub IST Eigentümer und setzt Digits/Suffix bei jedem Aufruf durch.
$GLOBALS['PROFILES']['MHB.Hz'] = ['Digits' => 9, 'Suffix' => ' FREMD'];
$ensureOwn = new ReflectionMethod('MeterHub', 'ensureProfile');
$ensureOwn->invoke($hubForProfile, 'MHB.Hz', ' Hz', 2, '');
check('modulspezifisches MHB.Hz wird weiterhin durchgesetzt',
    ($GLOBALS['PROFILES']['MHB.Hz'] ?? null) === ['Digits' => 2, 'Suffix' => ' Hz'],
    json_encode($GLOBALS['PROFILES']['MHB.Hz'] ?? null));

echo "\n10) Sicherheitsnetz gegen den 25.07.2026-Vorfall (#16933)\n";
// Nachstellung des realen Vorfalls: eine Instanz mit funktionierender Formel
// (Ausgaben existieren) verliert alle Datenpunkte — vorher wurden dabei ALLE
// Ausgabevariablen auf einen Schlag geloescht, obwohl nur die Verdrahtung
// betroffen war.
$before = [];
foreach (IPS_GetChildrenIDs($new) as $c) { $before[$GLOBALS['OBJ'][$c]['ObjectIdent']] = $c; }
check('Ausgangslage: Ausgaben vorhanden', isset($before['power']), implode(', ', array_keys($before)));

// 10a) Alle Datenpunkt-Felder auf 0 — keine einzige Zeile hat mehr einen
// Zähler. Das MUSS das Sicherheitsnetz auslösen: Status Fehler, Ausgaben
// bleiben unangetastet.
$emptyNodes = json_decode(IPS_GetProperty($new, 'Nodes'), true);
foreach ($emptyNodes as &$r) { $r['PowerID'] = 0; $r['EnergyImportID'] = 0; $r['EnergyExportID'] = 0; }
unset($r);
IPS_SetProperty($new, 'Nodes', json_encode($emptyNodes));
$GLOBALS['MODOBJ'][$new]->ApplyChanges();
check('10a: Status = Fehler (201)', ($GLOBALS['STATUS'][$new] ?? 0) === 201, 'Status=' . ($GLOBALS['STATUS'][$new] ?? '-'));
$after10a = [];
foreach (IPS_GetChildrenIDs($new) as $c) { $after10a[$GLOBALS['OBJ'][$c]['ObjectIdent']] = $c; }
check('10a: vorhandene Ausgaben NICHT gelöscht', $after10a === $before, 'vorher=' . implode(',', array_keys($before)) . ' nachher=' . implode(',', array_keys($after10a)));
$checkSafetyErr = (new ReflectionMethod('MeterHubVirtual', 'Validate'))->invoke($GLOBALS['MODOBJ'][$new]);
check('10a: Fehlermeldung nennt die Ursache', !empty($checkSafetyErr) && str_contains(implode(' ', $checkSafetyErr), 'keine einzige Ausgabe'), implode(' | ', $checkSafetyErr));

// 10b) Ein echter Fehler (verweist auf gelöschte Variable), unabhängig vom
// Sicherheitsnetz — auch der muss die Löschung verhindern. Ein Zähler bleibt
// dabei bewusst gültig, damit klar ist: nicht das Sicherheitsnetz greift
// hier, sondern die allgemeine Fehlerprüfung.
$badNodes = $emptyNodes;
$badNodes[0]['PowerID'] = 103; // Hausanschluss-Leistung wieder gültig
$badNodes[1]['EnergyImportID'] = 999999; // existiert nicht
IPS_SetProperty($new, 'Nodes', json_encode($badNodes));
$GLOBALS['MODOBJ'][$new]->ApplyChanges();
check('10b: Status = Fehler (201)', ($GLOBALS['STATUS'][$new] ?? 0) === 201, 'Status=' . ($GLOBALS['STATUS'][$new] ?? '-'));
$after10b = [];
foreach (IPS_GetChildrenIDs($new) as $c) { $after10b[$GLOBALS['OBJ'][$c]['ObjectIdent']] = $c; }
check('10b: vorhandene Ausgaben weiterhin NICHT gelöscht (allgemeiner Fehlerfall)', $after10b === $after10a, 'nachher=' . implode(',', array_keys($after10b)));

// 10c) Gegenprobe: Formel sauber reparieren — jetzt MUSS RegisterVariables()
// wieder normal arbeiten, sonst würde das Sicherheitsnetz zur Dauerblockade.
$cleanNodes = $badNodes;
$cleanNodes[0]['EnergyImportID'] = 104; // Hausanschluss-Bezug, real vorhanden
$cleanNodes[0]['EnergyExportID'] = 105; // Hausanschluss-Einspeisung, real vorhanden
$cleanNodes[1]['EnergyImportID'] = 204; // Wärmepumpe-Bezug, real vorhanden
$cleanNodes[1]['PowerID'] = 203;
$cleanNodes[2]['PowerID'] = 303;
$cleanNodes[2]['EnergyImportID'] = 304;
IPS_SetProperty($new, 'Nodes', json_encode($cleanNodes));
$GLOBALS['MODOBJ'][$new]->ApplyChanges();
check('10c: nach Reparatur wieder aktiv (102)', ($GLOBALS['STATUS'][$new] ?? 0) === 102, 'Status=' . ($GLOBALS['STATUS'][$new] ?? '-'));
$after10c = [];
foreach (IPS_GetChildrenIDs($new) as $c) { $after10c[$GLOBALS['OBJ'][$c]['ObjectIdent']] = $c; }
check('10c: Ausgaben nach Reparatur weiter vorhanden', isset($after10c['power']), implode(',', array_keys($after10c)));

echo "\n11) Formular-Konvention: News-Panel + Doku-Panel (aktualisiert für das flache Modell, 31.08.2026)\n";
$newsVersion = (new ReflectionClass('MeterHubVirtual'))->getConstant('NEWS_VERSION');
$form11 = json_decode(cf($GLOBALS['MODOBJ'][$new]), true);
check('Formular bleibt gültiges JSON', is_array($form11));
$panelCaptions = array_column($form11['elements'] ?? [], 'caption');
check('News-Panel erscheint vor ungesehener Bestätigung', in_array('🆕  Neu in dieser Version', $panelCaptions, true), implode(' | ', $panelCaptions));
$dokuPanel = null;
foreach ($form11['elements'] ?? [] as $el) { if (($el['caption'] ?? '') === '📖  Dokumentation & Hilfe') { $dokuPanel = $el; } }
check('Doku-Panel vorhanden', $dokuPanel !== null);
$dokuText = implode(' ', array_column($dokuPanel['items'] ?? [], 'caption'));
check('Doku-Panel nennt die Versionsnummer', str_contains($dokuText, $newsVersion), $dokuText);
check('Doku-Panel erklärt Anteil statt Baum', str_contains($dokuText, 'Anteil') && !str_contains($dokuText, 'hängt hinter'), $dokuText);
check('Doku-Panel nennt Verkettung für mehrstufige Fälle', str_contains($dokuText, 'mehrere Instanzen') || str_contains($dokuText, 'verketteten'), $dokuText);
check('Doku-Panel erklärt die Aufteilung eines Zählers (PV-Quotierung/Mieter)', str_contains($dokuText, 'Aufteilen') && str_contains($dokuText, 'Quotierung'), $dokuText);

$meterPanel = null;
foreach ($form11['elements'] ?? [] as $el) { if (($el['caption'] ?? '') === '🔌  Zähler') { $meterPanel = $el; } }
check('Zähler-Panel vorhanden (vorher "Verdrahtung")', $meterPanel !== null);
$listField = null;
foreach ($meterPanel['items'] ?? [] as $it) { if (($it['name'] ?? '') === 'Nodes') { $listField = $it; } }
check('Formel-Liste hat eine Anteil(%)-Spalte statt "hängt hinter"', $listField !== null && in_array('Factor', array_column($listField['columns'] ?? [], 'name'), true), json_encode(array_column($listField['columns'] ?? [], 'name')));
check('kein Kürzel-Spalte mehr', !in_array('Key', array_column($listField['columns'] ?? [], 'name'), true));
check('Liste erlaubt Drag & Drop zum Umsortieren', ($listField['changeOrder'] ?? false) === true, json_encode($listField));
$funcField = null;
foreach ($form11['elements'] ?? [] as $el) { if (($el['name'] ?? '') === 'Function') { $funcField = $el; } }
check('Funktion jetzt ein Instanz-Feld im Formular (nicht mehr Zeilen-Spalte)', $funcField !== null && ($funcField['type'] ?? '') === 'Select');

$GLOBALS['MODOBJ'][$new]->AckNews();
check('AckNews() merkt die Version dauerhaft', ($GLOBALS['ATTR'][$new]['SeenNews'] ?? null) === $newsVersion, 'ist ' . ($GLOBALS['ATTR'][$new]['SeenNews'] ?? '(leer)'));
check('AckNews() blendet das Panel im offenen Formular sofort aus', ($GLOBALS['FORMFIELDS']['NewsPanel']['visible'] ?? null) === false);
$form11b = json_decode(cf($GLOBALS['MODOBJ'][$new]), true);
$panelCaptions2 = array_column($form11b['elements'] ?? [], 'caption');
check('News-Panel bleibt nach Bestätigung auch bei einem Neuaufbau weg', !in_array('🆕  Neu in dieser Version', $panelCaptions2, true), implode(' | ', $panelCaptions2));

echo "\n12) Migration einer alten Baum-Verdrahtung (Kürzel/„hängt hinter“) ins neue flache Modell\n";
// Simuliert exakt Dietmars Live-Zustand: eine Instanz mit Nodes im ALTEN
// Format lädt nach dem Modul-Update. Sicherheitsnetz: NICHTS automatisch
// übernehmen — sonst würde beim ersten ApplyChanges nach dem Update sofort
// jede lose Kandidatenzeile mitsummiert (still falscher Wert, live genutzte
// Anlage).
$legacyRows = [
    ['Key' => 'hausanschluss', 'Name' => 'Hausanschluss', 'Parent' => '', 'PowerID' => 103, 'EnergyImportID' => 104, 'EnergyExportID' => 105, 'Function' => 'grid'],
    ['Key' => 'waermepumpe', 'Name' => 'Wärmepumpe', 'Parent' => 'hausanschluss', 'PowerID' => 203, 'EnergyImportID' => 204, 'EnergyExportID' => 0, 'Function' => 'heatpump'],
    ['Key' => 'staubsauger', 'Name' => 'Staubsauger', 'Parent' => '', 'PowerID' => 0, 'EnergyImportID' => 0, 'EnergyExportID' => 0, 'Function' => 'none'],
];
$legIid = IPS_CreateInstance('{ADF18291-2E60-4354-92F5-B96863C127C8}');
obj($legIid, 1, 'Migrationstest', 10);
IPS_SetProperty($legIid, 'Nodes', json_encode($legacyRows));
IPS_ApplyChanges($legIid);
check('12a: Status = Migration nötig (202), nichts wird berechnet', ($GLOBALS['STATUS'][$legIid] ?? 0) === 202, 'Status=' . ($GLOBALS['STATUS'][$legIid] ?? '-'));
check('12a: keine Ausgabevariablen angelegt, solange Migration offen ist', IPS_GetChildrenIDs($legIid) === [], implode(',', IPS_GetChildrenIDs($legIid)));

$legForm = json_decode(cf($GLOBALS['MODOBJ'][$legIid]), true);
$migPanel = null;
foreach ($legForm['elements'] ?? [] as $el) { if (($el['name'] ?? '') === 'MigrationPanel') { $migPanel = $el; } }
check('12b: Migrations-Panel erscheint im Formular', $migPanel !== null);
check('12b: News-Panel bleibt während offener Migration weg (Migration hat Vorrang)', !in_array('🆕  Neu in dieser Version', array_column($legForm['elements'] ?? [], 'caption'), true));
$legListField = null;
foreach ($legForm['elements'] ?? [] as $el) {
    if (($el['caption'] ?? '') === '🔌  Zähler') {
        foreach ($el['items'] ?? [] as $it) { if (($it['name'] ?? '') === 'Nodes') { $legListField = $it; } }
    }
}
check('12b: Liste bekommt die migrierten Zeilen als Vorschlag (noch nicht gespeichert)', $legListField !== null && isset($legListField['value']));
$proposed = json_decode($legListField['value'] ?? '[]', true);
check('12b: alle drei alten Zeilen stehen als Vorschlag da, Anteil 100', count($proposed) === 3 && array_unique(array_column($proposed, 'Factor')) === [100], json_encode($proposed));
check('12b: Kürzel/„hängt hinter"/Funktion sind aus dem Vorschlag verschwunden', !array_key_exists('Key', $proposed[0]) && !array_key_exists('Parent', $proposed[0]) && !array_key_exists('Function', $proposed[0]));

// Dietmar prüft den Vorschlag: den nie verdrahteten "Staubsauger" (Muster
// eines alten Suchlauf-Fundes, der nie tatsächlich Teil der Formel wurde)
// wirft er raus, den Rest bestätigt er mit "Übernehmen".
$confirmed = array_values(array_filter($proposed, fn ($r) => $r['Name'] !== 'Staubsauger'));
IPS_SetProperty($legIid, 'Nodes', json_encode($confirmed));
IPS_ApplyChanges($legIid);
check('12c: nach Bestätigung normaler Betrieb (102)', ($GLOBALS['STATUS'][$legIid] ?? 0) === 102, 'Status=' . ($GLOBALS['STATUS'][$legIid] ?? '-'));
$legOuts = [];
foreach (IPS_GetChildrenIDs($legIid) as $c) { $legOuts[$GLOBALS['OBJ'][$c]['ObjectIdent']] = $c; }
check('12c: Ausgaben entstehen nach der Migration', isset($legOuts['power']), implode(',', array_keys($legOuts)));
$GLOBALS['MODOBJ'][$legIid]->Recalc();
check('12c: Summe (beide "+") = 5000 + 1200', abs(GetValue($legOuts['power']) - 6200.0) < 0.01, 'ist ' . GetValue($legOuts['power']));

echo "\n13) Standort — freies Label, getrennt vom Dashboard-Vertrag \"Function\" (Dietmars Auftrag 31.08.2026)\n";
// $new hat aus Block 8 bereits Function='house'; Location ist bislang leer.
$form13 = json_decode(cf($GLOBALS['MODOBJ'][$new]), true);
$locPreset = null;
$locField = null;
foreach ($form13['elements'] ?? [] as $el) {
    if (($el['name'] ?? '') === 'LocationPreset') { $locPreset = $el; }
    if (($el['name'] ?? '') === 'Location')       { $locField = $el; }
}
check('13a: Standort-Freitextfeld vorhanden', $locField !== null && ($locField['type'] ?? '') === 'ValidationTextBox');
check('13a: Standort-Vorschlagsliste vorhanden (noch ohne Einträge, frisches System)', $locPreset !== null && count($locPreset['options'] ?? []) === 1, json_encode($locPreset['options'] ?? null));

IPS_SetProperty($new, 'Location', 'Keller');
$GLOBALS['MODOBJ'][$new]->ApplyChanges();
$form13b = json_decode(cf($GLOBALS['MODOBJ'][$sib]), true);
$locPreset2 = null;
foreach ($form13b['elements'] ?? [] as $el) { if (($el['name'] ?? '') === 'LocationPreset') { $locPreset2 = $el; } }
check('13b: Vorschlag "Keller" taucht bei einer ANDEREN Instanz auf (wächst mit echter Nutzung)', in_array('Keller', array_column($locPreset2['options'] ?? [], 'value'), true), json_encode($locPreset2['options'] ?? null));

$GLOBALS['FORMFIELDS'] = [];
$GLOBALS['MODOBJ'][$sib]->ApplyLocationPreset('Keller');
check('13c: ApplyLocationPreset() übernimmt den Vorschlag ins Freitextfeld (nur im offenen Formular, noch nicht gespeichert)', ($GLOBALS['FORMFIELDS']['Location']['value'] ?? null) === 'Keller');
check('13c: gespeicherte Property bleibt unangetastet, bis "Übernehmen" geklickt wird', IPS_GetProperty($sib, 'Location') === '');

$GLOBALS['FORMFIELDS'] = [];
$GLOBALS['MODOBJ'][$sib]->ApplyLocationPreset('');
check('13d: leerer Vorschlag (Platzhalter "— Vorschlag wählen —") tut nichts', !array_key_exists('value', $GLOBALS['FORMFIELDS']['Location'] ?? []));

echo "\n14) Prüfung & Vorschau zeigt die aktuellen Live-Werte, nicht nur die Struktur (Dietmars Anregung 31.08.2026)\n";
$form14 = json_decode(cf($GLOBALS['MODOBJ'][$new]), true);
$checkPanel14 = null;
foreach ($form14['elements'] ?? [] as $el) { if (($el['caption'] ?? '') === '🔎  Prüfung & Vorschau') { $checkPanel14 = $el; } }
check('14: Prüfung-Panel vorhanden', $checkPanel14 !== null);
$checkText14 = implode(' ', array_column($checkPanel14['items'] ?? [], 'caption'));
check('14: Leistung zeigt die Einzelwerte je Zeile', str_contains($checkText14, '5.000 W') && str_contains($checkText14, '1.200 W') && str_contains($checkText14, '1.800 W'), $checkText14);
check('14: Leistung zeigt das Rechenergebnis (5000 − 1200 − 1800 = 2000 W)', str_contains($checkText14, '2.000 W'), $checkText14);
check('14: Bezug zeigt das Rechenergebnis (26.000,0 kWh)', str_contains($checkText14, '26.000,0 kWh'), $checkText14);

echo "\n15) Zähler aufteilen: Anteil (%) statt nur +/− — Dietmars PV-Quotierungs-/Mieter-Fall (31.08.2026)\n";
// "Wenn eine PV-Anlage mehrere PV-Anlagen mit unterschiedlichem Baujahr hat,
// bekommt sie die Einspeisevergütung aus der Quotierung" — dieselbe
// Einspeisungs-Variable (#105, Wert 8000.0) wird anteilig auf zwei
// UNABHÄNGIGE Instanzen aufgeteilt (60 % / 40 %), z. B. zwei Mieter.
$mieterA = IPS_CreateInstance('{ADF18291-2E60-4354-92F5-B96863C127C8}');
obj($mieterA, 1, 'Mieter A', 10);
IPS_SetProperty($mieterA, 'Nodes', json_encode([
    ['Name' => 'Einspeisung Haus (60 %)', 'Factor' => 60, 'PowerID' => 0, 'EnergyImportID' => 0, 'EnergyExportID' => 105],
]));
IPS_ApplyChanges($mieterA);
$mieterB = IPS_CreateInstance('{ADF18291-2E60-4354-92F5-B96863C127C8}');
obj($mieterB, 1, 'Mieter B', 10);
IPS_SetProperty($mieterB, 'Nodes', json_encode([
    ['Name' => 'Einspeisung Haus (40 %)', 'Factor' => 40, 'PowerID' => 0, 'EnergyImportID' => 0, 'EnergyExportID' => 105],
]));
IPS_ApplyChanges($mieterB);

check('15a: Mieter A bleibt fehlerfrei — dieselbe Variable in zwei Instanzen ist ausdrücklich erlaubt', ($GLOBALS['STATUS'][$mieterA] ?? 0) === 102, 'Status=' . ($GLOBALS['STATUS'][$mieterA] ?? '-'));
check('15a: Mieter B ebenfalls fehlerfrei', ($GLOBALS['STATUS'][$mieterB] ?? 0) === 102, 'Status=' . ($GLOBALS['STATUS'][$mieterB] ?? '-'));
$GLOBALS['MODOBJ'][$mieterA]->Recalc();
$GLOBALS['MODOBJ'][$mieterB]->Recalc();
$outA = (int)@IPS_GetObjectIDByIdent('energy_export', $mieterA);
$outB = (int)@IPS_GetObjectIDByIdent('energy_export', $mieterB);
check('15b: Mieter A bekommt 60 % von 8000 = 4800', abs(GetValue($outA) - 4800.0) < 0.01, 'ist ' . GetValue($outA));
check('15b: Mieter B bekommt 40 % von 8000 = 3200', abs(GetValue($outB) - 3200.0) < 0.01, 'ist ' . GetValue($outB));

echo "\n  15c) Gegenprobe: dieselbe Variable ZWEIMAL in DERSELBEN Instanz bleibt ein Fehler (Doppelzählung)\n";
IPS_SetProperty($mieterA, 'Nodes', json_encode([
    ['Name' => 'Einspeisung Haus (60 %)', 'Factor' => 60, 'PowerID' => 0, 'EnergyImportID' => 0, 'EnergyExportID' => 105],
    ['Name' => 'Einspeisung Haus (nochmal)', 'Factor' => 10, 'PowerID' => 0, 'EnergyImportID' => 0, 'EnergyExportID' => 105],
]));
$errA = (new ReflectionMethod('MeterHubVirtual', 'Validate'))->invoke($GLOBALS['MODOBJ'][$mieterA]);
check('15c: innerhalb einer Instanz weiterhin ein Fehler', !empty($errA) && str_contains(implode(' ', $errA), 'doppelt gerechnet'), implode(' | ', $errA));
// Zustand zurücksetzen, damit nachfolgende Blöcke (falls je erweitert) sauber starten.
IPS_SetProperty($mieterA, 'Nodes', json_encode([
    ['Name' => 'Einspeisung Haus (60 %)', 'Factor' => 60, 'PowerID' => 0, 'EnergyImportID' => 0, 'EnergyExportID' => 105],
]));
IPS_ApplyChanges($mieterA);

echo "\n  15d) \"Prüfung & Vorschau\" zeigt den Anteil UND den anteiligen Beitrag, nicht nur +/−\n";
$formA = json_decode(cf($GLOBALS['MODOBJ'][$mieterA]), true);
$checkPanelA = null;
foreach ($formA['elements'] ?? [] as $el) { if (($el['caption'] ?? '') === '🔎  Prüfung & Vorschau') { $checkPanelA = $el; } }
$checkTextA = implode(' ', array_column($checkPanelA['items'] ?? [], 'caption'));
check('15d: zeigt "× 60 %"', str_contains($checkTextA, '× 60 %'), $checkTextA);
check('15d: zeigt Rohwert UND anteiligen Beitrag (8.000,0 kWh → 4.800,0 kWh)', str_contains($checkTextA, '8.000,0 kWh → 4.800,0 kWh'), $checkTextA);

echo "\n16) MHUB_CreateVirtual() schreibt jetzt \"Factor\" statt \"Sign\" (Brücke im Hauptmodul aktualisiert)\n";
$bridgeNodes = json_decode(IPS_GetProperty($new, 'Nodes'), true);
check('16: Zeilen haben Factor-Feld', array_key_exists('Factor', $bridgeNodes[0] ?? []), json_encode($bridgeNodes[0] ?? null));
check('16: kein Sign-Feld mehr in frisch erzeugten Zeilen', !array_key_exists('Sign', $bridgeNodes[0] ?? []), json_encode($bridgeNodes[0] ?? null));

echo "\n17) Name der Instanz direkt im Formular (Dietmar fand kein natives Feld, 31.08.2026)\n";
$form17 = json_decode(cf($GLOBALS['MODOBJ'][$new]), true);
$nameField = null;
foreach ($form17['elements'] ?? [] as $el) { if (($el['name'] ?? '') === 'InstanceName') { $nameField = $el; } }
check('17a: Namensfeld vorhanden', $nameField !== null);
check('17a: Namensfeld vorbelegt mit dem aktuellen IPS-Namen', ($nameField['value'] ?? null) === IPS_GetName($new), json_encode($nameField));
$GLOBALS['MODOBJ'][$new]->RenameInstance('Hausanschluss (umbenannt)');
check('17b: RenameInstance() ändert den echten IPS-Namen sofort', IPS_GetName($new) === 'Hausanschluss (umbenannt)', IPS_GetName($new));
$GLOBALS['MODOBJ'][$new]->RenameInstance('   ');
check('17c: leerer/nur-Leerzeichen-Name wird ignoriert (kein Absturz, alter Name bleibt)', IPS_GetName($new) === 'Hausanschluss (umbenannt)', IPS_GetName($new));

echo "\n18) Schneller Weg: Gerät wählen statt drei einzelne Variablen-Picker (Dietmars Anregung 31.08.2026)\n";
// $fresh (#8000) hat noch keine einzige Zeile — sauberer Ausgangspunkt.
echo "  18a) MeterHub-Instanz: eindeutig über bekannte Idents (power_total/energy_import)\n";
$GLOBALS['FORMFIELDS'] = [];
$resA = $fresh->AddDevice(700); // "Wallbox 2" aus Block 5
check('18a: Ergebnis meldet Erfolg mit allen drei Feldern benannt', str_contains($resA, '✅') && str_contains($resA, 'Leistung') && str_contains($resA, 'Bezug'), $resA);
$rowsA = json_decode($GLOBALS['FORMFIELDS']['Nodes']['values'] ?? '[]', true);
check('18a: neue Zeile mit korrekten IDs über Idents gefunden', count($rowsA) === 1 && $rowsA[0]['PowerID'] === 703 && $rowsA[0]['EnergyImportID'] === 704 && $rowsA[0]['EnergyExportID'] === 0, json_encode($rowsA));
check('18a: Anteil 100 vorbelegt, Name vom Gerät übernommen', $rowsA[0]['Factor'] === 100 && $rowsA[0]['Name'] === 'Wallbox 2', json_encode($rowsA[0]));

echo "  18b) Fremdgerät ohne NRG-Stack-Idents: über Profil-Klassifizierung wie im Suchlauf\n";
$GLOBALS['FORMFIELDS'] = [];
$resB = $fresh->AddDevice(520); // "Steckdose Keller" — 521 Leistung (W), 522 Energie (kWh)
check('18b: Ergebnis meldet Erfolg', str_contains($resB, '✅'), $resB);
$rowsB = json_decode($GLOBALS['FORMFIELDS']['Nodes']['values'] ?? '[]', true);
$newRowB = end($rowsB);
check('18b: Leistung und Bezug automatisch über Profil gefunden', $newRowB['PowerID'] === 521 && $newRowB['EnergyImportID'] === 522, json_encode($newRowB));

echo "  18c) Gerät mit ZWEI kWh-Datenpunkten (kein Ident-Hinweis): erster wird Bezug, der Rest als Warnung genannt\n";
$biCat = obj(950, 0, 'Bidirektional', 10);
vari(951, 'Leistung', $biCat, '', 'MHB.W', 300.0);
vari(952, 'Bezug', $biCat, '', 'MHB.kWh', 100.0);
vari(953, 'Einspeisung', $biCat, '', 'MHB.kWh', 50.0);
$GLOBALS['FORMFIELDS'] = [];
$resC = $fresh->AddDevice(950);
$rowsC = json_decode($GLOBALS['FORMFIELDS']['Nodes']['values'] ?? '[]', true);
$newRowC = end($rowsC);
check('18c: erste kWh-Variable wird als Bezug übernommen', $newRowC['EnergyImportID'] === 952 && $newRowC['EnergyExportID'] === 0, json_encode($newRowC));
check('18c: Ergebnistext warnt vor der zweiten kWh-Variable statt sie zu verwerfen', str_contains($resC, '⚠️') && str_contains($resC, 'Einspeisung'), $resC);

echo "  18d) Gerät ohne jeden passenden Datenpunkt: klare Fehlermeldung, kein Absturz, keine Zeile\n";
$emptyCat = obj(960, 0, 'Nur Temperatur', 10);
vari(961, 'Temperatur', $emptyCat, '', '', 21.0);
$GLOBALS['FORMFIELDS'] = [];
$rowsBefore = json_decode($fresh->ReadPropertyString('Nodes'), true);
$resD = $fresh->AddDevice(960);
check('18d: klare Fehlermeldung', str_contains($resD, '❌'), $resD);
check('18d: keine Zeile geschrieben (Formularfeld unberührt)', !isset($GLOBALS['FORMFIELDS']['Nodes']));

echo "  18e) Kein Gerät ausgewählt (ID 0): kein Absturz\n";
$resE = $fresh->AddDevice(0);
check('18e: klare Fehlermeldung ohne Absturz', str_contains($resE, '❌'), $resE);

echo "  18f) Fund ohne Geräte-Container (DeviceOf()-Fallback: die Variable selbst) wird trotzdem übernommen\n";
$GLOBALS['FORMFIELDS'] = [];
$resF = $fresh->AddDevice(511); // "Leistung" unter "Steckdose Küche" — direkt als Variable übergeben
check('18f: Leistung erkannt, Bezug/Einspeisung korrekt "nicht gefunden"', str_contains($resF, '✅') && str_contains($resF, 'Leistung „Leistung"') && str_contains($resF, 'Bezug: nicht gefunden'), $resF);

echo "\n19) Durchgängig: Suchen -> \"Fund auswählen\" -> übernehmen (Dietmars Anregung 31.08.2026)\n";
$fresh2 = new MeterHubVirtual(8100);
$GLOBALS['PROP'][8100]['AutoCompactionPower'] = true; $GLOBALS['PROP'][8100]['AutoCompactionEnergy'] = true;
$GLOBALS['INSTMOD'][8100] = '{ADF18291-2E60-4354-92F5-B96863C127C8}';
obj(8100, 1, 'Virtuell leer 2', 10);
$fresh2->Create();
// "Kaffeemaschine" (aus Block 6b) ist bislang in keiner Instanz verwendet —
// anders als "Wallbox 2" (Block 5, schon in $sib verdrahtet und deshalb per
// Kreuz-Instanz-Prüfung standardmäßig aus dem Suchlauf ausgeblendet).
$GLOBALS['FORMFIELDS'] = [];
$fresh2->ScanMeters(0, 'Kaffeemaschine', false, false);
$scanOptions = json_decode($GLOBALS['FORMFIELDS']['ScanPick']['options'] ?? '[]', true);
$picked = null;
foreach ($scanOptions as $opt) { if (($opt['caption'] ?? '') === 'Kaffeemaschine') { $picked = $opt['value']; } }
check('19a: "Fund auswählen" enthält den Suchlauf-Treffer mit der richtigen ID', $picked === 910, json_encode($scanOptions));
$GLOBALS['FORMFIELDS'] = [];
$res19 = $fresh2->AddDevice($picked);
check('19b: Übernehmen aus der Auswahlliste funktioniert genau wie beim direkten Geräte-Picker', str_contains($res19, '✅') && str_contains($res19, 'Kaffeemaschine'), $res19);
$rows19 = json_decode($GLOBALS['FORMFIELDS']['Nodes']['values'] ?? '[]', true);
check('19b: Zeile mit der über Profil gefundenen Leistungs-ID angelegt', ($rows19[0]['PowerID'] ?? 0) === 911 && ($rows19[0]['EnergyImportID'] ?? 0) === 0, json_encode($rows19));

echo "\n20) CompactionPlan() — Staffelung skaliert mit dem Update-Intervall UND ist getrennt für Leistung/Energie (Dietmars Vorgabe + Ergänzung 31.08.2026)\n";
$plan = new ReflectionMethod('MeterHubVirtual', 'CompactionPlan');
$anyInstance = $GLOBALS['MODOBJ'][$new];
check('20a: < 60s (typisch, viele Werte) — volle Staffelung (Power)', $plan->invoke($anyInstance, 10, 'Power') === [[-1, 0], [1, 1], [12, 2]], json_encode($plan->invoke($anyInstance, 10, 'Power')));
// Seit 01.09.2026 IMMER drei Paare — eine Leerlauf-Stufe bekommt aktiv
// Verdichtungstyp -1 statt einfach zu fehlen (Dietmars Fund: "aus"
// eingestellt, aber die Regel blieb im Archiv stehen, siehe SetArchive()).
check('20b: 60s..299s — "direkt" wird aktiv auf -1 gesetzt (wäre Leerlauf), Rest bleibt', $plan->invoke($anyInstance, 60, 'Power') === [[-1, -1], [1, 1], [12, 2]], json_encode($plan->invoke($anyInstance, 60, 'Power')));
check('20c: 300s..3599s — nur noch die 12-Monats-Stufe aktiv, Rest auf -1', $plan->invoke($anyInstance, 300, 'Power') === [[-1, -1], [1, -1], [12, 2]], json_encode($plan->invoke($anyInstance, 300, 'Power')));
check('20d: >= 3600s — bereits gröber als jede Stufe, alle drei aktiv auf -1', $plan->invoke($anyInstance, 3600, 'Power') === [[-1, -1], [1, -1], [12, -1]], json_encode($plan->invoke($anyInstance, 3600, 'Power')));
check('20d2: dieselbe Vorbelegung gilt unabhängig für Energy', $plan->invoke($anyInstance, 10, 'Energy') === [[-1, 0], [1, 1], [12, 2]], json_encode($plan->invoke($anyInstance, 10, 'Energy')));
$planHub = new ReflectionMethod('MeterHub', 'CompactionPlan');
$hubInstance = new MeterHub(998);
$GLOBALS['PROP'][998]['AutoCompactionPower'] = true; $GLOBALS['PROP'][998]['AutoCompactionEnergy'] = true;
$hubInstance->Create(); // registriert AutoCompaction u.a. mit ihren Vorbelegungen
check('20e: identische Staffelung im Schwestermodul MeterHub', $planHub->invoke($hubInstance, 10, 'Power') === [[-1, 0], [1, 1], [12, 2]], json_encode($planHub->invoke($hubInstance, 10, 'Power')));

echo "\n  20f) Wirklich konfigurierbar (Dietmars Einwand 31.08.2026: \"ich bin nicht der einzigste Nutzer\") — nicht nur intervallabhängig, sondern von den Formularwerten\n";
IPS_SetProperty(8100, 'AutoCompactionPower', false);
$GLOBALS['ATTR'][8100]['CompactionApplied' . 'Power'] = true; // sie lief vorher (Wechsel an → aus)
// Dietmars Entscheidung 01.09.2026: der Hauptschalter setzt aktiv zurück
// (alle drei Stufen auf -1), statt einfach nichts mehr zu tun — konsistent
// zur Einzelstufen-Regel, räumt auch Regeln aus einem früheren "an" auf.
check('20f: AutoCompactionPower aus -> aktiv alle drei Power-Stufen auf -1, unabhängig vom Intervall', $plan->invoke($fresh2, 10, 'Power') === [[-1, -1], [1, -1], [12, -1]], json_encode($plan->invoke($fresh2, 10, 'Power')));
check('20f: Energy bleibt davon unberührt (getrennt konfigurierbar)', $plan->invoke($fresh2, 10, 'Energy') === [[-1, 0], [1, 1], [12, 2]], json_encode($plan->invoke($fresh2, 10, 'Energy')));
IPS_SetProperty(8100, 'AutoCompactionPower', true);
IPS_SetProperty(8100, 'CompactDirectPower', -1);       // Stufe 1 bewusst aus
IPS_SetProperty(8100, 'CompactStage2MonthsPower', 3);  // andere Werte als Dietmars Standard
IPS_SetProperty(8100, 'CompactStage2TypePower', 3);    // 1×/Tag statt 1×/5 Min
IPS_SetProperty(8100, 'CompactStage3MonthsPower', 6);
IPS_SetProperty(8100, 'CompactStage3TypePower', 7);    // löschen statt verdichten
check('20f: eigene Power-Werte kommen 1:1 an, "aus" bei der Direkt-Stufe wird aktiv als -1 gesetzt', $plan->invoke($fresh2, 10, 'Power') === [[-1, -1], [3, 3], [6, 7]], json_encode($plan->invoke($fresh2, 10, 'Power')));
check('20f: Energy weiterhin unverändert bei Dietmars Standardwerten', $plan->invoke($fresh2, 10, 'Energy') === [[-1, 0], [1, 1], [12, 2]], json_encode($plan->invoke($fresh2, 10, 'Energy')));
IPS_SetProperty(8100, 'CompactDirectPower', 0);
IPS_SetProperty(8100, 'CompactStage2MonthsPower', 1);
IPS_SetProperty(8100, 'CompactStage2TypePower', 1);
IPS_SetProperty(8100, 'CompactStage3MonthsPower', 12);
IPS_SetProperty(8100, 'CompactStage3TypePower', 2);

// Zwei eigene Panels statt einem gemeinsamen (Dietmars Rückmeldung
// 31.08.2026: kein horizontales Nebeneinander in Symcons Formularsprache
// möglich, also wenigstens einzeln auf-/zuklappbar).
$form20 = json_decode(cf($fresh2), true);
$compactPanelPower = null;
$compactPanelEnergy = null;
foreach ($form20['elements'] ?? [] as $el) {
    if (($el['caption'] ?? '') === '🗄️  Archiv-Verdichtung: Leistung') { $compactPanelPower = $el; }
    if (($el['caption'] ?? '') === '🗄️  Archiv-Verdichtung: Energie (Bezug/Einspeisung)') { $compactPanelEnergy = $el; }
}
check('20g: beide Archiv-Verdichtung-Panels im Formular vorhanden', $compactPanelPower !== null && $compactPanelEnergy !== null);
$compactFieldNames = array_merge(array_column($compactPanelPower['items'] ?? [], 'name'), array_column($compactPanelEnergy['items'] ?? [], 'name'));
$expectedCompactFields = [];
foreach (['Power', 'Energy'] as $kind) {
    foreach (['AutoCompaction', 'CompactDirect', 'CompactStage2Months', 'CompactStage2Type', 'CompactStage3Months', 'CompactStage3Type'] as $base) {
        $expectedCompactFields[] = $base . $kind;
    }
}
check('20g: alle zwölf Einstellfelder vorhanden (getrennt für Power/Energy)', array_diff($expectedCompactFields, $compactFieldNames) === [], implode(',', $compactFieldNames));
$compactPowerText = implode(' ', array_column($compactPanelPower['items'] ?? [], 'caption'));
check('20h: Hauptschalter warnt vor dem aktiven Zurücksetzen beim Ausschalten (Dietmars Auftrag 01.09.2026) und nennt den neuen Standard aus', str_contains($compactPowerText, '⚠️') && str_contains($compactPowerText, 'löscht MeterHub einmalig aktiv') && str_contains($compactPowerText, 'starten deshalb mit'), $compactPowerText);

echo "\n21) Anteil (%) mit bis zu zwei Nachkommastellen (Dietmars Auftrag 01.09.2026: krumme Aufteilungen wie Drittel)\n";
$fracCat = obj(970, 0, 'Drittel-Test', 10);
vari(971, 'Quelle', $fracCat, '', 'MHB.W', 900.0);
$fracIid = IPS_CreateInstance('{ADF18291-2E60-4354-92F5-B96863C127C8}');
obj($fracIid, 1, 'Anteil-Test', 10);
IPS_SetProperty($fracIid, 'Nodes', json_encode([
    ['Name' => 'Quelle (ein Drittel)', 'Factor' => 33.33, 'PowerID' => 971, 'EnergyImportID' => 0, 'EnergyExportID' => 0],
]));
IPS_ApplyChanges($fracIid);
$GLOBALS['MODOBJ'][$fracIid]->Recalc();
$fracOut = (int)@IPS_GetObjectIDByIdent('power', $fracIid);
check('21a: 33,33 % von 900 W = 299,97 W (nicht auf ganze Prozent gerundet)', abs(GetValue($fracOut) - 299.97) < 0.01, 'ist ' . GetValue($fracOut));
$formFrac = json_decode(cf($GLOBALS['MODOBJ'][$fracIid]), true);
$fracListField = null;
foreach ($formFrac['elements'] ?? [] as $el) {
    if (($el['caption'] ?? '') === '🔌  Zähler') {
        foreach ($el['items'] ?? [] as $it) { if (($it['name'] ?? '') === 'Nodes') { $fracListField = $it; } }
    }
}
$fracFactorCol = null;
foreach ($fracListField['columns'] ?? [] as $col) { if (($col['name'] ?? '') === 'Factor') { $fracFactorCol = $col; } }
check('21b: Anteil-Spalte erlaubt zwei Nachkommastellen (digits=2)', ($fracFactorCol['edit']['digits'] ?? null) === 2, json_encode($fracFactorCol));
$checkPanelFrac = null;
foreach ($formFrac['elements'] ?? [] as $el) { if (($el['caption'] ?? '') === '🔎  Prüfung & Vorschau') { $checkPanelFrac = $el; } }
$checkTextFrac = implode(' ', array_column($checkPanelFrac['items'] ?? [], 'caption'));
check('21c: Vorschau zeigt "× 33,33 %" (keine Rundung, kein Nachkomma-Abschneiden)', str_contains($checkTextFrac, '× 33,33 %'), $checkTextFrac);

echo "\n22) SetArchive() — Sepps zwei Live-Funde 01.09.2026 (Testerfund, echte Warnungen von AC_SetCompaction)\n";
$setArchive = new ReflectionMethod('MeterHubVirtual', 'SetArchive');

echo "\n  22a) \"Direkt\" gleich beim Anlegen auf \"aus\": löscht einen NIE vorhandenen Eintrag — darf ApplyChanges() nicht zum Scheitern bringen\n";
IPS_SetProperty(8100, 'CompactDirectPower', -1); // "Direkt" = aus, Stage2/3 auf Standard (siehe unten)
IPS_SetProperty(8100, 'CompactStage2MonthsPower', 1);
IPS_SetProperty(8100, 'CompactStage2TypePower', 1);
IPS_SetProperty(8100, 'CompactStage3MonthsPower', 12);
IPS_SetProperty(8100, 'CompactStage3TypePower', 2);
$freshVid = 9998; // taucht in COMPACTION_STATE noch nirgends auf -- genau Sepps Fall (brandneue Instanz)
$GLOBALS['ARCHIVED'][$freshVid] = true;   // Logging läuft (der Benutzer hat es eingeschaltet) — Checkliste 19
$setArchive->invoke($fresh2, $freshVid, false, 10);
$stateA = $GLOBALS['COMPACTION_STATE'][$freshVid] ?? [];
check('22a: Löschversuch an nie vorhandenem Offset -1 wirft keinen Fehler (nur @-unterdrückte Warnung)', !array_key_exists(-1, $stateA), json_encode($stateA));
check('22a: die beiden echten Stufen kommen trotzdem an', ($stateA[1] ?? null) === 1 && ($stateA[12] ?? null) === 2, json_encode($stateA));

echo "\n  22b) Verwaiste Regel an einem Offset AUSSERHALB des aktuellen Plans (z. B. von einer früher anderen \"Nach so vielen Monaten\"-Einstellung, oder weil die Variable schon vorher eine eigene Verdichtung hatte) — muss vor der neuen Staffelung bereinigt werden\n";
$orphanVid = 9997;
$GLOBALS['ARCHIVED'][$orphanVid] = true;
$GLOBALS['COMPACTION_STATE'][$orphanVid] = [6 => 0]; // Fremd-/Alt-Regel, nicht Teil des Plans [-1,1,12]
$setArchive->invoke($fresh2, $orphanVid, false, 10);
$stateB = $GLOBALS['COMPACTION_STATE'][$orphanVid] ?? [];
check('22b: verwaister Offset 6 ist verschwunden', !array_key_exists(6, $stateB), json_encode($stateB));
check('22b: der eigentliche Plan wurde trotzdem vollständig gesetzt', $stateB === [1 => 1, 12 => 2], json_encode($stateB));
IPS_SetProperty(8100, 'CompactDirectPower', 0);
IPS_SetProperty(8100, 'CompactStage2MonthsPower', 1);
IPS_SetProperty(8100, 'CompactStage2TypePower', 1);
IPS_SetProperty(8100, 'CompactStage3MonthsPower', 12);
IPS_SetProperty(8100, 'CompactStage3TypePower', 2);

echo "\n  22c) \"Jetzt neu berechnen\" muss das offene Formular mitziehen (Sepps dritter Fund 01.09.2026: Knopf meldete Erfolg, Panel \"Prüfung & Vorschau\" blieb auf alten Werten stehen)\n";
$virtRefresh = $GLOBALS['MODOBJ'][$new];
$msgOld = $virtRefresh->Recalc();
$msgNew = $virtRefresh->RecalcAndRefreshForm();
check('22c: RecalcAndRefreshForm() liefert dieselbe Erfolgsmeldung wie Recalc()', str_starts_with($msgNew, '✅ Neu berechnet') && str_starts_with($msgOld, '✅ Neu berechnet'), $msgNew);
$formRefresh = json_decode(cf($virtRefresh), true);
$actionCaptions = array_column($formRefresh['actions'] ?? [], 'onClick', 'caption');
check('22c: Formular-Knopf ruft die refreshende Variante auf, nicht mehr das bloße Recalc()', str_contains($actionCaptions['Jetzt neu berechnen'] ?? '', 'MHUBV_RecalcAndRefreshForm'), json_encode($actionCaptions));

echo "\n23) AddDeviceFamily() — Geräte-Familie ohne gemeinsamen Container (Sepps MDT-AZI-Fund 01.09.2026: jeder Messwert eine eigene KNX-Instanz)\n";
$aziCat = obj(60000, 0, '6 Leistungsmessung', 10);

$wmPower = obj(60001, 1, 'AZI Waschmaschine Wirkleistung', $aziCat);
vari(60002, 'Value', $wmPower, 'Value', '', 45.0);
$wmEnergy = obj(60003, 1, 'AZI Waschmaschine Hauptzähler kWh', $aziCat);
vari(60004, 'Value', $wmEnergy, 'Value', '', 120.0);
$wmCosPhi = obj(60005, 1, 'AZI Waschmaschine cos Phi', $aziCat);
vari(60006, 'Value', $wmCosPhi, 'Value', '', 0.9);
$wmZwischen = obj(60007, 1, 'AZI Waschmaschine Zwischenzähler Wh', $aziCat);
vari(60008, 'Value', $wmZwischen, 'Value', '', 200.0);

$bfPower = obj(60010, 1, 'AZI Backofen Wirkleistung', $aziCat);
vari(60011, 'Value', $bfPower, 'Value', '', 1800.0);

$trPower = obj(60020, 1, 'AZI Trockner Wirkleistung', $aziCat);
vari(60021, 'Value', $trPower, 'Value', '', 500.0);
$trEnergy = obj(60022, 1, 'AZI Trockner Hauptzaehler kWh', $aziCat);
vari(60023, 'Value', $trEnergy, 'Value', '', 90.0);

$gsPower = obj(60030, 1, 'AZI Geschirr Wirkleistung', $aziCat);
vari(60031, 'Value', $gsPower, 'Value', '', 3.0);

$famIid = 60999;
obj($famIid, 1, 'AZI-Familie-Test', 10);
$fam = new MeterHubVirtual($famIid);
$fam->Create();
IPS_SetProperty($famIid, 'Nodes', json_encode([
    ['Name' => 'Schon verdrahtet', 'Factor' => 100, 'PowerID' => 60031, 'EnergyImportID' => 0, 'EnergyExportID' => 0],
]));
$GLOBALS['MODOBJ'][$famIid] = $fam;

$msg23a = $fam->AddDeviceFamily($aziCat);
$rowsAfter = json_decode($GLOBALS['FORMFIELDS']['Nodes']['values'] ?? '[]', true);
$namesAfter = array_column($rowsAfter, 'Name');
$wmRow = null;
$bfRow = null;
$trRow = null;
foreach ($rowsAfter as $r) {
    if ($r['Name'] === 'AZI Waschmaschine') { $wmRow = $r; }
    if ($r['Name'] === 'AZI Backofen') { $bfRow = $r; }
    if ($r['Name'] === 'AZI Trockner') { $trRow = $r; }
}
check('23a: "AZI Waschmaschine" mit Leistung UND Bezug übernommen, nicht cos Phi/Zwischenzähler', $wmRow !== null && $wmRow['PowerID'] === 60002 && $wmRow['EnergyImportID'] === 60004, json_encode($wmRow));
check('23b: "AZI Backofen" nur mit Leistung übernommen (kein Hauptzähler vorhanden)', $bfRow !== null && $bfRow['PowerID'] === 60011 && $bfRow['EnergyImportID'] === 0, json_encode($bfRow));
check('23c: "AZI Trockner" auch mit "Hauptzaehler" (ae-Schreibweise) erkannt', $trRow !== null && $trRow['PowerID'] === 60021 && $trRow['EnergyImportID'] === 60023, json_encode($trRow));
check('23d: "AZI Geschirr" nicht erneut eingetragen (Leistung schon anderswo verdrahtet) und im Ergebnistext genannt', !in_array('AZI Geschirr', $namesAfter, true) && str_contains($msg23a, 'AZI Geschirr'), $msg23a);
check('23e: Ergebnis nennt die drei neu übernommenen Geräte', str_contains($msg23a, 'AZI Waschmaschine') && str_contains($msg23a, 'AZI Backofen') && str_contains($msg23a, 'AZI Trockner'), $msg23a);

echo "\n  23f) Randfälle\n";
check('23f: unbekannte Bereichs-ID liefert klare Fehlermeldung, kein Absturz', str_contains($fam->AddDeviceFamily(999999), 'Kein Bereich'));
$emptyCat = obj(60100, 0, 'Leere Kategorie', 10);
check('23f: Kategorie ohne bekanntes Muster liefert klare Fehlermeldung, kein Absturz', str_contains($fam->AddDeviceFamily($emptyCat), 'kein bekanntes Muster'));

echo "\n  23g) Lingg&Janke-Muster (Sepps zweiter Diagnose-Dump 01.09.2026: getrennte Bezugs-/Einspeisungswerte statt einem Container)\n";
$knxCat = obj(60200, 0, 'Haus Zähler', 10);
function knxPoint($iid, $name, $parent, $vid, $value) {
    obj($iid, 1, $name, $parent); // eigene Instanz je Messwert, wie das echte KNX-Modul
    vari($vid, 'Value', $iid, 'Value', '', $value);
}
knxPoint(60201, 'Zähler Wirkleistung P14 (W)', $knxCat, 60301, 971.0);
knxPoint(60202, 'Zähler Wirkleistung P23 (W)', $knxCat, 60302, 0.0);
knxPoint(60203, 'Zähler Wirkenergie A14 (kWh)', $knxCat, 60303, 38543.0);
knxPoint(60204, 'Zähler Wirkenergie A23 (kWh)', $knxCat, 60304, 171.0);
// Rauschen, das NICHT erkannt werden darf: Phasenaufteilung, (Wh)-Duplikat, alles andere.
knxPoint(60211, 'Zähler Wirkleistung P14 L1 (W)', $knxCat, 60311, 369.0);
knxPoint(60212, 'Zähler Wirkleistung P14 L2 (W)', $knxCat, 60312, 227.0);
knxPoint(60213, 'Zähler Wirkenergie A14 (Wh)', $knxCat, 60313, 8543487.0);
knxPoint(60214, 'Zähler Spannung U L1 (V)', $knxCat, 60314, 224.0);
knxPoint(60215, 'Zähler Blindleistung Q12 (VAR)', $knxCat, 60315, 197.0);
knxPoint(60216, 'Zähler Status', $knxCat, 60317, 1.0);
// Sepps Live-Fund 01.09.2026: dieser Stichtags-Schnappschuss endet zufällig
// auf denselben Suffix wie der echte laufende Zähler ("...Wirkenergie A14
// (kWh)") und erzeugte fälschlich eine vierte Zeile "Zähler Stichtag — Bezug".
knxPoint(60218, 'Zähler Stichtag Wirkenergie A14 (kWh)', $knxCat, 60318, 0.0);

$msg23g = $fam->AddDeviceFamily($knxCat);
check('23g: Ergebnis nennt 1 Gerät als 3 neue Zeilen', str_contains($msg23g, '1 Gerät') && str_contains($msg23g, '3 neue Zeile'), $msg23g);
$rows23g = json_decode($GLOBALS['FORMFIELDS']['Nodes']['values'] ?? '[]', true);
$bezugRow = null;
$einspLeistungRow = null;
$einspEnergieRow = null;
foreach ($rows23g as $r) {
    if (($r['Name'] ?? '') === 'Zähler — Bezug') { $bezugRow = $r; }
    if (($r['Name'] ?? '') === 'Zähler — Einspeisung (Leistung)') { $einspLeistungRow = $r; }
    if (($r['Name'] ?? '') === 'Zähler — Einspeisung (Energie)') { $einspEnergieRow = $r; }
}
check('23g: Bezugs-Zeile hat P14 als Leistung, A14 (kWh, nicht Wh!) als Bezug, Faktor 100', $bezugRow !== null && $bezugRow['PowerID'] === 60301 && $bezugRow['EnergyImportID'] === 60303 && (int)$bezugRow['Factor'] === 100, json_encode($bezugRow));
check('23g: Einspeisung-Leistung-Zeile hat P23 als Leistung, Faktor -100, keine Energie-Spalte', $einspLeistungRow !== null && $einspLeistungRow['PowerID'] === 60302 && (int)$einspLeistungRow['Factor'] === -100 && $einspLeistungRow['EnergyImportID'] === 0 && $einspLeistungRow['EnergyExportID'] === 0, json_encode($einspLeistungRow));
check('23g: Einspeisung-Energie-Zeile hat A23 als Einspeisung, Faktor 100, keine Leistungs-Spalte', $einspEnergieRow !== null && $einspEnergieRow['EnergyExportID'] === 60304 && (int)$einspEnergieRow['Factor'] === 100 && $einspEnergieRow['PowerID'] === 0, json_encode($einspEnergieRow));
check('23g: Phasenaufteilung/Wh-Duplikat/sonstige Werte tauchen in KEINER Zeile auf', !in_array(60311, [$bezugRow['PowerID'] ?? 0, $einspLeistungRow['PowerID'] ?? 0]) && !in_array(60313, [$bezugRow['EnergyImportID'] ?? 0]), json_encode([$bezugRow, $einspLeistungRow, $einspEnergieRow]));
check('23g: "Zähler Stichtag Wirkenergie A14 (kWh)" erzeugt KEINE eigene vierte Zeile (Sepps Live-Fund 01.09.2026)', count(array_filter($rows23g, fn($r) => mb_stripos($r['Name'] ?? '', 'Stichtag') !== false)) === 0, json_encode($rows23g));

echo "\n24) AddCalculatedEnergy()/AdvanceCalculatedEnergy() — Leistung × Intervall hochrechnen, wenn der Bezug fehlt (Dietmars Auftrag 01.09.2026, ausdrücklich \"hochgerechnet\", nicht \"geschätzt\")\n";
$calcPowerCat = obj(61000, 0, 'Hochrechnungs-Test', 10);
vari(61001, 'Nur-Leistung-Quelle', $calcPowerCat, '', 'MHB.W', 900.0);
vari(61002, 'Mit-Bezug-Quelle', $calcPowerCat, '', 'MHB.W', 500.0);
vari(61003, 'Mit-Bezug-Quelle Bezug', $calcPowerCat, '', 'MHB.kWh', 42.0);

$calcIid = IPS_CreateInstance('{ADF18291-2E60-4354-92F5-B96863C127C8}');
obj($calcIid, 1, 'Hochrechnungs-Instanz', 10);
IPS_SetProperty($calcIid, 'Interval', 3600); // 1 Stunde -- macht die Rechnung leicht nachvollziehbar
IPS_SetProperty($calcIid, 'Nodes', json_encode([
    ['Name' => 'Nur Leistung', 'Factor' => 100, 'PowerID' => 61001, 'EnergyImportID' => 0, 'EnergyExportID' => 0],
    ['Name' => 'Mit Bezug', 'Factor' => 100, 'PowerID' => 61002, 'EnergyImportID' => 61003, 'EnergyExportID' => 0],
]));
IPS_ApplyChanges($calcIid);
$calc = $GLOBALS['MODOBJ'][$calcIid];

$msg24a = $calc->AddCalculatedEnergy(IPS_GetProperty($calcIid, 'Nodes'));
check('24a: Ergebnis nennt "hochgerechnet" und stellt klar "keine Schätzung", nie "geschätzt"', str_contains($msg24a, 'hochgerechnet') && str_contains($msg24a, 'keine Schätzung') && !str_contains($msg24a, 'geschätzt'), $msg24a);
check('24a: nur die Zeile ohne Bezug wird genannt', str_contains($msg24a, 'Nur Leistung') && !str_contains($msg24a, 'Mit Bezug'), $msg24a);

$rows24 = json_decode($GLOBALS['FORMFIELDS']['Nodes']['values'] ?? '[]', true);
$calcVid = null;
$mitBezugRow = null;
foreach ($rows24 as $r) {
    if ($r['Name'] === 'Nur Leistung') { $calcVid = (int)$r['EnergyImportID']; }
    if ($r['Name'] === 'Mit Bezug') { $mitBezugRow = $r; }
}
check('24b: neue Variable angelegt und in die Zeile eingetragen', $calcVid > 0 && IPS_VariableExists($calcVid));
check('24b: Zeile mit vorhandenem Bezug bleibt unverändert', ($mitBezugRow['EnergyImportID'] ?? null) === 61003, json_encode($mitBezugRow));
check('24c: Name endet auf "— Energie hochgerechnet"', str_ends_with(IPS_GetName($calcVid), '— Energie hochgerechnet'), IPS_GetName($calcVid));
check('24c: Beschreibung nennt "Hochgerechnet", keine "Schätzung"', str_contains($GLOBALS['OBJ'][$calcVid]['ObjectInfo'] ?? '', 'Hochgerechnet'), json_encode($GLOBALS['OBJ'][$calcVid] ?? null));

echo "\n  24d) Übernehmen: neue Zeile mit der hochgerechneten Variable wirklich speichern und archivieren lassen\n";
IPS_SetProperty($calcIid, 'Nodes', json_encode($rows24));
IPS_ApplyChanges($calcIid);
check('24d: Variable übersteht RegisterVariables() (keine Aufräumung, obwohl ihr Ident nicht in OutputDefs() steht)', IPS_VariableExists($calcVid));
check('24d: bekommt Aggregationstyp "Zähler" (1), wie ein echter Bezugszähler', ($GLOBALS['AGGTYPE'][$calcVid] ?? null) === 1, json_encode($GLOBALS['AGGTYPE'] ?? null));
// ApplyChanges() ruft am Ende selbst schon einmal Recalc() auf — der erste
// Durchlauf ist also bereits mit "Übernehmen" gelaufen: 900 W × 1 h = 0,9 kWh.
check('24d: ApplyChanges() hat selbst schon einen Durchlauf gerechnet: 900 W × 1 h = 0,9 kWh', abs(GetValue($calcVid) - 0.9) < 0.0001, 'ist ' . GetValue($calcVid));

$calc->Recalc();
check('24e: weiterer Durchlauf addiert 0,9 kWh drauf (0,9 + 0,9 = 1,8 kWh), kein Reset', abs(GetValue($calcVid) - 1.8) < 0.0001, 'ist ' . GetValue($calcVid));
$calc->Recalc();
check('24f: noch ein Durchlauf (1,8 + 0,9 = 2,7 kWh)', abs(GetValue($calcVid) - 2.7) < 0.0001, 'ist ' . GetValue($calcVid));

echo "\n  24g) Randfälle\n";
$msg24g = $calc->AddCalculatedEnergy(json_encode([['Name' => 'Alles ohne Leistung', 'Factor' => 100, 'PowerID' => 0, 'EnergyImportID' => 0, 'EnergyExportID' => 0]]));
check('24g: keine Zeile mit Leistung -> klare "nichts zu tun"-Meldung', str_contains($msg24g, 'nichts zu tun'), $msg24g);
$calc->AddCalculatedEnergy(json_encode([['Name' => 'Nur Leistung', 'Factor' => 100, 'PowerID' => 61001, 'EnergyImportID' => 0, 'EnergyExportID' => 0]]));
$rowsAgain = json_decode($GLOBALS['FORMFIELDS']['Nodes']['values'] ?? '[]', true);
check('24g: erneuter Aufruf für dieselbe PowerID liefert dieselbe Variable (idempotent über den Ident)', (int)($rowsAgain[0]['EnergyImportID'] ?? 0) === $calcVid, json_encode($rowsAgain));

echo "\n25) Warnings() — Hinweis, wenn eine Zeile Leistung aber keinen Bezug hat, obwohl andere Zeilen einen haben (Dietmars Auftrag 01.09.2026, nicht blockierend)\n";
$warnCat = obj(62000, 0, 'Warnungs-Test', 10);
vari(62001, 'Zähler A Leistung', $warnCat, '', 'MHB.W', 300.0);
vari(62002, 'Zähler A Bezug', $warnCat, '', 'MHB.kWh', 10.0);
vari(62003, 'Zähler B Leistung', $warnCat, '', 'MHB.W', 150.0);

$warnIid = IPS_CreateInstance('{ADF18291-2E60-4354-92F5-B96863C127C8}');
obj($warnIid, 1, 'Warnungs-Instanz', 10);
IPS_SetProperty($warnIid, 'Nodes', json_encode([
    ['Name' => 'Zähler A', 'Factor' => 100, 'PowerID' => 62001, 'EnergyImportID' => 62002, 'EnergyExportID' => 0],
    ['Name' => 'Zähler B', 'Factor' => 100, 'PowerID' => 62003, 'EnergyImportID' => 0, 'EnergyExportID' => 0],
]));
IPS_ApplyChanges($warnIid);

function checkPanelText($iid) {
    $form = json_decode(cf($GLOBALS['MODOBJ'][$iid]), true);
    foreach ($form['elements'] ?? [] as $el) {
        if (($el['caption'] ?? '') === '🔎  Prüfung & Vorschau') {
            return implode(' | ', array_column($el['items'] ?? [], 'caption'));
        }
    }
    return '';
}

$checkTextWarn = checkPanelText($warnIid);
check('25a: Formel bleibt gültig (nicht blockierend) trotz Warnung', str_contains($checkTextWarn, '✅ Formel schlüssig'), $checkTextWarn);
check('25a: Warnung nennt "Zeile 2 (Zähler B)" und den fehlenden Bezug', str_contains($checkTextWarn, 'Zeile 2 („Zähler B“)') && str_contains($checkTextWarn, 'keinen Bezug'), $checkTextWarn);
check('25a: Warnung verweist aufs Hochrechnen', str_contains($checkTextWarn, 'hochrechnen'), $checkTextWarn);
check('25a: "Zeile 1 (Zähler A)" (vollständig) wird NICHT gewarnt', !str_contains($checkTextWarn, 'Zeile 1 („Zähler A“)'), $checkTextWarn);

echo "\n  25b) Keine Warnung, wenn KEINE Zeile einen Bezug hat (reine Leistungs-Formel ist ein gültiger, gewollter Fall)\n";
IPS_SetProperty($warnIid, 'Nodes', json_encode([
    ['Name' => 'Nur Leistung A', 'Factor' => 100, 'PowerID' => 62001, 'EnergyImportID' => 0, 'EnergyExportID' => 0],
    ['Name' => 'Nur Leistung B', 'Factor' => 100, 'PowerID' => 62003, 'EnergyImportID' => 0, 'EnergyExportID' => 0],
]));
IPS_ApplyChanges($warnIid);
$checkTextWarn2 = checkPanelText($warnIid);
check('25b: keine Warnung, wenn gar keine Zeile Bezug hat', !str_contains($checkTextWarn2, '⚠️'), $checkTextWarn2);

echo "\n  25c) Warnung verschwindet, sobald der fehlende Wert hochgerechnet und übernommen wird\n";
IPS_SetProperty($warnIid, 'Nodes', json_encode([
    ['Name' => 'Zähler A', 'Factor' => 100, 'PowerID' => 62001, 'EnergyImportID' => 62002, 'EnergyExportID' => 0],
    ['Name' => 'Zähler B', 'Factor' => 100, 'PowerID' => 62003, 'EnergyImportID' => 0, 'EnergyExportID' => 0],
]));
IPS_ApplyChanges($warnIid);
$GLOBALS['MODOBJ'][$warnIid]->AddCalculatedEnergy(IPS_GetProperty($warnIid, 'Nodes'));
$rowsWarnAfter = json_decode($GLOBALS['FORMFIELDS']['Nodes']['values'] ?? '[]', true);
IPS_SetProperty($warnIid, 'Nodes', json_encode($rowsWarnAfter));
IPS_ApplyChanges($warnIid);
$checkTextWarn3 = checkPanelText($warnIid);
check('25c: Warnung verschwindet nach Hochrechnen + Übernehmen', !str_contains($checkTextWarn3, '⚠️'), $checkTextWarn3);

echo "\n26) Lizenz-/Unterstützungs-Hinweis — verbundweite Konvention \"Variante A\" (Dietmars Auftrag 01.09.2026), nicht wegklickbar\n";
$formLic = json_decode(cf($GLOBALS['MODOBJ'][$warnIid]), true);
$licPanel = null;
foreach ($formLic['elements'] ?? [] as $el) {
    if (($el['caption'] ?? '') === '🧡  Über dieses Modul') { $licPanel = $el; }
}
check('26a: Panel vorhanden und eingeklappt by default', $licPanel !== null && $licPanel['expanded'] === false, json_encode($licPanel));
check('26a: kein "name" -> nicht wegklickbar (kein AckX() kann es per UpdateFormField ausblenden)', !array_key_exists('name', $licPanel), json_encode($licPanel));
$licText = implode(' | ', array_column($licPanel['items'] ?? [], 'caption'));
check('26b: nennt PolyForm Noncommercial 1.0.0 und die Kontakt-E-Mail', str_contains($licText, 'PolyForm Noncommercial 1.0.0') && str_contains($licText, 'dietmar@gureth.eu'), $licText);
// Bei einem normalen Button (nicht PopupButton) ist "link" ein reiner
// true/false-Schalter — die eigentliche URL kommt aus dem ECHO-Ausgabewert
// von "onClick", nicht aus einer eigenen "link"-Eigenschaft. Live gegen die
// offizielle SDK-Doku geprüft, nachdem eine URL direkt als "link"-Wert
// (falsche Annahme) beim Klick nichts auslöste (Dietmars Fund 01.09.2026).
$licenseBtn = null;
$paypalBtn = null;
foreach ($licPanel['items'] ?? [] as $it) {
    if (($it['caption'] ?? '') === 'Lizenztext ansehen') { $licenseBtn = $it; }
    if (($it['caption'] ?? '') === '☕  Spenden via PayPal') { $paypalBtn = $it; }
}
check('26c: Lizenz-Knopf hat link=true und onClick echot die LICENSE-URL', $licenseBtn['link'] === true && str_contains($licenseBtn['onClick'] ?? '', "echo 'https://github.com/DG65/NRGMeterHub/blob/ems-integration/LICENSE'"), json_encode($licenseBtn));
check('26c: PayPal-Knopf hat link=true und onClick echot die PayPal-URL', $paypalBtn['link'] === true && str_contains($paypalBtn['onClick'] ?? '', "echo 'https://paypal.me/DietmarGureth'"), json_encode($paypalBtn));

echo "\n27) \"Vier Alternativen\"-Orientierung im Verdrahtungs-Panel (Sepps Rückmeldung 01.09.2026: \"nicht so klar was erreicht man wie\")\n";
$zaehlerPanel = null;
foreach ($formLic['elements'] ?? [] as $el) {
    if (($el['caption'] ?? '') === '🔌  Zähler') { $zaehlerPanel = $el; }
}
$zaehlerText = implode(' | ', array_column($zaehlerPanel['items'] ?? [], 'caption'));
check('27a: Kurzorientierung mit allen vier benannten Alternativen VOR den Bedienelementen', str_contains($zaehlerText, 'Vier gleichwertige Alternativen') && str_contains($zaehlerText, '1. Die Sucher-Alternative') && str_contains($zaehlerText, '2. Die Quick-Pick-Alternative') && str_contains($zaehlerText, '3. Die Familien-Alternative') && str_contains($zaehlerText, '4. Die Handarbeit-Alternative'), $zaehlerText);
check('27b: jede Alternative hat eine eigene, gleich benannte Zwischenüberschrift', str_contains($zaehlerText, '━━━ 1. Die Sucher-Alternative ━━━') && str_contains($zaehlerText, '━━━ 2. Die Quick-Pick-Alternative ━━━') && str_contains($zaehlerText, '━━━ 3. Die Familien-Alternative ━━━') && str_contains($zaehlerText, '━━━ 4. Die Handarbeit-Alternative ━━━'), $zaehlerText);
check('27c: Reihenfolge stimmt — Sucher-Überschrift kommt vor Quick-Pick-Überschrift', strpos($zaehlerText, '━━━ 1. Die Sucher-Alternative ━━━') < strpos($zaehlerText, '━━━ 2. Die Quick-Pick-Alternative ━━━'));

echo "\n28) PurposeIntro() — Zweck-Einführung \"Wozu dieses Modul?\" (Dietmars Auftrag 01.09.2026, ausgelöst durch Sepps Rückmeldung)\n";
$purposeInst = $GLOBALS['MODOBJ'][$warnIid];
$formPurpose = json_decode(cf($purposeInst), true);
$elementCaptions = array_map(fn($el) => $el['caption'] ?? '', $formPurpose['elements'] ?? []);
$purposeIdx = array_search('👋  Wozu dieses Modul?', $elementCaptions, true);
$newsIdx = null;
foreach ($formPurpose['elements'] ?? [] as $i => $el) {
    if (($el['name'] ?? '') === 'NewsPanel') { $newsIdx = $i; }
}
check('28a: Panel vorhanden, aufgeklappt by default', $purposeIdx !== false && $formPurpose['elements'][$purposeIdx]['expanded'] === true, json_encode($formPurpose['elements'][$purposeIdx] ?? null));
check('28b: steht VOR dem News-Panel (Zweck vor "was ist neu")', $newsIdx === null || $purposeIdx < $newsIdx, "purposeIdx=$purposeIdx newsIdx=" . json_encode($newsIdx));
$purposeInst->AckPurposeIntro();
check('28c: nach Bestätigen dauerhaft weg (Attribut, nicht pro Version)', $GLOBALS['ATTR'][$warnIid]['PurposeIntroGone'] === true, json_encode($GLOBALS['ATTR'][$warnIid] ?? null));
$formPurpose2 = json_decode(cf($purposeInst), true);
$captions2 = array_map(fn($el) => $el['caption'] ?? '', $formPurpose2['elements'] ?? []);
check('28c: taucht im Formular nicht mehr auf', !in_array('👋  Wozu dieses Modul?', $captions2, true), json_encode($captions2));

echo "\n29) WebFront-Kachel (Experiment 02.09.2026, Dietmars Anregung nach dem Vorbild OCPPHubAbrechnung) — buildTilePayload()/sanitizeNodeRows()\n";
$tileInst = $GLOBALS['MODOBJ'][$warnIid];
$tileHtml = $tileInst->GetVisualizationTile();
check('29a: GetVisualizationTile() liefert HTML samt eingebettetem JSON-Payload', str_contains($tileHtml, '<script>handleMessage(') && str_contains($tileHtml, '"hookPath"'), substr($tileHtml, -400));
if (preg_match('/handleMessage\((\{.*\})\);<\/script>/s', $tileHtml, $m)) {
    $payload = json_decode($m[1], true);
} else {
    $payload = null;
}
check('29b: Payload enthält rows[] mit den Formel-Zeilen der Instanz', is_array($payload['rows'] ?? null) && count($payload['rows']) > 0, json_encode($payload['rows'] ?? null));
check('29c: Payload enthält result{} mit power/energy_import/energy_export', is_array($payload['result'] ?? null) && array_key_exists('power', $payload['result']), json_encode($payload['result'] ?? null));
check('29d: hookPath ist instanzspezifisch', ($payload['hookPath'] ?? '') === '/hook/mhubvtile' . $warnIid, $payload['hookPath'] ?? null);

$sanitize = new ReflectionMethod('MeterHubVirtual', 'sanitizeNodeRows');
$dirty = [
    ['name' => 'Test A', 'factor' => '75.5', 'powerId' => '123', 'impId' => 0, 'expId' => 0],
    'kein array — muss übersprungen werden',
    ['name' => 'Test B', 'factor' => 100],
];
$clean = $sanitize->invoke($tileInst, $dirty);
check('29e: sanitizeNodeRows() erzwingt Typen und überspringt Nicht-Arrays', count($clean) === 2
    && $clean[0]['Name'] === 'Test A' && $clean[0]['Factor'] === 75.5 && $clean[0]['PowerID'] === 123
    && $clean[1]['Name'] === 'Test B' && $clean[1]['PowerID'] === 0, json_encode($clean));

// Schreibweg wie ProcessHookData() ihn nutzt: Property setzen + ApplyChanges().
IPS_SetProperty($warnIid, 'Nodes', json_encode($sanitize->invoke($tileInst, $dirty)));
IPS_ApplyChanges($warnIid);
$afterNodes = json_decode(IPS_GetProperty($warnIid, 'Nodes'), true);
check('29f: Schreibweg (IPS_SetProperty+IPS_ApplyChanges) übernimmt die Kachel-Änderung', count($afterNodes) === 2 && $afterNodes[0]['Name'] === 'Test A', json_encode($afterNodes));

echo "\n30) Suchfilter \"Nur Datenpunkte mit Funktion X\" (Dietmars Anregung 02.09.2026: Sparte wie \"Beleuchtung\" über mehrere Stromkreise sammeln, auch bei uneinheitlichen Namen)\n";
meter(1400, 'Flur', 40.0, 12.0);
meter(1500, 'Kühlschrank Küche', 90.0, 300.0);
IPS_SetProperty(1400, 'FuncTotal', 'light');
IPS_SetProperty(1500, 'FuncTotal', 'fridge');
$hubLicht = new MeterHub(1400); $hubLicht->Create();
$hubFridge = new MeterHub(1500); $hubFridge->Create();
$GLOBALS['MODOBJ'][1400] = $hubLicht;
$GLOBALS['MODOBJ'][1500] = $hubFridge;

$fresh3 = new MeterHubVirtual(8200);
$GLOBALS['INSTMOD'][8200] = '{ADF18291-2E60-4354-92F5-B96863C127C8}';
obj(8200, 1, 'Sammelzähler Beleuchtung', 10);
$fresh3->Create();

// Die Anzeige gruppiert je Container (hier: die "Summenwerte"/
// "Energiezähler"-Kategorien unterhalb der jeweiligen MeterHub-Instanz) —
// deren NAME ist bei jeder MeterHub-Instanz identisch, ihre ID aber nicht.
// Deshalb wird über die IDs in ScanPick geprüft (1401/1402 = Flur-Kategorien,
// 1501/1502 = Kühlschrank-Kategorien), nicht über den Anzeigetext.
$runFn = function ($onlyFunction) use ($fresh3) {
    $GLOBALS['FORMFIELDS'] = [];
    $fresh3->ScanMetersEx(0, '', false, false, false, $onlyFunction);
    $ids = array_column(json_decode($GLOBALS['FORMFIELDS']['ScanPick']['options'] ?? '[]', true), 'value');
    return ['caption' => $GLOBALS['FORMFIELDS']['ScanResult']['caption'] ?? '', 'ids' => $ids];
};
$capAll = $runFn('');
check('30a: ohne Funktionsfilter (\'\') stecken beide Ursprungsinstanzen im Fund', array_intersect([1401, 1402], $capAll['ids']) && array_intersect([1501, 1502], $capAll['ids']), json_encode($capAll['ids']));

$capLight = $runFn('light');
check('30b: Filter "light" findet NUR die als Beleuchtung getaggte Ursprungsinstanz (Flur)', array_intersect([1401, 1402], $capLight['ids']) && !array_intersect([1501, 1502], $capLight['ids']), json_encode($capLight['ids']));
check('30c: Ergebnistext nennt die gewählte Funktion im Suchbereich', str_contains($capLight['caption'], 'nur Funktion „Beleuchtung“'), $capLight['caption']);

$capOther = $runFn('heatpump');
check('30d: Filter auf eine NICHT vorkommende Funktion findet weder Flur noch Kühlschrank', !array_intersect([1401, 1402], $capOther['ids']) && !array_intersect([1501, 1502], $capOther['ids']), json_encode($capOther['ids']));

$origin = new ReflectionMethod('MeterHubVirtual', 'OriginFunctionFor');
check('30e: OriginFunctionFor() liest die Funktion direkt von der Ursprungsinstanz', $origin->invoke($fresh3, 1403) === 'light' && $origin->invoke($fresh3, 1503) === 'fridge', $origin->invoke($fresh3, 1403) . '/' . $origin->invoke($fresh3, 1503));

echo "\n31) MeterHubVirtual als Quelle für eine ANDERE MeterHubVirtual-Instanz übernehmen (Sepps Live-Fund 02.09.2026: \"Leistung\" fand sich nicht, Bezug/Einspeisung schon)\n";
// $new (aus Block 1) hat bereits volle power/energy_import/energy_export-
// Ausgaben — genau wie Sepps "Zähler Test KNX Zähler LJ" mit sichtbaren
// Leistung/Bezug/Einspeisung-Kindern.
$resChain = $fresh3->AddDevice($new);
check('31a: Ergebnis meldet Erfolg mit allen drei Feldern benannt (nicht mehr "Leistung: nicht gefunden")', str_contains($resChain, '✅') && !str_contains($resChain, 'Leistung: nicht gefunden') && str_contains($resChain, 'Leistung „Leistung"'), $resChain);
$rowsChain = json_decode($GLOBALS['FORMFIELDS']['Nodes']['values'] ?? '[]', true);
$newRowChain = end($rowsChain);
check('31b: alle drei IDs korrekt über den eigenen "power"-Ident gefunden (nicht nur "power_total" von MeterHub)', $newRowChain['PowerID'] > 0 && $newRowChain['EnergyImportID'] > 0 && $newRowChain['EnergyExportID'] > 0, json_encode($newRowChain));

echo "\n32) Neue Sammelfunktionen \"Haushaltsgeräte (allgemein)\" und \"Unterhaltungsmedien\" (Dietmars Anregung 02.09.2026, in Absprache mit der Dashboard-Sitzung)\n";
$funcRefl = new ReflectionClass('MeterHubVirtual');
$funcVocab = $funcRefl->getConstant('FUNCTIONS');
check('32a: "appliances" im Vokabular, mit Label und gültigem Icon', i18n_tr((string)($funcVocab['appliances'][0] ?? '')) === 'Haushaltsgeräte (allgemein)' && ($funcVocab['appliances'][1] ?? '') !== '', json_encode($funcVocab['appliances'] ?? null));
check('32b: "entertainment" im Vokabular, mit Label und gültigem Icon', ($funcVocab['entertainment'][0] ?? null) === 'Unterhaltungsmedien' && ($funcVocab['entertainment'][1] ?? '') !== '', json_encode($funcVocab['entertainment'] ?? null));

$funcVocabHub = (new ReflectionClass('MeterHub'))->getConstant('FUNCTIONS');
check('32c: Vokabular in MeterHub und MeterHubVirtual synchron (gleiche Schlüssel)', array_keys($funcVocab) === array_keys($funcVocabHub), implode(',', array_diff(array_keys($funcVocab), array_keys($funcVocabHub))) . ' | ' . implode(',', array_diff(array_keys($funcVocabHub), array_keys($funcVocab))));

// Über den neuen Suchfilter erreichbar wie jede andere Funktion auch —
// keine Sonderbehandlung nötig, da ScanOnlyFunction die Optionen direkt aus
// self::FUNCTIONS aufbaut (siehe GetConfigurationForm()).
$GLOBALS['FORMFIELDS'] = [];
$formFunc = json_decode(cf($fresh3), true);
$scanFuncField = null;
foreach ($formFunc['elements'] ?? [] as $el) {
    if (($el['caption'] ?? '') === '🔌  Zähler') {
        foreach ($el['items'] ?? [] as $it) {
            if (($it['name'] ?? '') === 'ScanOnlyFunction') { $scanFuncField = $it; }
        }
    }
}
$scanFuncValues = array_column($scanFuncField['options'] ?? [], 'value');
check('32d: neue Funktionen stehen im Suchfilter "Nur Funktion X" zur Auswahl', in_array('appliances', $scanFuncValues, true) && in_array('entertainment', $scanFuncValues, true), implode(',', $scanFuncValues));

echo "\n33) MHUBV_GetFunctions 1.3: \"members\" — Mitglieder einer Formel nach außen (Dashboards Anfrage 03.09.2026, Hierarchie liegt beim Anbieter)\n";
// $new (Block 1): Hausanschluss (+100), Wärmepumpe (−100), Wallbox (−100), Funktion 'house' seit Block 11.
$gf33 = json_decode($GLOBALS['MODOBJ'][$new]->GetFunctions(), true);
check('33a: contractVersion 1.6 (additive Minor-Sprünge: 1.3 members, 1.4 switchID/switchStateID, 1.5 energyMeasured, 1.6 contractType)', ($gf33['contractVersion'] ?? '') === '1.6', $gf33['contractVersion'] ?? 'fehlt');
$m33 = $gf33['assignments'][0]['members'] ?? null;
check('33b: members je Zuordnung, alle drei Terme, Felder name/factor/powerID/energyImportID/energyExportID', is_array($m33) && count($m33) === 3 && isset($m33[0]['name'], $m33[0]['factor'], $m33[0]['powerID'], $m33[0]['energyImportID'], $m33[0]['energyExportID']), json_encode($m33));
$factors33 = is_array($m33) ? array_map(fn($x) => (float)$x['factor'], $m33) : [];
check('33c: negative Anteile werden NICHT weggelassen (Hausanschluss +100, Wärmepumpe/Wallbox −100)', $factors33 === [100.0, -100.0, -100.0], json_encode($factors33));
check('33d: powerIDs zeigen auf die Quell-Variablen (103/203/303), nicht auf die eigenen Ausgaben', is_array($m33) && array_column($m33, 'powerID') === [103, 203, 303], json_encode(is_array($m33) ? array_column($m33, 'powerID') : null));
check('33e: sourceCount == count(members)', ($gf33['assignments'][0]['sourceCount'] ?? -1) === 3);
check('33f: members auch auf Instanzebene (fuer die Rekursion des Konsumenten)', ($gf33['members'] ?? null) === $m33);

// Zwischenknoten OHNE Funktion (z. B. "Licht OG"): assignments bleibt leer,
// members auf Instanzebene muss trotzdem da sein — sonst bricht die
// Rekursion des Dashboards genau dort ab (Sepps "Zähler Technik"-Fund).
$midIid = IPS_CreateInstance('{ADF18291-2E60-4354-92F5-B96863C127C8}');
obj($midIid, 1, 'Licht OG (Zwischenknoten)', 10);
IPS_SetProperty($midIid, 'Nodes', json_encode([
    ['Name' => 'Steckdose Keller', 'Factor' => 100, 'PowerID' => 521, 'EnergyImportID' => 522, 'EnergyExportID' => 0],
]));
IPS_ApplyChanges($midIid);
$gfMid = json_decode($GLOBALS['MODOBJ'][$midIid]->GetFunctions(), true);
check('33g: ohne Funktion: assignments leer (unveraendert), members auf Instanzebene aber vorhanden', ($gfMid['assignments'] ?? null) === [] && count($gfMid['members'] ?? []) === 1 && ($gfMid['members'][0]['powerID'] ?? 0) === 521, json_encode($gfMid));

echo "\n34) Schaltgruppe (Dietmars Entscheidung 03.09.2026, über Dashboard adressiert: \"das mit dem Schalten ... die Aufgabe von MeterHub\")\n";
// Zwei Leuchten mit je EINEM Bool+Aktion-Schalter (eindeutig erkennbar),
// ein "Heizstab" ebenso schaltbar, aber später als abgezogener Term
// (Factor -100) verdrahtet, und eine Leuchte mit ZWEI Schaltkanälen
// (mehrdeutig — darf nicht geraten werden).
$fluCat = obj(3001, 0, 'Leuchte Flur', 10);
vari(3002, 'Leistung', $fluCat, '', 'MHB.W', 12.0);
vari(3003, 'Schalter', $fluCat, '', '~Switch', false, 0, 0, 1);
$badCat = obj(3011, 0, 'Leuchte Bad', 10);
vari(3012, 'Leistung', $badCat, '', 'MHB.W', 8.0);
vari(3013, 'Schalter', $badCat, '', '~Switch', false, 0, 0, 1);
$ambCat = obj(3021, 0, 'Leuchte Ambig', 10);
vari(3022, 'Leistung', $ambCat, '', 'MHB.W', 5.0);
vari(3023, 'Schalter A', $ambCat, '', '~Switch', false, 0, 0, 1);
vari(3024, 'Schalter B', $ambCat, '', '~Switch', false, 0, 0, 1);
$heizCat = obj(3031, 0, 'Heizstab', 10);
vari(3032, 'Leistung', $heizCat, '', 'MHB.W', 2000.0);
vari(3033, 'Schalter', $heizCat, '', '~Switch', false, 0, 0, 1);

$lichtOG = new MeterHubVirtual(8300);
$GLOBALS['INSTMOD'][8300] = '{ADF18291-2E60-4354-92F5-B96863C127C8}';
obj(8300, 1, 'Licht OG', 10);
$lichtOG->Create();
IPS_SetProperty(8300, 'Function', 'light');

echo "  34a) AddDevice(): Schalter wird bei eindeutigem Fund automatisch vorgeschlagen, bei Mehrdeutigkeit nicht\n";
// AddDevice() liest wie ScanMeters() die GESPEICHERTE Property — jede Zeile
// wird deshalb wie in der echten Bedienung einzeln mit "Übernehmen"
// gespeichert, bevor das nächste Gerät gewählt wird (kein Sammeln mehrerer
// Funde in derselben offenen Maske ohne Zwischenspeichern).
$applyRow = function () use ($lichtOG) {
    $rows = json_decode($GLOBALS['FORMFIELDS']['Nodes']['values'] ?? '[]', true);
    IPS_SetProperty(8300, 'Nodes', json_encode($rows));
    IPS_ApplyChanges(8300);
    return $rows;
};
$GLOBALS['FORMFIELDS'] = [];
$resFlur = $lichtOG->AddDevice(3001);
check('34a: eindeutiger Schalter automatisch übernommen', str_contains($resFlur, 'Schalter „Schalter"'), $resFlur);
$applyRow();
$resBad = $lichtOG->AddDevice(3011);
$applyRow();
$resAmb = $lichtOG->AddDevice(3021);
check('34a: mehrdeutiger Fund NICHT geraten, stattdessen Hinweis', str_contains($resAmb, 'mehrere schaltbare Variablen') && !str_contains($resAmb, 'Schalter „'), $resAmb);
$applyRow();
$resHeiz = $lichtOG->AddDevice(3031);
$rows34 = $applyRow();
check('34a: vier Zeilen in der offenen Maske', count($rows34) === 4, json_encode($rows34));
// Heizstab manuell zum abgezogenen Term machen (z. B. "Verbrauch ohne Heizstab").
foreach ($rows34 as $i => $r) {
    if ($r['Name'] === 'Heizstab') { $rows34[$i]['Factor'] = -100; }
}
IPS_SetProperty(8300, 'Nodes', json_encode($rows34));
IPS_ApplyChanges(8300);
check('34a: Status aktiv (Formel gültig)', ($GLOBALS['STATUS'][8300] ?? 0) === 102, 'Status=' . ($GLOBALS['STATUS'][8300] ?? '-'));

echo "  34b) Gruppen-Variablen entstehen nur, wenn es schaltbare (positive) Mitglieder gibt\n";
$outs34 = [];
foreach (IPS_GetChildrenIDs(8300) as $c) { $outs34[$GLOBALS['OBJ'][$c]['ObjectIdent']] = $c; }
check('34b: "Gruppe schalten" und "Gruppenstatus" wurden angelegt', isset($outs34['group_switch'], $outs34['group_state']), implode(',', array_keys($outs34)));
check('34b: EnableAction() auf "Gruppe schalten" registriert', $GLOBALS['ENABLED_ACTIONS'][8300]['group_switch'] ?? false);
check('34b: Profil MHBV.GroupState mit drei Ausprägungen (aus/teilweise/an)', count($GLOBALS['PROFILES']['MHBV.GroupState']['Assoc'] ?? []) === 3, json_encode($GLOBALS['PROFILES']['MHBV.GroupState'] ?? null));

echo "  34c) SwitchableMembers(): nur positive Anteile — der abgezogene Heizstab bleibt außen vor\n";
$swMembers = (new ReflectionMethod('MeterHubVirtual', 'SwitchableMembers'))->invoke($lichtOG, (new ReflectionMethod('MeterHubVirtual', 'Nodes'))->invoke($lichtOG));
check('34c: genau die zwei eindeutigen Leuchten, nicht der Heizstab', $swMembers === [3003, 3013], json_encode($swMembers));

echo "  34d) SwitchGroup(true/false) schaltet nur die Gruppenmitglieder, Gruppenstatus folgt\n";
$GLOBALS['REQUESTED'] = [];
$resOn = $lichtOG->SwitchGroup(true);
check('34d: Ergebnistext meldet 2 von 2', str_contains($resOn, '2 von 2'), $resOn);
check('34d: RequestAction traf genau die zwei Leuchten-Schalter, nicht den Heizstab', array_column($GLOBALS['REQUESTED'], 0) === [3003, 3013], json_encode($GLOBALS['REQUESTED']));
check('34d: Gruppenstatus = 2 (an), Gruppenschalter = true', (int)GetValue($outs34['group_state']) === 2 && GetValue($outs34['group_switch']) === true, (int)GetValue($outs34['group_state']) . '/' . var_export(GetValue($outs34['group_switch']), true));
SetValueBoolean(3003, false); // eine Leuchte "von Hand" (Skript/App) wieder aus
$lichtOG->Recalc();
check('34d: Recalc() führt den Gruppenstatus nach (1 von 2 an -> "teilweise")', (int)GetValue($outs34['group_state']) === 1, (int)GetValue($outs34['group_state']));
$GLOBALS['REQUESTED'] = [];
$resOff = $lichtOG->SwitchGroup(false);
check('34d: Ausschalten trifft wieder beide, Gruppenstatus 0', array_column($GLOBALS['REQUESTED'], 0) === [3003, 3013] && (int)GetValue($outs34['group_state']) === 0, $resOff);

echo "  34e) RequestAction() der Instanz löst SwitchGroup() aus (WebFront-Klick auf \"Gruppe schalten\")\n";
$GLOBALS['REQUESTED'] = [];
$lichtOG->RequestAction('group_switch', true);
check('34e: schaltet wie SwitchGroup(true)', count($GLOBALS['REQUESTED']) === 2 && (int)GetValue($outs34['group_state']) === 2, json_encode($GLOBALS['REQUESTED']));
$threw = false;
try { $lichtOG->RequestAction('unbekannt', true); } catch (\Throwable $e) { $threw = true; }
check('34e: unbekannter Ident wirft (kein stiller Fehlschlag)', $threw);

echo "  34f) MHUBV_GetFunctions 1.4: switchID je Mitglied (auch bei abgezogenen Zeilen) + switchID/switchStateID der Gruppe, je Zuordnung UND auf Instanzebene\n";
$gf34 = json_decode($lichtOG->GetFunctions(), true);
check('34f: contractVersion 1.6', ($gf34['contractVersion'] ?? '') === '1.6', $gf34['contractVersion'] ?? 'fehlt');
$heizMember = null;
foreach ($gf34['members'] ?? [] as $m) { if ($m['name'] === 'Heizstab') { $heizMember = $m; } }
check('34f: Heizstab (abgezogen) hat trotzdem sein switchID — einzeln bleibt er schaltbar', ($heizMember['switchID'] ?? 0) === 3033, json_encode($heizMember));
check('34f: Gruppen-switchID/switchStateID auf Instanzebene', ($gf34['switchID'] ?? 0) === $outs34['group_switch'] && ($gf34['switchStateID'] ?? 0) === $outs34['group_state']);
check('34f: Gruppen-switchID/switchStateID auch in der Zuordnung (Funktion "light" gesetzt)', ($gf34['assignments'][0]['switchID'] ?? 0) === $outs34['group_switch'] && ($gf34['assignments'][0]['switchStateID'] ?? 0) === $outs34['group_state']);

echo "  34g) Warnings(): kaputter/nicht-Bool-Schalter und Schalter an abgezogener Zeile werden gemeldet, nichts blockiert\n";
vari(3040, 'Kein Schalter (Float)', $fluCat, '', 'MHB.W', 1.0);
$nodes34 = (new ReflectionMethod('MeterHubVirtual', 'Nodes'))->invoke($lichtOG);
$nodes34[] = ['name' => 'Kaputter Schalter', 'factor' => 100.0, 'power' => 0, 'imp' => 0, 'exp' => 0, 'switch' => 999999];
$nodes34[] = ['name' => 'Falscher Typ', 'factor' => 100.0, 'power' => 0, 'imp' => 0, 'exp' => 0, 'switch' => 3040];
$warn34 = (new ReflectionMethod('MeterHubVirtual', 'Warnings'))->invoke($lichtOG, $nodes34);
$warn34Text = implode(' | ', $warn34);
check('34g: nicht mehr existierender Schalter wird gemeldet', str_contains($warn34Text, 'Kaputter Schalter') && str_contains($warn34Text, 'existiert nicht mehr'), $warn34Text);
check('34g: Nicht-Bool-Variable als Schalter wird gemeldet', str_contains($warn34Text, 'Falscher Typ') && str_contains($warn34Text, 'keine Bool-Variable'), $warn34Text);
check('34g: Schalter an abgezogener Zeile (Heizstab) wird gemeldet', str_contains($warn34Text, 'Heizstab') && str_contains($warn34Text, 'abgezogen'), $warn34Text);

echo "  34h) FindSwitches(): trägt Schalter für vorhandene Zeilen ohne SwitchID nach\n";
$litCat2 = obj(3051, 0, 'Leuchte Küche', 10);
vari(3052, 'Leistung', $litCat2, '', 'MHB.W', 9.0);
vari(3053, 'Schalter', $litCat2, '', '~Switch', false, 0, 0, 1);
$altRows = [['Name' => 'Leuchte Küche', 'Factor' => 100, 'PowerID' => 3052, 'EnergyImportID' => 0, 'EnergyExportID' => 0]]; // altes Format, kein SwitchID
$resFind = $lichtOG->FindSwitches(json_encode($altRows));
check('34h: Ergebnistext meldet einen gefundenen Schalter', str_contains($resFind, '1 Schalter gefunden'), $resFind);
$rowsAfterFind = json_decode($GLOBALS['FORMFIELDS']['Nodes']['values'] ?? '[]', true);
check('34h: SwitchID in der offenen Maske nachgetragen', ($rowsAfterFind[0]['SwitchID'] ?? 0) === 3053, json_encode($rowsAfterFind));

echo "\n35) Objektbaum als Mitglieder-Quelle (0.25.0, Dietmars Anregung 11.09.2026: \"nur durch die Anordnung im Objektbaum zusammenbauen … Reihenfolge nach Einsortierung\")\n";
$GLOBALS['LEGACY_LIST'] = false;
// Block 9 legt absichtlich ein „fremdes" NRG.Watt/NRG.kWh an (Suffix
// FREMD) — hier wieder echte Einheiten, sonst meldet die Einheiten-Prüfung
// für jede verschachtelte Instanz W vs. FREMD.
$GLOBALS['PROFILES']['NRG.Watt'] = ['Digits' => 0, 'Suffix' => ' W'];
$GLOBALS['PROFILES']['NRG.kWh'] = ['Digits' => 1, 'Suffix' => ' kWh'];
const T35_GV = '{ADF18291-2E60-4354-92F5-B96863C127C8}';
function t35_link($parent, $target, $name, $pos) {
    $l = IPS_CreateLink();
    IPS_SetName($l, $name);
    IPS_SetLinkTargetID($l, $target);
    IPS_SetParent($l, $parent);
    IPS_SetPosition($l, $pos);
    return $l;
}
function t35_apply($iid) { IPS_ApplyChanges($iid); return $GLOBALS['MODOBJ'][$iid]; }
function t35_out($iid, $ident) { $v = IPS_GetObjectIDByIdent($ident, $iid); return $v ? GetValue($v) : null; }
function t35_call($obj, $method, ...$args) { return (new ReflectionMethod('MeterHubVirtual', $method))->invoke($obj, ...$args); }
function t35_names($obj) { return array_column(t35_call($obj, 'Nodes'), 'name'); }
function t35_find($els, $name) {
    foreach ((array)$els as $e) {
        if (is_array($e)) {
            if (($e['name'] ?? null) === $name) { return $e; }
            $r = t35_find($e, $name);
            if ($r !== null) { return $r; }
        }
    }
    return null;
}
check('35: Test-IDs 4700/4800 frei', !IPS_ObjectExists(4700) && !IPS_ObjectExists(4800) && !IPS_ObjectExists(4801));

echo "  35a) neue Instanz ohne Tabellenzeilen startet im Objektbaum-Modus\n";
$aIid = IPS_CreateInstance(T35_GV);
IPS_SetParent($aIid, 10);
IPS_SetName($aIid, 'Fahrzeugbeladung');
$a = t35_apply($aIid);
check('35a: IsTreeMode() ohne jede Einstellung', t35_call($a, 'IsTreeMode') === true);
check('35a: leer ist kein Fehler (Status 102)', ($GLOBALS['STATUS'][$aIid] ?? 0) === 102, (string)($GLOBALS['STATUS'][$aIid] ?? ''));

echo "  35b) Links in falscher Anlage-Reihenfolge — Mitglieder folgen der Position, Summen stimmen\n";
$lWb = t35_link($aIid, 300, 'Wallbox', 200);     // zuerst angelegt, aber weiter hinten
$lWp = t35_link($aIid, 200, 'Wärmepumpe', 110);
$a = t35_apply($aIid);
check('35b: Reihenfolge nach Position, nicht nach Anlage', t35_names($a) === ['Wärmepumpe', 'Wallbox'], json_encode(t35_names($a)));
check('35b: Leistung = 1200 + 1800', abs((float)t35_out($aIid, 'power') - 3000.0) < 0.01, (string)t35_out($aIid, 'power'));
check('35b: Bezug = 9000 + 5000', abs((float)t35_out($aIid, 'energy_import') - 14000.0) < 0.01, (string)t35_out($aIid, 'energy_import'));
$msgs = array_keys($GLOBALS['MSGS'][$aIid] ?? []);
check('35b: Kind-Meldungen an der Instanz abonniert', in_array("$aIid:" . OM_CHILDADDED, $msgs, true) && in_array("$aIid:" . OM_CHILDREMOVED, $msgs, true), json_encode($msgs));
check('35b: Position/Name/Ziel des Links und Löschen des Ziels abonniert', in_array("$lWb:" . OM_CHANGEPOSITION, $msgs, true) && in_array("$lWb:" . LM_CHANGETARGET, $msgs, true) && in_array('300:' . OM_UNREGISTER, $msgs, true), json_encode($msgs));

echo "  35c) Anteil über die Mitglieder-Einstellungen — per MemberID und ersatzweise per Zeilen-Position\n";
IPS_SetProperty($aIid, 'MemberSettings', json_encode([['MemberID' => $lWp, 'Factor' => 50]]));
$a = t35_apply($aIid);
check('35c: Wärmepumpe zur Hälfte (600 + 1800)', abs((float)t35_out($aIid, 'power') - 2400.0) < 0.01, (string)t35_out($aIid, 'power'));
IPS_SetProperty($aIid, 'MemberSettings', json_encode([['Factor' => 100], ['Factor' => -100]]));
$a = t35_apply($aIid);
check('35c: ohne MemberID gilt die Zeilen-Position (1200 − 1800)', abs((float)t35_out($aIid, 'power') + 600.0) < 0.01, (string)t35_out($aIid, 'power'));
IPS_SetProperty($aIid, 'MemberSettings', '[]');
$a = t35_apply($aIid);

echo "  35d) Umsortieren/Umbenennen im Objektbaum wird ohne \"Übernehmen\" nachgeführt\n";
IPS_SetPosition($lWb, 100);
$recalcMsg = $a->Recalc();
check('35d: Recalc() erkennt die neue Position und wendet neu an', str_contains($recalcMsg, 'neu übernommen'), $recalcMsg);
check('35d: jetzt Wallbox vorn', t35_names($a) === ['Wallbox', 'Wärmepumpe'], json_encode(t35_names($a)));
IPS_SetName($lWb, 'Wallbox Garage');
$a->MessageSink(time(), $lWb, OM_CHANGENAME, []);
check('35d: MessageSink() übernimmt den neuen Namen (Fingerabdruck aktuell)', $a->ReadAttributeString('TreeSignature') === t35_call($a, 'TreeSignature', t35_call($a, 'Nodes')));
$sigBefore = $a->ReadAttributeString('TreeSignature');
$a->MessageSink(time(), 424242, OM_CHANGENAME, []);
check('35d: fremde Meldung ohne Änderung lässt alles, wie es ist', $a->ReadAttributeString('TreeSignature') === $sigBefore);

echo "  35e) toter Link: Warnung statt Fehler, erscheint als \"Ziel fehlt\"\n";
$lDead = t35_link($aIid, 999999, 'Altes Gerät', 300);
$a = t35_apply($aIid);
check('35e: kein Fehler, rechnet weiter (102)', ($GLOBALS['STATUS'][$aIid] ?? 0) === 102, json_encode(t35_call($a, 'Validate')));
$warn35 = implode(' | ', t35_call($a, 'Warnings', t35_call($a, 'Nodes')));
check('35e: Warnung nennt das Mitglied und „existiert nicht mehr"', str_contains($warn35, 'Altes Gerät') && str_contains($warn35, 'existiert nicht mehr'), $warn35);
$form35 = json_decode(cf($a), true);
$list35 = t35_find($form35, 'MemberSettings');
$found35 = array_column($list35['values'] ?? [], 'Found');
check('35e: Formular-Liste zeigt „Ziel fehlt"', count(array_filter($found35, fn($f) => str_contains($f, 'Ziel fehlt'))) === 1, json_encode($found35));
$cols35 = array_column($list35['columns'] ?? [], null, 'name');
check('35e: Liste lädt nicht die gespeicherten Zeilen, MemberID wird mitgespeichert', ($list35['loadValuesFromConfiguration'] ?? true) === false
    && ($cols35['MemberID']['save'] ?? false) === true && !isset($cols35['MemberID']['edit']));
check('35e: Formel-Tabelle „Nodes" gibt es im Baum-Modus nicht', t35_find($form35, 'Nodes') === null);
IPS_DeleteLink($lDead);
$a = t35_apply($aIid);
check('35e: nach dem Löschen sind die Abos des Links gelöst', !isset($GLOBALS['MSGS'][$aIid]["$lDead:" . OM_CHANGEPOSITION]));

echo "  35f) Selbstbezug blockiert, Ausgaben bleiben erhalten\n";
$powerVid35 = IPS_GetObjectIDByIdent('power', $aIid);
$lSelf = t35_link($aIid, $aIid, 'Ich selbst', 400);
$a = t35_apply($aIid);
check('35f: Fehlerstatus 201 mit Begründung', ($GLOBALS['STATUS'][$aIid] ?? 0) === 201 && str_contains(implode(' ', t35_call($a, 'Validate')), 'diese Instanz selbst'), json_encode(t35_call($a, 'Validate')));
check('35f: Ausgabevariable nicht gelöscht', IPS_GetObjectIDByIdent('power', $aIid) === $powerVid35);
IPS_DeleteLink($lSelf);
$a = t35_apply($aIid);
check('35f: nach Entfernen wieder aktiv', ($GLOBALS['STATUS'][$aIid] ?? 0) === 102);

echo "  35g) Verschachteln: virtueller Zähler als Mitglied; Kreisverweis wird abgelehnt bzw. blockiert\n";
$bIid = IPS_CreateInstance(T35_GV);
IPS_SetParent($bIid, 10);
IPS_SetName($bIid, 'Hausanschluss virtuell');
t35_link($bIid, 100, 'Hausanschluss', 100);
t35_apply($bIid);
check('35g: B rechnet den Hausanschluss durch (5000 W)', abs((float)t35_out($bIid, 'power') - 5000.0) < 0.01, (string)t35_out($bIid, 'power'));
$lBA = t35_link($bIid, $aIid, 'Fahrzeugbeladung', 110);   // B enthält jetzt A
t35_apply($bIid);
$res35 = $a->AddDevice($bIid);
check('35g: AddDevice(B) in A wird als Kreisverweis abgelehnt, kein Link angelegt', str_contains($res35, 'Kreisverweis') && count(t35_call($a, 'TreeMembers')) === 2, $res35);
$lAB = t35_link($aIid, $bIid, 'Hausanschluss virtuell', 300);  // von Hand trotzdem angelegt
$a = t35_apply($aIid);
check('35g: Kreisverweis blockiert (201)', ($GLOBALS['STATUS'][$aIid] ?? 0) === 201 && str_contains(implode(' ', t35_call($a, 'Validate')), 'Kreisverweis'), json_encode(t35_call($a, 'Validate')));
IPS_DeleteLink($lBA);
t35_apply($bIid);
$a = t35_apply($aIid);
check('35g: ohne Rückweg rechnet A die verschachtelte Instanz mit (1800 + 1200 + 5000)', ($GLOBALS['STATUS'][$aIid] ?? 0) === 102 && abs((float)t35_out($aIid, 'power') - 8000.0) < 0.01, (string)t35_out($aIid, 'power'));
check('35g: members[] nennt die verschachtelte Instanz als Mitglied', in_array('Hausanschluss virtuell', array_column(json_decode($a->GetFunctions(), true)['members'] ?? [], 'name'), true));

echo "  35h) Link auf eine einzelne Variable: Rolle automatisch bzw. aus den Einstellungen\n";
vari(4800, 'Zwischenstecker Leistung', 10, '', 'MHB.W', 250.0);
vari(4801, 'Rohwert ohne Einheit', 10, '', '', 7.0);
$lVarP = t35_link($aIid, 4800, 'Zwischenstecker', 500);
$lVarX = t35_link($aIid, 4801, 'Rohwert', 510);
IPS_SetProperty($aIid, 'MemberSettings', json_encode([['MemberID' => $lVarX, 'Role' => 'exp']]));
$a = t35_apply($aIid);
check('35h: W-Variable automatisch als Leistung (+250)', abs((float)t35_out($aIid, 'power') - 8250.0) < 0.01, (string)t35_out($aIid, 'power'));
// Seit 0.28.3 läuft ein Summen-Zählerstand bei geänderter Zusammensetzung
// nahtlos weiter (Block 40) — das neue Mitglied ändert die Einspeisung also
// erst einmal nicht. Wie eine frische Instanz (Ausgleich leer) ergibt sich
// dann die reine Summe mit dem neuen Mitglied.
check('35h: neue Rolle ändert die Zusammensetzung — Einspeisung läuft nahtlos weiter (8000)', abs((float)t35_out($aIid, 'energy_export') - 8000.0) < 0.01, (string)t35_out($aIid, 'energy_export'));
$GLOBALS['ATTR'][$aIid]['EnergyContinuity'] = '{}';
$a->Recalc();
check('35h: Variable ohne Einheit per Rolle als Einspeisung (8000 + 7)', abs((float)t35_out($aIid, 'energy_export') - 8007.0) < 0.01, (string)t35_out($aIid, 'energy_export'));
$warn35h = implode(' | ', t35_call($a, 'Warnings', t35_call($a, 'Nodes')));
check('35h: keine „Leistung ohne Bezug"-Warnung für einen Einzel-Variablen-Link', !str_contains($warn35h, 'Zwischenstecker'), $warn35h);

echo "  35i) AddDevice() legt einen Link am Ende an und lehnt Doppelte ab\n";
meter(4700, 'Garage', 700.0, 3000.0);
$resAdd = $a->AddDevice(4700);
$a = $GLOBALS['MODOBJ'][$aIid];
$members35 = t35_call($a, 'TreeMembers');
$last35 = end($members35);
check('35i: Link auf das Gerät angelegt, als letztes Mitglied', str_contains($resAdd, 'als Mitglied verknüpft') && $last35['target'] === 4700 && $last35['isLink'], $resAdd);
check('35i: sofort wirksam (Leistung + 700)', abs((float)t35_out($aIid, 'power') - 8950.0) < 0.01, (string)t35_out($aIid, 'power'));
$resDup = $a->AddDevice(4700);
check('35i: zweites Mal abgelehnt, kein zweiter Link', str_contains($resDup, 'bereits Mitglied') && count(t35_call($a, 'TreeMembers')) === count($members35), $resDup);
check('35i: vorhandene Rolle-Einstellung blieb beim Speichern erhalten', abs((float)t35_out($aIid, 'energy_export') - 8007.0) < 0.01, (string)t35_out($aIid, 'energy_export'));

echo "  35j) Hochrechnen im Baum-Modus arbeitet auf der offenen Mitglieder-Tabelle\n";
$GLOBALS['FORMFIELDS'] = [];
$resCalc = $a->AddCalculatedEnergy(json_encode(t35_call($a, 'TreeFormRows')));
$calcRows = json_decode($GLOBALS['FORMFIELDS']['MemberSettings']['values'] ?? '[]', true);
$calcRow = array_values(array_filter($calcRows, fn($r) => $r['MemberID'] === $lVarP))[0] ?? [];
$calcVid = IPS_GetObjectIDByIdent('calc_energy_4800', $aIid);
check('35j: Zwischenstecker bekommt eine hochgerechnete Bezugs-Variable als Übersteuerung', $calcVid && ($calcRow['EnergyImportID'] ?? 0) === $calcVid, $resCalc . ' ' . json_encode($calcRow));
check('35j: hochgerechnete Variable (Ident) zählt nicht als Mitglied', !in_array($calcVid, array_column(t35_call($a, 'TreeMembers'), 'member'), true));

echo "  35k) Tabellen-Instanz bleibt Tabelle; ConvertToTree() liefert rechnerisch dasselbe\n";
$cIid = IPS_CreateInstance(T35_GV);
IPS_SetParent($cIid, 10);
IPS_SetProperty($cIid, 'Nodes', json_encode([
    ['Name' => 'Wärmepumpe', 'Factor' => 100, 'PowerID' => 203, 'EnergyImportID' => 204, 'EnergyExportID' => 0, 'SwitchID' => 0],
    ['Name' => 'Halbe Wallbox', 'Factor' => -50, 'PowerID' => 303, 'EnergyImportID' => 0, 'EnergyExportID' => 0, 'SwitchID' => 0],
]));
$c = t35_apply($cIid);
check('35k: Instanz mit Zeilen bleibt im Tabellen-Modus', t35_call($c, 'IsTreeMode') === false);
$formC = json_decode(cf($c), true);
check('35k: Umstell-Angebot sichtbar', t35_find($formC, 'TreeOfferPanel') !== null);
$beforeP = (float)t35_out($cIid, 'power');
$beforeI = (float)t35_out($cIid, 'energy_import');
$resConv = $c->ConvertToTree();
$c = $GLOBALS['MODOBJ'][$cIid];
check('35k: Umstellung gemeldet (1 aufs Gerät, 1 auf Variable)', str_contains($resConv, '1 aufs Gerät, 1 auf eine einzelne Variable'), $resConv);
check('35k: jetzt Baum-Modus, Tabelle leer, Sicherung vorhanden', t35_call($c, 'IsTreeMode') === true && IPS_GetProperty($cIid, 'Nodes') === '[]' && $c->ReadAttributeString('NodesBackup') !== '');
$mC = t35_call($c, 'TreeMembers');
check('35k: erster Link aufs Gerät (exakte Übereinstimmung), zweiter auf die Variable', ($mC[0]['target'] ?? 0) === 200 && ($mC[1]['target'] ?? 0) === 303, json_encode($mC));
check('35k: Leistung unverändert (1200 − 900)', abs((float)t35_out($cIid, 'power') - $beforeP) < 0.01 && abs($beforeP - 300.0) < 0.01, "$beforeP → " . t35_out($cIid, 'power'));
check('35k: Bezug unverändert', abs((float)t35_out($cIid, 'energy_import') - $beforeI) < 0.01, "$beforeI → " . t35_out($cIid, 'energy_import'));
check('35k: zweiter Aufruf ändert nichts', str_contains($c->ConvertToTree(), 'bereits'));

echo "  35l) Dashboard-Befunde 11.09.2026: Schalter am Ziel erkennen, leere Link-Namen, sourceCount\n";
check('35l: Test-IDs 4900–4933 frei', !IPS_ObjectExists(4900) && !IPS_ObjectExists(4910) && !IPS_ObjectExists(4920) && !IPS_ObjectExists(4930));
function t35_zwave($iid, $name, $power, array $bools) {
    obj($iid, 1, $name, 10);
    $GLOBALS['INSTMOD'][$iid] = '{TEST-ZWAVE}';
    if ($power !== null) { vari($iid + 1, 'Leistung', $iid, '', 'MHB.W', $power); }
    $i = 2;
    foreach ($bools as $ident => $bname) { vari($iid + $i++, $bname, $iid, $ident, '~Switch', false, 0, 0, 1); }
}
t35_zwave(4900, 'Terrasse', 40.0, ['StatusVariable' => 'Status', 'DataVariableBoolean' => 'Daten (Boolean)']);
t35_zwave(4910, 'Flur', 20.0, ['StatusVariable' => 'Status']);
t35_zwave(4920, 'Zweikanal', 10.0, ['Ch1' => 'Kanal 1', 'Ch2' => 'Kanal 2']);
t35_zwave(4930, 'Nur Schalter', null, ['StatusVariable' => 'Status']);
$dIid = IPS_CreateInstance(T35_GV);
IPS_SetParent($dIid, 10);
IPS_SetProperty($dIid, 'Function', 'light');
$lTer = t35_link($dIid, 4900, '', 100);   // Links ohne eigenen Namen
$lFlur = t35_link($dIid, 4910, '', 110);
$lZwei = t35_link($dIid, 4920, '', 120);
$lNur = t35_link($dIid, 4930, '', 130);
$d = t35_apply($dIid);
$nodesD = t35_call($d, 'Nodes');
check('35l: leerer Link-Name fällt auf den Zielnamen zurück', array_column($nodesD, 'name') === ['Terrasse', 'Flur', 'Zweikanal', 'Nur Schalter'], json_encode(array_column($nodesD, 'name'), JSON_UNESCAPED_UNICODE));
check('35l: Schalter automatisch erkannt — Terrasse wählt eindeutig die StatusVariable, Zweikanal bleibt offen', array_column($nodesD, 'switch') === [4902, 4912, 0, 4932], json_encode(array_column($nodesD, 'switch')));
$warnD = implode(' | ', t35_call($d, 'Warnings', $nodesD));
check('35l: mehrdeutiger Zweikanal-Aktor wird gewarnt statt geraten', str_contains($warnD, 'Zweikanal') && str_contains($warnD, 'nicht eindeutig'), $warnD);
check('35l: Gruppenschalter entsteht ohne jede Einstellung', (bool)IPS_GetObjectIDByIdent('group_switch', $dIid));
$gfD = json_decode($d->GetFunctions(), true);
check('35l: members[] tragen Namen und switchID', array_column($gfD['members'], 'name')[0] === 'Terrasse' && array_column($gfD['members'], 'switchID')[1] === 4912, json_encode($gfD['members'], JSON_UNESCAPED_UNICODE));
check('35l: sourceCount zählt nur messende Mitglieder (3 von 4)', ($gfD['assignments'][0]['sourceCount'] ?? -1) === 3 && count($gfD['members']) === 4, json_encode($gfD['assignments'][0]['sourceCount'] ?? null));
$rowsD = t35_call($d, 'TreeFormRows');
check('35l: Formular speichert den automatischen Schalter NICHT als Übersteuerung', ($rowsD[0]['SwitchID'] ?? -1) === 0 && str_contains($rowsD[0]['Found'], 'Schalter: Status'), json_encode($rowsD[0], JSON_UNESCAPED_UNICODE));
IPS_SetProperty($dIid, 'MemberSettings', json_encode([['MemberID' => $lFlur, 'NoSwitch' => true], ['MemberID' => $lZwei, 'SwitchID' => 4923]]));
$d = t35_apply($dIid);
check('35l: „nicht schalten" und Übersteuerung wirken', array_column(t35_call($d, 'Nodes'), 'switch') === [4902, 0, 4923, 4932], json_encode(array_column(t35_call($d, 'Nodes'), 'switch')));

echo "  35m) Mitglieder im Formular bearbeiten (Dietmars Wunsch 11.09.2026): hinzufügen, löschen, umsortieren, umbenennen, Ziel ändern\n";
check('35m: Test-IDs 4950/4960 frei', !IPS_ObjectExists(4950) && !IPS_ObjectExists(4960));
meter(4950, 'Sauna', 3000.0, 800.0);
$eIid = IPS_CreateInstance(T35_GV);
IPS_SetParent($eIid, 10);
$lE1 = t35_link($eIid, 200, 'WP', 100);
$lE2 = t35_link($eIid, 300, 'WB', 110);
vari(4960, 'Direkter Zähler', $eIid, '', 'MHB.W', 55.0);   // direkt (kein Link) einsortiert
IPS_SetPosition(4960, 120);
$e = t35_apply($eIid);
$listE = t35_find(json_decode(cf($e), true), 'MemberSettings');
check('35m: Tabelle erlaubt Hinzufügen, Löschen und Umsortieren', ($listE['add'] ?? false) === true && ($listE['delete'] ?? false) === true && ($listE['changeOrder'] ?? false) === true);
$colsE = array_column($listE['columns'] ?? [], null, 'name');
check('35m: Name und Ziel editierbar, Ausgangswerte unsichtbar mitgespeichert', isset($colsE['Name']['edit'], $colsE['Target']['edit'])
    && ($colsE['OrigName']['save'] ?? false) === true && ($colsE['OrigName']['visible'] ?? true) === false && ($colsE['Form']['save'] ?? false) === true);
$rowsE = array_column($listE['values'], null, 'MemberID');
// Nutzer: WB und den direkten Zähler löschen, WP umbenennen, neue Zeile
// „Garage" (4700) mit 50 % ganz nach oben, dazu eine Doppel-Zeile auf 200
// und eine neue Zeile ohne Ziel.
$newRow = ['MemberID' => 0, 'Name' => '', 'Target' => 4700, 'OrigName' => '', 'OrigTarget' => 0, 'Form' => true, 'Factor' => 50, 'Role' => '', 'PowerID' => 0, 'EnergyImportID' => 0, 'EnergyExportID' => 0, 'SwitchID' => 0, 'NoSwitch' => false];
$wpRow = array_merge($rowsE[$lE1], ['Name' => 'Wärmepumpe neu']);
IPS_SetProperty($eIid, 'MemberSettings', json_encode([$newRow, $wpRow, array_merge($newRow, ['Target' => 200, 'Factor' => 100]), array_merge($newRow, ['Target' => 0])]));
$e = t35_apply($eIid);
$notesE = $e->ReadAttributeString('ReconcileNotes');
check('35m: gelöschte Link-Zeile löscht den Link', !IPS_ObjectExists($lE2));
check('35m: direkt einsortierter Zähler wird NICHT gelöscht, sondern gemeldet', IPS_ObjectExists(4960) && str_contains($notesE, 'nie gel'), $notesE);
check('35m: neuer Link angelegt, umbenannt, Reihenfolge wie im Formular', t35_names($e) === ['Garage', 'Wärmepumpe neu', 'Direkter Zähler'], json_encode(t35_names($e), JSON_UNESCAPED_UNICODE));
check('35m: Anteil der neuen Zeile gilt (0,5 × 700 + 1200 + 55)', abs((float)t35_out($eIid, 'power') - 1605.0) < 0.01, (string)t35_out($eIid, 'power'));
check('35m: Doppel-Zeile und Zeile ohne Ziel gemeldet statt angelegt', str_contains($notesE, 'bereits Mitglied') && str_contains($notesE, 'ohne Ziel') && count(t35_call($e, 'TreeMembers')) === 3, $notesE);
$formLabels = json_encode(json_decode(cf($e), true), JSON_UNESCAPED_UNICODE);
check('35m: Hinweise stehen im Formular', str_contains($formLabels, 'Beim letzten'));

IPS_SetName($lE1, 'Im Baum umbenannt');
$e = t35_apply($eIid);
check('35m: spätere Umbenennung im Objektbaum wird nicht vom alten Formular-Stand überschrieben', IPS_GetName($lE1) === 'Im Baum umbenannt');
$resSauna = $e->AddDevice(4950);
$e = $GLOBALS['MODOBJ'][$eIid];
check('35m: interne Speicherung (AddDevice) spielt keinen alten Formular-Stand zurück', IPS_GetName($lE1) === 'Im Baum umbenannt' && count(t35_call($e, 'TreeMembers')) === 4, $resSauna);
check('35m: Anteil der Formular-Zeile bleibt dabei erhalten (+3000 Sauna)', abs((float)t35_out($eIid, 'power') - 4605.0) < 0.01, (string)t35_out($eIid, 'power'));

$rowsE2 = t35_find(json_decode(cf($e), true), 'MemberSettings')['values'];
foreach ($rowsE2 as &$r) { if ($r['MemberID'] === $lE1) { $r['Target'] = 4920; } }
unset($r);
array_unshift($rowsE2, array_pop($rowsE2));   // Drag & Drop: letzte Zeile (Sauna) nach oben
IPS_SetProperty($eIid, 'MemberSettings', json_encode($rowsE2));
$e = t35_apply($eIid);
check('35m: Ziel geändert (Link zeigt jetzt auf den Zweikanal-Aktor)', (IPS_GetLink($lE1)['TargetID'] ?? 0) === 4920);
check('35m: Umsortieren setzt die Positionen', t35_names($e) === ['Sauna', 'Garage', 'Im Baum umbenannt', 'Direkter Zähler'], json_encode(t35_names($e), JSON_UNESCAPED_UNICODE));
check('35m: ohne Probleme keine Hinweise', $e->ReadAttributeString('ReconcileNotes') === '');

echo "  35m2) Übernehmen ohne eigene Umsortierung überschreibt keine Umsortierung von außen (HeishaMon-Fund im Symcon-Store-Review 23.09.2026)\n";
check('35m2: Test-IDs 4970/4972/4974 frei', !IPS_ObjectExists(4970) && !IPS_ObjectExists(4972) && !IPS_ObjectExists(4974));
meter(4970, 'Reorder A', 100.0, 10.0);
meter(4972, 'Reorder B', 200.0, 20.0);
meter(4974, 'Reorder C', 300.0, 30.0);
$fIid = IPS_CreateInstance(T35_GV);
IPS_SetParent($fIid, 10);
$lF1 = t35_link($fIid, 4970, 'A', 100);
$lF2 = t35_link($fIid, 4972, 'B', 110);
$lF3 = t35_link($fIid, 4974, 'C', 120);
$f = t35_apply($fIid);
// Formular öffnen (setzt FormSnapshot = [A, B, C]), Zeilen unverändert wieder
// einreichen — der Nutzer hat die Liste selbst NICHT angefasst.
$rowsF = t35_find(json_decode(cf($f), true), 'MemberSettings')['values'];
check('35m2: Formular zeigt A, B, C', array_column($rowsF, 'Name') === ['A', 'B', 'C'], json_encode(array_column($rowsF, 'Name')));
// Während die Maske offen war, hat jemand im Objektbaum umsortiert — hier
// simuliert durch direktes IPS_SetPosition, unabhängig von diesem Formular.
IPS_SetPosition($lF1, 999);
check('35m2: externe Umsortierung wirkt sofort im Baum (B, C, A)', t35_names($f) === ['B', 'C', 'A'], json_encode(t35_names($f)));
IPS_SetProperty($fIid, 'MemberSettings', json_encode($rowsF));
$f = t35_apply($fIid);
check('35m2: unverändertes Übernehmen wirft die externe Umsortierung NICHT zurück (bleibt B, C, A)', t35_names($f) === ['B', 'C', 'A'], json_encode(t35_names($f)));
check('35m2: keine Hinweise, kein stiller Fehlschlag', $f->ReadAttributeString('ReconcileNotes') === '');
// Gegenprobe: sortiert der Nutzer jetzt selbst im Formular um, gilt das weiter.
// (Erste Zeile ans Ende — NICHT einfach der vorige Öffnungsstand [A,B,C],
// sonst träfe die Einreichung zufällig wieder den zuletzt abgeglichenen Stand
// und der „schon bekannt"-Kurzschluss oben würde den Test verfälschen.)
$rowsF2 = t35_find(json_decode(cf($f), true), 'MemberSettings')['values'];
array_push($rowsF2, array_shift($rowsF2));   // erste Zeile ans Ende
IPS_SetProperty($fIid, 'MemberSettings', json_encode($rowsF2));
$f = t35_apply($fIid);
check('35m2: echtes Umsortieren im Formular wirkt weiterhin', t35_names($f) === ['C', 'A', 'B'], json_encode(t35_names($f)));

echo "  35n) Dashboard-Befund 11.09.2026: Wallbox-Gesamtleistung statt einer Phase — Vertrag des Ziels, Ident \"power\", Rangfolge\n";
check('35n: Test-IDs 5000–5212 frei', !IPS_ObjectExists(5000) && !IPS_ObjectExists(5100) && !IPS_ObjectExists(5200) && !IPS_ObjectExists(5210));
$GLOBALS['MODULES']['{TEST-CHUB}'] = ['ModuleID' => '{TEST-CHUB}', 'Prefix' => 'TESTCHUB'];
function t35_wallbox($iid, $guid, $label) {
    obj($iid, 1, $label, 10);
    $GLOBALS['INSTMOD'][$iid] = $guid;
    obj($iid + 1, 0, 'Gerät', $iid);
    vari($iid + 2, 'Ladeleistung', $iid + 1, 'power', 'MHB.W', 11000.0);
    vari($iid + 3, 'Energie gesamt', $iid + 1, 'energy_total', 'MHB.kWh', 1234.0);
    vari($iid + 4, 'Energie Ladevorgang', $iid + 1, 'energy_session', 'MHB.kWh', 5.0);
    obj($iid + 5, 0, 'Phasen', $iid);   // zuletzt angelegt — die alte Suche nahm sie zuerst
    vari($iid + 6, 'Leistung L1', $iid + 5, 'power_l1', 'MHB.W', 3700.0);
    vari($iid + 7, 'Leistung L2', $iid + 5, 'power_l2', 'MHB.W', 3650.0);
    vari($iid + 8, 'Leistung L3', $iid + 5, 'power_l3', 'MHB.W', 3650.0);
}
t35_wallbox(5000, '{TEST-CHUB}', 'WB 1');
$GLOBALS['CONTRACT'][5000] = [['function' => 'charger', 'powerID' => 5002, 'energyImportID' => 5003, 'measured' => true]];
$mWb = t35_call($a, 'MetersOfDevice', 5000);
check('35n: Vertrag des Link-Ziels gewinnt (Gesamtleistung + Gesamtzähler)', $mWb['power'] === 5002 && $mWb['imp'] === 5003, json_encode($mWb));
$GLOBALS['CONTRACT'][5000] = [['function' => 'charger', 'powerID' => 5002, 'energyImportID' => 5004, 'energyKind' => 'interval']];
$mWbI = t35_call($a, 'MetersOfDevice', 5000);
check('35n: Vertrag mit energyKind "interval" liefert keinen Zähler', $mWbI['power'] === 5002 && $mWbI['imp'] === 0, json_encode($mWbI));
$GLOBALS['CONTRACT'][5000] = [['function' => 'charger', 'powerID' => 5002, 'energyImportID' => 5003]];
t35_wallbox(5100, '{TEST-NOCONTRACT}', 'WB ohne Vertrag');
$mNo = t35_call($a, 'MetersOfDevice', 5100);
check('35n: ohne Vertrag: Ident "power" statt Phase, Gesamtzähler vor Ladevorgangs-Zähler', $mNo['power'] === 5102 && $mNo['imp'] === 5103, json_encode($mNo));
obj(5200, 1, 'Fremdgerät', 10);
$GLOBALS['INSTMOD'][5200] = '{TEST-NOCONTRACT}';
obj(5201, 0, 'Werte', 5200);
vari(5202, 'Wirkleistung', 5201, '', 'MHB.W', 900.0);
obj(5203, 0, 'Phasen', 5200);
vari(5204, 'Leistung Phase 1', 5203, '', 'MHB.W', 300.0);
$mGen = t35_call($a, 'MetersOfDevice', 5200);
check('35n: generische Suche: Phasenwert nachrangig, unabhängig von der Kategorie-Reihenfolge', $mGen['power'] === 5202, json_encode($mGen));
obj(5210, 1, 'Zweikanal-Messer', 10);
$GLOBALS['INSTMOD'][5210] = '{TEST-NOCONTRACT}';
vari(5211, 'Leistung Kanal A', 5210, '', 'MHB.W', 100.0);
vari(5212, 'Leistung Kanal B', 5210, '', 'MHB.W', 200.0);
$mTwo = t35_call($a, 'MetersOfDevice', 5210);
check('35n: zwei gleichwertige Gesamtwerte: erster gewählt, zweiter gemeldet', $mTwo['power'] === 5211 && $mTwo['extraPower'] === [5212], json_encode($mTwo));
$fIid = IPS_CreateInstance(T35_GV);
IPS_SetParent($fIid, 10);
t35_link($fIid, 5000, 'WB 1', 100);
t35_link($fIid, 5210, 'Zweikanal', 110);
$f = t35_apply($fIid);
check('35n: Summe mit der Gesamtleistung der Wallbox (11000 + 100)', abs((float)t35_out($fIid, 'power') - 11100.0) < 0.01, (string)t35_out($fIid, 'power'));
$warnF = implode(' | ', t35_call($f, 'Warnings', t35_call($f, 'Nodes')));
check('35n: Warnung für den mehrdeutigen Messer', str_contains($warnF, 'Zweikanal') && str_contains($warnF, 'mehrere gleichwertige'), $warnF);

echo "\n36) blue'Log SCADA – Datenlogger (Adresse 97): Rohwerte live am Solarpark gemessen (blue'Log .201, 11.09.2026)\n";
class T36_FakeModbus extends MHUB_ModbusTcpClient
{
    public $regs = [];
    public function __construct() { parent::__construct('', 0, 97); }
    public function readHolding($startReg, $count)
    {
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            if (!array_key_exists($startReg + $i, $this->regs)) { return null; }
            $out[] = $this->regs[$startReg + $i];
        }
        return $out;
    }
}
class T36_FakeHub
{
    public $v = [];
    public function SetVarBool($i, $x)  { $this->v[$i] = $x; }
    public function SetVarFloat($i, $x) { $this->v[$i] = $x; }
    public function SetVarInt($i, $x)   { $this->v[$i] = $x; }
    public $groups = [];
    public function GroupActive($g)     { return !empty($this->groups[$g]); }
}
$mb36  = new T36_FakeModbus();
// Echte Rohwörter vom blue'Log .201 (11.09.2026): 10000 = Park-Leistung,
// 10002 reserviert, 10004/10006 = 31,0 installierte/aktive Wechselrichter
// (per Modbus-Zählung bestätigt: 31 WR an SCADA 127–157), 10008/10010 NaN
// (keine Leistungsregelung an diesem XM).
$raw36 = [10000 => 0x9AD0, 10001 => 0x490A, 10002 => 0xFFFF, 10003 => 0xFFFF,
          10004 => 0x0000, 10005 => 0x41F8, 10006 => 0x0000, 10007 => 0x41F8,
          10008 => 0x0000, 10009 => 0x7FC0, 10010 => 0x0000, 10011 => 0x7FC0,
          10100 => 0x0000, 10101 => 0x42C8, 40000 => 0];
$mb36->regs = $raw36;
$hub36 = new T36_FakeHub();
$drv36 = new MHUB_BlueLogScadaLoggerDriver();
check('36: Park-Leistung aus den echten Rohwörtern (9AD0 490A, CDAB = 567725 W)', $drv36->readFast($mb36, $hub36) === true && abs(($hub36->v['power_total'] ?? 0) - 567725.0) < 1, json_encode($hub36->v));
check('36: Gerätetyp 0 = Datenlogger', ($hub36->v['device_type'] ?? -1) === 0);
check('36: installierte/aktive Wechselrichter = 31/31 (V2.27.0: PPC_INV_INST/PPC_INV_AVAIL)', ($hub36->v['inv_installed'] ?? -1) === 31 && ($hub36->v['inv_active'] ?? -1) === 31, json_encode($hub36->v));
check('36: Leistungsregelungs-Werte nur mit aktivierter Gruppe', !isset($hub36->v['p_setpoint_rel']) && !isset($hub36->v['q_available']));
$hub36->groups = ['GroupPpc' => true];
$hub36->v = [];
$drv36->readFast($mb36, $hub36);
check('36: Gruppe aktiv: Sollwert 100 % gelesen, NaN (verfügbare Leistung) nicht geschrieben', ($hub36->v['p_setpoint_rel'] ?? null) === 100.0 && !isset($hub36->v['p_available']) && !isset($hub36->v['q_available']), json_encode($hub36->v));
$hub36->groups = [];
$mb36->regs[10000] = 0xFFFF;
$mb36->regs[10001] = 0xFFFF;
$hub36->v = [];
$drv36->readFast($mb36, $hub36);
check('36: fehlender Wert (0xFFFFFFFF) wird nicht als Zahl geschrieben', !isset($hub36->v['power_total']) && ($hub36->v['connected'] ?? false) === true, json_encode($hub36->v));
$mb36->regs = [];
$hub36->v = [];
check('36: keine Antwort → Verbindung „false"', $drv36->readFast($mb36, $hub36) === false && ($hub36->v['connected'] ?? true) === false);
check('36: rein lesend (kein Schreib-Interface)', !($drv36 instanceof MHUB_WritableMeterDriverInterface));
$drivers36 = (new ReflectionClassConstant('MeterHub', 'DRIVERS'))->getValue();
check('36: Zählertyp registriert', ($drivers36['bluelog_scada_logger'] ?? '') === 'MHUB_BlueLogScadaLoggerDriver');

echo "  36b) Ertrag aus der Leistung hochrechnen (Dietmars Auftrag 11.09.2026: „dann müssen wir die Energie selbst ausrechnen lassen\")\n";
check('36b: Datenlogger meldet hochgerechnete Energie an (Abgabe aus power_total)', $drv36 instanceof MHUB_CalculatedEnergyDriverInterface && $drv36->calculatedEnergy() === ['energy_export' => 'power_total']);
$baseIdents36 = array_column($drv36->getBaseVars(), 0);
check('36b: Variable „Ertrag gesamt (hochgerechnet)" als archivierter Zählerstand', in_array('energy_export', $baseIdents36, true)
    && array_values(array_filter($drv36->getBaseVars(), fn($v) => $v[0] === 'energy_export'))[0][5] === 'energy');
$step = fn($prev, $t, $p, $gap = 300) => (new ReflectionMethod('MeterHub', 'CalcEnergyStep'))->invoke(null, $prev, $t, $p, $gap);
[$k0, $s0] = $step(null, 1000, 500000.0);
check('36b: erster Messwert setzt nur den Ausgangspunkt', $k0 === 0.0 && $s0 === ['t' => 1000, 'p' => 500000.0]);
[$k1, $s1] = $step($s0, 1010, 520000.0);
check('36b: Trapez: (500 + 520 kW)/2 × 10 s = 1,4167 kWh', abs($k1 - 510000.0 * 10 / 3600000.0) < 1e-9, (string)$k1);
[$kSame, $sSame] = $step($s1, 1010, 999999.0);
check('36b: kein neuer Zeitstempel (Takt ohne gültigen Wert) zählt nicht', $kSame === 0.0 && $sSame === $s1);
[$kGap, $sGap] = $step($s1, 1010 + 1000, 400000.0);
check('36b: Lücke > 300 s wird nicht überbrückt, Neustart ab dem neuen Wert', $kGap === 0.0 && $sGap === ['t' => 2010, 'p' => 400000.0]);
[$kNeg, ] = $step(['t' => 3000, 'p' => 0.0], 3010, -50.0);
check('36b: negative Nacht-Leistung lässt den Zähler nicht rückwärts laufen', $kNeg === 0.0);
[$kNan, $sNan] = $step($s1, 1020, NAN);
check('36b: NaN ändert nichts', $kNan === 0.0 && $sNan === $s1);
$sum = 0.0;
$st = null;
for ($t = 0; $t <= 3600; $t += 5) {
    [$k, $st] = $step($st, 100000 + $t, 3600000.0);
    $sum += $k;
}
check('36b: eine Stunde konstant 3,6 MW in 5-s-Schritten = 3600 kWh', abs($sum - 3600.0) < 1e-6, (string)$sum);

echo "\n37) Zählerschutz und Energie-Archiv-Reparatur (Inexogy lieferte am 10./11.09.2026 Zählerstand 0 für eine Übertragungslücke)\n";
$m37 = fn($name, ...$a) => (new ReflectionMethod('MeterHub', $name))->invoke(null, ...$a);
check('37: Nullwert verworfen', $m37('CounterGuardStep', 10982.0, 0.0, 0) === [false, 0, 'null']);
check('37: NaN verworfen', $m37('CounterGuardStep', 10982.0, NAN, 0)[0] === false);
check('37: steigender Wert übernommen, Zähler der Rückschritte zurückgesetzt', $m37('CounterGuardStep', 10982.0, 10982.5, 3) === [true, 0, '']);
check('37: gleicher Wert übernommen', $m37('CounterGuardStep', 10982.0, 10982.0, 0)[0] === true);
check('37: einzelner Rückschritt verworfen', $m37('CounterGuardStep', 10982.0, 10981.9, 0) === [false, 1, 'rueckwaerts']);
check('37: leerer Zähler (0) übernimmt den ersten Wert', $m37('CounterGuardStep', 0.0, 5.0, 0)[0] === true);
$rej = 0;
$res37 = null;
for ($k = 0; $k < 30; $k++) {
    $res37 = $m37('CounterGuardStep', 10982.0, 12.5, $rej);
    $rej = $res37[1];
    if ($res37[0]) { break; }
}
check('37: dauerhaft niedrigerer Stand wird nach 30 Lesungen als Zählertausch übernommen', $res37 === [true, 0, 'reset'] && $k === 29, json_encode([$res37, $k]));

// Das echte Muster: 22:30 gültig, 22:45–08:30 Nullen (40), 08:45 gültig,
// 09:00–10:45 Nullen (8), 11:00 und 11:15 gültig.
$t37 = 1789072200; // 10.09.2026 22:30 Ortszeit
$ser = [[$t37, 10982.005]];
for ($k = 1; $k <= 40; $k++) { $ser[] = [$t37 + $k * 900, 0.0]; }
$ser[] = [$t37 + 41 * 900, 10993.224];
for ($k = 42; $k <= 49; $k++) { $ser[] = [$t37 + $k * 900, 0.0]; }
$ser[] = [$t37 + 50 * 900, 10993.255];
$ser[] = [$t37 + 51 * 900, 10993.260];
$gaps37 = $m37('FindCounterGaps', $ser);
check('37: zwei Lücken erkannt (40 + 8 Nullwerte), getrennt durch den echten Wert von 08:45', count($gaps37) === 2 && count($gaps37[0]['bad']) === 40 && count($gaps37[1]['bad']) === 8
    && $gaps37[0]['after'] === [$t37 + 41 * 900, 10993.224] && $gaps37[1]['before'] === [$t37 + 41 * 900, 10993.224] && $gaps37[0]['zero'], json_encode(array_map(fn($g) => [count($g['bad']), $g['before'], $g['after']], $gaps37)));
// Referenz: erste 20 Viertelstunden doppelt so viel Verbrauch wie danach
$ref37 = [];
$rv = 500.0;
for ($k = 0; $k <= 41; $k++) { $ref37[] = [$t37 + $k * 900, $rv]; $rv += $k < 20 ? 2.0 : 1.0; }
$fillRef = $m37('ShapeFill', $gaps37[0]['before'], $gaps37[0]['after'], $gaps37[0]['bad'], $ref37);
$fillLin = $m37('ShapeFill', $gaps37[0]['before'], $gaps37[0]['after'], $gaps37[0]['bad'], null);
$D = 10993.224 - 10982.005;
$v20ref = $fillRef[19][1];
$v20lin = $fillLin[19][1];
check('37: nach Referenz verteilt (nach 20 Vierteln 40/61 der Menge)', abs($v20ref - (10982.005 + $D * 40 / 61)) < 1e-6, (string)$v20ref);
check('37: ohne Referenz gleichmäßig (20/41 der Menge)', abs($v20lin - (10982.005 + $D * 20 / 41)) < 1e-6, (string)$v20lin);
$mono = true;
$prevV = 10982.005;
foreach ($fillRef as [$ts, $v]) { $mono = $mono && $v >= $prevV && $v <= 10993.224; $prevV = $v; }
check('37: aufgefüllte Reihe steigt monoton und bleibt zwischen den gültigen Ständen', $mono && count($fillRef) === 40);
$back37 = $m37('FindCounterGaps', [[1, 100.0], [2, 100.2], [3, 100.1], [4, 100.3]]);
check('37: einzelner Rückschritt als Lücke ohne Nullwert erkannt', count($back37) === 1 && $back37[0]['bad'] === [3] && !$back37[0]['zero'] && $back37[0]['after'] === [4, 100.3]);
$open37 = $m37('FindCounterGaps', [[1, 100.0], [2, 0.0], [3, 0.0]]);
check('37: Lücke bis zum Ende bleibt offen (kein gültiger Stand danach)', count($open37) === 1 && $open37[0]['after'] === null);
check('37: InterpAt interpoliert und liefert außerhalb null', $m37('InterpAt', [[0, 0.0], [10, 10.0]], 5) === 5.0 && $m37('InterpAt', [[0, 0.0], [10, 10.0]], 11) === null);

echo "\n38) Inexogy: nur offizielle Viertelstundenwerte im Archiv (Befund 12.09.2026: Live-Werte hinken hinterher, Rückschritte doppelt gezählt)\n";
$q = 1789200000; // auf dem Viertelstunden-Raster (durch 900 teilbar)
check('38: Testbasis liegt auf dem Raster', $q % 900 === 0);
$ser38 = [
    [$q,            100.0],   // offiziell 16:00
    [$q + 300,      99.95],   // live, veraltet, von offiziellen umschlossen
    [$q + 900,      100.2],   // offiziell 16:15
    [$q + 1080,     100.0],   // live 16:18 = Stand von 16:00 (echtes Muster)
    [$q + 1800,     100.5],   // offiziell 16:30
    [$q + 2400,     100.3],   // live nach dem letzten offiziellen, darunter → weg
    [$q + 3000,     100.6],   // live nach dem letzten offiziellen, darüber → bleibt
];
$del38 = $m37('SelectStaleLivePoints', $ser38);
check('38: genau die drei überholten Live-Werte gewählt, offizielle nie', $del38 === [$q + 300, $q + 1080, $q + 2400], json_encode($del38));
$gap38 = [[$q, 100.0], [$q + 3600, 100.4], [$q + 7200, 100.6], [$q + 10800, 101.0]]; // live-Werte mitten in 3 h ohne offizielle Daten
$gap38[1][0] += 17; $gap38[2][0] += 23;
check('38: Live-Werte in Zeiträumen ohne offizielle Daten bleiben', $m37('SelectStaleLivePoints', $gap38) === []);
check('38: ohne offizielle Werte (Nachtrag aus) wird nichts gewählt', $m37('SelectStaleLivePoints', [[$q + 7, 1.0], [$q + 99, 2.0]]) === []);
[$ob38, $bb38] = $m37('CounterOvercount', $ser38);
$kept38 = array_values(array_filter($ser38, fn($p) => !in_array($p[0], $del38, true)));
[$oa38, $ba38] = $m37('CounterOvercount', $kept38);
// Positive Schritte 0,25 + 0,5 + 0,3 = 1,05 kWh, Nettozunahme 0,6 kWh → 0,45 kWh doppelt gezählt.
check('38: vorher 3 Rückschritte und 0,45 kWh doppelt gezählt', $bb38 === 3 && abs($ob38 - 0.45) < 1e-9, json_encode([$ob38, $bb38]));
check('38: nachher 0 Rückschritte, nichts doppelt gezählt', $ba38 === 0 && abs($oa38) < 1e-9, json_encode([$oa38, $ba38]));

echo "\n39) Doppelte Anbindung desselben Geräts (0.28.0, Dietmars Regel 13.09.2026: ChargerHub und OCPPHub für dieselbe Wallbox)\n";
$m39 = fn($name, ...$a) => (new ReflectionMethod('MeterHubVirtual', $name))->invoke(null, ...$a);
check('39: gleiche Seriennummer (WB 1: 050306)', $m39('SameDevice', ['serial' => '050306'], ['serial' => '050306 '], null, null) === 'gleiche Seriennummer 050306');
check('39: verschiedene Seriennummern schließen aus, auch bei gleichen Zählerständen', $m39('SameDevice', ['serial' => '050306'], ['serial' => '050308'], 27437.7, 27437.7) === null);
check('39: gleiche IP-Adresse', $m39('SameDevice', ['ip' => '192.168.2.31'], ['ip' => '192.168.2.31'], null, null) === 'gleiche IP-Adresse 192.168.2.31');
check('39: fast gleiche Zählerstände (WB 2 live: 14 785,1 / 14 743,4 kWh) als Hinweis', str_starts_with((string)$m39('SameDevice', [], [], 14785.1, 14743.40431), 'Zählerstände fast gleich'));
check('39: Zählerstände ohne Angabe (gleiches Modul) zählen nicht', $m39('SameDevice', [], [], null, null) === null);
check('39: kleine Zählerstände (< 100) zählen nicht', $m39('SameDevice', [], [], 5.0, 5.01) === null);
check('39: mehr als 1 % Abstand zählt nicht', $m39('SameDevice', [], [], 1000.0, 1015.0) === null);
$n39 = [
    ['name' => 'WB 1', 'factor' => 100.0, 'switch' => 11, 'active' => true],
    ['name' => 'WB1', 'factor' => 100.0, 'switch' => 12, 'active' => true],
    ['name' => 'Wärmepumpe', 'factor' => 100.0, 'switch' => 0, 'active' => true],
];
$r39 = $m39('ApplyDuplicateRules', $n39, [[0, 1, 'gleiche Seriennummer 050306']]);
check('39: bis zur Wahl zählt nur die erste Anbindung', $r39[0]['factor'] === 100.0 && $r39[1]['factor'] === 0.0 && $r39[1]['excluded'] === 'undecided' && $r39[1]['switch'] === 0 && empty($r39[2]['excluded']));
check('39: beide kennen sich als Paar', $r39[0]['dup'][0]['with'] === 1 && $r39[1]['dup'][0]['with'] === 0);
$n39b = $n39;
$n39b[0]['active'] = false;   // Nutzer wählt die OCPP-Anbindung (zweite) als aktive
$r39b = $m39('ApplyDuplicateRules', $n39b, [[0, 1, 'gleiche Seriennummer 050306']]);
check('39: nach der Wahl zählt die gewählte, die abgewählte fällt heraus', $r39b[0]['factor'] === 0.0 && $r39b[0]['excluded'] === 'inactive' && $r39b[1]['factor'] === 100.0 && empty($r39b[1]['excluded']));
$n39c = $n39;
$n39c[2]['active'] = false;
$r39c = $m39('ApplyDuplicateRules', $n39c, []);
check('39: „aktiv“ aus wirkt auch ohne Doppel (Mitglied zählt nicht, schaltet nicht)', $r39c[2]['factor'] === 0.0 && $r39c[2]['excluded'] === 'inactive');
$n39d = $n39;
$n39d[1]['markedDup'] = true;   // am Quellmodul als Dublette markiert (duplicateOf)
$r39d = $m39('ApplyDuplicateRules', $n39d, [[0, 1, 'gleiche Seriennummer 050306']]);
check('39: am Quellmodul markierte Dublette zählt nicht, die andere zählt', $r39d[1]['excluded'] === 'marked' && $r39d[1]['factor'] === 0.0 && $r39d[0]['factor'] === 100.0 && empty($r39d[0]['excluded']));
$n39e = $n39;
$n39e[0]['markedDup'] = true;   // die ERSTE Anbindung ist die Dublette
$r39e = $m39('ApplyDuplicateRules', $n39e, [[0, 1, 'gleiche Seriennummer 050306']]);
check('39: ist die erste markiert, zählt die zweite — keine Vorab-Aussetzung', $r39e[0]['excluded'] === 'marked' && empty($r39e[1]['excluded']) && $r39e[1]['factor'] === 100.0);
$n39f = $n39;
$n39f[0]['fresh'] = false;   // erste Anbindung ohne aktuelle Messwerte (OCPPHub WB2 seit 10.09. getrennt)
$n39f[1]['fresh'] = true;
$r39f = $m39('ApplyDuplicateRules', $n39f, [[0, 1, 'Zählerstände fast gleich (14.785,1 / 14.743,4)']]);
check('39: bis zur Entscheidung zählt die frische Anbindung, auch wenn sie an zweiter Stelle steht', $r39f[0]['excluded'] === 'undecided' && empty($r39f[1]['excluded']) && $r39f[1]['factor'] === 100.0);
$n39g = $n39;
$n39g[0]['fresh'] = false;
$n39g[1]['fresh'] = false;
$r39g = $m39('ApplyDuplicateRules', $n39g, [[0, 1, 'x']]);
check('39: beide veraltet → wie bisher die erste', empty($r39g[0]['excluded']) && $r39g[1]['excluded'] === 'undecided');

echo "\n40) Energie-Summe läuft bei geänderter Zusammensetzung nahtlos weiter (0.28.3, „Ladestation“ 13.09.2026: −41,7 kWh beim Wechsel ChargerHub → OCPPHub)\n";
$m40 = fn(...$a) => (new ReflectionMethod('MeterHubVirtual', 'ContinuityStep'))->invoke(null, ...$a);
[$o40, $s40] = $m40(null, 'A', 42222.8, 42222.8);
check('40: erster Lauf merkt sich nur die Zusammensetzung, kein Ausgleich', abs($o40 - 42222.8) < 1e-9 && $s40 === ['sig' => 'A', 'offset' => 0.0]);
[$o40, $s40] = $m40($s40, 'A', 42223.0, 42222.8);
check('40: gleiche Zusammensetzung → Rohsumme unverändert durchgereicht', abs($o40 - 42223.0) < 1e-9);
[$o40, $s40] = $m40($s40, 'B', 42181.33, 42223.0);   // Wechsel auf OCPPHub: Rohsumme 41,67 kWh tiefer
check('40: Wechsel der Zusammensetzung → kein Rückschritt, nahtlos weiter', abs($o40 - 42223.0) < 1e-9 && abs($s40['offset'] - 41.67) < 1e-6, json_encode([$o40, $s40]));
[$o40, $s40] = $m40($s40, 'B', 42182.33, $o40);
check('40: danach zählt jede echte kWh normal weiter', abs($o40 - 42224.0) < 1e-9);
[$o40, $s40] = $m40($s40, 'C', 42182.33 + 27437.7, $o40);  // Mitglied mit 27 437,7 kWh kommt dazu
check('40: neues Mitglied mit hohem Stand → kein Riesensprung nach oben', abs($o40 - 42224.0) < 1e-9);
[$o40b] = $m40(['sig' => 'A', 'offset' => 5.0], 'B', 100.0, 0.0);
check('40: ohne bisherigen Ausgabewert (0) bleibt der Ausgleich unverändert', abs($o40b - 105.0) < 1e-9);
// Privat 18.11.2026: „Hausverbrauch ohne Wallboxen“ (Stand −35.584,6 kWh) sprang beim Umhängen zweier Wallbox-Zähler um −403,9 kWh,
// weil die Stetigkeit nur für positive Ausgabewerte galt.
[$o40n, $s40n] = $m40(['sig' => 'A', 'offset' => 0.0], 'B', -35988.4832, -35584.5844);
check('40: negativer Ausgabewert, Zusammensetzung wechselt: Stand läuft stetig weiter (kein Sprung um 403,9)', abs($o40n - (-35584.5844)) < 1e-9 && abs($s40n['offset'] - 403.8988) < 1e-4, json_encode([$o40n, $s40n]));
[$o40n2] = $m40($s40n, 'B', -35987.4832, $o40n);
check('40: danach zählt der negative Stand normal weiter (+1 kWh)', abs($o40n2 - (-35583.5844)) < 1e-9);
[$o40n3] = $m40(['sig' => 'A', 'offset' => 5.0], 'B', -100.0, 0.0);
check('40: Ausgabewert genau 0 bleibt „noch kein Wert“, auch bei negativer Rohsumme', abs($o40n3 - (-95.0)) < 1e-9);

echo "\n41) Doppelte Anbindung: Haltezeit, damit die Zählquelle nicht pendelt (0.28.5, EMS-Anmerkung 13.09.2026)\n";
$m41 = fn(...$a) => (new ReflectionMethod('MeterHubVirtual', 'ChooseCounting'))->invoke(null, ...$a);
$t0 = 1789300000;
[$c41, $s41] = $m41(null, 36981, 30324, false, true, $t0);   // OCPP WB2 veraltet, ChargerHub frisch
check('41: erste Wahl — die frische Anbindung', $c41 === 30324 && $s41 === ['count' => 30324, 'since' => $t0]);
[$c41, $s41] = $m41($s41, 36981, 30324, true, true, $t0 + 60);   // OCPP meldet sich wieder
check('41: die gewählte bleibt, solange sie frisch ist — kein Rücksprung', $c41 === 30324 && $s41['since'] === $t0);
[$c41, $s41] = $m41($s41, 36981, 30324, true, false, $t0 + 600);   // ChargerHub stockt, Haltezeit noch nicht um
check('41: innerhalb der Haltezeit kein Wechsel, auch wenn die gewählte veraltet', $c41 === 30324);
[$c41, $s41] = $m41($s41, 36981, 30324, true, false, $t0 + 1800);
check('41: nach der Haltezeit Wechsel auf die frische', $c41 === 36981 && $s41['since'] === $t0 + 1800);
[$c41] = $m41($s41, 36981, 30324, false, false, $t0 + 9000);
check('41: beide veraltet — es bleibt bei der gewählten', $c41 === 36981);
[$c41] = $m41(['count' => 4711, 'since' => $t0], 36981, 30324, true, true, $t0);
check('41: gemerkte Wahl passt nicht mehr zum Paar — neu wählen (die erste)', $c41 === 36981);
$m39r = fn(...$a) => (new ReflectionMethod('MeterHubVirtual', 'ApplyDuplicateRules'))->invoke(null, ...$a);
$n41 = [['name' => 'WB2 (OCPP)', 'factor' => 100.0, 'switch' => 0, 'active' => true, 'fresh' => true],
        ['name' => 'WB 2', 'factor' => 100.0, 'switch' => 0, 'active' => true, 'fresh' => true, 'dupCount' => true]];
$r41 = $m39r($n41, [[0, 1, 'x']]);
check('41: die gemerkte Zählquelle hat Vorrang vor Reihenfolge und Frische', $r41[0]['excluded'] === 'undecided' && empty($r41[1]['excluded']));

echo "\n42) Doppelte Anbindung: Vertragsfeld active NICHT als Frische-Kriterium werten (0.28.9, EMS-Korrektur 13.09.2026: bei OCPPHub heißt active:false „extern geregelt“, der Ladepunkt misst weiter; abgeschaltet ist er allein bei Instanzstatus 104)\n";
$GLOBALS['CONTRACT'][5000] = [['function' => 'charger', 'powerID' => 5002, 'energyImportID' => 5003, 'lastSeenAt' => time(), 'active' => false]];
$n42 = [
    ['member' => 1, 'target' => 5000, 'power' => 5002, 'imp' => 5003],
    ['member' => 2, 'target' => 5100, 'power' => 5102, 'imp' => 5103],
];
[, , $f42] = t35_call($a, 'DuplicateInfo', $n42);
check('42: aktueller lastSeenAt macht die Anbindung frisch, auch bei active:false', ($f42[0] ?? null) === true, json_encode($f42));
unset($GLOBALS['CONTRACT'][5000][0]['active']);

echo "\n43) Geteiltes Ausblenden über Geschwister-Instanzen (0.29.1, Dietmar 14.09.2026 — Anlass: 54 MeterHub-Instanzen am Solarpark, jeder Hinweis sonst 54× einzeln wegzuklicken)\n";
$newsVersion43 = (new ReflectionClass('MeterHubVirtual'))->getConstant('NEWS_VERSION');
$sibA = IPS_CreateInstance('{ADF18291-2E60-4354-92F5-B96863C127C8}');
IPS_ApplyChanges($sibA);
$sibB = IPS_CreateInstance('{ADF18291-2E60-4354-92F5-B96863C127C8}');
IPS_ApplyChanges($sibB);
$sibC = IPS_CreateInstance('{ADF18291-2E60-4354-92F5-B96863C127C8}');
IPS_ApplyChanges($sibC);
// Seit 0.34.0 gleicht eine Instanz das Ausblenden beim Öffnen ihres Formulars ab, nicht mehr in ApplyChanges()
// (Store-Review Tessie, Checkliste 27: beim Neuladen sind die anderen Instanzen evtl. noch nicht geladen).
check('43z: ApplyChanges() fasst Geschwister-Instanzen nicht an — nach dem Übernehmen ist noch nichts übernommen', empty($GLOBALS['ATTR'][$sibA]['PurposeIntroGone']));
foreach ([$sibA, $sibB, $sibC] as $sib43) { cf($GLOBALS['MODOBJ'][$sib43]); }
// PurposeIntro (Block 28c) und News (Zeile ~604) wurden an früher im
// Prüfstand angelegten Instanzen schon bestätigt — jede der drei neuen
// Instanzen muss das beim eigenen ersten ApplyChanges() automatisch
// übernehmen (AdoptDismissFromSibling()), ohne dass hier irgendwer
// "Verstanden" geklickt hätte. Trotz der vielen anderswo im Prüfstand
// angelegten GUID_VIRTUAL-Leichen ohne MODOBJ kein Absturz — genau der Fall,
// den try/catch(\Throwable) statt @ abfängt.
check('43a: neue Instanzen übernehmen bereits andernorts bestätigtes PurposeIntro/News automatisch', $GLOBALS['ATTR'][$sibA]['PurposeIntroGone'] === true && $GLOBALS['ATTR'][$sibB]['PurposeIntroGone'] === true && $GLOBALS['ATTR'][$sibA]['SeenNews'] === $newsVersion43 && $GLOBALS['ATTR'][$sibC]['SeenNews'] === $newsVersion43, json_encode([$GLOBALS['ATTR'][$sibA] ?? null, $GLOBALS['ATTR'][$sibC] ?? null]));
check('43b: Forum-Hinweis ist dagegen noch nirgends bestätigt — echter, sauberer Ausgangspunkt', empty($GLOBALS['ATTR'][$sibA]['ForumHintGone']) && empty($GLOBALS['ATTR'][$sibB]['ForumHintGone']) && empty($GLOBALS['ATTR'][$sibC]['ForumHintGone']));

$GLOBALS['MODOBJ'][$sibA]->AckForumHint();
check('43c: A selbst bestätigt', $GLOBALS['ATTR'][$sibA]['ForumHintGone'] === true);
check('43d: propagiert auf B und C', $GLOBALS['ATTR'][$sibB]['ForumHintGone'] === true && $GLOBALS['ATTR'][$sibC]['ForumHintGone'] === true);
// Kein Ping-Pong nötig: AdoptDismissState() (das B und C hier ausführen) ruft
// PropagateDismiss() selbst nirgends auf — strukturell garantiert, nicht nur
// zur Laufzeit beobachtet. Der Lauf oben ist bereits der Beweis: B und C
// haben die Bestätigung übernommen, ohne selbst erneut A/das jeweils andere
// anzustoßen (sonst wäre PurposeIntro/News auf A/B/C hier durcheinandergeraten).

// Neue Instanz NACH allen drei Bestätigungen: übernimmt beim ersten
// ApplyChanges() automatisch den vollständigen Stand.
$sibD = IPS_CreateInstance('{ADF18291-2E60-4354-92F5-B96863C127C8}');
IPS_ApplyChanges($sibD);
cf($GLOBALS['MODOBJ'][$sibD]);
check('43e: neu hinzugekommene Instanz übernimmt den vollständigen Stand automatisch', $GLOBALS['ATTR'][$sibD]['PurposeIntroGone'] === true && $GLOBALS['ATTR'][$sibD]['ForumHintGone'] === true && $GLOBALS['ATTR'][$sibD]['SeenNews'] === $newsVersion43);

echo "\n44) Duplikat-Erkennung: Host-IP allein reicht nicht mehr, Unit-ID muss mit übereinstimmen (0.29.2, Dashboard-Fund Solarpark 14.09.2026: 24 blue'Log-SCADA-WR hinter einer Gateway-IP, 23 davon fälschlich als Dublette der 24. ausgeschlossen)\n";
obj(70000, 1, 'WR SCADA 151', 10);
$GLOBALS['INSTMOD'][70000] = G_METER;
$GLOBALS['PROP'][70000]['Host'] = '192.168.200.204';
$GLOBALS['PROP'][70000]['UnitId'] = 151;
obj(70001, 1, 'WR SCADA 154', 10);
$GLOBALS['INSTMOD'][70001] = G_METER;
$GLOBALS['PROP'][70001]['Host'] = '192.168.200.204';
$GLOBALS['PROP'][70001]['UnitId'] = 154;
obj(70002, 1, 'WR SCADA 151 Zweitinstanz (echte Dublette)', 10);
$GLOBALS['INSTMOD'][70002] = G_METER;
$GLOBALS['PROP'][70002]['Host'] = '192.168.200.204';
$GLOBALS['PROP'][70002]['UnitId'] = 151;
$id70000 = t35_call($a, 'DeviceIdentity', 70000);
$id70001 = t35_call($a, 'DeviceIdentity', 70001);
$id70002 = t35_call($a, 'DeviceIdentity', 70002);
check('44a: gleiche Host-IP, unterschiedliche Unit-ID → unterschiedliche Kennung', $id70000['ip'] !== $id70001['ip'], json_encode([$id70000, $id70001]));
check('44b: gleiche Host-IP UND gleiche Unit-ID → weiterhin dieselbe Kennung (echte Dublette bleibt erkennbar)', $id70000['ip'] === $id70002['ip'], json_encode([$id70000, $id70002]));
check('44c: SameDevice() erkennt 151/154 dadurch nicht mehr als dasselbe Gerät', $m39('SameDevice', $id70000, $id70001, null, null) === null);
check('44d: SameDevice() erkennt die echte Dublette (gleiche Host-IP + Unit-ID) weiterhin', $m39('SameDevice', $id70000, $id70002, null, null) === 'gleiche IP-Adresse 192.168.200.204:151');

echo "\n45) Plausibilitätssperre gegen Fehl-Lesewerte in AdvanceCalculatedEnergy() (15.09.2026, Solarpark-Fund: eine 24er-WR-Gruppe sprang in 591 s um 998.698 kWh, weil nur is_finite() prüfte)\n";
$plausCat = obj(63000, 0, 'Plausibilitäts-Test', 10);
vari(63001, 'WR A', $plausCat, '', 'MHB.W', 300.0);
vari(63002, 'WR B', $plausCat, '', 'MHB.W', 310.0);
vari(63003, 'WR C', $plausCat, '', 'MHB.W', 290.0);

$plausIid = IPS_CreateInstance('{ADF18291-2E60-4354-92F5-B96863C127C8}');
obj($plausIid, 1, 'Plausibilitäts-Instanz', 10);
IPS_SetProperty($plausIid, 'Interval', 3600); // 1 Stunde -- macht die Rechnung leicht nachvollziehbar
IPS_SetProperty($plausIid, 'Nodes', json_encode([
    ['Name' => 'WR A', 'Factor' => 100, 'PowerID' => 63001, 'EnergyImportID' => 0, 'EnergyExportID' => 0],
    ['Name' => 'WR B', 'Factor' => 100, 'PowerID' => 63002, 'EnergyImportID' => 0, 'EnergyExportID' => 0],
    ['Name' => 'WR C', 'Factor' => 100, 'PowerID' => 63003, 'EnergyImportID' => 0, 'EnergyExportID' => 0],
]));
IPS_ApplyChanges($plausIid);
$plaus = $GLOBALS['MODOBJ'][$plausIid];
$plaus->AddCalculatedEnergy(IPS_GetProperty($plausIid, 'Nodes'));
$rows45 = json_decode($GLOBALS['FORMFIELDS']['Nodes']['values'] ?? '[]', true);
IPS_SetProperty($plausIid, 'Nodes', json_encode($rows45));
IPS_ApplyChanges($plausIid); // ruft am Ende selbst schon einen Durchlauf, siehe Block 24d

$calcA = $calcB = $calcC = null;
foreach ($rows45 as $r) {
    if ($r['Name'] === 'WR A') { $calcA = (int)$r['EnergyImportID']; }
    if ($r['Name'] === 'WR B') { $calcB = (int)$r['EnergyImportID']; }
    if ($r['Name'] === 'WR C') { $calcC = (int)$r['EnergyImportID']; }
}
check('45a: alle drei Mitglieder bekommen eine hochgerechnete Variable', $calcA > 0 && $calcB > 0 && $calcC > 0);
check('45a: erster Durchlauf (aus ApplyChanges) rechnet normal: 300 W × 1 h = 0,3 kWh', abs(GetValue($calcA) - 0.3) < 0.0001, 'ist ' . GetValue($calcA));

echo "\n  45b) Ein einzelner Fehl-Lesewert (weit über dem robusten Median der anderen Mitglieder) wird NICHT verrechnet\n";
SetValueFloat(63002, 100000.0); // WR B: 100 kW statt 310 W -- Median der drei bleibt bei 300 W, 200-facher Deckel = 60 kW
[$beforeA, $beforeB, $beforeC] = [GetValue($calcA), GetValue($calcB), GetValue($calcC)];
$plaus->Recalc();
check('45b: WR B (Fehl-Lesewert) bleibt unverändert -- kein Zuwachs verrechnet', GetValue($calcB) === $beforeB, 'vorher ' . $beforeB . ', nachher ' . GetValue($calcB));
check('45b: WR A rechnet trotzdem normal weiter (0,3 + 0,3 = 0,6 kWh)', abs(GetValue($calcA) - ($beforeA + 0.3)) < 0.0001, 'ist ' . GetValue($calcA));
check('45b: WR C rechnet trotzdem normal weiter (0,29 + 0,29 = 0,58 kWh)', abs(GetValue($calcC) - ($beforeC + 0.29)) < 0.0001, 'ist ' . GetValue($calcC));

echo "\n  45c) Kein Verlaufsgedächtnis: sobald WR B wieder plausible Werte liefert, rechnet es normal weiter -- keine Dauersperre\n";
SetValueFloat(63002, 305.0);
$beforeB2 = GetValue($calcB);
$plaus->Recalc();
check('45c: WR B rechnet sofort wieder normal (305 W × 1 h = 0,305 kWh dazu)', abs(GetValue($calcB) - ($beforeB2 + 0.305)) < 0.0001, 'ist ' . GetValue($calcB));

echo "\n  45d) Unter drei Mitgliedern greift kein Median-Vergleich -- nur der generische Absolut-Deckel (1 GW)\n";
$smallCat = obj(63100, 0, 'Kleingruppen-Test', 10);
vari(63101, 'Einzelzähler', $smallCat, '', 'MHB.W', 5000000.0); // 5 MW -- gross, aber plausibel für einen einzelnen Großverbraucher
$smallIid = IPS_CreateInstance('{ADF18291-2E60-4354-92F5-B96863C127C8}');
obj($smallIid, 1, 'Kleingruppen-Instanz', 10);
IPS_SetProperty($smallIid, 'Interval', 3600);
IPS_SetProperty($smallIid, 'Nodes', json_encode([
    ['Name' => 'Einzelzähler', 'Factor' => 100, 'PowerID' => 63101, 'EnergyImportID' => 0, 'EnergyExportID' => 0],
]));
IPS_ApplyChanges($smallIid);
$small = $GLOBALS['MODOBJ'][$smallIid];
$small->AddCalculatedEnergy(IPS_GetProperty($smallIid, 'Nodes'));
$rows45d = json_decode($GLOBALS['FORMFIELDS']['Nodes']['values'] ?? '[]', true);
IPS_SetProperty($smallIid, 'Nodes', json_encode($rows45d));
IPS_ApplyChanges($smallIid);
$calcSmall = (int)($rows45d[0]['EnergyImportID'] ?? 0);
check('45d: 5 MW an einem einzelnen Mitglied wird normal verrechnet (kein Peer zum Vergleich, unter dem Deckel)', abs(GetValue($calcSmall) - 5000.0) < 0.001, 'ist ' . GetValue($calcSmall));

SetValueFloat(63101, 2000000000.0); // 2 GW -- kein realer Einzel-Messpunkt dieser Art, muss am Absolut-Deckel scheitern
$beforeSmall = GetValue($calcSmall);
$small->Recalc();
check('45d: 2 GW überschreitet den Absolut-Deckel (1 GW) und wird verworfen, auch ohne Peers', GetValue($calcSmall) === $beforeSmall, 'vorher ' . $beforeSmall . ', nachher ' . GetValue($calcSmall));

echo "\n46) Plausibilitätssperre in MeterHub::CalcEnergyStep() — Pendant zu Block 45 für den Einzelzähler (kein Median-Vergleich möglich: Absolutdeckel + Sprungvergleich mit Bestätigung)\n";
$s46 = fn($prev, $t, $p, $gap = 300) => (new ReflectionMethod('MeterHub', 'CalcEnergyStep'))->invoke(null, $prev, $t, $p, $gap);
$base46 = ['t' => 1000, 'p' => 500000.0];

[$k, $st] = $s46($base46, 1005, 2.0e9);
check('46a: Wert über dem 1-GW-Deckel wird nie übernommen, Stand unverändert', $k === 0.0 && $st === $base46, json_encode([$k, $st]));
[$k, $st] = $s46(null, 1000, 2.0e9);
check('46a: auch als allererster Messwert (kein Ausgangspunkt gesetzt)', $k === 0.0 && $st === null);

[$k1, $st1] = $s46($base46, 1005, 5.0e8); // 500 MW: unter dem Deckel, aber 1000-mal so hoch wie der letzte Wert (500 kW)
check('46b: einzelner Fehl-Lesewert (unter dem Deckel) wird nicht verrechnet', $k1 === 0.0, (string)$k1);
check('46b: Ausgangszeitpunkt bleibt beim letzten akzeptierten Wert, Ablehnung wird gemerkt', $st1['t'] === 1000 && $st1['p'] === 500000.0 && $st1['rn'] === 1, json_encode($st1));
[$k2, $st2] = $s46($st1, 1010, 510000.0);
check('46b: nächster plausibler Wert überbrückt die Zeit mit beiden Nachbarwerten: (500+510 kW)/2 × 10 s', abs($k2 - 505000.0 * 10 / 3600000.0) < 1e-9, (string)$k2);
check('46b: nach einem plausiblen Wert ist der Stand wieder sauber (keine Reste der Ablehnung)', $st2 === ['t' => 1010, 'p' => 510000.0], json_encode($st2));

$dawn = ['t' => 2000, 'p' => 2.0];
[$k, $sa] = $s46($dawn, 2005, 5000.0);
[$k, $sb] = $s46($sa, 2010, 5100.0);
check('46c: zwei gleichartig hohe Werte in Folge sind noch nicht bestätigt (Energie 0, Stand wartet)', $k === 0.0 && $sb['t'] === 2000 && $sb['rn'] === 2, json_encode($sb));
[$k, $sc] = $s46($sb, 2015, 5200.0);
check('46c: der dritte gleichartige Wert bestätigt den Stufenwechsel: neu aufsetzen, ohne Energie für die Stufe', $k === 0.0 && $sc === ['t' => 2015, 'p' => 5200.0], json_encode([$k, $sc]));
[$k, $sd] = $s46($sc, 2020, 5300.0);
check('46c: danach läuft die Rechnung normal weiter', abs($k - 5250.0 * 5 / 3600000.0) < 1e-9 && $sd === ['t' => 2020, 'p' => 5300.0]);

[$k, $sx] = $s46($dawn, 2005, 5000.0);
[$k, $sx] = $s46($sx, 2010, 5.0e7); // ganz anderer Wert -- kein Bestätigen
check('46d: wechselnder Unsinn (nicht ~gleich hoch) bestätigt nie: Zähler beginnt wieder bei 1', $sx['rn'] === 1 && $sx['t'] === 2000, json_encode($sx));

[$k, $sb2] = $s46(['t' => 3000, 'p' => 0.5], 3005, 800.0);
check('46e: unter 1 W Ausgangswert greift der Sprungvergleich nicht (Sonnenaufgang, Balkonanlage) — normal verrechnet', $sb2 === ['t' => 3005, 'p' => 800.0] && abs($k - 400.25 * 5 / 3600000.0) < 1e-9, json_encode([$k, $sb2]));

[$k, $sr] = $s46($base46, 1005, 900000.0);
check('46f: ein normaler Anstieg (500 kW → 900 kW) wird nie als Sprung gewertet', $sr === ['t' => 1005, 'p' => 900000.0] && $k > 0.0);

[$k, $sg] = $s46($base46, 1000 + 1000, 5.0e8);
check('46g: nach einer Lücke über 300 s gibt es keinen Vergleichswert — nur der Absolutdeckel schützt, Neustart ohne Energie', $k === 0.0 && $sg === ['t' => 2000, 'p' => 5.0e8]);

$sum46 = 0.0;
$st46 = null;
for ($t = 0; $t <= 3600; $t += 5) {
    $val = ($t === 1800) ? 6.0e9 : 3600000.0; // ein einzelner 6-GW-Ausreißer mitten in einer Stunde 3,6 MW (der Solarpark-Fund)
    [$k, $st46] = $s46($st46, 100000 + $t, $val);
    $sum46 += $k;
}
check('46h: Solarpark-Fund nachgestellt — ein 6-GW-Ausreißer in einer Stunde 3,6 MW verfälscht den Ertrag nicht (3600 kWh)', abs($sum46 - 3600.0) < 1e-6, (string)$sum46);

$sum46b = 0.0;
$st46 = null;
for ($t = 0; $t <= 3600; $t += 5) {
    $val = ($t === 1800) ? 5.0e8 : 3600000.0; // Ausreißer UNTER dem Deckel: nur der Sprungvergleich fängt ihn
    [$k, $st46] = $s46($st46, 100000 + $t, $val);
    $sum46b += $k;
}
check('46h: auch ein 500-MW-Ausreißer (unter dem Deckel) verfälscht den Ertrag nicht (3600 kWh)', abs($sum46b - 3600.0) < 1e-6, (string)$sum46b);

echo "\n47) Symbox-Gateway-Felder (Gateway wählen, „Brücke anlegen und verbinden\", Brückenauswahl) erscheinen NUR im Verbindungsweg „Symbox-Gateway\" (Dietmars Frage 19.09.2026)\n";
$findEl = function (array $els, string $name) use (&$findEl) {
    foreach ($els as $e) {
        if (is_array($e) && ($e['name'] ?? null) === $name) { return $e; }
        foreach (['items', 'elements'] as $k) {
            if (isset($e[$k]) && is_array($e[$k])) { $r = $findEl($e[$k], $name); if ($r) { return $r; } }
        }
    }
    return null;
};
$hub47 = new MeterHub(9200);
$hub47->Create();
$visOf = function (string $mode, string $meter) use ($findEl, $hub47) {
    IPS_SetProperty(9200, 'Meter', $meter);
    IPS_SetProperty(9200, 'ConnectionMode', $mode);
    $f = json_decode(cf($hub47), true);
    $out = [];
    foreach (['GatewayPick', 'BtnCreateBridge', 'BridgeInstanceID', 'Host'] as $n) {
        $e = $findEl($f['elements'], $n);
        $out[$n] = $e === null ? null : (bool)($e['visible'] ?? true);
    }
    return $out;
};
$direct = $visOf('direct', 'siemens_pac2200');
check('47a: Direktweg — keines der drei Gateway-Felder sichtbar, Host sichtbar', $direct === ['GatewayPick' => false, 'BtnCreateBridge' => false, 'BridgeInstanceID' => false, 'Host' => true], json_encode($direct));
$gw47 = $visOf('gateway', 'siemens_pac2200');
check('47b: Symbox-Gateway — alle drei Gateway-Felder sichtbar, Host ausgeblendet', $gw47 === ['GatewayPick' => true, 'BtnCreateBridge' => true, 'BridgeInstanceID' => true, 'Host' => false], json_encode($gw47));
$cloud47 = $visOf('gateway', 'inexogy');
check('47c: Cloud-Zähler (Inexogy) — auch bei gespeichertem „gateway" keine Gateway-Felder', $cloud47['GatewayPick'] === false && $cloud47['BtnCreateBridge'] === false && $cloud47['BridgeInstanceID'] === false, json_encode($cloud47));

$statusCaption = function (string $mode, string $meter, int $code) use ($hub47) {
    IPS_SetProperty(9200, 'Meter', $meter);
    IPS_SetProperty(9200, 'ConnectionMode', $mode);
    $f = json_decode(cf($hub47), true);
    foreach ($f['status'] as $st) { if ($st['code'] === $code) { return $st['caption']; } }
    return '';
};
check('47d: Status 104 ist in JEDEM Verbindungsweg gleich und neutral „Bitte Verbindung einstellen und übernehmen." (Forum-Feedback Mstaudi 20.09.2026: die Zeile folgt dem gespeicherten Stand, nicht dem offenen Formular)', $statusCaption('gateway', 'siemens_pac2200', 104) === 'Bitte Verbindung einstellen und übernehmen.' && $statusCaption('direct', 'siemens_pac2200', 104) === 'Bitte Verbindung einstellen und übernehmen.' && $statusCaption('gateway', 'inexogy', 104) === 'Bitte Verbindung einstellen und übernehmen.', $statusCaption('gateway', 'siemens_pac2200', 104));
IPS_SetProperty(9200, 'Active', false);
$off47 = [$statusCaption('gateway', 'siemens_pac2200', 104), $statusCaption('direct', 'siemens_pac2200', 104), $statusCaption('gateway', 'inexogy', 104)];
check('47d2: Ist „Kommunikation aktiv" gespeichert ausgeschaltet, sagt Status 104 genau das (und nicht „Verbindung einstellen") — in jedem Verbindungsweg', $off47 === array_fill(0, 3, 'Kommunikation ist ausgeschaltet. „Kommunikation aktiv“ einschalten und übernehmen.'), json_encode($off47, JSON_UNESCAPED_UNICODE));
IPS_SetProperty(9200, 'Active', true);
check('47d3: Wieder eingeschaltet, kehrt Status 104 zum Text „Verbindung einstellen" zurück', $statusCaption('direct', 'siemens_pac2200', 104) === 'Bitte Verbindung einstellen und übernehmen.', $statusCaption('direct', 'siemens_pac2200', 104));
check('47e: Status 201 im Gateway-Modus nennt Brücke und Gateway', str_contains($statusCaption('gateway', 'siemens_pac2200', 201), 'Brücke und ModBus Gateway'), $statusCaption('gateway', 'siemens_pac2200', 201));
check('47e: Status 201 bei Direkt und Cloud bleibt allgemein', $statusCaption('direct', 'siemens_pac2200', 201) === 'Verbindungsfehler – Zähler nicht erreichbar.' && !str_contains($statusCaption('gateway', 'inexogy', 201), 'Brücke'));

echo "\n48) Eastron SDM120/SDM220/SDM230 im Zählertyp-Dropdown (einphasig, nicht mehr experimentell)\n";
IPS_SetProperty(9200, 'Meter', 'eastron_sdm120');
IPS_SetProperty(9200, 'ConnectionMode', 'direct');
$f48 = json_decode(cf($hub47), true);
$meterSel = $findEl($f48['elements'], 'Meter');
$opts48 = [];
foreach ($meterSel['options'] ?? [] as $o) { $opts48[$o['value']] = $o['caption']; }
foreach (['eastron_sdm120' => 'SDM120', 'eastron_sdm220' => 'SDM220', 'eastron_sdm230' => 'SDM230'] as $k => $n) {
    check("48: $n steht im Dropdown als einphasig und NICHT mehr als experimentell (ein Tester hat es an Hardware bestätigt)", isset($opts48[$k]) && str_contains($opts48[$k], $n) && str_contains($opts48[$k], 'einphasig') && !str_contains($opts48[$k], 'experimentell'), $opts48[$k] ?? 'fehlt');
}
check('48: der Formularaufbau mit dem neuen Treiber liefert gültiges JSON mit Verbindungspanel', is_array($f48) && $findEl($f48['elements'], 'Host') !== null);

echo "\n49) Einphasige Zähler (SDM120/220/230): kein Messmodus „dreiphasig / je Phase\" (Forum-Feedback Mstaudi 20.09.2026)\n";
$modeVis = function (string $meter, string $mode = 'combined') use ($hub47, $findEl) {
    IPS_SetProperty(9200, 'Meter', $meter);
    IPS_SetProperty(9200, 'ConnectionMode', 'direct');
    IPS_SetProperty(9200, 'MeasureMode', $mode);
    $f = json_decode(cf($hub47), true);
    $vis = fn($n) => ($e = $findEl($f['elements'], $n)) === null ? null : (bool)($e['visible'] ?? true);
    return ['select' => $vis('MeasureMode'), 'intro' => $vis('MeasureModeIntro'), 'single' => $vis('MeasureModeSingle'), 'phaseFields' => $findEl($f['elements'], 'FuncL1') !== null, 'total' => $findEl($f['elements'], 'FuncTotal') !== null];
};
$three = $modeVis('siemens_pac2200');
check('49a: dreiphasiger Zähler — Messmodus-Auswahl sichtbar, kein Einphasig-Hinweis', $three['select'] === true && $three['intro'] === true && $three['single'] === false, json_encode($three));
foreach (['eastron_sdm120', 'eastron_sdm220', 'eastron_sdm230'] as $m) {
    $one = $modeVis($m);
    check("49b: $m — Messmodus-Auswahl ausgeblendet, Hinweis „misst nur eine Phase\" sichtbar, eine Funktion für das ganze Gerät", $one['select'] === false && $one['intro'] === false && $one['single'] === true && $one['total'] === true && $one['phaseFields'] === false, json_encode($one));
}
$oneStale = $modeVis('eastron_sdm120', 'perphase');
check('49c: früher gespeichertes „je Phase" wirkt bei einem einphasigen Zähler nicht (weiter nur eine Funktion, keine Phasenfelder)', $oneStale['total'] === true && $oneStale['phaseFields'] === false, json_encode($oneStale));
$isPer = new ReflectionMethod('MeterHub', 'IsPerPhaseMode');
IPS_SetProperty(9200, 'Meter', 'siemens_pac2200'); IPS_SetProperty(9200, 'MeasureMode', 'perphase');
check('49d: bei einem dreiphasigen Zähler bleibt „je Phase" wirksam', $isPer->invoke($hub47) === true);
IPS_SetProperty(9200, 'Meter', 'eastron_sdm230');
check('49d: bei einem SDM230 nie', $isPer->invoke($hub47) === false);
IPS_SetProperty(9200, 'MeasureMode', 'combined');

echo "\n50) Verbund-Verbindungen im Formular sichtbar machen (SUITE.md 21.09.2026): je Verbindung eine live berechnete Statuszeile im ausgelieferten JSON\n";
$line50 = function (string $mode, string $meter, string $name) use ($hub47, $findEl) {
    IPS_SetProperty(9200, 'Meter', $meter);
    IPS_SetProperty(9200, 'ConnectionMode', $mode);
    $f = json_decode(cf($hub47), true);
    $e = $findEl($f['elements'], $name);
    return $e === null ? null : ['caption' => (string)($e['caption'] ?? ''), 'visible' => (bool)($e['visible'] ?? true)];
};
IPS_SetProperty(9200, 'BridgeInstanceID', 0);
$b = $line50('gateway', 'siemens_pac2200', 'BridgeStatusLine');
check('50a: Brücke — die Zeile steht im Formular, im Gateway-Modus sichtbar, ⛔ ohne gewählte Brücke', $b !== null && $b['visible'] === true && str_starts_with($b['caption'], '⛔') && str_contains($b['caption'], 'Keine Brücke gewählt'), json_encode($b));
check('50a: Brücke — bei „Direkt" ausgeblendet', ($line50('direct', 'siemens_pac2200', 'BridgeStatusLine')['visible'] ?? null) === false);
IPS_SetProperty(9200, 'BridgeInstanceID', 99999);
$b = $line50('gateway', 'siemens_pac2200', 'BridgeStatusLine');
check('50a: Brücke — gewählte, aber fehlende Instanz (⛔)', str_starts_with($b['caption'] ?? '', '⛔') && str_contains($b['caption'], '#99999'), json_encode($b));
IPS_SetProperty(9200, 'BridgeInstanceID', 0);

unset($GLOBALS['ATTR'][9200]['InexogyToken']);
IPS_SetProperty(9200, 'InexogyMeterID', '');
$i = $line50('direct', 'inexogy', 'InexogyStatusLine');
check('50b: Inexogy — nicht angemeldet (⛔), sichtbar bei Cloud-Zähler', $i !== null && $i['visible'] === true && str_starts_with($i['caption'], '⛔') && str_contains($i['caption'], 'Ohne Anmeldung liest diese Instanz nichts'), json_encode($i));
$GLOBALS['ATTR'][9200]['InexogyToken'] = 'token';
$i = $line50('direct', 'inexogy', 'InexogyStatusLine');
check('50b: Inexogy — angemeldet, aber keine Zähler-UID (⚠️)', str_starts_with($i['caption'] ?? '', '⚠️') && str_contains($i['caption'], 'Zähler-UID'), json_encode($i));
IPS_SetProperty(9200, 'InexogyMeterID', 'abc123');
$i = $line50('direct', 'inexogy', 'InexogyStatusLine');
check('50b: Inexogy — angemeldet mit Zähler-UID (✅): nennt UID und Quelle', str_starts_with($i['caption'] ?? '', '✅') && str_contains($i['caption'], 'abc123') && str_contains($i['caption'], 'Quelle'), json_encode($i));
check('50b: Inexogy — bei einem Modbus-Zähler ausgeblendet', ($line50('direct', 'siemens_pac2200', 'InexogyStatusLine')['visible'] ?? null) === false);

echo "\n50b3) Inexogy — Statuszeile unterscheidet „Zugriffsschlüssel abgelehnt (HTTP 401)\" von einem sonstigen Abfragefehler (Dietmars Screenshot 06.10.2026: ✅ angemeldet, aber „letzte Abfrage fehlgeschlagen\" — widersprüchlich und ohne Handlungshinweis; Inexogy-Doku: bei ungültigem Token muss die Anmeldung wiederholt werden)\n";
$GLOBALS['ATTR'][9200]['InexogyToken'] = 'token';
IPS_SetProperty(9200, 'InexogyMeterID', 'abc123');
$GLOBALS['ATTR'][9200]['InexogyAuthRejected'] = false;
$GLOBALS['INSTSTATUS'][9200] = 102;
$i = $line50('direct', 'inexogy', 'InexogyStatusLine');
check('50b3: alles in Ordnung bleibt ✅', str_starts_with($i['caption'] ?? '', '✅') && !str_contains($i['caption'], 'fehlgeschlagen'), json_encode($i));
$GLOBALS['INSTSTATUS'][9200] = 201;
$i = $line50('direct', 'inexogy', 'InexogyStatusLine');
check('50b3: Abfrage fehlgeschlagen ohne 401 ist jetzt ⚠️ statt ✅ (kein Widerspruch mehr)', str_starts_with($i['caption'] ?? '', '⚠️') && str_contains($i['caption'], 'fehlgeschlagen'), json_encode($i));
$GLOBALS['ATTR'][9200]['InexogyAuthRejected'] = true;
$i = $line50('direct', 'inexogy', 'InexogyStatusLine');
check('50b3: 401 → ⚠️ mit klarem Satz und Handlungsweg (neu anmelden), UID bleibt erhalten', str_starts_with($i['caption'] ?? '', '⚠️') && str_contains($i['caption'], 'HTTP 401') && str_contains($i['caption'], 'Anmelden und Zähler abrufen') && str_contains($i['caption'], 'abc123') && !str_contains($i['caption'], 'Zugang, Zähler-UID und Internetverbindung prüfen'), json_encode($i));
$GLOBALS['ATTR'][9200]['InexogyAuthRejected'] = true;
$i = $line50('direct', 'inexogy', 'InexogyStatusLine');
check('50b3: bei 401 ohne Tresor weist die Zeile auf die Tresor-Möglichkeit hin (Tipp, SymconSecrets, wo einrichten)', str_contains($i['caption'] ?? '', 'Tipp') && str_contains($i['caption'], 'SymconSecrets') && str_contains($i['caption'], 'Automatische Neuanmeldung'), json_encode($i));
IPS_SetProperty(9200, 'SecretsEnabled', false);
$i = $line50('direct', 'inexogy', 'InexogyStatusLine');
check('50b3: bewusst abgeschaltete Tresor-Nutzung → kein Werben mehr, aber weiter der klare 401-Satz', !str_contains($i['caption'] ?? '', 'Tipp') && str_contains($i['caption'], 'HTTP 401'), json_encode($i));
IPS_SetProperty(9200, 'SecretsEnabled', true);
IPS_SetProperty(9200, 'SecretsInstanceID', 9301);
$GLOBALS['INSTMOD'][9301] = '{TEST-SECRETS}';
$GLOBALS['ATTR'][9200]['InexogyAutoReloginInfo'] = '06.10.2026 12:00 — fehlgeschlagen: Passwort nicht lesbar';
$i = $line50('direct', 'inexogy', 'InexogyStatusLine');
check('50b3: mit Tresor in Benutzung nennt die 401-Zeile stattdessen den Stand der automatischen Neuanmeldung', str_contains($i['caption'] ?? '', 'läuft') && str_contains($i['caption'], 'fehlgeschlagen: Passwort nicht lesbar') && !str_contains($i['caption'], 'Tipp'), json_encode($i));
unset($GLOBALS['INSTMOD'][9301], $GLOBALS['ATTR'][9200]['InexogyAutoReloginInfo']);
IPS_SetProperty(9200, 'SecretsInstanceID', 0);
$GLOBALS['ATTR'][9200]['InexogyAuthRejected'] = false;
$GLOBALS['INSTSTATUS'][9200] = 102;
// NoteInexogyAuth(): meldet erst nach 5 Minuten ohne gelungene Abfrage (0.42.12), schreibt nur bei Wechsel
$GLOBALS['LOGMSG'] = [];
$flag = fn() => $GLOBALS['ATTR'][9200]['InexogyAuthRejected'] ?? null;
$ago = fn(int $sec) => $hub47->SetBuffer('InexogyRejectedSince', (string)(time() - $sec));
$hub47->NoteInexogyAuth(true);
check('50b3: ein einzelnes 401 meldet nichts, merkt sich nur den Beginn', $flag() === false && count($GLOBALS['LOGMSG']) === 0 && abs(time() - (int)$hub47->GetBuffer('InexogyRejectedSince')) <= 2, $hub47->GetBuffer('InexogyRejectedSince'));
$ago(290);
$hub47->NoteInexogyAuth(true);
check('50b3: nach 290 s noch keine Meldung', $flag() === false && count($GLOBALS['LOGMSG']) === 0);
$hub47->NoteInexogyAuth(false);
check('50b3: eine gelungene Abfrage setzt den Beginn zurück', $hub47->GetBuffer('InexogyRejectedSince') === '' && $flag() === false);
$hub47->NoteInexogyAuth(true);
check('50b3: danach zählt die Wartezeit von vorn', $flag() === false);
$ago(300);
$hub47->NoteInexogyAuth(true);
check('50b3: nach 300 s ohne Erfolg: Attribut gesetzt, einmal protokolliert', $flag() === true && count($GLOBALS['LOGMSG']) === 1 && str_contains($GLOBALS['LOGMSG'][0], 'HTTP 401'), json_encode($GLOBALS['LOGMSG']));
$hub47->NoteInexogyAuth(true);
check('50b3: wiederholtes NoteInexogyAuth(true) protokolliert nicht erneut (kein Log-Fluten je Abfragetakt)', count($GLOBALS['LOGMSG']) === 1);
$hub47->NoteInexogyAuth(false);
check('50b3: NoteInexogyAuth(false) nimmt den Zustand zurück, ohne zu protokollieren', $flag() === false && count($GLOBALS['LOGMSG']) === 1);
// eigene Instanz: ApplyChanges() legt Variablen an, die die folgenden Formularprüfungen an 9200 nicht erwarten
obj(9290, 1, 'Inexogy-Warten', 10);
$wh = new MeterHub(9290);
$wh->Create();
IPS_SetProperty(9290, 'Meter', 'inexogy');
$wh->SetBuffer('InexogyRejectedSince', (string)(time() - 1000));
$wh->ApplyChanges();
check('50b3: „Übernehmen" beginnt die Wartezeit neu', $wh->GetBuffer('InexogyRejectedSince') === '');
unset($GLOBALS['ATTR'][9200]['InexogyToken']);
IPS_SetProperty(9200, 'InexogyMeterID', '');

echo "\n50b2) Inexogy — Zählerliste übersteht den Formular-Reload nach IPS_ApplyChanges() (HeishaMon-Fund im Symcon-Store-Review 23.09.2026: InexogyLogin() rief bisher ApplyChanges() VOR den UpdateFormField()-Aufrufen auf, die dadurch laut Reviewer wirkungslos blieben — Fix: Reihenfolge getauscht + Zählerliste zusätzlich im Attribut InexogyMeterOptions gecacht, GetConfigurationForm() liest es beim [erzwungenen] Neuaufbau)\n";
$meterOptsEl = function () use ($hub47, $findEl) {
    $f = json_decode(cf($hub47), true);
    return $findEl($f['elements'], 'InexogyMeterID');
};
unset($GLOBALS['ATTR'][9200]['InexogyMeterOptions']);
IPS_SetProperty(9200, 'InexogyMeterID', '');
IPS_SetProperty(9200, 'Meter', 'inexogy');
$el = $meterOptsEl();
check('50b2: ohne Cache (nie angemeldet oder noch nie erfolgreich abgerufen): alter Platzhalter-Text', ($el['options'] ?? null) === [['caption' => '— bitte zuerst anmelden —', 'value' => '']], json_encode($el['options'] ?? 'fehlt'));
$GLOBALS['ATTR'][9200]['InexogyMeterOptions'] = json_encode([['caption' => 'SN12345 (SGM)', 'value' => 'm1'], ['caption' => 'SN67890 (SGM)', 'value' => 'm2']]);
$el = $meterOptsEl();
check('50b2: Cache vorhanden, noch nichts gewählt: „bitte wählen" + beide gecachten Zähler, KEIN „zuerst anmelden" mehr (genau das ging vorher beim Reload verloren)', ($el['options'] ?? null) === [['caption' => '— bitte wählen —', 'value' => ''], ['caption' => 'SN12345 (SGM)', 'value' => 'm1'], ['caption' => 'SN67890 (SGM)', 'value' => 'm2']], json_encode($el['options'] ?? 'fehlt'));
IPS_SetProperty(9200, 'InexogyMeterID', 'm2');
$el = $meterOptsEl();
check('50b2: Cache vorhanden, gewählter Wert ist Teil davon: kein Platzhalter, keine Dopplung', ($el['options'] ?? null) === [['caption' => 'SN12345 (SGM)', 'value' => 'm1'], ['caption' => 'SN67890 (SGM)', 'value' => 'm2']], json_encode($el['options'] ?? 'fehlt'));
IPS_SetProperty(9200, 'InexogyMeterID', 'm3');
$el = $meterOptsEl();
check('50b2: gewählter Wert fehlt im Cache (z. B. Zähler beim Anbieter seither entfernt): wird trotzdem angeboten, nicht verworfen', ($el['options'] ?? null) === [['caption' => 'SN12345 (SGM)', 'value' => 'm1'], ['caption' => 'SN67890 (SGM)', 'value' => 'm2'], ['caption' => 'm3', 'value' => 'm3']], json_encode($el['options'] ?? 'fehlt'));
unset($GLOBALS['ATTR'][9200]['InexogyMeterOptions']);
$src = mhub_source('MeterHub');
$a50 = strpos($src, 'private function RunInexogyLogin(');
$loginSrc = substr($src, strpos($src, 'public function InexogyLogin()'), strpos($src, 'public function DiagnoseInexogyReadings()') - strpos($src, 'public function InexogyLogin()'));
check('50b2: die Anmeldung schreibt keine Eigenschaft und ruft kein IPS_ApplyChanges() (SUITE.md 9l)', $a50 !== false && !str_contains($loginSrc, 'IPS_SetProperty(') && !str_contains($loginSrc, 'IPS_ApplyChanges($this->'), substr($loginSrc, 0, 200));

unset($GLOBALS['ATTR'][9200]['InexogyToken']);
IPS_SetProperty(9200, 'InexogyMeterID', '');

$a = $line50('direct', 'siemens_pac2200', 'ArchiveStatusLine');
check('50c: Archiv — gefunden (✅): nennt Instanz-ID und Name', str_starts_with($a['caption'] ?? '', '✅') && str_contains($a['caption'], '#50'), json_encode($a));
$acMod = $GLOBALS['INSTMOD'][50];
unset($GLOBALS['INSTMOD'][50]);
$a = $line50('direct', 'siemens_pac2200', 'ArchiveStatusLine');
check('50c: Archiv — nicht gefunden (ℹ️): sagt, was dann gilt (nichts aufgezeichnet, Verdichtung entfällt)', str_starts_with($a['caption'] ?? '', 'ℹ️') && str_contains($a['caption'], 'nicht aufgezeichnet') && str_contains($a['caption'], 'entfällt'), json_encode($a));
$GLOBALS['INSTMOD'][50] = $acMod;
IPS_SetProperty(9200, 'Meter', 'siemens_pac2200');
IPS_SetProperty(9200, 'ConnectionMode', 'direct');

$formV = json_decode(cf($GLOBALS['MODOBJ'][$plausIid]), true);
$vText = json_encode($formV, JSON_UNESCAPED_UNICODE);
check('50d: Virtual — die ✅-Vorschau nennt je Term die gelesene Variable (Quelle #ID und Name)', str_contains($vText, '✅ Formel schlüssig') && str_contains($vText, '[Quelle #63001') && str_contains($vText, '[Quelle #63002') && str_contains($vText, '[Quelle #63003'), substr($vText, 0, 200));

echo "\n51) MHUBV_GetFunctions 1.5: energyMeasured — hochgerechnete Terme machen den Zählerstand des virtuellen Zählers nicht \"gemessen\" (EMS/Prognose-Frage 21.09.2026)\n";
$emOf = fn(int $iid) => json_decode($GLOBALS['MODOBJ'][$iid]->GetFunctions(), true);
// 51a: eigene "Energie hochgerechnet"-Variable (Block 24) → false, auf Instanz-Ebene
$e24 = $emOf($calcIid);
check('51a: Instanz mit eigener „Energie hochgerechnet"-Variable meldet energyMeasured=false (Instanz-Ebene)', ($e24['energyMeasured'] ?? null) === false, json_encode($e24['energyMeasured'] ?? 'fehlt'));
// 51b: nur gemessene Terme → true, an Instanz UND Zuordnung
$measCat = obj(64000, 0, 'Gemessen-Test', 10);
vari(64001, 'Gemessen Leistung', $measCat, '', 'MHB.W', 700.0);
vari(64002, 'Gemessen Bezug', $measCat, '', 'MHB.kWh', 30.0);
$measIid = IPS_CreateInstance('{ADF18291-2E60-4354-92F5-B96863C127C8}');
obj($measIid, 1, 'Gemessen-Instanz', 10);
IPS_SetProperty($measIid, 'Function', 'house');
IPS_SetProperty($measIid, 'Nodes', json_encode([['Name' => 'Zähler', 'Factor' => 100, 'PowerID' => 64001, 'EnergyImportID' => 64002, 'EnergyExportID' => 0]]));
IPS_ApplyChanges($measIid);
$e = $emOf($measIid);
check('51b: nur gemessene Terme → energyMeasured=true, an Instanz UND Zuordnung, Vertrag 1.6', ($e['energyMeasured'] ?? null) === true && ($e['assignments'][0]['energyMeasured'] ?? null) === true && ($e['contractVersion'] ?? '') === '1.6', json_encode([$e['energyMeasured'] ?? 'fehlt', $e['assignments'][0]['energyMeasured'] ?? 'fehlt', $e['contractVersion'] ?? '']));
// 51c: Term aus einem echten MeterHub, der die Variable als hochgerechnet meldet (MHUB_GetFunctions 1.4 calculatedEnergyIDs)
obj(64010, 1, 'Logger-Instanz', 10);
$GLOBALS['INSTMOD'][64010] = G_METER;
vari(64011, 'Ertrag gesamt (hochgerechnet)', 64010, '', 'MHB.kWh', 5.0);
$GLOBALS['FAKE_MHUB_CALC'] = [64011];
$GLOBALS['MODOBJ'][64010] = new class {
    public function GetFunctions() { return json_encode(['contractVersion' => '1.4', 'instanceID' => 64010, 'calculatedEnergyIDs' => $GLOBALS['FAKE_MHUB_CALC'], 'assignments' => []]); }
};
$logIid = IPS_CreateInstance('{ADF18291-2E60-4354-92F5-B96863C127C8}');
obj($logIid, 1, 'Logger-Summe', 10);
IPS_SetProperty($logIid, 'Function', 'pv');
IPS_SetProperty($logIid, 'Nodes', json_encode([['Name' => 'Logger', 'Factor' => 100, 'PowerID' => 0, 'EnergyImportID' => 0, 'EnergyExportID' => 64011]]));
IPS_ApplyChanges($logIid);
$e = $emOf($logIid);
check('51c: Term liegt in der calculatedEnergyIDs eines MeterHub → energyMeasured=false (Instanz UND Zuordnung)', ($e['energyMeasured'] ?? null) === false && ($e['assignments'][0]['energyMeasured'] ?? null) === false, json_encode([$e['energyMeasured'] ?? 'fehlt', $e['assignments'][0]['energyMeasured'] ?? 'fehlt']));
$GLOBALS['FAKE_MHUB_CALC'] = [];
check('51c: meldet der MeterHub die Variable NICHT als hochgerechnet → true (Gegenprobe)', ($emOf($logIid)['energyMeasured'] ?? null) === true);
$GLOBALS['FAKE_MHUB_CALC'] = [64011];
// 51d: Faktor 0 und ausgesetzte Terme gehen nicht ein
IPS_SetProperty($logIid, 'Nodes', json_encode([
    ['Name' => 'Logger', 'Factor' => 0, 'PowerID' => 0, 'EnergyImportID' => 0, 'EnergyExportID' => 64011],
    ['Name' => 'Zähler', 'Factor' => 100, 'PowerID' => 64001, 'EnergyImportID' => 64002, 'EnergyExportID' => 0],
]));
IPS_ApplyChanges($logIid);
check('51d: Term mit Anteil 0 geht nicht ein → true', ($emOf($logIid)['energyMeasured'] ?? null) === true);
// 51e: Verkettung — ein virtueller Zähler, der einen hochgerechneten virtuellen Zähler als Term nutzt
$outA = (int)IPS_GetObjectIDByIdent('energy_import', $calcIid);
check('51e: Vorbedingung: der hochgerechnete virtuelle Zähler hat eine Energie-Ausgabe', $outA > 0);
$chainIid = IPS_CreateInstance('{ADF18291-2E60-4354-92F5-B96863C127C8}');
obj($chainIid, 1, 'Kette', 10);
IPS_SetProperty($chainIid, 'Nodes', json_encode([['Name' => 'Vorstufe', 'Factor' => 100, 'PowerID' => 0, 'EnergyImportID' => $outA, 'EnergyExportID' => 0]]));
IPS_ApplyChanges($chainIid);
check('51e: Verkettung reicht „hochgerechnet" nach oben durch (Zwischenknoten ohne Funktion)', ($emOf($chainIid)['energyMeasured'] ?? null) === false && ($emOf($chainIid)['assignments'] ?? []) === []);
// 51f: ohne MeterHub-Funktion (Fremdvariable) zählt alles als gemessen
$foreignIid = IPS_CreateInstance('{ADF18291-2E60-4354-92F5-B96863C127C8}');
obj($foreignIid, 1, 'Fremd', 10);
IPS_SetProperty($foreignIid, 'Nodes', json_encode([['Name' => 'Fremd', 'Factor' => 100, 'PowerID' => 0, 'EnergyImportID' => 61003, 'EnergyExportID' => 0]]));
IPS_ApplyChanges($foreignIid);
check('51f: Fremdvariable ohne bekannte Hochrechnung → true (Vertragsstandard)', ($emOf($foreignIid)['energyMeasured'] ?? null) === true);

echo "\n52) MeterHub::RegisterVar() — Position nur beim erstmaligen Anlegen setzen (Store-Review-Fund 9m, EMS-Sitzung 28.09.2026, HeishaMon-Muster wie bei MeterHubVirtual oben, auch von InverterHub identisch gefixt): eine Umsortierung im Objektbaum von Hand darf ein späteres ApplyChanges() nicht zurückwerfen\n";
$rv = new ReflectionMethod('MeterHub', 'RegisterVar');
$findVar = new ReflectionMethod('MeterHub', 'FindVarByIdent'); // rekursiv über Kategorien, wie IPS_GetObjectIDByIdent es NICHT ist
obj(4990, 1, 'Positions-Test-Hub', 10);
$rvHub = new MeterHub(4990);
$rvHub->Create();
$rv->invoke($rvHub, ['pos_test_a', 'Test A', 'F', '', false, 'total'], 0);
$rv->invoke($rvHub, ['pos_test_b', 'Test B', 'F', '', false, 'total'], 1);
$vidA = $findVar->invoke($rvHub, 'pos_test_a');
$vidB = $findVar->invoke($rvHub, 'pos_test_b');
check('52a: beide Variablen angelegt, Positionen wie beim Anlegen übergeben', $vidA > 0 && $vidB > 0 && $vidA !== $vidB && $GLOBALS['OBJ'][$vidA]['ObjectPosition'] === 0 && $GLOBALS['OBJ'][$vidB]['ObjectPosition'] === 1);
// Von Hand im Objektbaum umsortiert (z. B. per Ziehen in der Konsole) — NICHT
// über RegisterVar(), unabhängig davon.
IPS_SetPosition($vidA, 50);
IPS_SetPosition($vidB, 40);
// Erneuter Durchlauf, wie ihn jedes ApplyChanges() auslöst — dieselben
// Idents existieren schon, RegisterVar() soll die Positionen deshalb NICHT
// wieder auf 0/1 zurückwerfen.
$rv->invoke($rvHub, ['pos_test_a', 'Test A', 'F', '', false, 'total'], 0);
$rv->invoke($rvHub, ['pos_test_b', 'Test B', 'F', '', false, 'total'], 1);
check('52b: erneuter Durchlauf bei bereits vorhandenen Variablen lässt die von Hand gesetzten Positionen unangetastet', $GLOBALS['OBJ'][$vidA]['ObjectPosition'] === 50 && $GLOBALS['OBJ'][$vidB]['ObjectPosition'] === 40, json_encode(['a' => $GLOBALS['OBJ'][$vidA]['ObjectPosition'], 'b' => $GLOBALS['OBJ'][$vidB]['ObjectPosition']]));
check('52c: Name/Ident bleiben trotzdem gepflegt (kein Totalausfall der Funktion)', IPS_GetName($vidA) === 'Test A' && IPS_GetName($vidB) === 'Test B');
// Gegenprobe: eine WIRKLICH neue Variable bekommt weiterhin ihre Position.
$rv->invoke($rvHub, ['pos_test_c', 'Test C', 'F', '', false, 'total'], 2);
$vidC = $findVar->invoke($rvHub, 'pos_test_c');
check('52d: eine neu angelegte Variable bekommt weiterhin ihre Position', $vidC > 0 && $GLOBALS['OBJ'][$vidC]['ObjectPosition'] === 2);

echo "\n53) MeterHubVirtual::RegisterVariables()/EnsureGroupVariables() — dieselbe Regel für die eigenen Ausgabe- und Gruppen-Variablen\n";
check('53: Test-ID 4995 frei', !IPS_ObjectExists(4995));
$rvvIid = IPS_CreateInstance('{ADF18291-2E60-4354-92F5-B96863C127C8}');
obj($rvvIid, 1, 'Positions-Test', 10);
meter(4995, 'Positions-Zähler', 100.0, 10.0);
IPS_SetProperty($rvvIid, 'Nodes', json_encode([['Name' => 'Zähler', 'Factor' => 100, 'PowerID' => 4998, 'EnergyImportID' => 4999, 'EnergyExportID' => 0]]));
$rvv = t35_apply($rvvIid);
$pOut = IPS_GetObjectIDByIdent('power', $rvvIid);
$iOut = IPS_GetObjectIDByIdent('energy_import', $rvvIid);
check('53a: power/energy_import angelegt', $pOut > 0 && $iOut > 0);
IPS_SetPosition($pOut, 77);
IPS_SetPosition($iOut, 88);
$rvv = t35_apply($rvvIid);
check('53b: erneutes ApplyChanges() wirft eine von Hand gesetzte Position der eigenen Ausgaben nicht zurück', $GLOBALS['OBJ'][$pOut]['ObjectPosition'] === 77 && $GLOBALS['OBJ'][$iOut]['ObjectPosition'] === 88, json_encode(['power' => $GLOBALS['OBJ'][$pOut]['ObjectPosition'], 'imp' => $GLOBALS['OBJ'][$iOut]['ObjectPosition']]));

echo "\n54) Inexogy: automatische Neuanmeldung aus dem Tresor (SymconSecrets, Dietmars Wunsch 06.10.2026: Passwort nicht in MeterHub speichern)\n";
function SEC_GetSecret($id, $path) { return $GLOBALS['SEC'][$id][$path] ?? false; }
class InexogyClientFake {
    public $failAt = 0;      // 0 = alles gut, 1..4 = scheitert in Schritt n
    public $seen = [];
    public function registerConsumer($n) { return $this->failAt !== 1; }
    public function fetchRequestToken() { return $this->failAt !== 2; }
    public function authorize($email, $pass) { $this->seen = [$email, $pass]; return $this->failAt === 3 ? '' : 'verifier'; }
    public function fetchAccessToken($v) { return $this->failAt !== 4; }
    public function getLastError() { return 'HTTP 401'; }
    public function getConsumerKey() { return 'ck2'; }
    public function getConsumerSecret() { return 'cs2'; }
    public function getToken() { return 'tok2'; }
    public function getTokenSecret() { return 'ts2'; }
    public function getMeters() { return []; }
}
class MHTestVaultHub extends MeterHub {
    public $clientStub;
    public $handshakeCalls = 0;
    protected function NewInexogyClient() { $this->handshakeCalls++; return $this->clientStub; }
}
$PW54 = 'geheim-123-xyz';
obj(9300, 1, 'Inexogy-Auto', 10);
obj(9301, 1, 'Tresor', 10);
$GLOBALS['INSTMOD'][9301] = '{TEST-SECRETS}';
$GLOBALS['MODULES']['{TEST-SECRETS}'] = ['ModuleID' => '{TEST-SECRETS}', 'Prefix' => 'SEC'];
function IPS_GetModuleList() { return array_keys($GLOBALS['MODULES']); }
$vh = new MHTestVaultHub(9300);
$vh->Create();
$vh->clientStub = new InexogyClientFake();
IPS_SetProperty(9300, 'Meter', 'inexogy');
IPS_SetProperty(9300, 'InexogyEmail', '');
$cool = new ReflectionMethod('MeterHub', 'AutoReloginCooldown');
$secStatus = new ReflectionMethod('MeterHub', 'SecretsStatusLine');
// Ablehnung, die schon länger als die Wartezeit anhält (die Wartezeit selbst prüft 50b3)
$reject = function () use ($vh) { $vh->SetBuffer('InexogyRejectedSince', (string)(time() - 301)); $vh->NoteInexogyAuth(true); };

$reject();
check('54a: ohne Tresor wird bei 401 nicht automatisch angemeldet', $vh->handshakeCalls === 0 && ($GLOBALS['ATTR'][9300]['InexogyAuthRejected'] ?? null) === true);
$vh->NoteInexogyAuth(false);

IPS_SetProperty(9300, 'SecretsInstanceID', 9301);
$GLOBALS['SEC'][9301]['Inexogy'] = json_encode(['User' => 'a@b.de', 'Pass' => $PW54]);
$GLOBALS['LOGMSG'] = [];
$reject();
check('54b: mit Tresor wird bei 401 genau einmal neu angemeldet, E-Mail ersatzweise aus dem Tresor', $vh->handshakeCalls === 1 && $vh->clientStub->seen === ['a@b.de', $PW54], json_encode([$vh->handshakeCalls, $vh->clientStub->seen === ['a@b.de', $PW54]]));
check('54b: neue Tokens gespeichert, „abgelehnt" zurückgenommen, Fehlversuche 0, Zeitpunkt gemerkt', ($GLOBALS['ATTR'][9300]['InexogyToken'] ?? '') === 'tok2' && ($GLOBALS['ATTR'][9300]['InexogyTokenSecret'] ?? '') === 'ts2' && ($GLOBALS['ATTR'][9300]['InexogyAuthRejected'] ?? null) === false && $vh->ReadAttributeInteger('InexogyAutoReloginFails') === 0 && $vh->ReadAttributeInteger('InexogyAutoReloginLastTs') > 0);
check('54b: nach der Anmeldung beginnt die Wartezeit neu', $vh->GetBuffer('InexogyRejectedSince') === '');
check('54b: Kurzbericht „erfolgreich", Protokollzeile ohne Passwort', str_contains($vh->ReadAttributeString('InexogyAutoReloginInfo'), 'erfolgreich') && count(array_filter($GLOBALS['LOGMSG'], fn($m) => str_contains($m, 'Automatisch bei Inexogy neu angemeldet'))) === 1);
$leak = json_encode([$GLOBALS['LOGMSG'], $GLOBALS['ATTR'][9300], $GLOBALS['FORMFIELDS']], JSON_UNESCAPED_UNICODE);
check('54c: das Passwort taucht in keinem Protokoll, Attribut oder Formularfeld auf', !str_contains($leak, $PW54));

$vh->NoteInexogyAuth(false);
$reject();
check('54d: innerhalb der Wartezeit kein zweiter Versuch (Abstand ≥ 15 Minuten)', $vh->handshakeCalls === 1);
$GLOBALS['ATTR'][9300]['InexogyAutoReloginLastTs'] = 0;
$vh->clientStub->failAt = 3;
$GLOBALS['LOGMSG'] = [];
$reject();
check('54e: scheitert die Anmeldung, bleiben die alten Tokens, ein Fehlversuch wird gezählt, der Bericht sagt warum', $vh->handshakeCalls === 2 && ($GLOBALS['ATTR'][9300]['InexogyToken'] ?? '') === 'tok2' && $vh->ReadAttributeInteger('InexogyAutoReloginFails') === 1 && str_contains($vh->ReadAttributeString('InexogyAutoReloginInfo'), 'Schritt 3/4'), $vh->ReadAttributeString('InexogyAutoReloginInfo'));
check('54e: auch ein Fehlversuch verrät das Passwort nicht', !str_contains(json_encode([$GLOBALS['LOGMSG'], $GLOBALS['ATTR'][9300]], JSON_UNESCAPED_UNICODE), $PW54));
check('54f: Wartezeit wächst bei Fehlversuchen (900 s, 1800 s, … Obergrenze 6 h)', (function () use ($cool, $vh) {
    $out = [];
    foreach ([0, 1, 2, 5, 9] as $f) { $GLOBALS['ATTR'][9300]['InexogyAutoReloginFails'] = $f; $out[] = $cool->invoke($vh); }
    $GLOBALS['ATTR'][9300]['InexogyAutoReloginFails'] = 1;
    return $out === [900, 1800, 3600, 21600, 21600];
})());

// Tresor nicht lesbar -> kein Netzzugriff, Fehlversuch mit Grund
$before = $vh->handshakeCalls;
$GLOBALS['ATTR'][9300]['InexogyAutoReloginLastTs'] = 0;
$GLOBALS['SEC'][9301] = [];
$reject();
check('54g: Eintrag fehlt im Tresor → kein Anmeldeversuch bei Inexogy, Grund im Bericht', $vh->handshakeCalls === $before && str_contains($vh->ReadAttributeString('InexogyAutoReloginInfo'), 'nicht gefunden'), $vh->ReadAttributeString('InexogyAutoReloginInfo'));
$GLOBALS['ATTR'][9300]['InexogyAutoReloginLastTs'] = 0;
$GLOBALS['SEC'][9301]['Inexogy'] = json_encode(['User' => 'a@b.de']);
$reject();
check('54h: Feld fehlt im Eintrag → Bericht nennt die vorhandenen Felder', $vh->handshakeCalls === $before && str_contains($vh->ReadAttributeString('InexogyAutoReloginInfo'), 'fehlt') && str_contains($vh->ReadAttributeString('InexogyAutoReloginInfo'), 'User'), $vh->ReadAttributeString('InexogyAutoReloginInfo'));

// Statuszeile der Tresor-Anbindung, alle Zustände
$GLOBALS['SEC'][9301]['Inexogy'] = json_encode(['User' => 'a@b.de', 'Pass' => $PW54]);
$GLOBALS['ATTR'][9300]['InexogyAutoReloginInfo'] = '';
// Ohne ausdrückliche Auswahl erkennt MeterHub den Tresor selbst (Dietmar 06.10.2026)
$l = $secStatus->invoke($vh, true, 0);
check('54i: keine Auswahl, genau ein Tresor mit Eintrag und Feld → ✅ „automatisch erkannt" (Tresor, Eintrag, Feld, nur die Länge)', str_starts_with($l, '✅') && str_contains($l, 'automatisch erkannt') && str_contains($l, '#9301') && str_contains($l, '14 Zeichen') && !str_contains($l, $PW54), $l);
$l = $secStatus->invoke($vh, false, 0);
check('54i: Tresor-Nutzung abgeschaltet (ℹ️): sagt, was dann gilt (normaler Weg)', str_starts_with($l, 'ℹ️') && str_contains($l, 'abgeschaltet') && str_contains($l, 'von Hand'), $l);
$saveSec = $GLOBALS['SEC'][9301];
$GLOBALS['SEC'][9301] = [];
$l = $secStatus->invoke($vh, true, 0);
check('54i: Tresor da, aber ohne den Eintrag (ℹ️): nennt Tresor, Eintrag und Feld, normaler Weg', str_starts_with($l, 'ℹ️') && str_contains($l, '#9301') && str_contains($l, 'ohne Eintrag') && str_contains($l, 'von Hand'), $l);
$GLOBALS['SEC'][9301] = ['Inexogy' => json_encode(['User' => 'a@b.de', 'Pass' => ''])];
$l = $secStatus->invoke($vh, true, 0);
check('54i: Eintrag da, aber Passwortfeld leer → gilt als „nicht vorhanden" (ℹ️), kein Rätselraten', str_starts_with($l, 'ℹ️') && str_contains($l, 'ohne Eintrag'), $l);
$GLOBALS['SEC'][9301] = $saveSec;
$mods54 = $GLOBALS['INSTMOD'][9301];
unset($GLOBALS['INSTMOD'][9301]);
$l = $secStatus->invoke($vh, true, 0);
check('54i: Tresor-Modul installiert, aber noch keine Instanz (ℹ️): sagt „anlegen"', str_starts_with($l, 'ℹ️') && str_contains($l, 'noch keine Instanz') && str_contains($l, 'anlegen'), $l);
$GLOBALS['INSTMOD'][9301] = $mods54;
// zwei Tresore enthalten beide den Eintrag: nicht raten
$GLOBALS['INSTMOD'][9302] = '{TEST-SECRETS}';
obj(9302, 1, 'Zweiter Tresor', 10);
$GLOBALS['SEC'][9302]['Inexogy'] = json_encode(['User' => 'x@y.de', 'Pass' => 'anderes-pw']);
$l = $secStatus->invoke($vh, true, 0);
check('54i: zwei Tresore mit dem Eintrag → ⚠️ „rät nicht", nennt beide', str_starts_with($l, '⚠️') && str_contains($l, '#9301') && str_contains($l, '#9302') && str_contains($l, 'rät nicht'), $l);
$l = $secStatus->invoke($vh, true, 9301);
check('54i: ausdrückliche Auswahl gewinnt auch bei zwei Tresoren (✅ ohne „automatisch")', str_starts_with($l, '✅') && !str_contains($l, 'automatisch erkannt') && str_contains($l, '#9301'), $l);
// Automatik ohne Auswahl: nur bei genau einem Tresor, bei zwei NICHT
IPS_SetProperty(9300, 'SecretsInstanceID', 0);
$GLOBALS['ATTR'][9300]['InexogyAutoReloginLastTs'] = 0;
$vh->clientStub->failAt = 0;
$callsA = $vh->handshakeCalls;
$vh->NoteInexogyAuth(false);
$reject();
check('54l: zwei Tresore → keine automatische Anmeldung (kein Raten)', $vh->handshakeCalls === $callsA);
unset($GLOBALS['INSTMOD'][9302], $GLOBALS['SEC'][9302]);
$GLOBALS['ATTR'][9300]['InexogyAutoReloginLastTs'] = 0;
$vh->NoteInexogyAuth(false);
$reject();
check('54l: ohne Auswahl, genau ein Tresor mit Passwort → meldet sich automatisch neu an (selbst erkannt)', $vh->handshakeCalls === $callsA + 1 && ($GLOBALS['ATTR'][9300]['InexogyAuthRejected'] ?? null) === false && $vh->clientStub->seen === ['a@b.de', $PW54]);
IPS_SetProperty(9300, 'SecretsEnabled', false);
$GLOBALS['ATTR'][9300]['InexogyAutoReloginLastTs'] = 0;
$vh->NoteInexogyAuth(false);
$reject();
check('54m: Tresor-Nutzung abgeschaltet → keine automatische Anmeldung, auch wenn ein Tresor da wäre', $vh->handshakeCalls === $callsA + 1);
IPS_SetProperty(9300, 'SecretsEnabled', true);
$vh->NoteInexogyAuth(false);
IPS_SetProperty(9300, 'SecretsInstanceID', 9301);
$GLOBALS['INSTMOD'][9300] = G_METER; // eine echte, aber falsche Instanz (ein MeterHub)
$l = $secStatus->invoke($vh, true, 9300);
check('54i: versehentlich eine andere Instanz gewählt (⚠️): „ist kein Tresor" statt irreführend „Eintrag nicht gefunden"', str_starts_with($l, '⚠️') && str_contains($l, 'kein Tresor') && !str_contains($l, 'nicht gefunden'), $l);
$l = $secStatus->invoke($vh, true, 9999);
check('54i: Tresor-Instanz gibt es nicht mehr (⚠️)', str_starts_with($l, '⚠️') && str_contains($l, '#9999'), $l);
$l = $secStatus->invoke($vh, true, 9301, 'Gibtsnicht');
check('54i: Eintrag nicht gefunden (⚠️)', str_starts_with($l, '⚠️') && str_contains($l, 'Gibtsnicht'), $l);
$l = $secStatus->invoke($vh, true, 9301, 'Inexogy', 'Passwort');
check('54i: Feld fehlt (⚠️): nennt die vorhandenen Felder', str_starts_with($l, '⚠️') && str_contains($l, 'Pass') && str_contains($l, 'User'), $l);
$l = $secStatus->invoke($vh, true, 9301, 'Inexogy', 'Pass');
check('54i: alles in Ordnung (✅): nennt Tresor, Eintrag, Feld und nur die LÄNGE, nie das Passwort', str_starts_with($l, '✅') && str_contains($l, '14 Zeichen') && str_contains($l, 'Tresor #9301') && !str_contains($l, $PW54), $l);
$GLOBALS['FORMFIELDS'] = [];
$vh->OnChangeSecrets(true, 9301, 'Inexogy', 'Pass');
check('54i: Auswahl im offenen Formular frischt die Zeile auf', str_starts_with($GLOBALS['FORMFIELDS']['SecretsStatusLine']['caption'] ?? '', '✅'));

// Manuelles „Anmelden" nutzt den Tresor, wenn das Passwortfeld leer ist
$vh->clientStub->failAt = 0;
$GLOBALS['ATTR'][9300]['InexogyToken'] = 'alt';
$calls = $vh->handshakeCalls;
set_error_handler(function () { return true; }); // InexogyLogin() meldet per trigger_error ins Protokoll
$vh->InexogyLogin();
restore_error_handler();
check('54j: „Anmelden" bei leerem Passwortfeld und gewähltem Tresor nutzt das Tresor-Passwort', $vh->handshakeCalls === $calls + 1 && ($GLOBALS['ATTR'][9300]['InexogyToken'] ?? '') === 'tok2' && $vh->clientStub->seen[1] === $PW54);

// 54n: Anmeldefenster — Passwort kommt als Parameter und wird nirgends gespeichert (SUITE.md 9l)
$propsBefore = $GLOBALS['PROP'][9300];
$GLOBALS['FORMFIELDS'] = [];
set_error_handler(function () { return true; });
$vh->InexogyLoginWithPassword(' neu@example.invalid ', 'Popup-Geheim-1');
restore_error_handler();
check('54n: Anmeldefenster reicht E-Mail und Passwort an die Anmeldung', $vh->clientStub->seen === ['neu@example.invalid', 'Popup-Geheim-1'], json_encode($vh->clientStub->seen[0] ?? null));
check('54n: keine Eigenschaft geändert, Passwort steht in keinem Attribut', $GLOBALS['PROP'][9300] === $propsBefore && !str_contains((string)json_encode($GLOBALS['ATTR'][9300]), 'Popup-Geheim-1'));
check('54n: Passwortfeld wird geleert, E-Mail als Vorschlag ins Formular, Ergebnis in Fenster und Formular',
    ($GLOBALS['FORMFIELDS']['InexogyLoginPassword']['value'] ?? null) === '' && ($GLOBALS['FORMFIELDS']['InexogyEmail']['value'] ?? '') === 'neu@example.invalid'
    && str_starts_with($GLOBALS['FORMFIELDS']['InexogyLoginResult']['caption'] ?? '', '✅') && str_starts_with($GLOBALS['FORMFIELDS']['InexogyResult']['caption'] ?? '', '✅'));
check('54n: die Meldungen enthalten das Passwort nicht', !str_contains((string)json_encode($GLOBALS['FORMFIELDS']), 'Popup-Geheim-1'));
IPS_SetProperty(9300, 'InexogyPassword', 'Alt-Gespeichert');
IPS_SetProperty(9300, 'InexogyEmail', 'alt@example.invalid');
set_error_handler(function () { return true; });
$vh->InexogyLogin();
restore_error_handler();
check('54n: Altbestand — MHUB_InexogyLogin() ohne Parameter nutzt das früher gespeicherte Passwort und lässt die Eigenschaft stehen', $vh->clientStub->seen[1] === 'Alt-Gespeichert' && $GLOBALS['PROP'][9300]['InexogyPassword'] === 'Alt-Gespeichert');
$formOf = function () use ($vh) { return json_decode(cf($vh), true); };
$f54 = $formOf();
$popup = $findEl($f54['elements'], 'InexogyLoginButton');
check('54n: Formular — PopupButton, der das Passwort als Parameter übergibt', ($popup['type'] ?? '') === 'PopupButton' && str_contains((string)json_encode($popup['popup']['items'] ?? []), 'MHUB_InexogyLoginWithPassword($id, $InexogyLoginEmail, $InexogyLoginPassword);'), json_encode($popup));
check('54n: Formular — das alte Passwortfeld erscheint nur noch, solange etwas darin steht', ($findEl($f54['elements'], 'InexogyPassword')['visible'] ?? null) === ($vh->ReadPropertyString('Meter') === 'inexogy'));
IPS_SetProperty(9300, 'InexogyPassword', '');
check('54n: Formular — ohne alten Wert ausgeblendet', ($findEl($formOf()['elements'], 'InexogyPassword')['visible'] ?? null) === false);

// Formular: Felder vorhanden, nur bei Cloud-Zählern sichtbar
$sv = $line50('direct', 'inexogy', 'SecretsStatusLine');
check('54k: Formular enthält die Tresor-Zeile, bei einem Cloud-Zähler sichtbar', $sv !== null && $sv['visible'] === true && $sv['caption'] !== '', json_encode($sv));
check('54k: bei einem Modbus-Zähler ausgeblendet', ($line50('direct', 'siemens_pac2200', 'SecretsStatusLine')['visible'] ?? null) === false);
$fAll = json_decode(cf($hub47), true);
check('54k: Tresor-Auswahl und Feldnamen stehen im Formular', $findEl($fAll['elements'], 'SecretsInstanceID') !== null && $findEl($fAll['elements'], 'SecretsRecord') !== null && $findEl($fAll['elements'], 'SecretsPassField') !== null && $findEl($fAll['elements'], 'SecretsUserField') !== null);
// 0.37.3: Tresor-Felder liegen in einem eigenen, eingeklappten Panel (hbraun 15.11.2026 hielt sie für Pflicht)
IPS_SetProperty(9200, 'Meter', 'inexogy');
IPS_SetProperty(9200, 'ConnectionMode', 'direct');
$secPanel = $findEl(json_decode(cf($hub47), true)['elements'], 'SecretsPanel');
check('54k2: Panel „Automatische Neuanmeldung" existiert, bei Cloud-Zähler sichtbar und eingeklappt', $secPanel !== null && ($secPanel['visible'] ?? null) === true && ($secPanel['expanded'] ?? null) === false, json_encode($secPanel));
check('54k2: Panel enthält Statuszeile und Tresor-Auswahl', $secPanel !== null && $findEl($secPanel['items'] ?? [], 'SecretsStatusLine') !== null && $findEl($secPanel['items'] ?? [], 'SecretsInstanceID') !== null);
check('54k2: bei einem Modbus-Zähler ist das Panel ausgeblendet', ($line50('direct', 'siemens_pac2200', 'SecretsPanel')['visible'] ?? null) === false);
IPS_SetProperty(9200, 'Meter', 'siemens_pac2200');

echo "\n55) Logging nur über \$this->LogMessage() (Symcon-Store-Review 12.10.2026, SUITE.md Punkt 15)\n";
foreach (['MeterHub', 'MeterHubVirtual', 'MeterHubDiscovery', 'MeterHubBridge'] as $mod55) {
    $src55 = mhub_source($mod55);
    check("55: $mod55/module.php enthält kein IPS_LogMessage(", strpos($src55, 'IPS_LogMessage(') === false);
}
$src55 = mhub_source('MeterHub');
$withType55 = preg_match_all('/->LogMessage\((?:(?!->LogMessage\().)*?KL_(?:WARNING|ERROR|NOTIFY|MESSAGE|DEBUG|CUSTOM)\);/s', $src55);
$all55 = substr_count($src55, '->LogMessage(');
check('55: jeder LogMessage()-Aufruf trägt eine KL_*-Konstante als Typ (kein nacktes Zahlenliteral)', $all55 >= 9 && $withType55 === $all55, "$withType55 von $all55");

echo "\n56) Symcon-START: ApplyChanges() löscht keine Ausgabevariablen, solange der Kernel nicht KR_READY ist (Store-Review-Checkliste Punkt 17, EMS 18.10.2026)\n";
$svIid = IPS_CreateInstance('{ADF18291-2E60-4354-92F5-B96863C127C8}');
obj($svIid, 1, 'Start-Test', 10);
meter(5300, 'Start-Zähler', 100.0, 10.0, 5.0);   // Leistung 5303, Bezug 5304, Einspeisung 5305
IPS_SetProperty($svIid, 'Nodes', json_encode([['Name' => 'Z', 'Factor' => 100, 'PowerID' => 5303, 'EnergyImportID' => 5304, 'EnergyExportID' => 5305]]));
$sv = t35_apply($svIid);
$ident56 = fn($i) => (int)IPS_GetObjectIDByIdent($i, $svIid);
check('56a: Ausgangslage: Leistung, Bezug und Einspeisung als Ausgaben angelegt', $ident56('power') > 0 && $ident56('energy_import') > 0 && $ident56('energy_export') > 0);
// Beim Start lösen sich die Datenpunkte noch nicht auf: die Mitglieder-Variablen fehlen (Fremdinstanz nicht bereit)
$saveNodes = IPS_GetProperty($svIid, 'Nodes');
IPS_SetProperty($svIid, 'Nodes', json_encode([['Name' => 'Z', 'Factor' => 100, 'PowerID' => 5303, 'EnergyImportID' => 0, 'EnergyExportID' => 0]]));
$GLOBALS['RUNLEVEL'] = 10101; // KR_STARTING o. ä., nicht KR_READY
$sv = t35_apply($svIid);
check('56b: Kernel nicht bereit und kleinere Ausgabeliste → Bezug/Einspeisung bleiben erhalten (nichts gelöscht)', $ident56('energy_import') > 0 && $ident56('energy_export') > 0);
$GLOBALS['RUNLEVEL'] = KR_READY;
$sv = t35_apply($svIid);
check('56c: Gegenprobe: bei KR_READY wird mit derselben Eingabe wie bisher aufgeräumt (die Ausgaben ohne Mitglied-Datenpunkt entfallen)', $ident56('energy_import') === 0 && $ident56('energy_export') === 0 && $ident56('power') > 0);
IPS_SetProperty($svIid, 'Nodes', $saveNodes);
$sv = t35_apply($svIid);
check('56d: danach mit voller Verdrahtung werden die Ausgaben wieder angelegt', $ident56('energy_import') > 0 && $ident56('energy_export') > 0);

echo "\n57) Darstellungen: keine Presentation-OPTIONS in den Modulen (EMS 18.10.2026, SUITE.md Punkt 16: Farb-Schlüssel hängen von der Darstellung ab, ein falscher bricht das Anlegen der Instanz ab)\n";
foreach (['MeterHub', 'MeterHubVirtual', 'MeterHubDiscovery', 'MeterHubBridge'] as $mod57) {
    $src57 = mhub_source($mod57);
    check("57: $mod57/module.php baut keine OPTIONS/ColorValue/ColorActive-Darstellung (kommt eine hinzu, diesen Test bewusst gegen die Symcon-Doku prüfen)", !preg_match("/'(OPTIONS|ColorValue|ColorActive)'/", $src57));
}

echo "\n58) Archiv-Verdichtung: Standard AUS, Bestandsinstanzen bleiben AN, zurückgesetzt wird nur beim Wechsel an → aus (Store-Review-Checkliste 9k, Dietmar 27.10.2026: „bei den vorhandenen Installationen an lassen\")\n";
$newV = new MeterHubVirtual(8200); $newV->Create();
$newH = new MeterHub(8201); $newH->Create();
check('58a: neue Instanz, Standard aus: MeterHubVirtual plant nichts (Archiv unangetastet)', $plan->invoke($newV, 10, 'Power') === [] && $plan->invoke($newV, 10, 'Energy') === [], json_encode($plan->invoke($newV, 10, 'Power')));
check('58a: neue Instanz, Standard aus: MeterHub plant nichts', $planHub->invoke($newH, 10, 'Power') === [] && $planHub->invoke($newH, 10, 'Energy') === []);
$src58 = mhub_source('MeterHub') . mhub_source('MeterHubVirtual');
check('58a: der Standard im Code ist „false" (Checkliste 9k), kein RegisterPropertyBoolean(AutoCompaction…, true) mehr', !preg_match("/RegisterPropertyBoolean\\('AutoCompaction' \\. \\$kind, true\\)/", $src58));

meter(5400, 'Verdichtungs-Zähler', 100.0, 10.0);   // Leistung 5403
$cIid = IPS_CreateInstance('{ADF18291-2E60-4354-92F5-B96863C127C8}');   // Stub: gespeichert AN (Bestand)
obj($cIid, 1, 'Verdichtungs-Test', 10);
IPS_SetProperty($cIid, 'Nodes', json_encode([['Name' => 'Z', 'Factor' => 100, 'PowerID' => 5403, 'EnergyImportID' => 0, 'EnergyExportID' => 0]]));
$cv = t35_apply($cIid);
$cPow = (int)IPS_GetObjectIDByIdent('power', $cIid);
check('58b: Bestandsinstanz (gespeichert AN): Verdichtung wird wie bisher gesetzt', $cPow > 0 && count($GLOBALS['COMPACTION_STATE'][$cPow] ?? []) === 3, json_encode($GLOBALS['COMPACTION_STATE'][$cPow] ?? null));
check('58b: danach ist „angewendet" vermerkt', ($GLOBALS['ATTR'][$cIid]['CompactionAppliedPower'] ?? null) === true);
IPS_SetProperty($cIid, 'AutoCompactionPower', false);
$cv = t35_apply($cIid);
check('58c: bewusstes Ausschalten (an → aus) setzt die Regeln im Archiv EINMAL zurück', count($GLOBALS['COMPACTION_STATE'][$cPow] ?? []) === 0 && ($GLOBALS['ATTR'][$cIid]['CompactionAppliedPower'] ?? null) === false, json_encode($GLOBALS['COMPACTION_STATE'][$cPow] ?? null));
// Von Hand wieder Regeln in der Konsole gesetzt, Schalter bleibt aus → weiteres Übernehmen fasst sie NICHT mehr an
$GLOBALS['COMPACTION_STATE'][$cPow] = [3 => 2];
$logBefore = count($GLOBALS['COMPACTION'][$cPow] ?? []);
$cv = t35_apply($cIid);
check('58d: Schalter bleibt aus → weiteres Übernehmen lässt von Hand gesetzte Regeln unberührt, kein AC_SetCompaction-Aufruf', $GLOBALS['COMPACTION_STATE'][$cPow] === [3 => 2] && count($GLOBALS['COMPACTION'][$cPow] ?? []) === $logBefore, json_encode($GLOBALS['COMPACTION_STATE'][$cPow]));
// Der gefährliche Randfall: Wert fehlt/ist ohne unser Zutun auf dem neuen Standard „aus", Regeln aus früherem „an" liegen im Archiv
$dIid = IPS_CreateInstance('{ADF18291-2E60-4354-92F5-B96863C127C8}');
obj($dIid, 1, 'Bestand ohne gespeicherten Wert', 10);
IPS_SetProperty($dIid, 'Nodes', json_encode([['Name' => 'Z', 'Factor' => 100, 'PowerID' => 5403, 'EnergyImportID' => 0, 'EnergyExportID' => 0]]));
unset($GLOBALS['PROP'][$dIid]['AutoCompactionPower'], $GLOBALS['PROP'][$dIid]['AutoCompactionEnergy']);   // Wert fehlt → neuer Standard aus
t35_apply($dIid);
$dPow = (int)IPS_GetObjectIDByIdent('power', $dIid);
$GLOBALS['COMPACTION_STATE'][$dPow] = [-1 => 0, 1 => 1, 12 => 2];   // Regeln aus dem früheren Zustand
t35_apply($dIid);
check('58e: Bestandsinstanz mit fehlendem Wert (neuer Standard aus): vorhandene Verdichtungsregeln bleiben ERHALTEN, nichts wird gelöscht', $GLOBALS['COMPACTION_STATE'][$dPow] === [-1 => 0, 1 => 1, 12 => 2], json_encode($GLOBALS['COMPACTION_STATE'][$dPow]));

// dieselbe Kette im Hauptmodul MeterHub (Bestand an → Ausschalten → Rest bleibt in Ruhe)
$h58 = new MeterHub(8210); $h58->Create();
$GLOBALS['PROP'][8210]['AutoCompactionPower'] = true;
$rv58 = new ReflectionMethod('MeterHub', 'RegisterVar');
$commit58 = new ReflectionMethod('MeterHub', 'CommitCompactionState');
$def58 = ['hub58_power', 'Leistung 58', 'F', '', true, 'total'];
$rv58->invoke($h58, $def58, 0);
$hv58 = (new ReflectionMethod('MeterHub', 'FindVarByIdent'))->invoke($h58, 'hub58_power');
check('58f: MeterHub, gespeichert AN: Verdichtung wird gesetzt', count($GLOBALS['COMPACTION_STATE'][$hv58] ?? []) === 3, json_encode($GLOBALS['COMPACTION_STATE'][$hv58] ?? null));
$commit58->invoke($h58);
check('58f: MeterHub vermerkt „angewendet"', ($GLOBALS['ATTR'][8210]['CompactionAppliedPower'] ?? null) === true);
$GLOBALS['PROP'][8210]['AutoCompactionPower'] = false;
$rv58->invoke($h58, $def58, 0);
check('58f: MeterHub, bewusst ausgeschaltet: einmal zurückgesetzt', count($GLOBALS['COMPACTION_STATE'][$hv58] ?? []) === 0);
$commit58->invoke($h58);
$GLOBALS['COMPACTION_STATE'][$hv58] = [6 => 3];
$rv58->invoke($h58, $def58, 0);
check('58f: MeterHub, weiter aus: von Hand gesetzte Regel bleibt unberührt', $GLOBALS['COMPACTION_STATE'][$hv58] === [6 => 3], json_encode($GLOBALS['COMPACTION_STATE'][$hv58]));

echo "\n59) Formular: Aufbau (SUITE.md 3a, EMS 29.10.2026): Aufklapp-Zustand, Reihenfolge und Ausblenden der Fachpanels wählbar — MeterHub und MeterHubVirtual\n";
function t59_form($obj) { return json_decode(cf($obj), true); }
function t59_panels($form) {
    $out = [];
    foreach ($form['elements'] as $e) { if (($e['type'] ?? '') === 'ExpansionPanel') { $out[] = $e; } }
    return $out;
}
function t59_find($form, $needle) {
    foreach (t59_panels($form) as $e) { if (mb_strpos((string)($e['caption'] ?? ''), $needle) !== false) { return $e; } }
    return null;
}
function t59_layoutRows($form) {
    $lp = t59_find($form, 'Formular: Aufbau');
    foreach ($lp['items'] as $it) { if (($it['name'] ?? '') === 'FormLayout') { return $it['values']; } }
    return null;
}
function t59_order($form) { return array_map(function ($e) { return $e['caption']; }, t59_panels($form)); }
$t59 = [
    // [Klasse, Instanz-ID, Schlüssel-Präfix der Fachpanels, erwartete Schlüssel in Standardreihenfolge, Name eines Panels zum Prüfen, Präfix der PHP-Wrapper]
    ['MeterHub', 8301, ['write', 'func', 'virtual', 'conn', 'polling', 'archPower', 'archEnergy', 'repairEnergy', 'repairDirection', 'datapoints'], 'Polling', 'MHUB'],
    ['MeterHubVirtual', 8302, ['meters', 'check', 'calc', 'archPower', 'archEnergy'], 'Berechnung', 'MHUBV'],
];
foreach ($t59 as [$cls, $iid, $keys, $probe, $pfx]) {
    obj($iid, 1, "$cls 59", 0);
    $o = new $cls($iid); $o->Create();
    $GLOBALS['PROP'][$iid]['FormLayout'] = '[]';
    $f0 = t59_form($o);
    $rows0 = t59_layoutRows($f0);
    check("59a $cls: Panel „Formular: Aufbau“ vorhanden, eingeklappt, listet alle Fachpanels in Standardreihenfolge",
        $rows0 !== null && array_column($rows0, 'Key') === $keys && t59_find($f0, 'Formular: Aufbau')['expanded'] === false, json_encode(array_column($rows0 ?? [], 'Key')));
    $order0 = t59_order($f0);
    $iAufbau = array_search(t59_find($f0, 'Formular: Aufbau')['caption'], $order0);
    $iForum = null; $iLicense = null;
    foreach ($order0 as $i => $c) { if (mb_strpos($c, 'Feedback im Symcon-Forum') !== false) { $iForum = $i; } if (mb_strpos($c, 'Über dieses Modul') !== false) { $iLicense = $i; } }
    check("59b $cls: Aufbau-Panel steht NACH den Fachpanels und VOR dem Forum-Hinweis, „Über dieses Modul“ ganz unten",
        ($iForum === null || $iAufbau < $iForum) && $iLicense === count($order0) - 1, json_encode([$iAufbau, $iForum, $iLicense]));
    check("59c $cls: ohne Auswahl bleibt der Standard — kein Fachpanel ist ausgeblendet",
        count(array_filter(t59_panels($f0), function ($e) { return ($e['visible'] ?? true) === false; })) === 0);

    // Zustände: aufgeklappt / zugeklappt / ausgeblendet
    $mk = function ($key, $o2, $c, $h, $pos) { return ['Key' => $key, 'Panel' => '', 'Opened' => $o2, 'Closed' => $c, 'Hidden' => $h, 'Pos' => $pos]; };
    $rows = []; foreach ($keys as $i => $k) { $rows[] = $mk($k, false, false, false, $i + 1); }
    $probeKey = null; foreach ($rows0 as $r) { if (mb_strpos($r['Panel'], $probe) !== false) { $probeKey = $r['Key']; } }
    $setRow = function ($key, $o2, $c, $h, $pos) use (&$rows, $iid, $mk) {
        foreach ($rows as $i => $r) { if ($r['Key'] === $key) { $rows[$i] = $mk($key, $o2, $c, $h, $pos); } }
        $GLOBALS['PROP'][$iid]['FormLayout'] = json_encode($rows);
    };
    $setRow($probeKey, true, false, false, array_search($probeKey, $keys) + 1);
    check("59d $cls: „Aufgeklappt“ klappt das Panel auf", (t59_find(t59_form($o), $probe)['expanded'] ?? null) === true, json_encode(t59_order(t59_form($o)), JSON_UNESCAPED_UNICODE));
    $setRow($probeKey, false, true, false, array_search($probeKey, $keys) + 1);
    check("59d $cls: „Zugeklappt“ klappt das Panel zu", t59_find(t59_form($o), $probe)['expanded'] === false);
    $setRow($probeKey, true, true, true, array_search($probeKey, $keys) + 1);
    $fh = t59_form($o);
    $hp = t59_find($fh, $probe);
    check("59e $cls: „Ausgeblendet“ heißt visible:false, das Panel samt Feldern bleibt im Formular (Werte bleiben erhalten); bei Widerspruch gewinnt Ausgeblendet",
        $hp !== null && ($hp['visible'] ?? true) === false && count($hp['items']) > 0, json_encode($hp['visible'] ?? null));
    check("59e $cls: Caption des Aufbau-Panels zählt die ausgeblendeten Bereiche, im Panel steht eine Zeile dazu",
        mb_strpos(t59_find($fh, 'Formular: Aufbau')['caption'], '(1 ausgeblendet)') !== false
        && mb_strpos(json_encode(t59_find($fh, 'Formular: Aufbau')['items'], JSON_UNESCAPED_UNICODE), 'Ausgeblendet: ') !== false);

    // Reihenfolge: das letzte Fachpanel an die erste Stelle
    $rows = []; foreach ($keys as $i => $k) { $rows[] = $mk($k, false, false, false, $i + 1); }
    $last = end($keys);
    $rows[count($rows) - 1]['Pos'] = 1; $rows[0]['Pos'] = 2;
    foreach ($rows as $i => $r) { if ($i > 0 && $i < count($rows) - 1) { $rows[$i]['Pos'] = $i + 2; } }
    $GLOBALS['PROP'][$iid]['FormLayout'] = json_encode($rows);
    $fo = t59_form($o);
    $capFirst = null; foreach ($rows0 as $r) { if ($r['Key'] === $last) { $capFirst = $r['Panel']; } }
    $ordNames = array_map(function ($c) { return trim((string)preg_replace('/\s*\(.*$/u', '', $c)); }, t59_order($fo));
    $idxLast = array_search($capFirst, $ordNames);
    $iFirstStd = null; foreach ($rows0 as $r) { if ($r['Key'] === $keys[0]) { $iFirstStd = array_search($r['Panel'], $ordNames); } }
    check("59f $cls: Position wirkt — das letzte Fachpanel steht jetzt vor dem früher ersten", $idxLast !== false && $iFirstStd !== false && $idxLast < $iFirstStd, json_encode([$idxLast, $iFirstStd]));

    // gleiche Position → Standardreihenfolge
    $rows = []; foreach ($keys as $i => $k) { $rows[] = $mk($k, false, false, false, 5); }
    $GLOBALS['PROP'][$iid]['FormLayout'] = json_encode($rows);
    check("59g $cls: bei gleicher Position bleibt die Standardreihenfolge", t59_order(t59_form($o)) === $order0);

    // Rückfall: unbekannter Schlüssel, fehlender Schlüssel, kaputter JSON-Text
    $GLOBALS['PROP'][$iid]['FormLayout'] = json_encode([$mk('gibt_es_nicht', false, false, true, 1), $mk($keys[0], false, true, false, 1)]);
    $fb = t59_form($o);
    $rowsFb = t59_layoutRows($fb);
    check("59h $cls: unbekannter Schlüssel wird ignoriert, fehlende Schlüssel fallen auf Standard und Standardposition zurück (neue Panels erscheinen automatisch)",
        array_column($rowsFb, 'Key') === $keys && count(array_filter(t59_panels($fb), function ($e) { return ($e['visible'] ?? true) === false; })) === 0);
    foreach (['', 'kein json', '{"a":1}', 'null', '5'] as $junk) {
        $GLOBALS['PROP'][$iid]['FormLayout'] = $junk;
        $fj = t59_form($o);
        check("59i $cls: ungültiger Inhalt " . var_export($junk, true) . " → Standard, kein Fehler", t59_order($fj) === $order0);
    }

    // Reset
    $GLOBALS['PROP'][$iid]['FormLayout'] = json_encode([$mk($keys[0], false, false, true, 9)]);
    unset($GLOBALS['FORMFIELDS']['FormLayout']);
    $msg = $o->ResetFormLayout();
    $resetRows = json_decode($GLOBALS['FORMFIELDS']['FormLayout']['values'] ?? 'null', true);
    check("59j $cls: ResetFormLayout() setzt die Liste per UpdateFormField auf Standard (Reihenfolge, nichts angehakt) und gibt Klartext zurück",
        is_array($resetRows) && array_column($resetRows, 'Key') === $keys && array_sum(array_map(function ($r) { return (int)$r['Opened'] + (int)$r['Closed'] + (int)$r['Hidden']; }, $resetRows)) === 0
        && array_column($resetRows, 'Pos') === range(1, count($keys)) && mb_strpos($msg, 'Übernehmen') !== false, json_encode($resetRows));
    check("59j $cls: ResetFormLayout() speichert selbst nichts (Property unverändert)", mb_strpos((string)$GLOBALS['PROP'][$iid]['FormLayout'], $keys[0]) !== false);
    $lp = t59_find($f0, 'Formular: Aufbau');
    $btn = null; foreach ($lp['items'] as $it) { if (($it['type'] ?? '') === 'Button') { $btn = $it; } }
    check("59k $cls: Knopf „Auf Standard zurücksetzen“ ruft {$pfx}_ResetFormLayout", $btn !== null && mb_strpos($btn['onClick'], $pfx . '_ResetFormLayout($id)') !== false);
    $keyCol = null; $listDef = null; foreach ($lp['items'] as $it) { if (($it['name'] ?? '') === 'FormLayout') { $listDef = $it; } }
    foreach ($listDef['columns'] as $c) { if ($c['name'] === 'Key') { $keyCol = $c; } }
    check("59k $cls: Schlüsselspalte ist unsichtbar, aber save:true; Liste ohne Hinzufügen/Löschen", ($keyCol['visible'] ?? true) === false && ($keyCol['save'] ?? false) === true && $listDef['add'] === false && $listDef['delete'] === false);
}
// Quelltext: Property registriert, Neu-Eintrag vorhanden
foreach (['MeterHub', 'MeterHubVirtual', 'MeterHubDiscovery'] as $cls) {
    $src = mhub_source($cls);
    check("59l $cls: Property FormLayout (String, '[]') registriert", strpos($src, "RegisterPropertyString('FormLayout', '[]')") !== false);
    check("59l $cls: Neu-Panel erwähnt „Formular-Aufbau selbst wählen“ (englischer Quelltext, Deutsch in locale.json)", mb_strpos($src, 'New: choose the form layout yourself') !== false && mb_strpos((string)file_get_contents(dirname(__DIR__) . "/$cls/locale.json"), 'Neu: Formular-Aufbau selbst wählen') !== false);
}

echo "\n60) Keine Kategorien unter der Instanz (Symcon-Store-Review 30.10.2026): alle Variablen direkt unter der Instanz, alte Kategorien werden aufgeräumt, IDs bleiben\n";
$rvs = new ReflectionMethod('MeterHub', 'RegisterVariables');
$gd  = new ReflectionMethod('MeterHub', 'GetDriver');
// 60a: neue Instanz — keine Kategorie wird angelegt, jede Variable hängt direkt an der Instanz
obj(8401, 1, 'Neu-Hub 60', 10);
$h60 = new MeterHub(8401); $h60->Create();
$GLOBALS['PROP'][8401]['Meter'] = 'siemens_pac2200';
$cats0 = $GLOBALS['CATEGORIES_CREATED'];
$rvs->invoke($h60);
$kids60 = IPS_GetChildrenIDs(8401);
$types60 = array_unique(array_map(function ($c) { return IPS_GetObject($c)['ObjectType']; }, $kids60));
check('60a: neue Instanz legt keine Kategorie an, alle Kinder sind Variablen', $GLOBALS['CATEGORIES_CREATED'] === $cats0 && count($kids60) > 5 && $types60 === [2], json_encode([$GLOBALS['CATEGORIES_CREATED'] - $cats0, count($kids60), $types60]));
// 60b: Altbestand — Variablen liegen in cat_*-Kategorien
$base60 = $gd->invoke($h60)->getBaseVars();
obj(8410, 1, 'Alt-Hub 60', 10);
$h60b = new MeterHub(8410); $h60b->Create();
$GLOBALS['PROP'][8410]['Meter'] = 'siemens_pac2200';
$legacyIds = [];
$catIds = [];
$nid = 8420;
foreach ($base60 as $v) {
    $g = $v[5];
    if (!isset($catIds[$g])) { $catIds[$g] = $nid++; obj($catIds[$g], 0, 'Kat ' . $g, 8410, 'cat_' . $g); }
    $vid = $nid++;
    obj($vid, 2, 'alt', $catIds[$g], $v[0]);
    $GLOBALS['VAR'][$vid] = ['VariableType' => (new ReflectionMethod('MeterHub', 'VarTypeFor'))->invoke($h60b, $v[2]), 'VariableCustomProfile' => ''];
    $legacyIds[$v[0]] = $vid;
}
// eine Kategorie mit einem vom Nutzer hineingelegten Objekt
$userCat = array_key_first($catIds);
$userObj = $nid++;
obj($userObj, 2, 'Meine eigene Variable', $catIds[$userCat]);   // ohne Ident, wie von Hand angelegt
$GLOBALS['VAR'][$userObj] = ['VariableType' => 2, 'VariableCustomProfile' => ''];
$rvs->invoke($h60b);
$moved = true; $sameId = true;
foreach ($legacyIds as $ident => $vid) {
    $moved = $moved && ((int)($GLOBALS['OBJ'][$vid]['ParentID'] ?? -1) === 8410 || false);
    $sameId = $sameId && isset($GLOBALS['OBJ'][$vid]);
}
check('60b: Altbestand — alle Variablen der Kategorien hängen jetzt direkt an der Instanz, mit unveränderter ID (Archiv, Verknüpfungen bleiben)', $moved && $sameId, json_encode(array_map(function ($v) { return $GLOBALS['OBJ'][$v]['ParentID'] ?? null; }, $legacyIds)));
$remainingCats = array_filter(IPS_GetChildrenIDs(8410), function ($c) { return IPS_GetObject($c)['ObjectType'] === 0; });
check('60c: leere Alt-Kategorien sind entfernt; nur die Kategorie mit dem Objekt des Nutzers bleibt, samt Inhalt', array_values($remainingCats) === [$catIds[$userCat]] && ($GLOBALS['OBJ'][$userObj]['ParentID'] ?? 0) === $catIds[$userCat], json_encode(array_values($remainingCats)));
$rvs->invoke($h60b);
check('60d: erneuter Durchlauf ist stabil — keine neue Kategorie, Variablen bleiben direkt unter der Instanz', count(array_filter(IPS_GetChildrenIDs(8410), function ($c) { return IPS_GetObject($c)['ObjectType'] === 0; })) === 1 && $GLOBALS['CATEGORIES_CREATED'] === $cats0);
$src60 = mhub_source('MeterHub');
check('60e: Quelltext legt nirgends mehr Kategorien an (kein IPS_CreateCategory in MeterHub, MeterHubVirtual, MeterHubDiscovery, MeterHubBridge)',
    strpos($src60, 'IPS_CreateCategory') === false
    && strpos(mhub_source('MeterHubVirtual'), 'IPS_CreateCategory') === false
    && strpos(mhub_source('MeterHubDiscovery'), 'IPS_CreateCategory') === false
    && strpos(file_get_contents(dirname(__DIR__) . '/MeterHubBridge/module.php'), 'IPS_CreateCategory') === false);

echo "\n61) Store-Checkliste 19/26/27/28 (Symcon-Reviews 30.10.–06.11.2026): Archivierung nur auf Klick, UnregisterVariable, kein Geschwister-Abgleich in ApplyChanges, kein benutzerdefiniertes Profil\n";
// Quelltext ohne Kommentare — die Prüfungen sollen Aufrufe finden, nicht Erwähnungen in Erklärtexten
function t61_code($file) {
    $out = '';
    foreach (token_get_all(file_get_contents($file)) as $tok) {
        if (is_array($tok)) { if ($tok[0] !== T_COMMENT && $tok[0] !== T_DOC_COMMENT) { $out .= $tok[1]; } } else { $out .= $tok; }
    }
    return $out;
}
$srcMH61 = t61_code(dirname(__DIR__) . '/MeterHub/module.php') . t61_code(dirname(__DIR__) . '/libs/MeterHubInexogy.php') . t61_code(dirname(__DIR__) . '/libs/MeterHubArchive.php');
$srcV61  = t61_code(dirname(__DIR__) . '/MeterHubVirtual/module.php');
$srcD61  = t61_code(dirname(__DIR__) . '/MeterHubDiscovery/module.php');
// 26
check('61a (26): kein IPS_DeleteVariable mehr in MeterHub und MeterHubVirtual — Variablen gehen über UnregisterVariable', strpos($srcMH61, 'IPS_DeleteVariable') === false && strpos($srcV61, 'IPS_DeleteVariable') === false && strpos($srcMH61, '$this->UnregisterVariable(') !== false && strpos($srcV61, '$this->UnregisterVariable(') !== false);
// 28
$badProfile = fn($src) => preg_match("/IPS_SetVariableCustomProfile\(\s*\\\$[a-z]+\s*,(?!\s*'')[^)]+\)/", $src) === 1;
check('61b (28): kein IPS_SetVariableCustomProfile mit einem Profil mehr (nur noch das Leeren eigener alter Profile)', !$badProfile($srcMH61) && !$badProfile($srcV61));
check('61b (28): kein IPS_SetVariableCustomPresentation', strpos($srcMH61 . $srcV61, 'IPS_SetVariableCustomPresentation') === false);
// 27: AdoptDismissFromSibling nur im Formularaufbau
foreach (['MeterHub' => $srcMH61, 'MeterHubVirtual' => $srcV61, 'MeterHubDiscovery' => $srcD61] as $cls61 => $src61) {
    $applyBody = '';
    if (preg_match('/public function ApplyChanges\(\)\s*\{(.*?)\n    \}\n/s', $src61, $m61)) { $applyBody = $m61[1]; }
    check("61c (27) $cls61: ApplyChanges() ruft AdoptDismissFromSibling() nicht auf", $applyBody !== '' && strpos($applyBody, 'AdoptDismissFromSibling') === false);
    check("61c (27) $cls61: der Abgleich läuft beim Öffnen des Formulars (BuildForm)", preg_match('/function BuildForm\(bool \$freeOnly = false\)\s*\{.*?AdoptDismissFromSibling\(\)/s', $src61) === 1);
}

// 28: neue Variablen — Profil als Standarddarstellung, KEIN benutzerdefiniertes Profil
$GLOBALS['PRELOGGED'] = false;
obj(8501, 1, 'Archiv-Test-Hub', 10);
$h61 = new MeterHub(8501); $h61->Create();
$GLOBALS['PROP'][8501]['Meter'] = 'siemens_pac2200';
$rvs61 = new ReflectionMethod('MeterHub', 'RegisterVariables');
$rvs61->invoke($h61);
$pw61 = (new ReflectionMethod('MeterHub', 'FindVarByIdent'))->invoke($h61, 'power_total');
$en61 = (new ReflectionMethod('MeterHub', 'FindVarByIdent'))->invoke($h61, 'energy_import');
check('61d (28): neue Variable — Profil kommt als Standarddarstellung (Legacy-Profil), benutzerdefiniertes Profil bleibt leer',
    ($GLOBALS['VAR'][$pw61]['VariablePresentation']['PROFILE'] ?? '') !== '' && ($GLOBALS['VAR'][$pw61]['VariableCustomProfile'] ?? 'x') === '', json_encode($GLOBALS['VAR'][$pw61] ?? null));
check('61d (28): kWh-Variable bekommt NRG.kWh als Standardprofil', ($GLOBALS['VAR'][$en61]['VariableProfile'] ?? '') === 'NRG.kWh');
// Wh-Umschaltung wirkt über die Standarddarstellung
$GLOBALS['PROP'][8501]['EnergyUnitWh'] = true;
$rvs61->invoke($h61);
check('61d (28): „Energie in Wh" schaltet das Standardprofil auf MHB.Wh um', ($GLOBALS['VAR'][$en61]['VariableProfile'] ?? '') === 'MHB.Wh', json_encode($GLOBALS['VAR'][$en61]['VariablePresentation'] ?? null));
$GLOBALS['PROP'][8501]['EnergyUnitWh'] = false;
// Bestand: eigenes altes benutzerdefiniertes Profil wird einmal geleert, ein fremdes bleibt
$GLOBALS['VAR'][$pw61]['VariableCustomProfile'] = 'NRG.Watt';
$GLOBALS['VAR'][$en61]['VariableCustomProfile'] = '~Temperature';
check('61e (28): nach dem ersten vollständigen Durchlauf ist der Merker „einmal geleert“ gesetzt', ($GLOBALS['ATTR'][8501]['OwnCustomProfileCleared'] ?? false) === true);
unset($GLOBALS['ATTR'][8501]['OwnCustomProfileCleared']);   // Instanz aus einer älteren Version: Merker fehlt
$rvs61->invoke($h61);
check('61e (28): altes EIGENES benutzerdefiniertes Profil (NRG.*) wird einmal entfernt, die Standarddarstellung übernimmt', ($GLOBALS['VAR'][$pw61]['VariableCustomProfile'] ?? 'x') === '');
check('61e (28): ein vom Nutzer gewähltes fremdes Profil bleibt unangetastet', ($GLOBALS['VAR'][$en61]['VariableCustomProfile'] ?? '') === '~Temperature');
check('61e (28): nach dem Leeren ist der Merker gesetzt', ($GLOBALS['ATTR'][8501]['OwnCustomProfileCleared'] ?? false) === true);
$GLOBALS['VAR'][$pw61]['VariableCustomProfile'] = 'NRG.Watt';   // der Nutzer trägt das Profil später selbst wieder ein
$rvs61->invoke($h61);
check('61e (28): trägt der Nutzer ein eigenes NRG.*-Profil später wieder ein, wird es NICHT erneut geleert (nur einmal, EMS-Bedingung 1)', ($GLOBALS['VAR'][$pw61]['VariableCustomProfile'] ?? '') === 'NRG.Watt');
$GLOBALS['VAR'][$pw61]['VariableCustomProfile'] = '';
$GLOBALS['VAR'][$en61]['VariableCustomProfile'] = '';
// 26: eine überzählige eigene Variable verschwindet über UnregisterVariable (Ident bleibt Schlüssel)
$stray61 = IPS_CreateVariable(VARIABLETYPE_FLOAT); IPS_SetIdent($stray61, 'gibt_es_nicht_mehr'); IPS_SetParent($stray61, 8501); IPS_SetName($stray61, 'Rest');
$rvs61->invoke($h61);
check('61f (26): überzählige eigene Variable wird entfernt, die übrigen bleiben', !isset($GLOBALS['OBJ'][$stray61]) && isset($GLOBALS['OBJ'][$pw61]));

// 19 MeterHub: nichts wird von selbst geloggt
$logged61 = array_filter(IPS_GetChildrenIDs(8501), fn($c) => isset($GLOBALS['ARCHIVED'][$c]));
check('61g (19) MeterHub: nach dem Registrieren ist KEINE Variable von selbst im Archiv', count($logged61) === 0 && count(IPS_GetChildrenIDs(8501)) > 5, json_encode(array_values($logged61)));
$f61 = json_decode(cf($h61), true);
$pl61 = null; foreach ($f61['elements'] as $e61) { if (($e61['name'] ?? '') === 'PanelLogging') { $pl61 = $e61; } }
$btn61 = null; foreach (($pl61['items'] ?? []) as $it61) { if (($it61['type'] ?? '') === 'Button') { $btn61 = $it61; } }
check('61h (19) MeterHub: Formular zeigt das Panel „Archivierung fehlt“ mit Knopf', $pl61 !== null && $btn61 !== null && strpos($btn61['onClick'], 'MHUB_EnableArchiving($id)') !== false, json_encode(array_column($f61['elements'], 'name')));
check('61h (19) MeterHub: Compaction/Aggregationstyp wurden bei nicht geloggten Variablen NICHT angefasst', !isset($GLOBALS['AGGTYPE'][$pw61]) && empty($GLOBALS['COMPACTION_STATE'][$pw61]));
// Ein Nutzer, der eine Variable selbst loggt, behält das; und wird nicht angefasst
$GLOBALS['ARCHIVED'][$pw61] = true;
$msg61 = $h61->EnableArchiving();
$missing61 = new ReflectionMethod('MeterHub', 'ArchivingMissing');
check('61i (19) MeterHub: Klick schaltet die fehlenden Variablen ein (danach fehlt keine mehr), Aggregationstyp wird gesetzt', $missing61->invoke($h61) === [] && isset($GLOBALS['ARCHIVED'][$en61]) && ($GLOBALS['AGGTYPE'][$en61] ?? -1) === 1 && str_contains($msg61, 'eingeschaltet'), $msg61);
$reagg61 = fn($v) => count(array_keys($GLOBALS['REAGG'] ?? [], $v, true));
check('61i2 (0.40.0) MeterHub: der Klick stellt den Aggregationstyp auf „Zähler“ und aggregiert diese Variable neu, genau einmal', $reagg61($en61) === 1 && $reagg61($pw61) === 0, json_encode($GLOBALS['REAGG'] ?? null));
$h61->ApplyChanges();
check('61i3 (0.40.0) MeterHub: erneutes Übernehmen ohne Typwechsel aggregiert nicht noch einmal', $reagg61($en61) === 1);
$GLOBALS['AGGTYPE'][$en61] = 0;
$h61->ApplyChanges();
check('61i4 (0.40.0) MeterHub: wurde der Typ von Hand zurückgestellt, wird er gesetzt und neu aggregiert', ($GLOBALS['AGGTYPE'][$en61] ?? -1) === 1 && $reagg61($en61) === 2, json_encode($GLOBALS['REAGG'] ?? null));
check('61i (19) MeterHub: danach verschwindet das Panel (UpdateFormField) und im Formular fehlt es', ($GLOBALS['FORMFIELDS']['PanelLogging']['visible'] ?? true) === false);
$f61b = json_decode(cf($h61), true);
check('61i (19) MeterHub: nach dem Einschalten zeigt das Formular das Panel nicht mehr', !in_array('PanelLogging', array_column($f61b['elements'], 'name'), true));
$loggedBefore61 = count($GLOBALS['ARCHIVED']);
check('61j (19) MeterHub: ein zweiter Klick ändert nichts („Es fehlte nichts“), nichts wird abgeschaltet', str_contains($h61->EnableArchiving(), 'fehlte nichts') && count($GLOBALS['ARCHIVED']) === $loggedBefore61);
check('61j (19): MeterHub und MeterHubVirtual schalten das Logging nie ab', strpos($srcMH61 . $srcV61, 'AC_SetLoggingStatus($ac, $vid, false)') === false && !preg_match('/AC_SetLoggingStatus\([^)]*false\)/', $srcMH61 . $srcV61));
check('61k (19): AC_SetLoggingStatus steht nur noch in EnableArchiving()', preg_match_all('/AC_SetLoggingStatus\(/', $srcMH61) === 1 && preg_match_all('/AC_SetLoggingStatus\(/', $srcV61) === 1
    && preg_match('/function EnableArchiving\(\).*?AC_SetLoggingStatus\(/s', $srcMH61) === 1 && preg_match('/function EnableArchiving\(\).*?AC_SetLoggingStatus\(/s', $srcV61) === 1);

// 19 MeterHubVirtual
meter(5500, 'Archiv-Test-Zähler', 100.0, 10.0);
$vIid61 = IPS_CreateInstance('{ADF18291-2E60-4354-92F5-B96863C127C8}');
obj($vIid61, 1, 'Archiv-Test-Virtual', 10);
IPS_SetProperty($vIid61, 'Nodes', json_encode([['Name' => 'Z', 'Factor' => 100, 'PowerID' => 5503, 'EnergyImportID' => 5504, 'EnergyExportID' => 0]]));
$vo61 = t35_apply($vIid61);
$vp61 = (int)IPS_GetObjectIDByIdent('power', $vIid61);
$ve61 = (int)IPS_GetObjectIDByIdent('energy_import', $vIid61);
check('61l (19) MeterHubVirtual: nach dem Übernehmen ist keine Ausgabe von selbst im Archiv', $vp61 > 0 && $ve61 > 0 && !isset($GLOBALS['ARCHIVED'][$vp61]) && !isset($GLOBALS['ARCHIVED'][$ve61]));
check('61l (28) MeterHubVirtual: Ausgaben haben das Profil als Standarddarstellung, kein benutzerdefiniertes', ($GLOBALS['VAR'][$vp61]['VariablePresentation']['PROFILE'] ?? '') === 'NRG.Watt' && ($GLOBALS['VAR'][$vp61]['VariableCustomProfile'] ?? 'x') === '' && ($GLOBALS['VAR'][$ve61]['VariableProfile'] ?? '') === 'NRG.kWh');
$fv61 = json_decode(cf($vo61), true);
$plv61 = null; foreach ($fv61['elements'] as $e61) { if (($e61['name'] ?? '') === 'PanelLogging') { $plv61 = $e61; } }
check('61m (19) MeterHubVirtual: Panel „Archivierung fehlt“ mit Knopf MHUBV_EnableArchiving', $plv61 !== null && strpos(json_encode($plv61), 'MHUBV_EnableArchiving($id)') !== false);
$msgv61 = $vo61->EnableArchiving();
check('61n (19) MeterHubVirtual: Klick schaltet ein und setzt Aggregationstyp „Zähler“ für Bezug, „Standard“ für Leistung',
    isset($GLOBALS['ARCHIVED'][$vp61], $GLOBALS['ARCHIVED'][$ve61]) && ($GLOBALS['AGGTYPE'][$ve61] ?? -1) === 1 && ($GLOBALS['AGGTYPE'][$vp61] ?? -1) === 0, $msgv61);
// Bestand mit älterem eigenen Profil
$GLOBALS['VAR'][$vp61]['VariableCustomProfile'] = 'NRG.Watt';
unset($GLOBALS['ATTR'][$vIid61]['OwnCustomProfileCleared']);   // Instanz aus einer älteren Version
t35_apply($vIid61);
check('61o (28) MeterHubVirtual: altes eigenes benutzerdefiniertes Profil wird einmal geleert', ($GLOBALS['VAR'][$vp61]['VariableCustomProfile'] ?? 'x') === '' && ($GLOBALS['ATTR'][$vIid61]['OwnCustomProfileCleared'] ?? false) === true);
$GLOBALS['VAR'][$vp61]['VariableCustomProfile'] = 'NRG.Watt';
t35_apply($vIid61);
check('61o (28) MeterHubVirtual: ein später selbst eingetragenes NRG.*-Profil bleibt (nur einmal geleert)', ($GLOBALS['VAR'][$vp61]['VariableCustomProfile'] ?? '') === 'NRG.Watt');
// Inexogy-Nachtrag: ohne Archivierung gibt es nichts zu beschreiben — klare Meldung statt blindem Schreiben
$GLOBALS['PRELOGGED'] = false;
obj(8510, 1, 'Archiv-Test-Inexogy', 10);
$hi61 = new MeterHub(8510); $hi61->Create();
$GLOBALS['PROP'][8510]['Meter'] = 'inexogy';
$GLOBALS['PROP'][8510]['InexogyMeterID'] = 'abc';
$rvs61->invoke($hi61);
$bf61 = (new ReflectionMethod('MeterHub', 'DoBackfillInexogyArchive'))->invoke($hi61, time() - 86400, time());
check('61p (19): Inexogy-Nachtrag ohne Archivierung meldet das klar und schreibt nichts', str_contains($bf61, 'noch nicht archiviert') && str_contains($bf61, 'Archivierung für diese Variablen einschalten'), $bf61);
$GLOBALS['PRELOGGED'] = true;

echo "\n62) Zweisprachigkeit (SUITE.md Punkt 9, Checkliste 25): englische Oberfläche — keine deutschen Reste in den erzeugten Formularen\n";
putenv('I18N_LANG=en');
$enForms = [];
foreach (['siemens_pac2200', 'inexogy', 'goe_controller', 'bluelog_scada_logger', 'bluelog_rpc', 'janitza_umg800', 'eastron_sdm120'] as $mt62) {
    $id62 = 8600 + count($enForms);
    obj($id62, 1, "EN-Form $mt62", 0);
    $h = new MeterHub($id62); $h->Create();
    $GLOBALS['PROP'][$id62]['Meter'] = $mt62;
    $enForms["MeterHub/$mt62"] = json_decode(cf($h), true);
}
obj(8620, 1, 'EN-Form Virtual', 0);
$vEn = new MeterHubVirtual(8620); $vEn->Create();
$enForms['MeterHubVirtual'] = json_decode(cf($vEn), true);
// Namen aus den Prüfstand-Anlagen (Instanz- und Standortnamen wie „Keller“, „Werkstatt“) sind Nutzerdaten, kein Modultext
$fixtureNames62 = [];
foreach ($GLOBALS['OBJ'] as $o62) { $fixtureNames62[(string)($o62['ObjectName'] ?? '')] = true; }
foreach ($GLOBALS['PROP'] as $p62) { if (isset($p62['Location'])) { $fixtureNames62[(string)$p62['Location']] = true; } }
foreach ($enForms as $label62 => $form62) {
    // Nutzerdaten aus den Prüfstand-Anlagen (Instanz-/Standortnamen wie „Keller“, „Hausanschluss (#100)“) sind kein Modultext
    $left = array_values(array_filter(i18n_german_leftovers($form62), fn($t) => !isset($fixtureNames62[$t]) && !in_array($t, ['Keller', 'Backofen', 'Werkstatt'], true) && strpos($t, '(#') === false && strpos($t, "echo 'http") !== 0 && strpos($t, '…Wirkleistung') === false   // die KNX-Namensmuster sind bewusst deutsch: sie passen auf deutsche Instanznamen
        
        && ($t === ($t2 = str_replace('"Tresor"', '', $t)) || array_filter(i18n_german_leftovers(['caption' => $t2])))));
    check("62a $label62: englisches Formular enthält keinen deutschen Text", $form62 !== null && !$left, json_encode(array_slice($left, 0, 3), JSON_UNESCAPED_UNICODE));
}
// dieselben Formulare in der deutschen Oberfläche: nichts Englisches in den Beschriftungen, das übersetzt werden müsste
putenv('I18N_LANG=de');
$deForm = json_decode(cf($vEn), true);
$flat = json_encode($deForm, JSON_UNESCAPED_UNICODE);
check('62b: deutsche Oberfläche zeigt deutsche Panel-Namen (Zähler, Prüfung & Vorschau, Formular: Aufbau)', strpos($flat, '"🔌  Zähler"') !== false && strpos($flat, 'Prüfung & Vorschau') !== false && strpos($flat, 'Formular: Aufbau') !== false);
// Laufzeit-Meldungen: englisch mit englischer, deutsch mit deutscher Oberfläche
putenv('I18N_LANG=en');
check('62c: Laufzeit-Text auf Englisch (Quelltext)', str_starts_with($hub->EnableArchiving(), '❌ No archive') || str_contains($hub->EnableArchiving(), 'archiv'), $hub->EnableArchiving());
putenv('I18N_LANG=de');
check('62c: derselbe Laufzeit-Text auf Deutsch', i18n_tr('❌ No archive instance found.') === '❌ Keine Archiv-Instanz gefunden.');

echo "\n63) Stolperstein 24: wenige Translate()-Aufrufe je Formular und je Übernehmen (kein Aufruf pro Messwert/Abfrage)\n";
$GLOBALS['TR_COUNT'] = 0;
trait_exists('I18nStub');
$cntBefore = function () { return $GLOBALS['TR_COUNT']; };
// Zähler über den Übersetzer der Fassaden einhängen
MHUB_Text::set(function (string $t): string { $GLOBALS['TR_COUNT']++; return i18n_tr($t); });
obj(8630, 1, 'Zähl-Hub', 0);
$hc = new MeterHub(8630); $hc->Create();
MHUB_Text::set(function (string $t): string { $GLOBALS['TR_COUNT']++; return i18n_tr($t); });   // der Konstruktor hat ihn überschrieben
$GLOBALS['PROP'][8630]['Meter'] = 'siemens_pac2200';
$GLOBALS['TR_COUNT'] = 0;
$t0 = microtime(true);
$rvs61->invoke($hc);
$nReg = $GLOBALS['TR_COUNT'];
check("63a: Variablen anlegen (Übernehmen) braucht höchstens ~2 Übersetzungen je Variable", $nReg <= 2 * count(IPS_GetChildrenIDs(8630)) + 20, "$nReg Aufrufe für " . count(IPS_GetChildrenIDs(8630)) . ' Variablen');
$GLOBALS['TR_COUNT'] = 0;
cf($hc);
$nForm = $GLOBALS['TR_COUNT'];
check("63b: Formularaufbau MeterHub braucht nur wenige Übersetzungen (Formulartexte übersetzt die Konsole selbst)", $nForm < 80, "$nForm Aufrufe");
// Abfragezyklus: SetVarFloat/SetVarEnergyWh dürfen nie übersetzen
$GLOBALS['TR_COUNT'] = 0;
for ($i = 0; $i < 200; $i++) { $hc->SetVarFloat('power_total', 100.0 + $i); $hc->SetVarEnergyWh('energy_import', 1000.0 + $i); }
check('63c: 200 Messwert-Schreibvorgänge lösen keine einzige Übersetzung aus', $GLOBALS['TR_COUNT'] === 0, (string)$GLOBALS['TR_COUNT']);
MHUB_Text::set(function (string $t): string { return i18n_tr($t); });

echo "\n64) Tasmota (HTTP, experimentell, 0.36.0): Formular und Variablen einer Tasmota-Instanz\n";
function t64_find(array $els, string $name) {
    foreach ($els as $e) {
        if (($e['name'] ?? null) === $name) { return $e; }
        foreach (['items', 'elements'] as $k) { if (isset($e[$k]) && is_array($e[$k])) { $r = t64_find($e[$k], $name); if ($r) { return $r; } } }
    }
    return null;
}
obj(8640, 1, 'Tasmota 64', 0);
$ht = new MeterHub(8640); $ht->Create();
$GLOBALS['PROP'][8640]['Meter'] = 'tasmota';
$GLOBALS['PROP'][8640]['Host'] = '192.168.1.50';
$f64 = json_decode(cf($ht), true);
$els = $f64['elements'];
check('64a: Tasmota-Instanz: Host und HTTP-Port sichtbar, Unit ID, Modbus-Port und Verbindungsart ausgeblendet',
    (t64_find($els, 'Host')['visible'] ?? true) !== false && (t64_find($els, 'HttpPort')['visible'] ?? true) !== false
    && t64_find($els, 'UnitId')['visible'] === false && t64_find($els, 'Port')['visible'] === false && t64_find($els, 'ConnectionMode')['visible'] === false);
check('64b: Sensor-, Feld- und Einheitsfelder sowie der Hinweis sind im Formular',
    t64_find($els, 'TasmotaSensor') !== null && t64_find($els, 'TasmotaFieldPower') !== null && t64_find($els, 'TasmotaEnergyUnit') !== null && t64_find($els, 'TasmotaHint') !== null);
check('64c: Host-Prüfregex ist bei HTTP-Zählern leer (kein IP-Zwang, Hostnamen erlaubt)', (t64_find($els, 'Host')['validate'] ?? 'x') === '');
check('64d: das Formular enthält das Passwortfeld (PasswordTextBox) samt Speichern- und Löschknopf, bei Tasmota sichtbar', (t64_find($els, 'TasmotaPasswordInput')['type'] ?? '') === 'PasswordTextBox' && (t64_find($els, 'TasmotaPasswordInput')['visible'] ?? false) === true && t64_find($els, 'TasmotaPasswordSave') !== null && t64_find($els, 'TasmotaPasswordClear') !== null);
$GLOBALS['FORMFIELDS'] = [];
$ht->OnChangeMeter('siemens_pac2200');
check('64e: Wechsel von Tasmota auf Modbus-Zähler blendet die HTTP-Felder aus und Unit ID ein',
    ($GLOBALS['FORMFIELDS']['HttpPort']['visible'] ?? null) === false && ($GLOBALS['FORMFIELDS']['TasmotaSensor']['visible'] ?? null) === false && ($GLOBALS['FORMFIELDS']['UnitId']['visible'] ?? null) === true);
$GLOBALS['FORMFIELDS'] = [];
$ht->OnChangeMeter('tasmota');
check('64f: Wechsel auf Tasmota blendet die HTTP-Felder ein und Unit ID aus',
    ($GLOBALS['FORMFIELDS']['HttpPort']['visible'] ?? null) === true && ($GLOBALS['FORMFIELDS']['TasmotaSensor']['visible'] ?? null) === true && ($GLOBALS['FORMFIELDS']['UnitId']['visible'] ?? null) === false);
// 0.38.2: Web-Passwort der Tasmota-Geräte (Dirks Steckdosen) — nur als Attribut, nie sichtbar, nie in einer Einstellung
$GLOBALS['FORMFIELDS'] = [];
$resSet = $ht->SetTasmotaPassword('gehe!m-pw');
check('64h: Speichern legt das Passwort als Attribut ab', ($GLOBALS['ATTR'][8640]['TasmotaWebPassword'] ?? '') === 'gehe!m-pw');
check('64h: die Rückmeldung nennt das Passwort nicht', !str_contains($resSet, 'gehe!m-pw') && str_starts_with($resSet, '✅'), $resSet);
check('64h: das Eingabefeld wird geleert, die Statuszeile nennt nur die Länge (9 Zeichen)', ($GLOBALS['FORMFIELDS']['TasmotaPasswordInput']['value'] ?? 'x') === '' && str_contains($GLOBALS['FORMFIELDS']['TasmotaPasswordStatus']['caption'] ?? '', '9') && !str_contains($GLOBALS['FORMFIELDS']['TasmotaPasswordStatus']['caption'] ?? '', 'gehe'), json_encode($GLOBALS['FORMFIELDS']['TasmotaPasswordStatus'] ?? null));
check('64h: das Passwort steht in keiner Einstellung und nicht im Formular-JSON', !str_contains(json_encode($GLOBALS['PROP'][8640]), 'gehe!m-pw') && !str_contains(cf($ht), 'gehe!m-pw'));
$gt64 = new ReflectionMethod('MeterHub', 'GetTransport'); $gt64->setAccessible(true);
$cl64 = $gt64->invoke($ht); $pp64 = new ReflectionProperty($cl64, 'password'); $pp64->setAccessible(true);
check('64h: der Tasmota-Client bekommt das gespeicherte Passwort', $pp64->getValue($cl64) === 'gehe!m-pw');
$resEmpty = $ht->SetTasmotaPassword('');
check('64h: leeres Feld ändert nichts', ($GLOBALS['ATTR'][8640]['TasmotaWebPassword'] ?? '') === 'gehe!m-pw' && str_starts_with($resEmpty, 'ℹ️'), $resEmpty);
$ht->ClearTasmotaPassword();
check('64h: Löschen leert das Attribut', ($GLOBALS['ATTR'][8640]['TasmotaWebPassword'] ?? 'x') === '' && str_contains($GLOBALS['FORMFIELDS']['TasmotaPasswordStatus']['caption'] ?? '', 'Kein'));
$GLOBALS['FORMFIELDS'] = [];
$ht->OnChangeMeter('siemens_pac2200');
check('64h: bei einem Modbus-Zähler sind die Passwort-Elemente ausgeblendet', ($GLOBALS['FORMFIELDS']['TasmotaPasswordInput']['visible'] ?? null) === false && ($GLOBALS['FORMFIELDS']['TasmotaPasswordSave']['visible'] ?? null) === false);
$ht->OnChangeMeter('tasmota');
$rvs64 = new ReflectionMethod('MeterHub', 'RegisterVariables'); $rvs64->setAccessible(true);
$rvs64->invoke($ht);
$idents64 = array_map(fn($c) => IPS_GetObject($c)['ObjectIdent'], IPS_GetChildrenIDs(8640));
check('64g: Variablen einer Tasmota-Instanz: Leistung, Bezug, Einspeisung, Verbindung', !array_diff(['power_total', 'energy_import', 'energy_export', 'connected'], $idents64), implode(',', $idents64));

echo "\n65) Shelly (MQTT, experimentell, 0.37.0): Formular einer MQTT-Instanz\n";
obj(8650, 1, 'Shelly 65', 0);
$hs = new MeterHub(8650); $hs->Create();
$GLOBALS['PROP'][8650]['Meter'] = 'shelly_mqtt';
$f65 = json_decode(cf($hs), true);
$els65 = $f65['elements'];
check('65a: MQTT-Instanz: Brücke, MQTT-Präfix, Kanal und Statuszeile sichtbar; Host, Port, Unit ID, HTTP-Port, Verbindungsweg ausgeblendet',
    (t64_find($els65, 'MqttBridgeID')['visible'] ?? false) === true && (t64_find($els65, 'MqttTopic')['visible'] ?? false) === true && (t64_find($els65, 'MqttChannel')['visible'] ?? false) === true && (t64_find($els65, 'MqttStatusLine')['visible'] ?? false) === true
    && t64_find($els65, 'Host')['visible'] === false && t64_find($els65, 'Port')['visible'] === false && t64_find($els65, 'UnitId')['visible'] === false && t64_find($els65, 'HttpPort')['visible'] === false && t64_find($els65, 'ConnectionMode')['visible'] === false);
check('65b: Statuszeile ohne Brücke ist ⛔ und nennt die Lösung', str_starts_with(t64_find($els65, 'MqttStatusLine')['caption'], '⛔') && str_contains(t64_find($els65, 'MqttStatusLine')['caption'], 'Brücke'));
check('65c: Brücken-Auswahl filtert auf das MQTT-Brückenmodul', (t64_find($els65, 'MqttBridgeID')['moduleID'] ?? '') === '{EF16A82F-4B66-4722-91C7-CB9518E2F807}');
check('65d: bei Tasmota und Modbus-Zählern sind die MQTT-Felder ausgeblendet', (function () use ($ht) { $f = json_decode(cf($ht), true)['elements']; return t64_find($f, 'MqttTopic')['visible'] === false && t64_find($f, 'MqttBridgeID')['visible'] === false; })());
$GLOBALS['FORMFIELDS'] = [];
$hs->OnChangeMeter('siemens_pac2200');
check('65e: Wechsel auf einen Modbus-Zähler blendet die MQTT-Felder aus und Host/Unit ID ein', ($GLOBALS['FORMFIELDS']['MqttTopic']['visible'] ?? null) === false && ($GLOBALS['FORMFIELDS']['Host']['visible'] ?? null) === true && ($GLOBALS['FORMFIELDS']['UnitId']['visible'] ?? null) === true);
$GLOBALS['FORMFIELDS'] = [];
$hs->OnChangeMeter('shelly_mqtt');
check('65f: Wechsel auf Shelly (MQTT) blendet die MQTT-Felder ein, Host/Port/Unit ID/Verbindungsweg aus', ($GLOBALS['FORMFIELDS']['MqttTopic']['visible'] ?? null) === true && ($GLOBALS['FORMFIELDS']['Host']['visible'] ?? null) === false && ($GLOBALS['FORMFIELDS']['Port']['visible'] ?? null) === false && ($GLOBALS['FORMFIELDS']['UnitId']['visible'] ?? null) === false && ($GLOBALS['FORMFIELDS']['ConnectionMode']['visible'] ?? null) === false);
$GLOBALS['FORMFIELDS'] = [];
$hs->OnChangeMqtt(0, 'shellypro3em-x', 0);
check('65g: Änderung der Auswahl aktualisiert die Statuszeile im offenen Formular', str_starts_with($GLOBALS['FORMFIELDS']['MqttStatusLine']['caption'] ?? '', '⛔'));

echo "  65h) Shelly mit einem Kanal und einer Phase (Steckdose, 1PM, EM50): keine Phasen-Optionen (0.38.1, Dirks Fund 15.11.2026)\n";
foreach (['GroupPowerPhase', 'GroupVoltagePhase', 'GroupCurrentPhase', 'GroupElectrical'] as $g65) { $GLOBALS['PROP'][8650][$g65] = true; }
$planned65 = function () use ($hs) { $r = (new ReflectionMethod('MeterHub', 'PlannedVariables'))->invoke($hs); return array_keys($r['valid']); };
$formEls65 = function () use ($hs) { return json_decode(cf($hs), true)['elements']; };
check('65h: ohne bekannte Komponente (noch keine Nachricht) bleibt alles wie bisher: Messmodus und Phasen-Gruppen da', (t64_find($formEls65(), 'MeasureMode')['visible'] ?? null) === true && t64_find($formEls65(), 'GroupPowerPhase') !== null && in_array('p_l1', $planned65(), true));
$hs->NoteShellyKind('em');
check('65h: Pro 3EM (em): unverändert dreiphasig', (t64_find($formEls65(), 'MeasureMode')['visible'] ?? null) === true && in_array('u_l2_n', $planned65(), true));
$hs->NoteShellyKind('switch');
check('65h: Steckdose (switch:0): Messmodus-Auswahl ausgeblendet, Hinweis „nur eine Phase“ sichtbar', (t64_find($formEls65(), 'MeasureMode')['visible'] ?? null) === false && (t64_find($formEls65(), 'MeasureModeSingle')['visible'] ?? null) === true);
check('65h: Steckdose: die drei Phasen-Gruppen fehlen im Bereich „Datenpunkte“, die Mittelwerte bleiben', t64_find($formEls65(), 'GroupPowerPhase') === null && t64_find($formEls65(), 'GroupVoltagePhase') === null && t64_find($formEls65(), 'GroupCurrentPhase') === null && t64_find($formEls65(), 'GroupElectrical') !== null);
$pl65 = $planned65();
check('65h: Steckdose: keine Variablen für L1–L3 geplant (werden beim Übernehmen entfernt), Mittelwerte und Kernwerte bleiben', !array_intersect(['p_l1', 'p_l2', 'p_l3', 'u_l1_n', 'i_l1'], $pl65) && in_array('voltage_avg', $pl65, true) && in_array('power_total', $pl65, true), json_encode($pl65));
check('65h: Treiber sieht die Gruppen als ausgeschaltet (GroupActive)', $hs->GroupActive('GroupPowerPhase') === false && $hs->GroupActive('GroupElectrical') === true);
foreach (['pm1', 'em1'] as $k65) { $hs->NoteShellyKind($k65); check("65h: auch $k65 gilt als einphasig", (t64_find($formEls65(), 'MeasureMode')['visible'] ?? null) === false); }
$GLOBALS['FORMFIELDS'] = [];
$hs->OnChangeMeter('shelly_mqtt');
check('65h: Wechsel des Zählertyps im offenen Formular blendet die Messmodus-Auswahl bei einer Steckdose aus', ($GLOBALS['FORMFIELDS']['MeasureMode']['visible'] ?? null) === false && ($GLOBALS['FORMFIELDS']['MeasureModeSingle']['visible'] ?? null) === true);
$hs->NoteShellyKind('em');
$GLOBALS['PROP'][8650]['Meter'] = 'siemens_pac2200';
$hs->NoteShellyKind('switch');
check('65h: bei einem anderen Zählertyp (Modbus) wirkt eine alte Shelly-Art nicht', $hs->GroupActive('GroupPowerPhase') === true && (t64_find($formEls65(), 'MeasureMode')['visible'] ?? null) === true);
$GLOBALS['PROP'][8650]['Meter'] = 'shelly_mqtt';
$hs->NoteShellyKind('em');

echo "\n66) Löschen der Instanz räumt ihren WebHook auf (Dirks Fund 14.11.2026)\n";
$hookCtl = IPS_CreateInstance('{015A6EB8-D6E5-4B93-B496-0D3F77AE9FE1}');
$hookA = IPS_CreateInstance('{ADF18291-2E60-4354-92F5-B96863C127C8}');
$hookB = IPS_CreateInstance('{ADF18291-2E60-4354-92F5-B96863C127C8}');
IPS_SetProperty($hookCtl, 'Hooks', json_encode([
    ['Hook' => '/hook/mhubvtile' . $hookA, 'TargetID' => $hookA],
    ['Hook' => '/hook/mhubvtile' . $hookB, 'TargetID' => $hookB],
    ['Hook' => '/hook/fremd', 'TargetID' => 99999],
]));
$mA = new MeterHubVirtual($hookA);
$mA->Destroy();
$left66 = array_column(json_decode(IPS_GetProperty($hookCtl, 'Hooks'), true), 'Hook');
check('66a: Destroy() bei weiterhin existierender Instanz (Modul wird nur entladen) lässt den Hook stehen', count($left66) === 3, json_encode($left66));
unset($GLOBALS['INSTMOD'][$hookA]);
$mA->Destroy();
$left66 = array_column(json_decode(IPS_GetProperty($hookCtl, 'Hooks'), true), 'Hook');
check('66b: nach dem Löschen ist nur der eigene Hook weg', $left66 === ['/hook/mhubvtile' . $hookB, '/hook/fremd'], json_encode($left66));
unset($GLOBALS['INSTMOD'][$hookB]);
$mB = new MeterHubVirtual($hookB);
IPS_SetProperty($hookCtl, 'Hooks', json_encode([['Hook' => '/hook/mhubvtile' . $hookB, 'TargetID' => 12345]]));
$mB->Destroy();
check('66c: ein Hook gleichen Namens, der auf eine andere Instanz zeigt, bleibt unangetastet', count(json_decode(IPS_GetProperty($hookCtl, 'Hooks'), true)) === 1);
unset($GLOBALS['INSTMOD'][$hookCtl]);
$mB->Destroy();
check('66d: ohne WebHook-Control passiert nichts (kein Fehler)', true);

echo "\n67) Assistent (0.38.0): Einstieg aus einem Zähler, Abziehen mit −100 %, Panel im Formular\n";
$GLOBALS['LEGACY_LIST'] = false;
$GLOBALS['PROFILES']['NRG.Watt'] = ['Digits' => 0, 'Suffix' => ' W'];
$GLOBALS['PROFILES']['NRG.kWh'] = ['Digits' => 1, 'Suffix' => ' kWh'];
meter(6100, 'Hauptzähler Inexogy', 4000.0, 90000.0, 5000.0);
$GLOBALS['PROP'][6100]['Meter'] = 'inexogy';
// Unterzähler eines FREMDEN Moduls (z. B. Homematic): Instanz mit Leistung (W) und Zählerstand (kWh), keine NRG-Stack-Idents
obj(6200, 1, 'Homematic Unterzähler', 10);
$GLOBALS['INSTMOD'][6200] = '{FREMD-HOMEMATIC}';
vari(6201, 'Leistung', 6200, '', 'MHB.W', 800.0);
vari(6202, 'Energiezähler', 6200, '', 'MHB.kWh', 3000.0);
$hubA = new MeterHub(6100); $hubA->Create();

echo "  67a) Einstieg aus einem Inexogy-Zähler: Rolle 'parent' mit einem fremden Gerät als Abzug\n";
$GLOBALS['FORMFIELDS'] = [];
$iidA = $hubA->StartVirtualAssistant(json_encode([['InstanceID' => 6200]]), 'parent');
check('67a: neue Instanz angelegt', $iidA > 0, (string)$iidA);
$va = $GLOBALS['MODOBJ'][$iidA] ?? null;
check('67a: Instanz startet im Objektbaum-Modus (keine Zeilentabelle)', $va !== null && t35_call($va, 'IsTreeMode') === true && (json_decode((string)IPS_GetProperty($iidA, 'Nodes'), true) ?: []) === []);
$va->Recalc();
check('67a: zwei Mitglieder: Hauptzähler 100 %, Unterzähler −100 %', array_column(t35_call($va, 'Nodes'), 'factor') === [100.0, -100.0] || array_column(t35_call($va, 'Nodes'), 'factor') === [100, -100], json_encode(array_column(t35_call($va, 'Nodes'), 'factor')));
check('67a: Leistung = 4000 − 800', abs((float)t35_out($iidA, 'power') - 3200.0) < 0.01, (string)t35_out($iidA, 'power'));
check('67a: Meldung nennt die neue Instanz', str_contains($GLOBALS['FORMFIELDS']['VirtualResult']['caption'] ?? '', '#' . $iidA));

echo "  67b) Assistenten-Panel: aufgeklappt bei höchstens einem Mitglied, sonst eingeklappt\n";
$assistOf = function ($mod) { return t35_find(json_decode(cf($mod), true)['elements'], 'AssistPanel'); };
check('67b: bei zwei Mitgliedern eingeklappt', ($assistOf($va)['expanded'] ?? null) === false, json_encode($assistOf($va)['expanded'] ?? null));
$iidB = IPS_CreateInstance(T35_GV); IPS_SetParent($iidB, 10); IPS_SetName($iidB, 'Leere Gruppe');
$vb = t35_apply($iidB);
check('67b: frische, leere Instanz: Panel aufgeklappt', ($assistOf($vb)['expanded'] ?? null) === true);

echo "  67c) AddDeviceAs: Abzug, Aufteilung und ungültige Anteile\n";
$resSub = $vb->AddDeviceAs(6100, 100);
$resMinus = $vb->AddDeviceAs(6200, -100);
check('67c: Meldung nennt den Anteil −100', str_contains($resMinus, '-100') || str_contains($resMinus, '−100'), $resMinus);
check('67c: genau zwei Mitglieder mit 100 und −100', array_column(t35_call($vb, 'Nodes'), 'factor') == [100, -100], json_encode(array_column(t35_call($vb, 'Nodes'), 'factor')));
check('67c: Anteil 0 abgelehnt, nichts verknüpft', str_starts_with($vb->AddDeviceAs(6100, 0), '❌') && count(t35_call($vb, 'Nodes')) === 2);
check('67c: Anteil über 1000 abgelehnt', str_starts_with($vb->AddDeviceAs(6100, 5000), '❌'));
$iidC = IPS_CreateInstance(T35_GV); IPS_SetParent($iidC, 10); IPS_SetName($iidC, 'Aufteilung'); $vc = t35_apply($iidC);
$vc->AssistantAdd(6200, 'share', 60);
check('67c: Modus „share“ verknüpft mit dem eingetragenen Anteil (60 %)', array_column(t35_call($vc, 'Nodes'), 'factor') == [60], json_encode(array_column(t35_call($vc, 'Nodes'), 'factor')));
$iidD = IPS_CreateInstance(T35_GV); IPS_SetParent($iidD, 10); IPS_SetName($iidD, 'Gruppe'); $vd = t35_apply($iidD);
$vd->AssistantAdd(6200, 'sum', 60);
check('67c: Modus „sum“ ignoriert das Anteilsfeld und nimmt 100 %', array_column(t35_call($vd, 'Nodes'), 'factor') == [100], json_encode(array_column(t35_call($vd, 'Nodes'), 'factor')));

echo "  67d) Moduswechsel im offenen Formular blendet die passenden Elemente ein und aus\n";
$GLOBALS['FORMFIELDS'] = [];
$vb->OnChangeAssistant('remainder');
check('67d: „remainder“ zeigt den Abzug-Knopf, nicht das Anteilsfeld', ($GLOBALS['FORMFIELDS']['AssistSub']['visible'] ?? null) === true && ($GLOBALS['FORMFIELDS']['AssistShare']['visible'] ?? null) === false);
$vb->OnChangeAssistant('share');
check('67d: „share“ zeigt das Anteilsfeld, nicht den Abzug-Knopf', ($GLOBALS['FORMFIELDS']['AssistShare']['visible'] ?? null) === true && ($GLOBALS['FORMFIELDS']['AssistSub']['visible'] ?? null) === false);
$vb->OnChangeAssistant('sum');
check('67d: „sum“ blendet beides aus', ($GLOBALS['FORMFIELDS']['AssistShare']['visible'] ?? null) === false && ($GLOBALS['FORMFIELDS']['AssistSub']['visible'] ?? null) === false);
check('67d: der Erklärtext wird je Modus ausgetauscht', str_contains($GLOBALS['FORMFIELDS']['AssistText']['caption'] ?? '', 'Gruppe'), $GLOBALS['FORMFIELDS']['AssistText']['caption'] ?? '');

echo "  67e) Hauptmodul-Formular: Knopf ruft den Assistenten, auch bei einem Cloud-Zähler (Inexogy)\n";
meter(6300, 'Zweiter Inexogy-Zähler', 1000.0, 20000.0, 0.0);
$GLOBALS['PROP'][6300]['Meter'] = 'inexogy';
$hubE = new MeterHub(6300); $hubE->Create();
$jsonE = cf($hubE);
check('67e: Knopf zum Assistenten im Formular eines Inexogy-Zählers', str_contains($jsonE, 'MHUB_StartVirtualAssistant'), substr($jsonE, 0, 80));
check('67e: Partner-Liste lässt beliebige Objekte zu (SelectObject statt nur MeterHub-Instanzen)', str_contains($jsonE, '"type":"SelectObject"'));
$jsonA = cf($hubA);
check('67e: ein Zähler, der schon in einem virtuellen Zähler (Objektbaum-Modus) steckt, zeigt stattdessen den Hinweis', !str_contains($jsonA, 'MHUB_StartVirtualAssistant') && str_contains($jsonA, '#' . $iidA), 'Hinweis fehlt');

echo "  67g) Gerät des alten Discovergy-Moduls als Mitglied: Bezug und Einspeisung werden über ihre Idents getrennt\n";
obj(6400, 1, 'Discovergy Altmodul', 10);
$GLOBALS['INSTMOD'][6400] = '{C0F160B2-0B9D-2AAE-0527-C0FA4BDEE743}';
vari(6401, 'Energy Bought', 6400, 'energy', 'MHB.kWh', 12000.0);
vari(6402, 'Energy Sold', 6400, 'energyout', 'MHB.kWh', 4000.0);
vari(6403, 'Current Power', 6400, 'power', 'MHB.W', 700.0);
$m67 = (new ReflectionMethod('MeterHubVirtual', 'MetersOfDevice'))->invoke($vc, 6400);
check('67g: Bezug = „energy“, Einspeisung = „energyout“, Leistung = „power“', $m67['imp'] === 6401 && $m67['exp'] === 6402 && $m67['power'] === 6403, json_encode($m67));

echo "  67f) Zähler, der schon in einem virtuellen Zähler steckt, startet keinen zweiten\n";
$GLOBALS['FORMFIELDS'] = [];
check('67f: Ablehnung', $hubA->StartVirtualAssistant('[]', 'parent') === 0);

echo "\n68) Fall hbraun (16.11.2026): Netzzähler minus Unterzähler bei PV, kW-Profil am Zählerstand, Zeitraum-Variable\n";
$GLOBALS['LEGACY_LIST'] = false;
$GLOBALS['PROFILES']['T68.kW'] = ['Digits' => 2, 'Suffix' => ' kW'];
meter(7000, 'Hauptstromzähler', 0.0, 439.1, 75.1);
$GLOBALS['PROP'][7000]['Meter'] = 'inexogy';
obj(7100, 1, 'Stromzähler Michaela', 10);
$GLOBALS['INSTMOD'][7100] = '{FREMD-HOMEMATIC}';
vari(7101, 'Strom Ela', 7100, '', 'MHB.W', 224.0);
vari(7102, 'Stromzähler Michaela', 7100, '', 'T68.kW', 1022.9);
vari(7103, 'Verbrauch Zeitraum', 7100, '', 'MHB.kWh', 1022.0);
$warn68 = function ($v) { return (new ReflectionMethod('MeterHubVirtual', 'Warnings'))->invoke($v, t35_call($v, 'Nodes')); };
$iid68 = IPS_CreateInstance(T35_GV); IPS_SetParent($iid68, 10); IPS_SetName($iid68, 'Haushalt ohne Ela'); $v68 = t35_apply($iid68);
$v68->AddDeviceAs(7000, 100);
$v68->AddDeviceAs(7100, -100);

echo "  68a) Zeitraum-Variable wird nicht als Bezug vorgeschlagen\n";
$m68 = (new ReflectionMethod('MeterHubVirtual', 'MetersOfDevice'))->invoke($v68, 7100);
check('68a: „Verbrauch Zeitraum“ ist nicht der Bezug (kein Zählerstand)', $m68['imp'] !== 7103, json_encode($m68));
check('68a: die Leistung bleibt „Strom Ela“', $m68['power'] === 7101, json_encode($m68));

echo "  68b) Hinweis bei kW-Profil mit zählerartigem Namen\n";
$w68 = implode("\n", $warn68($v68));
check('68b: Hinweis nennt „Stromzähler Michaela“ und das kW-Profil', str_contains($w68, 'kW-Profil') && str_contains($w68, 'Stromzähler Michaela'), $w68);

echo "  68c) Netzzähler minus Unterzähler bei PV/Batterie\n";
check('68c: ohne PV/Batterie im System keine Netzzähler-Warnung', !str_contains($w68, 'Netzanschluss'), $w68);
obj(7200, 1, 'FoxESS H3 Smart', 10);
$GLOBALS['INSTMOD'][7200] = '{BBE2C593-1A91-426D-A714-29A9C7E87589}';
$w68 = implode("\n", $warn68($v68));
check('68c: mit Wechselrichter im System: Hinweis, Name des Wechselrichters und des Unterzählers genannt', str_contains($w68, 'Netzanschluss') && str_contains($w68, 'FoxESS H3 Smart') && str_contains($w68, 'Stromzähler Michaela') && str_contains($w68, 'Gesamtverbrauch'), $w68);
$GLOBALS['PROP'][7000]['Meter'] = 'siemens_pac2200';
check('68c: ein Zähler, der nicht am Netzanschluss liegt (kein Cloud-Zähler, keine Netz-Funktion), löst nichts aus', !str_contains(implode("\n", $warn68($v68)), 'Netzanschluss'));
$GLOBALS['PROP'][7000]['FuncTotal'] = 'grid';
check('68c: ausdrücklich als „Netzanschluss“ eingestellt: Hinweis', str_contains(implode("\n", $warn68($v68)), 'Netzanschluss'));
$GLOBALS['PROP'][7000]['Meter'] = 'inexogy'; $GLOBALS['PROP'][7000]['FuncTotal'] = 'none';
unset($GLOBALS['INSTMOD'][7200]);
obj(7300, 1, 'PV Strang', 10); $GLOBALS['INSTMOD'][7300] = G_METER; $GLOBALS['PROP'][7300]['FuncTotal'] = 'pv';
check('68c: auch ein MeterHub mit Funktion „PV“ gilt als Beleg', str_contains(implode("\n", $warn68($v68)), 'PV Strang'));
unset($GLOBALS['INSTMOD'][7300]);

echo "  68d) Gruppe aus Summanden bekommt die Netzzähler-Warnung nicht\n";
$iid68b = IPS_CreateInstance(T35_GV); IPS_SetParent($iid68b, 10); IPS_SetName($iid68b, 'Summe'); $v68b = t35_apply($iid68b);
$GLOBALS['INSTMOD'][7200] = '{BBE2C593-1A91-426D-A714-29A9C7E87589}';
$v68b->AddDeviceAs(7000, 100);
check('68d: nur Summanden, nichts abgezogen → keine Warnung', !str_contains(implode("\n", $warn68($v68b)), 'Netzanschluss'));
unset($GLOBALS['INSTMOD'][7200]);

echo "\n69) Virtueller Zähler: Quelle mit Fehlerstatus wird gewarnt, Summe läuft weiter (0.42.7)\n";
$fs = new ReflectionMethod('MeterHubVirtual', 'Warnings');
$vIid = IPS_CreateInstance('{ADF18291-2E60-4354-92F5-B96863C127C8}');
obj(7600, 1, 'Zähler Keller', 10); $GLOBALS['INSTMOD'][7600] = '{BAB8E05C-9150-43B9-9F2B-E5215FA54F0A}';
obj(7601, 0, 'Werte', 7600);   // Kategorie zwischen Instanz und Variable wird übersprungen
vari(7602, 'Leistung', 7601, 'power_total', 'NRG.Watt', 500.0);
obj(7610, 1, 'Zähler Dach', 10); $GLOBALS['INSTMOD'][7610] = '{BAB8E05C-9150-43B9-9F2B-E5215FA54F0A}';
vari(7611, 'Leistung Dach', 7610, 'power_total', 'NRG.Watt', 100.0);
$rows69 = [
    ['name' => 'Keller', 'factor' => 100.0, 'power' => 7602, 'imp' => 0, 'exp' => 0, 'switch' => 0],
    ['name' => 'Dach',   'factor' => 100.0, 'power' => 7611, 'imp' => 0, 'exp' => 0, 'switch' => 0],
];
$warn69 = fn() => implode("\n", $fs->invoke(new MeterHubVirtual($vIid), $rows69));
$GLOBALS['INSTSTATUS'][7600] = 102; $GLOBALS['INSTSTATUS'][7610] = 102;
check('69a: beide Quellen aktiv: keine Fehler-Warnung', !str_contains($warn69(), 'Fehler'), $warn69());
$GLOBALS['INSTSTATUS'][7600] = 201;
$w = $warn69();
check('69b: Quelle mit Status 201: Warnung nennt Mitglied-Zeile, Quelle und Status', str_contains($w, 'Zeile 1') && str_contains($w, 'Zähler Keller') && str_contains($w, '201'), $w);
check('69c: nur das betroffene Mitglied', !str_contains($w, 'Zähler Dach'), $w);
$GLOBALS['INSTSTATUS'][7600] = 104;
check('69d: inaktiv (104) ist kein Fehler', !str_contains($warn69(), 'Fehler'), $warn69());
$GLOBALS['INSTSTATUS'][7600] = 102;
// Protokoll: einmal beim Ausfall, einmal bei der Wiederkehr — auch ohne geöffnetes Formular
$nf = new ReflectionMethod('MeterHubVirtual', 'NoteFailedSources');
$v69 = new MeterHubVirtual($vIid);
$log69 = function () use ($nf, $v69, $rows69) { $GLOBALS['LOGMSG'] = []; $nf->invoke($v69, $rows69); return implode("\n", $GLOBALS['LOGMSG']); };
check('69e: alles in Ordnung: keine Meldung', $log69() === '', $log69());
$GLOBALS['INSTSTATUS'][7600] = 201;
$l = $log69();
check('69f: Ausfall: eine Meldung mit Quelle und Status', substr_count($l, 'Zähler Keller') === 1 && str_contains($l, '201') && count($GLOBALS['LOGMSG']) === 1, $l);
check('69g: nächster Takt: keine zweite Meldung', $log69() === '', $log69());
$GLOBALS['INSTSTATUS'][7600] = 102;
$l = $log69();
check('69h: Wiederkehr: eine Meldung', str_contains($l, 'Zähler Keller') && str_contains($l, 'keinen Fehler') && count($GLOBALS['LOGMSG']) === 1, $l);
check('69i: danach wieder still', $log69() === '');

// Privat 20.12.2026 (Fund Archiv-Doktor): „Licht WC“ meldete einmal 4198522 statt 42,18 kWh. Der Schutz nahm den Sprung sofort an, hielt
// die Rückkehr 6 Stunden später für einen Zählertausch, und zwei verschachtelte virtuelle Zähler standen für immer 4,2 Mio. kWh zu hoch.
echo "\n70) Unplausibler Sprung nach oben und „neu aus den Mitgliedern setzen“ (0.42.13)\n";
$g70 = new ReflectionMethod('MeterHubVirtual', 'MemberGuardStep');
$s70 = fn(?array $st, float $raw, int $now, int $upd = 0, float $min = 100.0) => $g70->invoke(null, $st, $raw, $now, $upd, $min);
$base70 = ['a' => 42.18, 'o' => 0.0, 't' => 0];
[$v, $st, $e] = $s70($base70, 4198522.0, 1000, 900);
check('70a: Fehlwert wird zurückgehalten', $v === 42.18 && $e === 'jump' && $st === ['a' => 42.18, 'o' => 0.0, 't' => 0, 'j' => 1000, 'u' => 900], json_encode([$v, $st, $e]));
[$v2, $st2, $e2] = $s70($st, 4198522.0, 1000 + 21600, 900);
check('70b: 6 Stunden ohne neue Meldung des Zählers: weiter zurückgehalten', $v2 === 42.18 && $e2 === 'jumphold' && $st2 === $st, json_encode([$v2, $e2]));
[$v3, , $e3] = $s70($st, 4198522.0, 1000 + 21599, 5000);
check('70c: neue Meldung, aber eine Sekunde zu früh: zurückgehalten', $v3 === 42.18 && $e3 === 'jumphold');
[$v4, $st4, $e4] = $s70($st, 4198522.0, 1000 + 21600, 901);
check('70d: neue Meldung nach 6 Stunden, immer noch hoch: zählt, ohne Ausgleich', $v4 === 4198522.0 && $e4 === 'jumpaccept' && $st4 === ['a' => 4198522.0, 'o' => 0.0, 't' => 0]);
[$v5, $st5, $e5] = $s70($st, 42.18, 1000 + 2280, 3000);
check('70e: Zähler wieder beim alten Stand: Fehlwert verworfen und vergessen', $v5 === 42.18 && $e5 === 'discard' && $st5 === $base70, json_encode([$v5, $st5, $e5]));
[$v6, $st6, $e6] = $s70($st, 10.0, 1500, 3000);
check('70f: Zähler fällt danach sogar darunter: Sprung vergessen, Rückschrittschutz greift', $v6 === 42.18 && $e6 === 'hold' && !isset($st6['j']) && $st6['t'] === 1500);
[, $st7, $e7] = $s70(['a' => 42.18, 'o' => 0.0, 't' => 500], 4198522.0, 1000, 900);
check('70g: Sprung nach einer „niedriger“-Zeit: diese wird gelöscht', $e7 === 'jump' && $st7['t'] === 0);
check('70h: genau 100 kWh gelten sofort', $s70(['a' => 50.0, 'o' => 0.0, 't' => 0], 150.0, 1)[2] === '');
check('70i: mehr als 100 kWh und mehr als 1 %: zurückgehalten', $s70(['a' => 50.0, 'o' => 0.0, 't' => 0], 150.5, 1)[2] === 'jump');
check('70j: großer Zähler, mehr als 100 kWh, aber genau 1 %: gilt sofort', $s70(['a' => 100000.0, 'o' => 0.0, 't' => 0], 101000.0, 1)[2] === '');
check('70k: großer Zähler, mehr als 1 %: zurückgehalten', $s70(['a' => 100000.0, 'o' => 0.0, 't' => 0], 101001.0, 1)[2] === 'jump');
check('70l: negativer Stand zählt mit seinem Betrag', $s70(['a' => -35000.0, 'o' => 0.0, 't' => 0], -34800.0, 1)[2] === '' && $s70(['a' => -35000.0, 'o' => 0.0, 't' => 0], -30000.0, 1)[2] === 'jump');
[$z1, $zst, $ze] = $s70(['a' => 0.0, 'o' => 0.0, 't' => 0], 40000.0, 1000, 900);
check('70m: vom Stand 0 aus: erst zurückgehalten …', $z1 === 0.0 && $ze === 'jump' && $s70($zst, 40000.0, 1001, 900)[2] === 'jumphold');
[$z2, , $ze2] = $s70($zst, 40000.0, 1060, 960);
check('70n: … bei der nächsten Meldung gültig, ohne 6 Stunden', $z2 === 40000.0 && $ze2 === 'jumpaccept');
check('70o: Ausgleich bleibt beim zurückgehaltenen Sprung erhalten', $s70(['a' => 10.0, 'o' => 7.0, 't' => 0], 5000.0, 1)[0] === 17.0);

$G70 = '{ADF18291-2E60-4354-92F5-B96863C127C8}';
$stamp70 = time();
$put70 = function (int $vid, float $val) use (&$stamp70) { SetValueFloat($vid, $val); $GLOBALS['VAR'][$vid]['VariableUpdated'] = ++$stamp70; };
vari(9700, 'Licht WC', 10, '', '', 42.18);
vari(9701, 'Licht Küche', 10, '', '', 188.43);
vari(9702, 'Licht OG', 10, '', '', 134.6);
$mk70 = function (string $name, array $vids) use ($G70) {
    $id = IPS_CreateInstance($G70);
    obj($id, 1, $name, 10);
    IPS_SetProperty($id, 'Nodes', json_encode(array_map(fn($v) => ['Name' => 'm' . $v, 'Factor' => 100, 'PowerID' => 0, 'EnergyImportID' => $v, 'EnergyExportID' => 0], $vids)));
    IPS_ApplyChanges($id);
    return $id;
};
$eg = $mk70('EG-70', [9700, 9701]);
$GLOBALS['MODOBJ'][$eg]->Recalc();
$egOut = (int)IPS_GetObjectIDByIdent('energy_import', $eg);
$ges = $mk70('Licht Gesamt-70', [$egOut, 9702]);
$mEg = $GLOBALS['MODOBJ'][$eg];
$mGes = $GLOBALS['MODOBJ'][$ges];
$gesOut = (int)IPS_GetObjectIDByIdent('energy_import', $ges);
$run70 = function () use ($mEg, $mGes) { $GLOBALS['LOGMSG'] = []; $mEg->Recalc(); $mGes->Recalc(); return implode(' | ', $GLOBALS['LOGMSG']); };
$run70();
$put70(9700, 4198522.0);
$l = $run70();
check('70p: Fehlwert kommt in keiner der beiden Summen an', abs(GetValue($egOut) - 230.61) < 1e-6 && abs(GetValue($gesOut) - 365.21) < 1e-6, GetValue($egOut) . ' / ' . GetValue($gesOut));
check('70q: eine Warnung im Protokoll nennt den Sprung', str_contains($l, 'unplausibler Sprung') && str_contains($l, 'Licht WC') && count($GLOBALS['LOGMSG']) === 1, $l);
check('70r: im nächsten Takt keine zweite Meldung', $run70() === '');
$put70(9700, 42.27);
$l = $run70();
check('70s: Rückkehr: Fehlwert verworfen, Summen zählen normal weiter', str_contains($l, 'verworfen') && abs(GetValue($egOut) - 230.70) < 1e-6 && abs(GetValue($gesOut) - 365.30) < 1e-6, $l . ' / ' . GetValue($egOut));

// Echter großer Sprung: nach 6 Stunden und einer neuen Meldung zählt er
$put70(9700, 5042.27);
$run70();
$g = json_decode($mEg->ReadAttributeString('MemberGuard'), true);
$g['9700']['j'] -= 21600;
$mEg->WriteAttributeString('MemberGuard', json_encode($g));
$run70();
check('70t: ohne neue Meldung bleibt er auch nach 6 Stunden zurückgehalten', abs(GetValue($egOut) - 230.70) < 1e-6, (string)GetValue($egOut));
$put70(9700, 5042.30);
$l = $run70();
check('70u: mit neuer Meldung zählt er', str_contains($l, 'zählt jetzt') && abs(GetValue($egOut) - 5230.73) < 1e-6, $l . ' / ' . GetValue($egOut));
$put70(9700, 42.27);

// Zustand wie auf Privat: Differenz steckt als Ausgleich im Unter-Zähler und im Stand darüber
$off = 4198479.82;
$mEg->WriteAttributeString('MemberGuard', json_encode(['9700' => ['a' => 42.27, 'o' => $off, 't' => 0]]));
SetValueFloat($egOut, 230.70 + $off);
$mGes->WriteAttributeString('MemberGuard', json_encode([(string)$egOut => ['a' => 230.70 + $off, 'o' => 0.0, 't' => 0]]));
SetValueFloat($gesOut, 365.30 + $off);
$run70();
check('70v: ohne Knopf bleibt beides falsch', GetValue($egOut) > 4.0e6 && GetValue($gesOut) > 4.0e6);
$msg = $mEg->ResetEnergyTotals();
check('70w: Knopf am Unter-Zähler setzt ihn auf die Summe seiner Mitglieder', abs(GetValue($egOut) - 230.70) < 1e-6, (string)GetValue($egOut));
check('70x: Meldung nennt alt, neu und den Zähler darüber', str_contains($msg, '→') && str_contains($msg, '230,700') && str_contains($msg, 'Licht Gesamt-70'), $msg);
$mGes->Recalc();
check('70y: der Zähler darüber hält noch den alten Stand', GetValue($gesOut) > 4.0e6);
$msg = $mGes->ResetEnergyTotals();
check('70z: nach seinem Knopf stimmt auch er; niemand verwendet ihn', abs(GetValue($gesOut) - 365.30) < 1e-6 && !str_contains($msg, 'verwenden'), GetValue($gesOut) . ' / ' . $msg);
$run70();
check('70z2: bleibt danach richtig', abs(GetValue($egOut) - 230.70) < 1e-6 && abs(GetValue($gesOut) - 365.30) < 1e-6);
$put70(9700, 43.27);
$run70();
check('70z3: und zählt weiter', abs(GetValue($egOut) - 231.70) < 1e-6 && abs(GetValue($gesOut) - 366.30) < 1e-6, GetValue($egOut) . ' / ' . GetValue($gesOut));

// Schutz aus: gemerkter Stand wird vergessen
$mEg->WriteAttributeString('MemberGuard', json_encode(['9700' => ['a' => 43.27, 'o' => $off, 't' => 0]]));
IPS_SetProperty($eg, 'MemberCounterGuard', false);
$mEg->Recalc();
check('70z4: abgeschalteter Schutz vergisst den gemerkten Ausgleich', $mEg->ReadAttributeString('MemberGuard') === '{}', $mEg->ReadAttributeString('MemberGuard'));
IPS_SetProperty($eg, 'MemberCounterGuard', true);
$mEg->Recalc();
check('70z5: Wiedereinschalten bringt ihn nicht zurück', abs(GetValue($egOut) - 231.70) < 1e-6, (string)GetValue($egOut));

// Fehlt ein Mitglied, passiert nichts
$mEg->WriteAttributeString('MemberGuard', '{"x":1}');
$var9701 = $GLOBALS['VAR'][9701];
unset($GLOBALS['VAR'][9701]);
$msg = $mEg->ResetEnergyTotals();
check('70z6: fehlendes Mitglied: nichts geändert, Stand und Zustand bleiben', str_contains($msg, 'Nichts geändert') && str_contains($msg, 'Zeile 2') && abs(GetValue($egOut) - 231.70) < 1e-6 && $mEg->ReadAttributeString('MemberGuard') === '{"x":1}', $msg);
$GLOBALS['VAR'][9701] = $var9701;
IPS_SetProperty($eg, 'Active', false);
$msg = $mEg->ResetEnergyTotals();
check('70z7: deaktivierte Instanz: nichts geändert', str_contains($msg, 'deaktiviert') && $mEg->ReadAttributeString('MemberGuard') === '{"x":1}', $msg);
IPS_SetProperty($eg, 'Active', true);

// Zähler in Wh: die Grenze gilt in seiner Einheit
$GLOBALS['PROFILES']['T.Wh70'] = ['Suffix' => ' Wh', 'Digits' => 0];
vari(9703, 'Zähler in Wh', 10, '', 'T.Wh70', 50000.0);
$wh = $mk70('Wh-70', [9703]);
$mWh = $GLOBALS['MODOBJ'][$wh];
$mWh->Recalc();
$put70(9703, 90000.0); $mWh->Recalc();
$whOut = (int)IPS_GetObjectIDByIdent('energy_import', $wh);
check('70z8: 40 000 Wh sind nur 40 kWh und gelten sofort', abs(GetValue($whOut) - 90000.0) < 1e-6, (string)GetValue($whOut));
$put70(9703, 200000.0); $mWh->Recalc();
check('70z9: 110 000 Wh in einem Schritt werden zurückgehalten', abs(GetValue($whOut) - 90000.0) < 1e-6, (string)GetValue($whOut));

$formText70 = json_encode(json_decode($mEg->GetConfigurationForm(), true), JSON_UNESCAPED_UNICODE);
check('70z10: das Formular hat den Knopf mit Rückfrage', str_contains($formText70, 'MHUBV_ResetEnergyTotals') && str_contains($formText70, 'Zählerstände auf die aktuelle Summe'));

echo "\n" . ($fails === 0 ? "ALLE PRÜFUNGEN BESTANDEN\n" : "$fails PRÜFUNG(EN) FEHLGESCHLAGEN\n");
exit($fails === 0 ? 0 : 1);
