<?php

// ===========================================================================
// MeterHub — generisches Modbus-TCP-Framework für Energiezähler verschiedener
// Hersteller. Ein Modul, ein Auswahlfeld „Zählertyp" — je nach Auswahl werden
// die passenden Datenpunkt-Gruppen und Register freigeschaltet.
//
// Aufbau analog zu InverterHub:
//   MHUB_ModbusTcpClient        — gemeinsame Modbus-TCP-Grundfunktionen
//   MHUB_MeterDriverInterface   — Vertrag, den jeder Zähler-Treiber erfüllt
//   MHUB_Pac2200Driver          — Siemens SENTRON PAC2200
//   Umg604Driver           — Janitza UMG 604(-PRO)
//   MeterHub               — Hauptmodul, lädt den Treiber laut Meter-Property
//
// Zähler werden überwiegend nur gelesen (kein writeControl) — daher ist das
// Interface schlanker als beim InverterHub. Ausnahme seit 07.09.2026: die
// beiden blue'Log-Sollwertkanäle (RPC/Power Control, MHUB_BlueLogRpcDriver/
// MHUB_BlueLogPowerControlDriver) SCHREIBEN — über das optionale
// MHUB_WritableMeterDriverInterface, das rein lesende Treiber nicht berührt.
// ===========================================================================

require_once __DIR__ . '/../libs/MeterHubInexogy.php';
require_once __DIR__ . '/../libs/MeterHubArchive.php';
require_once __DIR__ . '/../libs/MeterHubShared.php';

// Gemeinsame Schnittstelle der beiden Verbindungswege (direkt/Gateway, siehe
// MHUB_ModbusGatewayClient weiter unten) — GetModbusClient() liefert je nach
// Property 'ConnectionMode' die eine oder die andere Klasse, Treibercode
// bleibt unverändert.
interface MHUB_ModbusClientInterface
{
    public function readHolding($startReg, $count);
    public function readInput($startReg, $count);
    public function writeHolding($startReg, array $regs): bool;
    public function close(): void;
    public function setWordSwap(bool $s);
    /** Grund des letzten Fehlschlags als Text ('' = kein Fehler bzw. keine genauere Auskunft, z. B. beim Gateway-Weg). */
    public function failureText(): string;
}

/**
 * Texte zur Laufzeit übersetzen (Quelltexte englisch, Deutsch in locale.json — SUITE.md Punkt 9). Die Modulklasse
 * hinterlegt im Konstruktor ihre Translate()-Methode; auch Hilfsklassen und statische Methoden kommen so an die Übersetzung.
 * Mit Argumenten: sprintf() auf den übersetzten Text.
 */
class MHUB_Text
{
    private static $fn = null;

    public static function set(\Closure $fn): void
    {
        self::$fn = $fn;
    }

    public static function t(string $text, ...$args): string
    {
        $s = self::$fn !== null ? (string)(self::$fn)($text) : $text;
        return $args ? sprintf($s, ...$args) : $s;
    }
}

class MHUB_ModbusTcpClient implements MHUB_ModbusClientInterface
{
    use MHUB_ModbusCodec;

    public $host;
    public $port;
    public $unitId;

    public function __construct($host, $port, $unitId)
    {
        $this->host   = $host;
        $this->port   = $port;
        $this->unitId = $unitId;
    }

    // Read Holding Registers (FC 0x03). Beide unterstützten Zähler (PAC2200,
    // UMG604) legen ihre Messwerte auf Holding-Registern ab.
    public function readHolding($startReg, $count)
    {
        return $this->modbusRead(0x03, $startReg, $count);
    }

    // Read Input Registers (FC 0x04) — für Zähler, die Messwerte auf
    // Input-Registern führen (aktuell keiner, aber für künftige Treiber da).
    public function readInput($startReg, $count)
    {
        return $this->modbusRead(0x04, $startReg, $count);
    }

    // -----------------------------------------------------------------------
    // Eine Verbindung je Lesezyklus (Dietmars Auftrag 12.09.2026). Vorher
    // öffnete JEDE Anfrage eine eigene TCP-Verbindung und schloss sie sofort
    // wieder — im Solarpark standen dadurch 2 333 abgebaute Verbindungen zu
    // einem einzigen blue'Log (.204, 48 Wechselrichter-Instanzen) im
    // Wartezustand, rund 20 neue pro Sekunde. Genau schnelles Verbinden/
    // Trennen verkraften blue'Logs nachweislich schlecht (live gemessen
    // 09.09.2026, siehe MeterHubDiscovery). Jetzt: die erste Anfrage öffnet,
    // alle weiteren desselben Zyklus nutzen die Verbindung mit, MeterHub
    // schließt sie am Zyklusende (close(), sonst spätestens der Destruktor).
    // -----------------------------------------------------------------------

    /** @var resource|null offene Verbindung für die Dauer eines Zyklus */
    private $sock = null;
    private $tid = 0;
    /** Anzahl aufgebauter Verbindungen (Prüfstand/Diagnose). */
    public $connects = 0;
    /** Grund des letzten Fehlschlags: 'connect' | 'write' | 'eof' | 'timeout' | 'frame' | '' */
    public $lastError = '';
    /** Fehlernummer und -text von fsockopen() beim letzten Verbindungsfehler (Stolperstein 31, Punkt d). */
    public $lastErrno = 0;
    public $lastErrstr = '';

    /** Grund des letzten Fehlschlags als Text, bei Verbindungsfehlern mit errno/errstr ('' = kein Fehler). */
    public function failureText(): string
    {
        if ($this->lastError === '') {
            return '';
        }
        $t = $this->lastError;
        if ($this->lastError === 'connect' && ($this->lastErrno !== 0 || $this->lastErrstr !== '')) {
            $t .= ' (' . $this->lastErrno . ': ' . $this->lastErrstr . ')';
        }
        return $t;
    }

    public function close(): void
    {
        if ($this->sock) {
            @fclose($this->sock);
        }
        $this->sock = null;
    }

    public function __destruct()
    {
        $this->close();
    }

    private function connect(): bool
    {
        if ($this->sock) {
            return true;
        }
        $s = @fsockopen($this->host, $this->port, $errno, $errstr, 3.0);
        if ($s === false) {
            $this->lastError = 'connect';
            $this->lastErrno = (int)$errno;
            $this->lastErrstr = (string)$errstr;
            return false;
        }
        stream_set_timeout($s, 3);
        $this->sock = $s;
        $this->connects++;
        return true;
    }

    /**
     * Anfrage senden, zugehörige Antwort-PDU (ab Funktionscode) liefern oder
     * null. Ein zweiter Versuch mit frischer Verbindung NUR, wenn eine schon
     * benutzte Verbindung weggebrochen ist (Gegenstelle hat sie geschlossen)
     * — nicht bei Zeitüberschreitung (ein stummes Gerät würde sonst doppelt
     * so lange blockieren) und nicht bei einer Modbus-Exception (die ist eine
     * gültige Antwort, die Verbindung bleibt nutzbar).
     */
    private function transact(string $pdu): ?string
    {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $reused = $this->sock !== null;
            if (!$this->connect()) {
                return null;
            }
            $resp = $this->exchange($pdu);
            if ($resp !== null) {
                $this->lastError = '';
                return $resp;
            }
            $this->close();
            if (!$reused || !in_array($this->lastError, ['write', 'eof'], true)) {
                return null;
            }
        }
        return null;
    }

    private function exchange(string $pdu): ?string
    {
        $this->tid = ($this->tid % 65535) + 1;
        $tid = $this->tid;
        $frame = pack('nnn', $tid, 0, strlen($pdu) + 1) . chr($this->unitId) . $pdu;
        if (@fwrite($this->sock, $frame) !== strlen($frame)) {
            $this->lastError = 'write';
            return null;
        }
        $deadline = microtime(true) + 3.0;
        while (true) {
            // MBAP: Transaktion(2) Protokoll(2) Länge(2) Unit(1); Länge zählt
            // Unit + PDU. Exakt so viel lesen — auf einer weiterbenutzten
            // Verbindung darf nichts von der nächsten Antwort verschluckt werden.
            $head = $this->readExact(7, $deadline);
            if ($head === null) {
                return null;
            }
            $h = unpack('ntid/npid/nlen', $head);
            if ($h['len'] < 2 || $h['len'] > 260) {
                $this->lastError = 'frame';
                return null;
            }
            $body = $this->readExact($h['len'] - 1, $deadline);
            if ($body === null) {
                return null;
            }
            if ($h['tid'] === $tid) {
                return $body;
            }
            // Verspätete Antwort einer früheren Anfrage — verwerfen, weiterlesen.
        }
    }

    private function readExact(int $n, float $deadline): ?string
    {
        $buf = '';
        while (strlen($buf) < $n) {
            if (microtime(true) >= $deadline) {
                $this->lastError = 'timeout';
                return null;
            }
            $chunk = @fread($this->sock, $n - strlen($buf));
            if ($chunk === false || $chunk === '') {
                $meta = @stream_get_meta_data($this->sock);
                $this->lastError = !empty($meta['timed_out']) ? 'timeout' : 'eof';
                return null;
            }
            $buf .= $chunk;
        }
        return $buf;
    }

    private function modbusRead($fc, $startReg, $count)
    {
        $pdu = $this->transact(pack('Cnn', $fc, $startReg, $count));
        if ($pdu === null || strlen($pdu) < 2) {
            return null;
        }
        $rfc = ord($pdu[0]);
        if ($rfc & 0x80 || $rfc !== $fc) {
            return null;
        }

        $byteCount = ord($pdu[1]);
        $data      = substr($pdu, 2, $byteCount);

        $regs = [];
        for ($i = 0; $i < $count && ($i * 2 + 1) < strlen($data); $i++) {
            $regs[$i] = (ord($data[$i * 2]) << 8) | ord($data[$i * 2 + 1]);
        }
        return $regs;
    }

    // Wortreihenfolge tauschen (CDAB statt ABCD). Die meisten Zähler liefern
    // Float/Double big-endian (ABCD); einige Geräte/Gateways drehen die
    // 16-Bit-Wörter (z. B. Phoenix EEM-XM). Per Instanz-Schalter umstellbar.
    public $wordSwap = false;
    public function setWordSwap(bool $s) { $this->wordSwap = $s; }

    // Write Multiple Registers (FC 0x10) — bisher rein lesendes Modul, jetzt
    // erstmals ein Schreibzugriff (blue'Log RPC/Power Control Sollwerte).
    // Rückgabe: Modbus-Exception oder Zeitüberschreitung -> false.
    public function writeHolding($startReg, array $regs): bool
    {
        $count   = count($regs);
        $payload = '';
        foreach ($regs as $r) {
            $payload .= pack('n', $r & 0xFFFF);
        }
        // Über dieselbe Zyklus-Verbindung wie die Lesezugriffe. Ein erneutes
        // Senden nach weggebrochener Verbindung (transact()) ist bei FC16
        // unkritisch: derselbe Wert wird ein zweites Mal geschrieben.
        $pdu = $this->transact(pack('CnnC', 0x10, $startReg, $count, $count * 2) . $payload);
        if ($pdu === null || $pdu === '') {
            return false;
        }
        $rfc = ord($pdu[0]);
        return !($rfc & 0x80) && $rfc === 0x10;
    }
}

// ===========================================================================
// MHUB_ModbusGatewayClient — zweiter Verbindungsweg über Symcons natives
// Modbus-Gateway (eingebauter RS485-Port einer Symbox), zusätzlich zum
// bisherigen direkten fsockopen-Weg (MHUB_ModbusTcpClient), NICHT als Ersatz.
// Abgestimmte gemeinsame Fassade mit InverterHub/ChargerHub (SUITE.md 9j,
// Dietmars Auftrag 18.09.2026) — dieselbe öffentliche Schnittstelle wie
// MHUB_ModbusTcpClient (MHUB_ModbusClientInterface), damit GetModbusClient()
// zwischen beiden Wegen umschalten kann, ohne dass Treiber-Code sich
// unterscheiden muss.
//
// Nutzlastformat 18.09.2026 gegen den ROHEN Quellcode von Symcons eigenem
// Referenzmodul verifiziert (curl auf raw.githubusercontent.com/symcon/
// SymconBC/master/EM24-DIN/module.php — nicht nur eine KI-Zusammenfassung,
// EMS' Fund direkt gegengelesen): Parent-GUID {A5F663AB-C400-4FE5-B207-
// 4D67CC030564}, DataID {E310B701-4AE7-458E-B618-EC13A1A6F6A8}. Anfrage
// ["DataID"=>DataID, "Function"=>FC, "Address"=>Register, "Quantity"=>Anzahl,
// "Data"=>""], Antwort roh (kein JSON) — erste 2 Byte (Function+ByteCount)
// überspringen, Rest unpack('n*', ...) als big-endian 16-Bit-Register.
// Verbindung zum Gateway (seit 0.30.0): MeterHub selbst hat KEIN Elternteil —
// parentRequirements/implemented in dessen module.json hätten jede bestehende
// Direkt-Instanz mit dem Balken „benötigt eine übergeordnete Instanz" versehen
// (live bei InverterHub gesehen, 19.09.2026). Stattdessen hängt die Instanz
// MeterHubBridge unter dem Gateway (die trägt die Anforderung allein); MeterHub
// wählt sie im Feld BridgeInstanceID und ruft MHUBB_Forward() (siehe
// MeterHub::BridgeCall()). ConnectParent() bleibt ungenutzt: es würde laut
// SDK-Doku ungefragt einen Parent anlegen (InverterHubs Fund 18.09.2026).
//
// LESEND (Function 3/4) exakt nach diesem Vorbild — SCHREIBEND (Function 16)
// ist dagegen KEINE verifizierte Fundstelle: das Referenzmodul liest nur.
// "Data" folgt hier der naheliegenden Ableitung (gepackte Registerwerte statt
// der beim Lesen leeren ""), ist aber ungetestet, bis echte Symbox-Hardware
// das bestätigt — deutlich gekennzeichnet, kein Fatal Error, nur ein
// einmaliger Protokollhinweis zusätzlich zum normalen false-Rückgabewert.
// ===========================================================================
class MHUB_ModbusGatewayClient implements MHUB_ModbusClientInterface
{
    use MHUB_ModbusCodec;
    public const GATEWAY_GUID = '{A5F663AB-C400-4FE5-B207-4D67CC030564}';
    private const DATA_ID = '{E310B701-4AE7-458E-B618-EC13A1A6F6A8}';

    public $unitId;
    public $wordSwap = false;

    /** @var callable string(string $json) — i. d. R. $meterHubInstanz->SendDataToParent(...) */
    private $sendFn;

    private static $writeWarned = false;
    /** Hinweise für die Modulklasse (Store-Review 12.10.2026: Bibliotheksklassen haben kein $this->LogMessage) — abgeholt per takeNotices(). */
    private $notices = [];

    /** Liefert die seit dem letzten Abholen aufgelaufenen Hinweise und leert die Liste. */
    public function takeNotices(): array
    {
        $n = $this->notices;
        $this->notices = [];
        return $n;
    }

    public function __construct($unitId, callable $sendFn)
    {
        $this->unitId = $unitId;
        $this->sendFn = $sendFn;
    }

    /** Rohe Registerantwort (0x03/0x04) -> 0-indiziertes Array, wie modbusRead() es liefert. */
    private function request(int $function, int $address, int $quantity, string $data = ''): ?array
    {
        $json = json_encode([
            'DataID'   => self::DATA_ID,
            'Function' => $function,
            'Address'  => $address,
            'Quantity' => $quantity,
            'Data'     => $data,
        ]);
        // $data ist bei Schreibzugriffen roh gepackte Registerbyte (siehe
        // writeHolding()) — json_encode() scheitert (liefert false) an
        // vielen davon, da rohe Binärbytes selten gueltiges UTF-8 sind
        // (z. B. Registerwert 0xFFFF). Ohne diese Absicherung wuerde ein
        // false-Rueckgabewert als String "" an sendFn gehen: eine leere,
        // aber SYNTAKTISCH gueltige Anfrage statt eines erkennbaren
        // Fehlschlags — still falsch statt sauber abgelehnt.
        if ($json === false) {
            return null;
        }
        $resp = ($this->sendFn)($json);
        if ($resp === false || $resp === '' || strlen($resp) < 2) {
            return null;
        }
        // Erste 2 Byte (Function Code + Byte Count) überspringen, wie im
        // verifizierten Referenzmodul — unpack('n*', ...) liefert 1-indiziert.
        $raw = unpack('n*', substr($resp, 2));
        $regs = [];
        $i = 0;
        foreach ($raw as $v) {
            $regs[$i++] = $v;
        }
        return $regs;
    }

    public function readHolding($startReg, $count)
    {
        return $this->request(3, $startReg, $count);
    }

    public function readInput($startReg, $count)
    {
        return $this->request(4, $startReg, $count);
    }

    // Function 16 (Write Multiple) — ungetestete Ableitung, siehe Klassenkopf.
    public function writeHolding($startReg, array $regs): bool
    {
        if (!self::$writeWarned) {
            self::$writeWarned = true;
            $this->notices[] = MHUB_Text::t('Symbox gateway: write access (function 16) is an untested derivation from the verified read scheme, SUITE.md 9j — be sure to check on real hardware before a setpoint meter type goes into production over this connection path.');
        }
        $payload = '';
        foreach ($regs as $r) {
            $payload .= pack('n', $r & 0xFFFF);
        }
        // Base64, nicht der rohe Binaerstring direkt (der scheitert an
        // json_encode() fuer die meisten Registerwerte, siehe request()) —
        // selbst diese Kodierung ist Teil der ungetesteten Ableitung, aber
        // WENIGSTENS JSON-sicher; kein verifiziertes Beispiel dafuer
        // vorhanden (Referenzmodul schreibt nicht, siehe Klassenkopf).
        $resp = $this->request(16, $startReg, count($regs), base64_encode($payload));
        return $resp !== null;
    }

    public function close(): void
    {
    }

    /** Der Gateway-Weg hat keine eigene Fehlerauskunft; die Modulklasse nimmt dafür BridgeErrorText(). */
    public function failureText(): string
    {
        return '';
    }

    public function setWordSwap(bool $s)
    {
        $this->wordSwap = $s;
    }

}

// ---------------------------------------------------------------------------
// MHUB_MeterDriverInterface — Vertrag, den jeder Zähler-Treiber erfüllt
// ---------------------------------------------------------------------------

interface MHUB_MeterDriverInterface
{
    /**
     * Immer aktive Basisvariablen.
     * [ident, caption, type(F/I/B/S), profile, archive, group, reg-info]
     */
    public function getBaseVars();

    /**
     * Optionale Variablengruppen, je Property-Name (Checkbox in der Instanz).
     * ['GroupXYZ' => ['caption' => '...', 'vars' => [...]]]
     */
    public function getOptionalGroups();

    /** Custom-Profile, die nur dieser Treiber zusätzlich braucht. */
    public function getProfiles();

    /** Enum-Profile (Assoziationen): [name => [wert => [label, farbe]]] */
    public function getEnumProfiles();

    /** Liest die schnellen (Momentan-)Werte. Rückgabe: Verbindung erfolgreich? */
    public function readFast($mb, $hub);

    /** Liest die langsamen Werte (Energiezähler). */
    public function readSlow($mb, $hub);
}

// ---------------------------------------------------------------------------
// MHUB_CalculatedEnergyDriverInterface — optionaler Zusatzvertrag für Treiber,
// deren Gerät KEINEN Zählerstand liefert, aber eine verlässliche Leistung
// (bisher: blue'Log-Datenlogger, Adresse 97). MeterHub rechnet dann nach
// jedem erfolgreichen Lesezyklus Leistung × Zeit zu einem kumulativen
// Zählerstand hoch (AdvanceCalculatedEnergy()). Dietmars Auftrag 11.09.2026:
// „Wenn 97 kein Register für Energie liefert, dann müssen wir die Energie
// selbst ausrechnen lassen." Bewusst „hochgerechnet", nie „geschätzt" —
// eine Rechnung aus real gemessenen Werten (Dietmars Wortwahl 01.09.2026).
// ---------------------------------------------------------------------------

interface MHUB_CalculatedEnergyDriverInterface
{
    /** [Energie-Ident => Leistungs-Ident], z. B. ['energy_export' => 'power_total']. */
    public function calculatedEnergy(): array;
}

// ---------------------------------------------------------------------------
// MHUB_WritableMeterDriverInterface — optionaler Zusatzvertrag für Treiber,
// die auch SCHREIBEN (bisher nur die beiden blue'Log-Sollwertkanäle RPC/Power
// Control). Bewusst ein separates, optionales Interface statt einer
// Erweiterung von MHUB_MeterDriverInterface — sonst bräuchten alle 15
// bestehenden, rein lesenden Treiber eine leere Implementierung. MeterHub
// prüft per `instanceof`, ob der aktuell gewählte Treiber schreibt.
// ---------------------------------------------------------------------------

interface MHUB_WritableMeterDriverInterface
{
    /** Schreibt den aktuellen Zielwert ($hub->TargetSetpoint()) auf das Gerät. true = alle Schreibvorgänge angekommen. */
    public function writeSetpoint($mb, $hub): bool;

    /** Schreibt den Ausfall-/Rückfallwert (Property „FailsafeDefaultPercent"), einmalig beim Deaktivieren. */
    public function writeFailsafe($mb, $hub): void;
}

// ---------------------------------------------------------------------------
// MHUB_Pac2200Driver — Siemens SENTRON PAC2200
// Float32-Messgrößen ab Register 1, Energiezähler als Double ab Register 801.
// Registeradressen laut Gerätehandbuch L1V30415167A (FC 0x03).
// ---------------------------------------------------------------------------

class MHUB_Pac2200Driver implements MHUB_MeterDriverInterface
{
    public function getBaseVars()
    {
        return [
            ['power_total',   'Total active power',       'F', 'NRG.Watt',   true,  'total',  'FC3 65 (Σ P)'],
            ['voltage_avg',   'Average voltage (L-N)',          'F', 'NRG.Volt',   false, 'total',  'FC3 57'],
            ['current_avg',   'Average current',                   'F', 'NRG.Ampere',   false, 'total',  'FC3 61'],
            ['frequency',     'Frequency',                  'F', 'MHB.Hz',  false, 'total',  'FC3 55'],
            ['energy_import', 'Active energy import (tariff 1)','F', 'NRG.kWh', true,  'energy', 'FC3 801 (Wh)'],
            ['energy_export', 'Active energy export (tariff 1)','F','NRG.kWh', true,  'energy', 'FC3 809 (Wh)'],
            ['connected',     'Connection',                'B', '~Alert.Reversed', false, 'errors', ''],
        ];
    }

    public function getOptionalGroups()
    {
        return [
            'GroupVoltagePhase' => ['caption' => 'Voltage per phase (L-N, L-L)', 'vars' => [
                ['u_l1_n',  'Voltage L1-N',  'F', 'NRG.Volt', false, 'voltage', 'FC3 1'],
                ['u_l2_n',  'Voltage L2-N',  'F', 'NRG.Volt', false, 'voltage', 'FC3 3'],
                ['u_l3_n',  'Voltage L3-N',  'F', 'NRG.Volt', false, 'voltage', 'FC3 5'],
                ['u_l1_l2', 'Voltage L1-L2', 'F', 'NRG.Volt', false, 'voltage', 'FC3 7'],
                ['u_l2_l3', 'Voltage L2-L3', 'F', 'NRG.Volt', false, 'voltage', 'FC3 9'],
                ['u_l3_l1', 'Voltage L3-L1', 'F', 'NRG.Volt', false, 'voltage', 'FC3 11'],
            ]],
            'GroupCurrentPhase' => ['caption' => 'Current per phase (+ neutral)', 'vars' => [
                ['i_l1', 'Current L1',           'F', 'NRG.Ampere', false, 'current', 'FC3 13'],
                ['i_l2', 'Current L2',           'F', 'NRG.Ampere', false, 'current', 'FC3 15'],
                ['i_l3', 'Current L3',           'F', 'NRG.Ampere', false, 'current', 'FC3 17'],
                ['i_n',  'Neutralleiterstrom', 'F', 'NRG.Ampere', false, 'current', 'FC3 71'],
            ]],
            'GroupPowerPhase' => ['caption' => 'Active power per phase', 'vars' => [
                ['p_l1', 'Active power L1', 'F', 'NRG.Watt', false, 'power', 'FC3 25'],
                ['p_l2', 'Active power L2', 'F', 'NRG.Watt', false, 'power', 'FC3 27'],
                ['p_l3', 'Active power L3', 'F', 'NRG.Watt', false, 'power', 'FC3 29'],
            ]],
            'GroupReactiveApparent' => ['caption' => 'Reactive/apparent power (total + per phase)', 'vars' => [
                ['s_total', 'Total apparent power', 'F', 'MHB.VA',  false, 'power', 'FC3 63'],
                ['q_total', 'Total reactive power',  'F', 'MHB.var', false, 'power', 'FC3 67'],
                ['s_l1', 'Apparent power L1', 'F', 'MHB.VA',  false, 'power', 'FC3 19'],
                ['s_l2', 'Apparent power L2', 'F', 'MHB.VA',  false, 'power', 'FC3 21'],
                ['s_l3', 'Apparent power L3', 'F', 'MHB.VA',  false, 'power', 'FC3 23'],
                ['q_l1', 'Reactive power L1',  'F', 'MHB.var', false, 'power', 'FC3 31'],
                ['q_l2', 'Reactive power L2',  'F', 'MHB.var', false, 'power', 'FC3 33'],
                ['q_l3', 'Reactive power L3',  'F', 'MHB.var', false, 'power', 'FC3 35'],
            ]],
            'GroupPowerFactor' => ['caption' => 'Power factor', 'vars' => [
                ['pf_total', 'Total power factor', 'F', 'MHB.PF', false, 'total', 'FC3 69'],
                ['pf_l1', 'Power factor L1', 'F', 'MHB.PF', false, 'total', 'FC3 37'],
                ['pf_l2', 'Power factor L2', 'F', 'MHB.PF', false, 'total', 'FC3 39'],
                ['pf_l3', 'Power factor L3', 'F', 'MHB.PF', false, 'total', 'FC3 41'],
            ]],
            'GroupTariff2' => ['caption' => 'Energy tariff 2 (import/export)', 'vars' => [
                ['energy_import_t2', 'Active energy import (tariff 2)',  'F', 'NRG.kWh', true, 'energy', 'FC3 805 (Wh)'],
                ['energy_export_t2', 'Active energy export (tariff 2)', 'F', 'NRG.kWh', true, 'energy', 'FC3 813 (Wh)'],
            ]],
        ];
    }

    public function getProfiles()   { return []; }
    public function getEnumProfiles(){ return []; }

    // Momentanwerte: zwei lückenfreie Block-Reads. Zwischen Reg 41
    // (Leistungsfaktor L3) und Reg 55 (Frequenz) liegen im PAC2200
    // undefinierte Register — ein Block-Read darüber hinweg riskiert einen
    // „Illegal Data Address"-Fehler für die ganze Anfrage. Daher getrennt:
    //   Block A = Reg 1..42  (je Phase, Offset = Registeradresse − 1)
    //   Block B = Reg 55..72 (Summen/Mittelwerte, Offset = Registeradresse − 55)
    public function readFast($mb, $hub)
    {
        $a = $mb->readHolding(1, 42);
        $b = $mb->readHolding(55, 18);
        if ($a === null || $b === null) {
            $hub->SetVarBool('connected', false);
            return false;
        }
        $hub->SetVarBool('connected', true);

        $hub->SetVarFloat('frequency',   $mb->readFloat32($b, 0));  // Reg 55
        $hub->SetVarFloat('voltage_avg', $mb->readFloat32($b, 2));  // Reg 57
        $hub->SetVarFloat('current_avg', $mb->readFloat32($b, 6));  // Reg 61
        $hub->SetVarFloat('power_total', $mb->readFloat32($b, 10)); // Reg 65

        if ($hub->GroupActive('GroupVoltagePhase')) {
            $hub->SetVarFloat('u_l1_n',  $mb->readFloat32($a, 0));   // Reg 1
            $hub->SetVarFloat('u_l2_n',  $mb->readFloat32($a, 2));
            $hub->SetVarFloat('u_l3_n',  $mb->readFloat32($a, 4));
            $hub->SetVarFloat('u_l1_l2', $mb->readFloat32($a, 6));
            $hub->SetVarFloat('u_l2_l3', $mb->readFloat32($a, 8));
            $hub->SetVarFloat('u_l3_l1', $mb->readFloat32($a, 10));
        }
        if ($hub->GroupActive('GroupCurrentPhase')) {
            $hub->SetVarFloat('i_l1', $mb->readFloat32($a, 12)); // Reg 13
            $hub->SetVarFloat('i_l2', $mb->readFloat32($a, 14));
            $hub->SetVarFloat('i_l3', $mb->readFloat32($a, 16));
            $hub->SetVarFloat('i_n',  $mb->readFloat32($b, 16)); // Reg 71 (Block B)
        }
        if ($hub->GroupActive('GroupPowerPhase')) {
            $hub->SetVarFloat('p_l1', $mb->readFloat32($a, 24)); // Reg 25
            $hub->SetVarFloat('p_l2', $mb->readFloat32($a, 26));
            $hub->SetVarFloat('p_l3', $mb->readFloat32($a, 28));
        }
        if ($hub->GroupActive('GroupReactiveApparent')) {
            $hub->SetVarFloat('s_total', $mb->readFloat32($b, 8));  // Reg 63 (Block B)
            $hub->SetVarFloat('q_total', $mb->readFloat32($b, 12)); // Reg 67 (Block B)
            $hub->SetVarFloat('s_l1', $mb->readFloat32($a, 18));    // Reg 19
            $hub->SetVarFloat('s_l2', $mb->readFloat32($a, 20));
            $hub->SetVarFloat('s_l3', $mb->readFloat32($a, 22));
            $hub->SetVarFloat('q_l1', $mb->readFloat32($a, 30));    // Reg 31
            $hub->SetVarFloat('q_l2', $mb->readFloat32($a, 32));
            $hub->SetVarFloat('q_l3', $mb->readFloat32($a, 34));
        }
        if ($hub->GroupActive('GroupPowerFactor')) {
            $hub->SetVarFloat('pf_total', $mb->readFloat32($b, 14)); // Reg 69 (Block B)
            $hub->SetVarFloat('pf_l1', $mb->readFloat32($a, 36));    // Reg 37
            $hub->SetVarFloat('pf_l2', $mb->readFloat32($a, 38));
            $hub->SetVarFloat('pf_l3', $mb->readFloat32($a, 40));
        }
        return true;
    }

    // Energiezähler: Double ab Register 801 (Bezug/Abgabe Tarif 1+2, in Wh).
    // Block-Read 801..816 (16 Register), Offset = Registeradresse − 801.
    public function readSlow($mb, $hub)
    {
        $r = $mb->readHolding(801, 16);
        if ($r === null) {
            return;
        }
        $hub->SetVarEnergyWh('energy_import', $mb->readDouble64($r, 0));  // Reg 801
        $hub->SetVarEnergyWh('energy_export', $mb->readDouble64($r, 8));  // Reg 809
        if ($hub->GroupActive('GroupTariff2')) {
            $hub->SetVarEnergyWh('energy_import_t2', $mb->readDouble64($r, 4));  // Reg 805
            $hub->SetVarEnergyWh('energy_export_t2', $mb->readDouble64($r, 12)); // Reg 813
        }
    }
}

// ---------------------------------------------------------------------------
// MHUB_JanitzaClassicDriver — klassische Janitza-UMG-Registerkarte (19000er-Block)
// Deckt UMG 604, 605-PRO, 509-PRO, 512-PRO, 806, 96PA und 801 ab — alle nutzen
// dieselbe feste Firmware-Karte: Float32-Messgrößen ab Register 19000, Energie
// als Float32 (Wh) bei 19068 (Bezug) / 19076 (Abgabe), Netzqualität (THD) ab
// 19110, Drehfeld 19052. FC 0x03. Ø-Spannung/-Strom werden aus den Phasen
// berechnet (statt aus dem optionalen 19630-Mittelwertblock, den nicht jedes
// Modell dieser Familie führt — z. B. der UMG 96PA nicht).
// ---------------------------------------------------------------------------

class MHUB_JanitzaClassicDriver implements MHUB_MeterDriverInterface
{
    public function getBaseVars()
    {
        return [
            ['power_total',   'Total active power',        'F', 'NRG.Watt',   true,  'total',  'FC3 19026 (Psum3)'],
            ['voltage_avg',   'Average voltage (L-N)',           'F', 'NRG.Volt',   false, 'total',  'FC3 19000/02/04 Ø'],
            ['current_avg',   'Average current',                    'F', 'NRG.Ampere',   false, 'total',  'FC3 19012/14/16 Ø'],
            ['frequency',     'Frequency',                   'F', 'MHB.Hz',  false, 'total',  'FC3 19050'],
            ['energy_import', 'Active energy import',           'F', 'NRG.kWh', true,  'energy', 'FC3 19068 (Wh)'],
            ['energy_export', 'Active energy export',          'F', 'NRG.kWh', true,  'energy', 'FC3 19076 (Wh)'],
            ['connected',     'Connection',                 'B', '~Alert.Reversed', false, 'errors', ''],
        ];
    }

    public function getOptionalGroups()
    {
        return [
            'GroupVoltagePhase' => ['caption' => 'Voltage per phase (L-N, L-L)', 'vars' => [
                ['u_l1_n',  'Voltage L1-N',  'F', 'NRG.Volt', false, 'voltage', 'FC3 19000'],
                ['u_l2_n',  'Voltage L2-N',  'F', 'NRG.Volt', false, 'voltage', 'FC3 19002'],
                ['u_l3_n',  'Voltage L3-N',  'F', 'NRG.Volt', false, 'voltage', 'FC3 19004'],
                ['u_l1_l2', 'Voltage L1-L2', 'F', 'NRG.Volt', false, 'voltage', 'FC3 19006'],
                ['u_l2_l3', 'Voltage L2-L3', 'F', 'NRG.Volt', false, 'voltage', 'FC3 19008'],
                ['u_l3_l1', 'Voltage L3-L1', 'F', 'NRG.Volt', false, 'voltage', 'FC3 19010'],
            ]],
            'GroupCurrentPhase' => ['caption' => 'Current per phase (+ total)', 'vars' => [
                ['i_l1', 'Current L1',       'F', 'NRG.Ampere', false, 'current', 'FC3 19012'],
                ['i_l2', 'Current L2',       'F', 'NRG.Ampere', false, 'current', 'FC3 19014'],
                ['i_l3', 'Current L3',       'F', 'NRG.Ampere', false, 'current', 'FC3 19016'],
                ['i_sum', 'Total current (I1+I2+I3)', 'F', 'NRG.Ampere', false, 'current', 'FC3 19018'],
            ]],
            'GroupPowerPhase' => ['caption' => 'Active power per phase', 'vars' => [
                ['p_l1', 'Active power L1', 'F', 'NRG.Watt', false, 'power', 'FC3 19020'],
                ['p_l2', 'Active power L2', 'F', 'NRG.Watt', false, 'power', 'FC3 19022'],
                ['p_l3', 'Active power L3', 'F', 'NRG.Watt', false, 'power', 'FC3 19024'],
            ]],
            'GroupReactiveApparent' => ['caption' => 'Reactive/apparent power (total + per phase)', 'vars' => [
                ['s_total', 'Total apparent power', 'F', 'MHB.VA',  false, 'power', 'FC3 19034'],
                ['q_total', 'Total reactive power',  'F', 'MHB.var', false, 'power', 'FC3 19042'],
                ['s_l1', 'Apparent power L1', 'F', 'MHB.VA',  false, 'power', 'FC3 19028'],
                ['s_l2', 'Apparent power L2', 'F', 'MHB.VA',  false, 'power', 'FC3 19030'],
                ['s_l3', 'Apparent power L3', 'F', 'MHB.VA',  false, 'power', 'FC3 19032'],
                ['q_l1', 'Reactive power L1',  'F', 'MHB.var', false, 'power', 'FC3 19036'],
                ['q_l2', 'Reactive power L2',  'F', 'MHB.var', false, 'power', 'FC3 19038'],
                ['q_l3', 'Reactive power L3',  'F', 'MHB.var', false, 'power', 'FC3 19040'],
            ]],
            'GroupPowerFactor' => ['caption' => 'Power factor / cos φ', 'vars' => [
                ['pf_total', 'Total power factor', 'F', 'MHB.PF', false, 'total', 'FC3 19636'],
                ['pf_l1', 'cos φ L1', 'F', 'MHB.PF', false, 'total', 'FC3 19044'],
                ['pf_l2', 'cos φ L2', 'F', 'MHB.PF', false, 'total', 'FC3 19046'],
                ['pf_l3', 'cos φ L3', 'F', 'MHB.PF', false, 'total', 'FC3 19048'],
            ]],
            'GroupQuality' => ['caption' => 'Power quality (THD, rotating field)', 'vars' => [
                ['thd_u_l1', 'THD voltage L1', 'F', 'NRG.Percent', false, 'quality', 'FC3 19110'],
                ['thd_u_l2', 'THD voltage L2', 'F', 'NRG.Percent', false, 'quality', 'FC3 19112'],
                ['thd_u_l3', 'THD voltage L3', 'F', 'NRG.Percent', false, 'quality', 'FC3 19114'],
                ['thd_i_l1', 'THD current L1',    'F', 'NRG.Percent', false, 'quality', 'FC3 19116'],
                ['thd_i_l2', 'THD current L2',    'F', 'NRG.Percent', false, 'quality', 'FC3 19118'],
                ['thd_i_l3', 'THD current L3',    'F', 'NRG.Percent', false, 'quality', 'FC3 19120'],
                ['phase_seq', 'Rotating field', 'I', 'MHB.PhaseSeq', false, 'quality', 'FC3 19052'],
            ]],
        ];
    }

    public function getProfiles() { return []; }

    public function getEnumProfiles()
    {
        return [
            'MHB.PhaseSeq' => [
                -1 => ['Counter-clockwise rotating field', 0xFF8000],
                 0 => ['no rotating field',  0x808080],
                 1 => ['Clockwise rotating field', 0x00A000],
            ],
        ];
    }

    // Momentanwerte: mehrere Block-Reads (Messwerte, Mittelwerte, optional THD).
    public function readFast($mb, $hub)
    {
        // Messwertblock 19000..19053, Offset = Registeradresse − 19000.
        $r = $mb->readHolding(19000, 54);
        if ($r === null) {
            $hub->SetVarBool('connected', false);
            return false;
        }
        $hub->SetVarBool('connected', true);

        $hub->SetVarFloat('power_total', $mb->readFloat32($r, 26)); // 19026
        $hub->SetVarFloat('frequency',   $mb->readFloat32($r, 50)); // 19050

        // Ø-Spannung/-Strom aus den Phasenwerten des Messblocks berechnen
        // (19000/02/04 bzw. 19012/14/16) — modellunabhängig verfügbar.
        $hub->SetVarFloat('voltage_avg',
            ($mb->readFloat32($r, 0) + $mb->readFloat32($r, 2) + $mb->readFloat32($r, 4)) / 3.0);
        $hub->SetVarFloat('current_avg',
            ($mb->readFloat32($r, 12) + $mb->readFloat32($r, 14) + $mb->readFloat32($r, 16)) / 3.0);

        if ($hub->GroupActive('GroupVoltagePhase')) {
            $hub->SetVarFloat('u_l1_n',  $mb->readFloat32($r, 0));   // 19000
            $hub->SetVarFloat('u_l2_n',  $mb->readFloat32($r, 2));
            $hub->SetVarFloat('u_l3_n',  $mb->readFloat32($r, 4));
            $hub->SetVarFloat('u_l1_l2', $mb->readFloat32($r, 6));
            $hub->SetVarFloat('u_l2_l3', $mb->readFloat32($r, 8));
            $hub->SetVarFloat('u_l3_l1', $mb->readFloat32($r, 10));
        }
        if ($hub->GroupActive('GroupCurrentPhase')) {
            $hub->SetVarFloat('i_l1',  $mb->readFloat32($r, 12)); // 19012
            $hub->SetVarFloat('i_l2',  $mb->readFloat32($r, 14));
            $hub->SetVarFloat('i_l3',  $mb->readFloat32($r, 16));
            $hub->SetVarFloat('i_sum', $mb->readFloat32($r, 18)); // 19018
        }
        if ($hub->GroupActive('GroupPowerPhase')) {
            $hub->SetVarFloat('p_l1', $mb->readFloat32($r, 20)); // 19020
            $hub->SetVarFloat('p_l2', $mb->readFloat32($r, 22));
            $hub->SetVarFloat('p_l3', $mb->readFloat32($r, 24));
        }
        if ($hub->GroupActive('GroupReactiveApparent')) {
            $hub->SetVarFloat('s_total', $mb->readFloat32($r, 34)); // 19034
            $hub->SetVarFloat('q_total', $mb->readFloat32($r, 42)); // 19042
            $hub->SetVarFloat('s_l1', $mb->readFloat32($r, 28));    // 19028
            $hub->SetVarFloat('s_l2', $mb->readFloat32($r, 30));
            $hub->SetVarFloat('s_l3', $mb->readFloat32($r, 32));
            $hub->SetVarFloat('q_l1', $mb->readFloat32($r, 36));    // 19036
            $hub->SetVarFloat('q_l2', $mb->readFloat32($r, 38));
            $hub->SetVarFloat('q_l3', $mb->readFloat32($r, 40));
        }
        if ($hub->GroupActive('GroupPowerFactor')) {
            $hub->SetVarFloat('pf_l1', $mb->readFloat32($r, 44)); // 19044
            $hub->SetVarFloat('pf_l2', $mb->readFloat32($r, 46));
            $hub->SetVarFloat('pf_l3', $mb->readFloat32($r, 48));
            // Gesamt-Leistungsfaktor liegt im Mittelwertblock (19636). Nicht
            // jedes Modell dieser Familie führt ihn — daher separat und robust
            // gegen Fehler (der UMG 96PA z. B. liefert ihn nicht).
            $pf = $mb->readHolding(19636, 2);
            if ($pf !== null) {
                $hub->SetVarFloat('pf_total', $mb->readFloat32($pf, 0)); // 19636
            }
        }
        if ($hub->GroupActive('GroupQuality')) {
            // Drehfeld: 1=rechts, 0=keins, -1=links (Float, auf Integer runden).
            // „Nicht verfügbar“ (NaN, 0xFFFFFFFF) nicht in eine Ganzzahl wandeln: PHP 8 warnt bei (int)NAN, und eine 0 hieße „keins“ (0.39.1).
            $seq = $mb->readFloat32($r, 52); // 19052
            if (is_finite($seq)) {
                $hub->SetVarInt('phase_seq', (int)round($seq));
            }
        }

        // THD-Block 19110..19121 nur bei aktiver Netzqualitäts-Gruppe lesen.
        if ($hub->GroupActive('GroupQuality')) {
            $q = $mb->readHolding(19110, 12);
            if ($q !== null) {
                $hub->SetVarFloat('thd_u_l1', $mb->readFloat32($q, 0));  // 19110
                $hub->SetVarFloat('thd_u_l2', $mb->readFloat32($q, 2));
                $hub->SetVarFloat('thd_u_l3', $mb->readFloat32($q, 4));
                $hub->SetVarFloat('thd_i_l1', $mb->readFloat32($q, 6));  // 19116
                $hub->SetVarFloat('thd_i_l2', $mb->readFloat32($q, 8));
                $hub->SetVarFloat('thd_i_l3', $mb->readFloat32($q, 10));
            }
        }
        return true;
    }

    // Energie: Float32 in Wh. Bezug 19068, Abgabe 19076. Block-Read 19068..19077.
    public function readSlow($mb, $hub)
    {
        $r = $mb->readHolding(19068, 10);
        if ($r === null) {
            return;
        }
        $hub->SetVarEnergyWh('energy_import', $mb->readFloat32($r, 0)); // 19068
        $hub->SetVarEnergyWh('energy_export', $mb->readFloat32($r, 8)); // 19076
    }
}

// ---------------------------------------------------------------------------
// MHUB_Umg800Driver — Janitza UMG 800 (neue Generation)
// Der UMG 800 hat eine frei konfigurierbare Modbus-Registerkarte; dieser
// Treiber folgt der ausgelieferten Werks-Standardzuordnung (VirtualMeter
// „Group19"). Sie liegt zwar auch im 19000er-Bereich, ist aber ANDERS
// aufgebaut als die klassische Karte: Summen-Wirkleistung 19030, Frequenz
// 19054, Bezug 19072, Abgabe 19080; zwischen 19019 und 19024 liegt eine Lücke.
// Wurde die Modbus-Zuordnung im Gerät geändert, stimmen diese Adressen nicht.
// ---------------------------------------------------------------------------

class MHUB_Umg800Driver implements MHUB_MeterDriverInterface
{
    public function getBaseVars()
    {
        return [
            ['power_total',   'Total active power', 'F', 'NRG.Watt',   true,  'total',  'FC3 19030 (Σ P)'],
            ['voltage_avg',   'Average voltage (L-N)',    'F', 'NRG.Volt',   false, 'total',  'FC3 19000/02/04 Ø'],
            ['current_avg',   'Average current',             'F', 'NRG.Ampere',   false, 'total',  'FC3 19012/14/16 Ø'],
            ['frequency',     'Frequency',            'F', 'MHB.Hz',  false, 'total',  'FC3 19054'],
            ['energy_import', 'Active energy import',    'F', 'NRG.kWh', true,  'energy', 'FC3 19072 (Wh)'],
            ['energy_export', 'Active energy export',   'F', 'NRG.kWh', true,  'energy', 'FC3 19080 (Wh)'],
            ['connected',     'Connection',          'B', '~Alert.Reversed', false, 'errors', ''],
        ];
    }

    public function getOptionalGroups()
    {
        return [
            'GroupVoltagePhase' => ['caption' => 'Voltage per phase (L-N, L-L)', 'vars' => [
                ['u_l1_n',  'Voltage L1-N',  'F', 'NRG.Volt', false, 'voltage', 'FC3 19000'],
                ['u_l2_n',  'Voltage L2-N',  'F', 'NRG.Volt', false, 'voltage', 'FC3 19002'],
                ['u_l3_n',  'Voltage L3-N',  'F', 'NRG.Volt', false, 'voltage', 'FC3 19004'],
                ['u_l1_l2', 'Voltage L1-L2', 'F', 'NRG.Volt', false, 'voltage', 'FC3 19006'],
                ['u_l2_l3', 'Voltage L2-L3', 'F', 'NRG.Volt', false, 'voltage', 'FC3 19008'],
                ['u_l3_l1', 'Voltage L3-L1', 'F', 'NRG.Volt', false, 'voltage', 'FC3 19010'],
            ]],
            'GroupCurrentPhase' => ['caption' => 'Current per phase (+ I4)', 'vars' => [
                ['i_l1',  'Current L1', 'F', 'NRG.Ampere', false, 'current', 'FC3 19012'],
                ['i_l2',  'Current L2', 'F', 'NRG.Ampere', false, 'current', 'FC3 19014'],
                ['i_l3',  'Current L3', 'F', 'NRG.Ampere', false, 'current', 'FC3 19016'],
                ['i_sum', 'Current I4', 'F', 'NRG.Ampere', false, 'current', 'FC3 19018'],
            ]],
            'GroupPowerPhase' => ['caption' => 'Active power per phase', 'vars' => [
                ['p_l1', 'Active power L1', 'F', 'NRG.Watt', false, 'power', 'FC3 19024'],
                ['p_l2', 'Active power L2', 'F', 'NRG.Watt', false, 'power', 'FC3 19026'],
                ['p_l3', 'Active power L3', 'F', 'NRG.Watt', false, 'power', 'FC3 19028'],
            ]],
            'GroupReactiveApparent' => ['caption' => 'Reactive/apparent power (total + per phase)', 'vars' => [
                ['s_total', 'Total apparent power', 'F', 'MHB.VA',  false, 'power', 'FC3 19038'],
                ['q_total', 'Total reactive power',  'F', 'MHB.var', false, 'power', 'FC3 19046'],
                ['s_l1', 'Apparent power L1', 'F', 'MHB.VA',  false, 'power', 'FC3 19032'],
                ['s_l2', 'Apparent power L2', 'F', 'MHB.VA',  false, 'power', 'FC3 19034'],
                ['s_l3', 'Apparent power L3', 'F', 'MHB.VA',  false, 'power', 'FC3 19036'],
                ['q_l1', 'Reactive power L1',  'F', 'MHB.var', false, 'power', 'FC3 19040'],
                ['q_l2', 'Reactive power L2',  'F', 'MHB.var', false, 'power', 'FC3 19042'],
                ['q_l3', 'Reactive power L3',  'F', 'MHB.var', false, 'power', 'FC3 19044'],
            ]],
            'GroupPowerFactor' => ['caption' => 'Power factor / cos φ', 'vars' => [
                ['pf_l1', 'cos φ L1', 'F', 'MHB.PF', false, 'total', 'FC3 19048'],
                ['pf_l2', 'cos φ L2', 'F', 'MHB.PF', false, 'total', 'FC3 19050'],
                ['pf_l3', 'cos φ L3', 'F', 'MHB.PF', false, 'total', 'FC3 19052'],
            ]],
            'GroupQuality' => ['caption' => 'Power quality (THD, rotating field)', 'vars' => [
                ['thd_u_l1', 'THD voltage L1', 'F', 'NRG.Percent', false, 'quality', 'FC3 19114'],
                ['thd_u_l2', 'THD voltage L2', 'F', 'NRG.Percent', false, 'quality', 'FC3 19116'],
                ['thd_u_l3', 'THD voltage L3', 'F', 'NRG.Percent', false, 'quality', 'FC3 19118'],
                ['thd_i_l1', 'THD current L1',    'F', 'NRG.Percent', false, 'quality', 'FC3 19120'],
                ['thd_i_l2', 'THD current L2',    'F', 'NRG.Percent', false, 'quality', 'FC3 19122'],
                ['thd_i_l3', 'THD current L3',    'F', 'NRG.Percent', false, 'quality', 'FC3 19124'],
                ['phase_seq', 'Rotating field', 'I', 'MHB.PhaseSeq', false, 'quality', 'FC3 19056'],
            ]],
        ];
    }

    public function getProfiles() { return []; }

    public function getEnumProfiles()
    {
        return [
            'MHB.PhaseSeq' => [
                -1 => ['Counter-clockwise rotating field', 0xFF8000],
                 0 => ['no rotating field',  0x808080],
                 1 => ['Clockwise rotating field', 0x00A000],
            ],
        ];
    }

    // Zwei lückenfreie Block-Reads: zwischen 19019 (I4) und 19024 (P1) liegen
    // im Werks-Mapping unbelegte Register.
    //   Block A = 19000..19019 (U L-N, U L-L, I1..I4), Offset = Adresse − 19000
    //   Block B = 19024..19057 (P/S/Q/PF, Freq, Drehfeld), Offset = Adresse − 19024
    public function readFast($mb, $hub)
    {
        $a = $mb->readHolding(19000, 20);
        $b = $mb->readHolding(19024, 34);
        if ($a === null || $b === null) {
            $hub->SetVarBool('connected', false);
            return false;
        }
        $hub->SetVarBool('connected', true);

        $hub->SetVarFloat('power_total', $mb->readFloat32($b, 6));  // 19030
        $hub->SetVarFloat('frequency',   $mb->readFloat32($b, 30)); // 19054
        $hub->SetVarFloat('voltage_avg',
            ($mb->readFloat32($a, 0) + $mb->readFloat32($a, 2) + $mb->readFloat32($a, 4)) / 3.0);
        $hub->SetVarFloat('current_avg',
            ($mb->readFloat32($a, 12) + $mb->readFloat32($a, 14) + $mb->readFloat32($a, 16)) / 3.0);

        if ($hub->GroupActive('GroupVoltagePhase')) {
            $hub->SetVarFloat('u_l1_n',  $mb->readFloat32($a, 0));   // 19000
            $hub->SetVarFloat('u_l2_n',  $mb->readFloat32($a, 2));
            $hub->SetVarFloat('u_l3_n',  $mb->readFloat32($a, 4));
            $hub->SetVarFloat('u_l1_l2', $mb->readFloat32($a, 6));   // 19006
            $hub->SetVarFloat('u_l2_l3', $mb->readFloat32($a, 8));
            $hub->SetVarFloat('u_l3_l1', $mb->readFloat32($a, 10));
        }
        if ($hub->GroupActive('GroupCurrentPhase')) {
            $hub->SetVarFloat('i_l1',  $mb->readFloat32($a, 12)); // 19012
            $hub->SetVarFloat('i_l2',  $mb->readFloat32($a, 14));
            $hub->SetVarFloat('i_l3',  $mb->readFloat32($a, 16));
            $hub->SetVarFloat('i_sum', $mb->readFloat32($a, 18)); // 19018 (I4)
        }
        if ($hub->GroupActive('GroupPowerPhase')) {
            $hub->SetVarFloat('p_l1', $mb->readFloat32($b, 0)); // 19024
            $hub->SetVarFloat('p_l2', $mb->readFloat32($b, 2));
            $hub->SetVarFloat('p_l3', $mb->readFloat32($b, 4));
        }
        if ($hub->GroupActive('GroupReactiveApparent')) {
            $hub->SetVarFloat('s_total', $mb->readFloat32($b, 14)); // 19038
            $hub->SetVarFloat('q_total', $mb->readFloat32($b, 22)); // 19046
            $hub->SetVarFloat('s_l1', $mb->readFloat32($b, 8));     // 19032
            $hub->SetVarFloat('s_l2', $mb->readFloat32($b, 10));
            $hub->SetVarFloat('s_l3', $mb->readFloat32($b, 12));
            $hub->SetVarFloat('q_l1', $mb->readFloat32($b, 16));    // 19040
            $hub->SetVarFloat('q_l2', $mb->readFloat32($b, 18));
            $hub->SetVarFloat('q_l3', $mb->readFloat32($b, 20));
        }
        if ($hub->GroupActive('GroupPowerFactor')) {
            $hub->SetVarFloat('pf_l1', $mb->readFloat32($b, 24)); // 19048
            $hub->SetVarFloat('pf_l2', $mb->readFloat32($b, 26));
            $hub->SetVarFloat('pf_l3', $mb->readFloat32($b, 28));
        }
        if ($hub->GroupActive('GroupQuality')) {
            // RotationField ist beim UMG 800 ein (vorzeichenbehafteter) Integer.
            $hub->SetVarInt('phase_seq', $mb->s32($b, 32)); // 19056

            $q = $mb->readHolding(19114, 12);
            if ($q !== null) {
                $hub->SetVarFloat('thd_u_l1', $mb->readFloat32($q, 0));  // 19114
                $hub->SetVarFloat('thd_u_l2', $mb->readFloat32($q, 2));
                $hub->SetVarFloat('thd_u_l3', $mb->readFloat32($q, 4));
                $hub->SetVarFloat('thd_i_l1', $mb->readFloat32($q, 6));  // 19120
                $hub->SetVarFloat('thd_i_l2', $mb->readFloat32($q, 8));
                $hub->SetVarFloat('thd_i_l3', $mb->readFloat32($q, 10));
            }
        }
        return true;
    }

    // Energie: Float32 in Wh. Bezug-Summe 19072, Abgabe-Summe 19080.
    public function readSlow($mb, $hub)
    {
        $r = $mb->readHolding(19072, 10);
        if ($r === null) {
            return;
        }
        $hub->SetVarEnergyWh('energy_import', $mb->readFloat32($r, 0)); // 19072
        $hub->SetVarEnergyWh('energy_export', $mb->readFloat32($r, 8)); // 19080
    }
}

// ---------------------------------------------------------------------------
// MHUB_EastronSdmDriver — Eastron SDM72D-M v2
// FC 0x04 (Input Register), Float32 Big-Endian, Basisadresse 0. Energie in kWh.
// Registerkarte laut IP-Symcon-Forum-Vorlage / Eastron-Handbuch.
// ---------------------------------------------------------------------------

class MHUB_EastronSdmDriver implements MHUB_MeterDriverInterface
{
    public function getBaseVars()
    {
        return [
            ['power_total',   'Total active power', 'F', 'NRG.Watt',   true,  'total',  'FC4 52'],
            ['voltage_avg',   'Average voltage (L-N)',    'F', 'NRG.Volt',   false, 'total',  'FC4 42'],
            ['current_avg',   'Average current',             'F', 'NRG.Ampere',   false, 'total',  'FC4 46'],
            ['frequency',     'Frequency',            'F', 'MHB.Hz',  false, 'total',  'FC4 70'],
            ['energy_import', 'Active energy import',    'F', 'NRG.kWh', true,  'energy', 'FC4 72 (kWh)'],
            ['energy_export', 'Active energy export',   'F', 'NRG.kWh', true,  'energy', 'FC4 74 (kWh)'],
            ['connected',     'Connection',          'B', '~Alert.Reversed', false, 'errors', ''],
        ];
    }

    public function getOptionalGroups()
    {
        return [
            'GroupVoltagePhase' => ['caption' => 'Voltage per phase (L-N, L-L)', 'vars' => [
                ['u_l1_n',  'Voltage L1-N',  'F', 'NRG.Volt', false, 'voltage', 'FC4 0'],
                ['u_l2_n',  'Voltage L2-N',  'F', 'NRG.Volt', false, 'voltage', 'FC4 2'],
                ['u_l3_n',  'Voltage L3-N',  'F', 'NRG.Volt', false, 'voltage', 'FC4 4'],
                ['u_l1_l2', 'Voltage L1-L2', 'F', 'NRG.Volt', false, 'voltage', 'FC4 200'],
                ['u_l2_l3', 'Voltage L2-L3', 'F', 'NRG.Volt', false, 'voltage', 'FC4 202'],
                ['u_l3_l1', 'Voltage L3-L1', 'F', 'NRG.Volt', false, 'voltage', 'FC4 204'],
            ]],
            'GroupCurrentPhase' => ['caption' => 'Current per phase (+ neutral)', 'vars' => [
                ['i_l1', 'Current L1',           'F', 'NRG.Ampere', false, 'current', 'FC4 6'],
                ['i_l2', 'Current L2',           'F', 'NRG.Ampere', false, 'current', 'FC4 8'],
                ['i_l3', 'Current L3',           'F', 'NRG.Ampere', false, 'current', 'FC4 10'],
                ['i_n',  'Neutralleiterstrom', 'F', 'NRG.Ampere', false, 'current', 'FC4 224'],
            ]],
            'GroupPowerPhase' => ['caption' => 'Active power per phase', 'vars' => [
                ['p_l1', 'Active power L1', 'F', 'NRG.Watt', false, 'power', 'FC4 12'],
                ['p_l2', 'Active power L2', 'F', 'NRG.Watt', false, 'power', 'FC4 14'],
                ['p_l3', 'Active power L3', 'F', 'NRG.Watt', false, 'power', 'FC4 16'],
            ]],
            'GroupReactiveApparent' => ['caption' => 'Reactive/apparent power (total + per phase)', 'vars' => [
                ['s_total', 'Total apparent power', 'F', 'MHB.VA',  false, 'power', 'FC4 56'],
                ['q_total', 'Total reactive power',  'F', 'MHB.var', false, 'power', 'FC4 60'],
                ['s_l1', 'Apparent power L1', 'F', 'MHB.VA',  false, 'power', 'FC4 18'],
                ['s_l2', 'Apparent power L2', 'F', 'MHB.VA',  false, 'power', 'FC4 20'],
                ['s_l3', 'Apparent power L3', 'F', 'MHB.VA',  false, 'power', 'FC4 22'],
                ['q_l1', 'Reactive power L1',  'F', 'MHB.var', false, 'power', 'FC4 24'],
                ['q_l2', 'Reactive power L2',  'F', 'MHB.var', false, 'power', 'FC4 26'],
                ['q_l3', 'Reactive power L3',  'F', 'MHB.var', false, 'power', 'FC4 28'],
            ]],
            'GroupPowerFactor' => ['caption' => 'Power factor', 'vars' => [
                ['pf_total', 'Total power factor', 'F', 'MHB.PF', false, 'total', 'FC4 62'],
                ['pf_l1', 'Power factor L1', 'F', 'MHB.PF', false, 'total', 'FC4 30'],
                ['pf_l2', 'Power factor L2', 'F', 'MHB.PF', false, 'total', 'FC4 32'],
                ['pf_l3', 'Power factor L3', 'F', 'MHB.PF', false, 'total', 'FC4 34'],
            ]],
        ];
    }

    public function getProfiles()    { return []; }
    public function getEnumProfiles(){ return []; }

    public function readFast($mb, $hub)
    {
        $a = $mb->readInput(0, 41);   // 0..40  (U/I/P/S/Q/PF je Phase)
        $b = $mb->readInput(42, 22);  // 42..63 (Ø + Summenwerte)
        if ($a === null || $b === null) {
            $hub->SetVarBool('connected', false);
            return false;
        }
        $hub->SetVarBool('connected', true);

        $hub->SetVarFloat('power_total', $mb->readFloat32($b, 10)); // 52
        $hub->SetVarFloat('voltage_avg', $mb->readFloat32($b, 0));  // 42
        $hub->SetVarFloat('current_avg', $mb->readFloat32($b, 4));  // 46

        if ($hub->GroupActive('GroupVoltagePhase')) {
            $hub->SetVarFloat('u_l1_n', $mb->readFloat32($a, 0));
            $hub->SetVarFloat('u_l2_n', $mb->readFloat32($a, 2));
            $hub->SetVarFloat('u_l3_n', $mb->readFloat32($a, 4));
            $ll = $mb->readInput(200, 6); // 200..205 (L-L Spannungen)
            if ($ll !== null) {
                $hub->SetVarFloat('u_l1_l2', $mb->readFloat32($ll, 0));
                $hub->SetVarFloat('u_l2_l3', $mb->readFloat32($ll, 2));
                $hub->SetVarFloat('u_l3_l1', $mb->readFloat32($ll, 4));
            }
        }
        if ($hub->GroupActive('GroupCurrentPhase')) {
            $hub->SetVarFloat('i_l1', $mb->readFloat32($a, 6));
            $hub->SetVarFloat('i_l2', $mb->readFloat32($a, 8));
            $hub->SetVarFloat('i_l3', $mb->readFloat32($a, 10));
            $nn = $mb->readInput(224, 2); // 224 Neutralleiterstrom
            if ($nn !== null) {
                $hub->SetVarFloat('i_n', $mb->readFloat32($nn, 0));
            }
        }
        if ($hub->GroupActive('GroupPowerPhase')) {
            $hub->SetVarFloat('p_l1', $mb->readFloat32($a, 12));
            $hub->SetVarFloat('p_l2', $mb->readFloat32($a, 14));
            $hub->SetVarFloat('p_l3', $mb->readFloat32($a, 16));
        }
        if ($hub->GroupActive('GroupReactiveApparent')) {
            $hub->SetVarFloat('s_total', $mb->readFloat32($b, 14)); // 56
            $hub->SetVarFloat('q_total', $mb->readFloat32($b, 18)); // 60
            $hub->SetVarFloat('s_l1', $mb->readFloat32($a, 18));
            $hub->SetVarFloat('s_l2', $mb->readFloat32($a, 20));
            $hub->SetVarFloat('s_l3', $mb->readFloat32($a, 22));
            $hub->SetVarFloat('q_l1', $mb->readFloat32($a, 24));
            $hub->SetVarFloat('q_l2', $mb->readFloat32($a, 26));
            $hub->SetVarFloat('q_l3', $mb->readFloat32($a, 28));
        }
        if ($hub->GroupActive('GroupPowerFactor')) {
            $hub->SetVarFloat('pf_total', $mb->readFloat32($b, 20)); // 62
            $hub->SetVarFloat('pf_l1', $mb->readFloat32($a, 30));
            $hub->SetVarFloat('pf_l2', $mb->readFloat32($a, 32));
            $hub->SetVarFloat('pf_l3', $mb->readFloat32($a, 34));
        }

        $f = $mb->readInput(70, 2); // 70 Frequenz
        if ($f !== null) {
            $hub->SetVarFloat('frequency', $mb->readFloat32($f, 0));
        }
        return true;
    }

    public function readSlow($mb, $hub)
    {
        $r = $mb->readInput(72, 4); // 72 Bezug, 74 Abgabe (kWh)
        if ($r === null) {
            return;
        }
        $hub->SetVarEnergykWh('energy_import', $mb->readFloat32($r, 0));
        $hub->SetVarEnergykWh('energy_export', $mb->readFloat32($r, 2));
    }
}

// ---------------------------------------------------------------------------
// MHUB_EastronSdmSinglePhaseDriver — Eastron SDM120 / SDM220 / SDM230 (einphasig)
// FC 0x04 (Input Register), Float32 Big-Endian, Energie in kWh. Reine
// RS485-Geräte (Modbus RTU) — im Verbund über die Symbox-Brücke oder ein
// RTU/TCP-Gateway. Ab Werk Modbus-Adresse 1.
//
// Registerkarte (Wire-Adresse = Doku − 30001): Spannung 0, Strom 6, Wirkleistung
// 12, Scheinleistung 18, Blindleistung 24, Leistungsfaktor 30, Frequenz 70,
// Bezug 72, Abgabe 74. Gegen drei unabhängige Quellen gegengelesen: nmakel/
// sdm_modbus (SDM120, SDM230), evcc (SDM120, SDM220/230) und volkszaehler/mbmd
// (SDM120, SDM220, SDM230) — alle drei Geräte teilen dieselbe Karte. Anders als
// beim dreiphasigen SDM630 gibt es KEINE Summenregister (52 …): die Wirkleistung
// steht auf 12. Jede Größe wird einzeln gelesen (je 2 Register), wie in allen
// drei Quellen — die Register dazwischen sind nicht belegt, ein Blocklesen darüber
// riskiert „Illegal Data Address" für die ganze Anfrage.
// An echter Hardware bestätigt: ein Forum-Tester meldete am 20.09.2026, dass SDM120, SDM220 und
// SDM230 alle funktionieren.
// ---------------------------------------------------------------------------

class MHUB_EastronSdmSinglePhaseDriver implements MHUB_MeterDriverInterface
{
    public function getBaseVars()
    {
        return [
            ['power_total',   'Active power',        'F', 'NRG.Watt',   true,  'total',  'FC4 12'],
            ['voltage_avg',   'Voltage (L-N)',      'F', 'NRG.Volt',   false, 'total',  'FC4 0'],
            ['current_avg',   'Current',               'F', 'NRG.Ampere', false, 'total',  'FC4 6'],
            ['frequency',     'Frequency',            'F', 'MHB.Hz',     false, 'total',  'FC4 70'],
            ['energy_import', 'Active energy import',    'F', 'NRG.kWh',    true,  'energy', 'FC4 72 (kWh)'],
            ['energy_export', 'Active energy export',   'F', 'NRG.kWh',    true,  'energy', 'FC4 74 (kWh)'],
            ['connected',     'Connection',          'B', '~Alert.Reversed', false, 'errors', ''],
        ];
    }

    public function getOptionalGroups()
    {
        return [
            'GroupReactiveApparent' => ['caption' => 'Reactive/apparent power', 'vars' => [
                ['s_total', 'Apparent power', 'F', 'MHB.VA',  false, 'power', 'FC4 18'],
                ['q_total', 'Reactive power',  'F', 'MHB.var', false, 'power', 'FC4 24'],
            ]],
            'GroupPowerFactor' => ['caption' => 'Power factor', 'vars' => [
                ['pf_total', 'Power factor', 'F', 'MHB.PF', false, 'total', 'FC4 30'],
            ]],
        ];
    }

    public function getProfiles()    { return []; }
    public function getEnumProfiles(){ return []; }

    public function readFast($mb, $hub)
    {
        $p = $mb->readInput(12, 2);
        if ($p === null) {
            $hub->SetVarBool('connected', false);
            return false;
        }
        $hub->SetVarBool('connected', true);
        $hub->SetVarFloat('power_total', $mb->readFloat32($p, 0));

        foreach ([['voltage_avg', 0], ['current_avg', 6], ['frequency', 70]] as [$ident, $reg]) {
            $r = $mb->readInput($reg, 2);
            if ($r !== null) {
                $hub->SetVarFloat($ident, $mb->readFloat32($r, 0));
            }
        }
        if ($hub->GroupActive('GroupReactiveApparent')) {
            foreach ([['s_total', 18], ['q_total', 24]] as [$ident, $reg]) {
                $r = $mb->readInput($reg, 2);
                if ($r !== null) {
                    $hub->SetVarFloat($ident, $mb->readFloat32($r, 0));
                }
            }
        }
        if ($hub->GroupActive('GroupPowerFactor')) {
            $r = $mb->readInput(30, 2);
            if ($r !== null) {
                $hub->SetVarFloat('pf_total', $mb->readFloat32($r, 0));
            }
        }
        return true;
    }

    public function readSlow($mb, $hub)
    {
        foreach ([['energy_import', 72], ['energy_export', 74]] as [$ident, $reg]) {
            $r = $mb->readInput($reg, 2);
            if ($r !== null) {
                $hub->SetVarEnergykWh($ident, $mb->readFloat32($r, 0));
            }
        }
    }
}

// ---------------------------------------------------------------------------
// MHUB_WhatWattDriver — WhatWatt Smart Meter
// FC 0x04, Float32 (Momentanwerte, Energie-Summen) + Double (Tarif-Energie),
// Big-Endian. Wirkleistung getrennt als Bezug (501) und Abgabe (505) →
// Gesamt = Bezug − Abgabe. Keine Frequenz in der Vorlage.
// ---------------------------------------------------------------------------

class MHUB_WhatWattDriver implements MHUB_MeterDriverInterface
{
    public function getBaseVars()
    {
        return [
            ['power_total',   'Total active power', 'F', 'NRG.Watt',   true,  'total',  'FC4 501−505'],
            ['voltage_avg',   'Average voltage',          'F', 'NRG.Volt',   false, 'total',  'FC4 1/3/5 Ø'],
            ['current_avg',   'Average current',             'F', 'NRG.Ampere',   false, 'total',  'FC4 13/15/17 Ø'],
            ['energy_import', 'Active energy import',    'F', 'NRG.kWh', true,  'energy', 'FC4 549 (Wh)'],
            ['energy_export', 'Active energy export',   'F', 'NRG.kWh', true,  'energy', 'FC4 553 (Wh)'],
            ['connected',     'Connection',          'B', '~Alert.Reversed', false, 'errors', ''],
        ];
    }

    public function getOptionalGroups()
    {
        return [
            'GroupVoltagePhase' => ['caption' => 'Voltage per phase', 'vars' => [
                ['u_l1_n', 'Voltage L1', 'F', 'NRG.Volt', false, 'voltage', 'FC4 1'],
                ['u_l2_n', 'Voltage L2', 'F', 'NRG.Volt', false, 'voltage', 'FC4 3'],
                ['u_l3_n', 'Voltage L3', 'F', 'NRG.Volt', false, 'voltage', 'FC4 5'],
            ]],
            'GroupCurrentPhase' => ['caption' => 'Current per phase', 'vars' => [
                ['i_l1', 'Current L1', 'F', 'NRG.Ampere', false, 'current', 'FC4 13'],
                ['i_l2', 'Current L2', 'F', 'NRG.Ampere', false, 'current', 'FC4 15'],
                ['i_l3', 'Current L3', 'F', 'NRG.Ampere', false, 'current', 'FC4 17'],
            ]],
            'GroupPowerPhase' => ['caption' => 'Active power per phase', 'vars' => [
                ['p_l1', 'Active power L1', 'F', 'NRG.Watt', false, 'power', 'FC4 25'],
                ['p_l2', 'Active power L2', 'F', 'NRG.Watt', false, 'power', 'FC4 27'],
                ['p_l3', 'Active power L3', 'F', 'NRG.Watt', false, 'power', 'FC4 29'],
            ]],
            'GroupTariff2' => ['caption' => 'Energy by tariff (T1/T2)', 'vars' => [
                ['energy_import_t1', 'Import tariff 1',  'F', 'NRG.kWh', true, 'energy', 'FC4 801 (Wh)'],
                ['energy_import_t2', 'Import tariff 2',  'F', 'NRG.kWh', true, 'energy', 'FC4 805 (Wh)'],
                ['energy_export_t1', 'Export tariff 1', 'F', 'NRG.kWh', true, 'energy', 'FC4 809 (Wh)'],
                ['energy_export_t2', 'Export tariff 2', 'F', 'NRG.kWh', true, 'energy', 'FC4 813 (Wh)'],
            ]],
        ];
    }

    public function getProfiles()    { return []; }
    public function getEnumProfiles(){ return []; }

    public function readFast($mb, $hub)
    {
        $a = $mb->readInput(1, 30);   // 1..30 (U 1/3/5, I 13/15/17, P 25/27/29)
        $p = $mb->readInput(501, 8);  // 501 Bezug-Leistung, 505 Abgabe-Leistung
        if ($a === null || $p === null) {
            $hub->SetVarBool('connected', false);
            return false;
        }
        $hub->SetVarBool('connected', true);

        $imp = $mb->readFloat32($p, 0); // 501
        $exp = $mb->readFloat32($p, 4); // 505
        $hub->SetVarFloat('power_total', $imp - $exp);
        $hub->SetVarFloat('voltage_avg',
            ($mb->readFloat32($a, 0) + $mb->readFloat32($a, 2) + $mb->readFloat32($a, 4)) / 3.0);
        $hub->SetVarFloat('current_avg',
            ($mb->readFloat32($a, 12) + $mb->readFloat32($a, 14) + $mb->readFloat32($a, 16)) / 3.0);

        if ($hub->GroupActive('GroupVoltagePhase')) {
            $hub->SetVarFloat('u_l1_n', $mb->readFloat32($a, 0));
            $hub->SetVarFloat('u_l2_n', $mb->readFloat32($a, 2));
            $hub->SetVarFloat('u_l3_n', $mb->readFloat32($a, 4));
        }
        if ($hub->GroupActive('GroupCurrentPhase')) {
            $hub->SetVarFloat('i_l1', $mb->readFloat32($a, 12));
            $hub->SetVarFloat('i_l2', $mb->readFloat32($a, 14));
            $hub->SetVarFloat('i_l3', $mb->readFloat32($a, 16));
        }
        if ($hub->GroupActive('GroupPowerPhase')) {
            $hub->SetVarFloat('p_l1', $mb->readFloat32($a, 24)); // 25
            $hub->SetVarFloat('p_l2', $mb->readFloat32($a, 26));
            $hub->SetVarFloat('p_l3', $mb->readFloat32($a, 28));
        }
        return true;
    }

    public function readSlow($mb, $hub)
    {
        $e = $mb->readInput(549, 6); // 549 Bezug, 553 Abgabe (Wh)
        if ($e !== null) {
            $hub->SetVarEnergyWh('energy_import', $mb->readFloat32($e, 0));
            $hub->SetVarEnergyWh('energy_export', $mb->readFloat32($e, 4));
        }
        if ($hub->GroupActive('GroupTariff2')) {
            $t = $mb->readInput(801, 16); // Doubles 801/805/809/813
            if ($t !== null) {
                $hub->SetVarEnergyWh('energy_import_t1', $mb->readDouble64($t, 0));
                $hub->SetVarEnergyWh('energy_import_t2', $mb->readDouble64($t, 4));
                $hub->SetVarEnergyWh('energy_export_t1', $mb->readDouble64($t, 8));
                $hub->SetVarEnergyWh('energy_export_t2', $mb->readDouble64($t, 12));
            }
        }
    }
}

// ---------------------------------------------------------------------------
// MHUB_PhoenixEem375Driver — Phoenix Contact EEM-EM375
// FC 0x04, Float32 Big-Endian, Basisadresse 4096. Nur Bezugsenergie (Wh).
// ---------------------------------------------------------------------------

class MHUB_PhoenixEem375Driver implements MHUB_MeterDriverInterface
{
    public function getBaseVars()
    {
        return [
            ['power_total',   'Total active power', 'F', 'NRG.Watt',   true,  'total',  'FC4 4134'],
            ['voltage_avg',   'Average voltage (L-N)',    'F', 'NRG.Volt',   false, 'total',  'FC4 4096/98/100 Ø'],
            ['current_avg',   'Average current',             'F', 'NRG.Ampere',   false, 'total',  'FC4 4110/12/14 Ø'],
            ['energy_import', 'Active energy import',    'F', 'NRG.kWh', true,  'energy', 'FC4 4358 (Wh)'],
            ['connected',     'Connection',          'B', '~Alert.Reversed', false, 'errors', ''],
        ];
    }

    public function getOptionalGroups()
    {
        return [
            'GroupVoltagePhase' => ['caption' => 'Voltage per phase (L-N)', 'vars' => [
                ['u_l1_n', 'Voltage L1-N', 'F', 'NRG.Volt', false, 'voltage', 'FC4 4096'],
                ['u_l2_n', 'Voltage L2-N', 'F', 'NRG.Volt', false, 'voltage', 'FC4 4098'],
                ['u_l3_n', 'Voltage L3-N', 'F', 'NRG.Volt', false, 'voltage', 'FC4 4100'],
            ]],
            'GroupCurrentPhase' => ['caption' => 'Current per phase', 'vars' => [
                ['i_l1', 'Current I1', 'F', 'NRG.Ampere', false, 'current', 'FC4 4110'],
                ['i_l2', 'Current I2', 'F', 'NRG.Ampere', false, 'current', 'FC4 4112'],
                ['i_l3', 'Current I3', 'F', 'NRG.Ampere', false, 'current', 'FC4 4114'],
            ]],
            'GroupPowerPhase' => ['caption' => 'Active power per phase', 'vars' => [
                ['p_l1', 'Active power L1', 'F', 'NRG.Watt', false, 'power', 'FC4 4128'],
                ['p_l2', 'Active power L2', 'F', 'NRG.Watt', false, 'power', 'FC4 4130'],
                ['p_l3', 'Active power L3', 'F', 'NRG.Watt', false, 'power', 'FC4 4132'],
            ]],
        ];
    }

    public function getProfiles()    { return []; }
    public function getEnumProfiles(){ return []; }

    public function readFast($mb, $hub)
    {
        $a = $mb->readInput(4096, 40); // 4096..4135
        if ($a === null) {
            $hub->SetVarBool('connected', false);
            return false;
        }
        $hub->SetVarBool('connected', true);

        $hub->SetVarFloat('power_total', $mb->readFloat32($a, 38)); // 4134
        $hub->SetVarFloat('voltage_avg',
            ($mb->readFloat32($a, 0) + $mb->readFloat32($a, 2) + $mb->readFloat32($a, 4)) / 3.0);
        $hub->SetVarFloat('current_avg',
            ($mb->readFloat32($a, 14) + $mb->readFloat32($a, 16) + $mb->readFloat32($a, 18)) / 3.0);

        if ($hub->GroupActive('GroupVoltagePhase')) {
            $hub->SetVarFloat('u_l1_n', $mb->readFloat32($a, 0));
            $hub->SetVarFloat('u_l2_n', $mb->readFloat32($a, 2));
            $hub->SetVarFloat('u_l3_n', $mb->readFloat32($a, 4));
        }
        if ($hub->GroupActive('GroupCurrentPhase')) {
            $hub->SetVarFloat('i_l1', $mb->readFloat32($a, 14));
            $hub->SetVarFloat('i_l2', $mb->readFloat32($a, 16));
            $hub->SetVarFloat('i_l3', $mb->readFloat32($a, 18));
        }
        if ($hub->GroupActive('GroupPowerPhase')) {
            $hub->SetVarFloat('p_l1', $mb->readFloat32($a, 32));
            $hub->SetVarFloat('p_l2', $mb->readFloat32($a, 34));
            $hub->SetVarFloat('p_l3', $mb->readFloat32($a, 36));
        }
        return true;
    }

    public function readSlow($mb, $hub)
    {
        $r = $mb->readInput(4358, 2); // Bezugsenergie (Wh)
        if ($r !== null) {
            $hub->SetVarEnergyWh('energy_import', $mb->readFloat32($r, 0));
        }
    }
}

// ---------------------------------------------------------------------------
// MHUB_PhoenixEemXmDriver — Phoenix Contact EEM-XM (xMxxx-Reihe)
// FC 0x04, Float32, Basisadresse 32774. Anordnung weicht vom EM375 ab; einige
// XM-Geräte liefern die Wörter getauscht — ggf. den WordSwap-Schalter nutzen.
// ---------------------------------------------------------------------------

class MHUB_PhoenixEemXmDriver implements MHUB_MeterDriverInterface
{
    public function getBaseVars()
    {
        return [
            ['power_total',   'Total active power', 'F', 'NRG.Watt',   true,  'total',  'FC4 32790'],
            ['voltage_avg',   'Average voltage (L-N)',    'F', 'NRG.Volt',   false, 'total',  'FC4 32774/76/78 Ø'],
            ['current_avg',   'Average current',             'F', 'NRG.Ampere',   false, 'total',  'FC4 32782/84/86 Ø'],
            ['energy_import', 'Active energy import',    'F', 'NRG.kWh', true,  'energy', 'FC4 37630 (Wh)'],
            ['connected',     'Connection',          'B', '~Alert.Reversed', false, 'errors', ''],
        ];
    }

    public function getOptionalGroups()
    {
        return [
            'GroupVoltagePhase' => ['caption' => 'Voltage per phase (L-N)', 'vars' => [
                ['u_l1_n', 'Voltage L1-N', 'F', 'NRG.Volt', false, 'voltage', 'FC4 32774'],
                ['u_l2_n', 'Voltage L2-N', 'F', 'NRG.Volt', false, 'voltage', 'FC4 32776'],
                ['u_l3_n', 'Voltage L3-N', 'F', 'NRG.Volt', false, 'voltage', 'FC4 32778'],
            ]],
            'GroupCurrentPhase' => ['caption' => 'Current per phase', 'vars' => [
                ['i_l1', 'Current I1', 'F', 'NRG.Ampere', false, 'current', 'FC4 32782'],
                ['i_l2', 'Current I2', 'F', 'NRG.Ampere', false, 'current', 'FC4 32784'],
                ['i_l3', 'Current I3', 'F', 'NRG.Ampere', false, 'current', 'FC4 32786'],
            ]],
            'GroupPowerPhase' => ['caption' => 'Active power per phase', 'vars' => [
                ['p_l1', 'Active power L1', 'F', 'NRG.Watt', false, 'power', 'FC4 32798'],
                ['p_l2', 'Active power L2', 'F', 'NRG.Watt', false, 'power', 'FC4 32800'],
                ['p_l3', 'Active power L3', 'F', 'NRG.Watt', false, 'power', 'FC4 32802'],
            ]],
        ];
    }

    public function getProfiles()    { return []; }
    public function getEnumProfiles(){ return []; }

    public function readFast($mb, $hub)
    {
        $a = $mb->readInput(32774, 30); // 32774..32803
        if ($a === null) {
            $hub->SetVarBool('connected', false);
            return false;
        }
        $hub->SetVarBool('connected', true);

        $hub->SetVarFloat('power_total', $mb->readFloat32($a, 16)); // 32790
        $hub->SetVarFloat('voltage_avg',
            ($mb->readFloat32($a, 0) + $mb->readFloat32($a, 2) + $mb->readFloat32($a, 4)) / 3.0);
        $hub->SetVarFloat('current_avg',
            ($mb->readFloat32($a, 8) + $mb->readFloat32($a, 10) + $mb->readFloat32($a, 12)) / 3.0);

        if ($hub->GroupActive('GroupVoltagePhase')) {
            $hub->SetVarFloat('u_l1_n', $mb->readFloat32($a, 0));
            $hub->SetVarFloat('u_l2_n', $mb->readFloat32($a, 2));
            $hub->SetVarFloat('u_l3_n', $mb->readFloat32($a, 4));
        }
        if ($hub->GroupActive('GroupCurrentPhase')) {
            $hub->SetVarFloat('i_l1', $mb->readFloat32($a, 8));
            $hub->SetVarFloat('i_l2', $mb->readFloat32($a, 10));
            $hub->SetVarFloat('i_l3', $mb->readFloat32($a, 12));
        }
        if ($hub->GroupActive('GroupPowerPhase')) {
            $hub->SetVarFloat('p_l1', $mb->readFloat32($a, 24)); // 32798
            $hub->SetVarFloat('p_l2', $mb->readFloat32($a, 26));
            $hub->SetVarFloat('p_l3', $mb->readFloat32($a, 28));
        }
        return true;
    }

    public function readSlow($mb, $hub)
    {
        $r = $mb->readInput(37630, 2); // Bezugsenergie (Wh)
        if ($r !== null) {
            $hub->SetVarEnergyWh('energy_import', $mb->readFloat32($r, 0));
        }
    }
}

// ---------------------------------------------------------------------------
// MHUB_CarloGavazziDriver — Carlo Gavazzi EM24 / EM300 / ET340
// FC 0x04, Int32 mit getauschter Wortreihenfolge (CDAB), Skalierung:
// U ×0,1 V · I ×0,001 A · P ×0,1 W · f ×0,1 Hz · Energie ×0,1 kWh.
// Registerkarte nach OpenEMS (io.openems.edge.meter.carlo.gavazzi.em300).
// ---------------------------------------------------------------------------

class MHUB_CarloGavazziDriver implements MHUB_MeterDriverInterface
{
    public function getBaseVars()
    {
        return [
            ['power_total',   'Total active power', 'F', 'NRG.Watt',   true,  'total',  'FC4 40 (×0,1)'],
            ['voltage_avg',   'Average voltage (L-N)',    'F', 'NRG.Volt',   false, 'total',  'FC4 0/2/4 Ø'],
            ['current_avg',   'Average current',             'F', 'NRG.Ampere',   false, 'total',  'FC4 12/14/16 Ø'],
            ['frequency',     'Frequency',            'F', 'MHB.Hz',  false, 'total',  'FC4 51 (×0,1)'],
            ['energy_import', 'Active energy import',    'F', 'NRG.kWh', true,  'energy', 'FC4 52 (×0,1 kWh)'],
            ['energy_export', 'Active energy export',   'F', 'NRG.kWh', true,  'energy', 'FC4 78 (×0,1 kWh)'],
            ['connected',     'Connection',          'B', '~Alert.Reversed', false, 'errors', ''],
        ];
    }

    public function getOptionalGroups()
    {
        return [
            'GroupVoltagePhase' => ['caption' => 'Voltage per phase (L-N)', 'vars' => [
                ['u_l1_n', 'Voltage L1-N', 'F', 'NRG.Volt', false, 'voltage', 'FC4 0'],
                ['u_l2_n', 'Voltage L2-N', 'F', 'NRG.Volt', false, 'voltage', 'FC4 2'],
                ['u_l3_n', 'Voltage L3-N', 'F', 'NRG.Volt', false, 'voltage', 'FC4 4'],
            ]],
            'GroupCurrentPhase' => ['caption' => 'Current per phase', 'vars' => [
                ['i_l1', 'Current L1', 'F', 'NRG.Ampere', false, 'current', 'FC4 12'],
                ['i_l2', 'Current L2', 'F', 'NRG.Ampere', false, 'current', 'FC4 14'],
                ['i_l3', 'Current L3', 'F', 'NRG.Ampere', false, 'current', 'FC4 16'],
            ]],
            'GroupPowerPhase' => ['caption' => 'Active power per phase', 'vars' => [
                ['p_l1', 'Active power L1', 'F', 'NRG.Watt', false, 'power', 'FC4 18'],
                ['p_l2', 'Active power L2', 'F', 'NRG.Watt', false, 'power', 'FC4 20'],
                ['p_l3', 'Active power L3', 'F', 'NRG.Watt', false, 'power', 'FC4 22'],
            ]],
            'GroupReactiveApparent' => ['caption' => 'Reactive/apparent power (total + per phase)', 'vars' => [
                ['s_total', 'Total apparent power', 'F', 'MHB.VA',  false, 'power', 'FC4 42'],
                ['q_total', 'Total reactive power',  'F', 'MHB.var', false, 'power', 'FC4 44'],
                ['s_l1', 'Apparent power L1', 'F', 'MHB.VA',  false, 'power', 'FC4 24'],
                ['s_l2', 'Apparent power L2', 'F', 'MHB.VA',  false, 'power', 'FC4 26'],
                ['s_l3', 'Apparent power L3', 'F', 'MHB.VA',  false, 'power', 'FC4 28'],
                ['q_l1', 'Reactive power L1',  'F', 'MHB.var', false, 'power', 'FC4 30'],
                ['q_l2', 'Reactive power L2',  'F', 'MHB.var', false, 'power', 'FC4 32'],
                ['q_l3', 'Reactive power L3',  'F', 'MHB.var', false, 'power', 'FC4 34'],
            ]],
        ];
    }

    public function getProfiles()    { return []; }
    public function getEnumProfiles(){ return []; }

    public function readFast($mb, $hub)
    {
        $a = $mb->readInput(0, 46);   // 0..45 (U/I/P/S/Q je Phase + Summen)
        $b = $mb->readInput(51, 3);   // 51 Frequenz (u16)
        if ($a === null || $b === null) {
            $hub->SetVarBool('connected', false);
            return false;
        }
        $hub->SetVarBool('connected', true);

        $hub->SetVarFloat('power_total', $mb->s32sw($a, 40) * 0.1); // 40
        $hub->SetVarFloat('voltage_avg',
            ($mb->s32sw($a, 0) + $mb->s32sw($a, 2) + $mb->s32sw($a, 4)) * 0.1 / 3.0);
        $hub->SetVarFloat('current_avg',
            ($mb->s32sw($a, 12) + $mb->s32sw($a, 14) + $mb->s32sw($a, 16)) * 0.001 / 3.0);
        $hub->SetVarFloat('frequency', $mb->u16($b, 0) * 0.1); // 51

        if ($hub->GroupActive('GroupVoltagePhase')) {
            $hub->SetVarFloat('u_l1_n', $mb->s32sw($a, 0) * 0.1);
            $hub->SetVarFloat('u_l2_n', $mb->s32sw($a, 2) * 0.1);
            $hub->SetVarFloat('u_l3_n', $mb->s32sw($a, 4) * 0.1);
        }
        if ($hub->GroupActive('GroupCurrentPhase')) {
            $hub->SetVarFloat('i_l1', $mb->s32sw($a, 12) * 0.001);
            $hub->SetVarFloat('i_l2', $mb->s32sw($a, 14) * 0.001);
            $hub->SetVarFloat('i_l3', $mb->s32sw($a, 16) * 0.001);
        }
        if ($hub->GroupActive('GroupPowerPhase')) {
            $hub->SetVarFloat('p_l1', $mb->s32sw($a, 18) * 0.1);
            $hub->SetVarFloat('p_l2', $mb->s32sw($a, 20) * 0.1);
            $hub->SetVarFloat('p_l3', $mb->s32sw($a, 22) * 0.1);
        }
        if ($hub->GroupActive('GroupReactiveApparent')) {
            $hub->SetVarFloat('s_total', $mb->s32sw($a, 42) * 0.1);
            $hub->SetVarFloat('q_total', $mb->s32sw($a, 44) * 0.1);
            $hub->SetVarFloat('s_l1', $mb->s32sw($a, 24) * 0.1);
            $hub->SetVarFloat('s_l2', $mb->s32sw($a, 26) * 0.1);
            $hub->SetVarFloat('s_l3', $mb->s32sw($a, 28) * 0.1);
            $hub->SetVarFloat('q_l1', $mb->s32sw($a, 30) * 0.1);
            $hub->SetVarFloat('q_l2', $mb->s32sw($a, 32) * 0.1);
            $hub->SetVarFloat('q_l3', $mb->s32sw($a, 34) * 0.1);
        }
        return true;
    }

    public function readSlow($mb, $hub)
    {
        $r = $mb->readInput(52, 28); // 52 Bezug, 78 Abgabe (×0,1 kWh)
        if ($r === null) {
            return;
        }
        $hub->SetVarEnergykWh('energy_import', $mb->s32sw($r, 0)  * 0.1); // 52
        $hub->SetVarEnergykWh('energy_export', $mb->s32sw($r, 26) * 0.1); // 78
    }
}

// ---------------------------------------------------------------------------
// MHUB_SocomecCountisDriver — Socomec Countis E23/E24/E27/E28/E34/E44 (EXPERIMENTELL)
// FC 0x03, Big-Endian; U als UInt32 ×0,01 V, I UInt32 ×0,001 A, f UInt32
// ×0,001 Hz, P/Q Int32 ×10 W/var, Energie UInt32 ×0,01 kWh. Skalen nach
// OpenEMS abgeleitet — an echtem Gerät prüfen (v. a. Leistungs-Skala).
//
// Gegenrecherche 27.07.2026 (offizielle Socomec-Countis-E23-Kommunikations-
// tabelle über eine Drittquelle, da socomec.fr/us automatisierte Abrufe
// blockt): U_L1/L2/L3, I_L1/L2/L3, Frequenz und Wirkleistung gesamt
// (0xC558–0xC568, sieben unabhängig geprüfte Register) stimmen exakt —
// starkes Indiz, dass dieser Block korrekt ist. Der Energiezähler
// (0xC702/0xC708 hier) weicht von der Drittquelle ab (dort „ea+" bei
// 50770 = 0xC652, ~176 Register Differenz) — die Quelle war aber selbst
// unvollständig („mehr Register, Vollversion nötig"), könnte also ein
// anderes Energiefeld (Tarif/rücksetzbar) meinen. Nicht blind übernommen
// (Lehre aus dem Shelly-Pro-3EM-Vorfall, siehe CLAUDE.md „Registerkarten:
// erst messen, dann glauben") — bleibt offen für eine echte Gegenprobe an
// Hardware oder der vollständigen Herstellertabelle.
// ---------------------------------------------------------------------------

class MHUB_SocomecCountisDriver implements MHUB_MeterDriverInterface
{
    public function getBaseVars()
    {
        return [
            ['power_total',   'Total active power', 'F', 'NRG.Watt',   true,  'total',  'FC3 0xC568 (×10)'],
            ['voltage_avg',   'Average voltage (L-N)',    'F', 'NRG.Volt',   false, 'total',  'FC3 0xC558/5A/5C Ø'],
            ['current_avg',   'Average current',             'F', 'NRG.Ampere',   false, 'total',  'FC3 0xC560/62/64 Ø'],
            ['frequency',     'Frequency',            'F', 'MHB.Hz',  false, 'total',  'FC3 0xC55E'],
            ['energy_import', 'Active energy import',    'F', 'NRG.kWh', true,  'energy', 'FC3 0xC702 (×0,01)'],
            ['energy_export', 'Active energy export',   'F', 'NRG.kWh', true,  'energy', 'FC3 0xC708 (×0,01)'],
            ['connected',     'Connection',          'B', '~Alert.Reversed', false, 'errors', ''],
        ];
    }

    public function getOptionalGroups()
    {
        return [
            'GroupVoltagePhase' => ['caption' => 'Voltage per phase (L-N)', 'vars' => [
                ['u_l1_n', 'Voltage L1-N', 'F', 'NRG.Volt', false, 'voltage', 'FC3 0xC558'],
                ['u_l2_n', 'Voltage L2-N', 'F', 'NRG.Volt', false, 'voltage', 'FC3 0xC55A'],
                ['u_l3_n', 'Voltage L3-N', 'F', 'NRG.Volt', false, 'voltage', 'FC3 0xC55C'],
            ]],
            'GroupCurrentPhase' => ['caption' => 'Current per phase', 'vars' => [
                ['i_l1', 'Current L1', 'F', 'NRG.Ampere', false, 'current', 'FC3 0xC560'],
                ['i_l2', 'Current L2', 'F', 'NRG.Ampere', false, 'current', 'FC3 0xC562'],
                ['i_l3', 'Current L3', 'F', 'NRG.Ampere', false, 'current', 'FC3 0xC564'],
            ]],
            'GroupPowerPhase' => ['caption' => 'Active power per phase', 'vars' => [
                ['p_l1', 'Active power L1', 'F', 'NRG.Watt', false, 'power', 'FC3 0xC570'],
                ['p_l2', 'Active power L2', 'F', 'NRG.Watt', false, 'power', 'FC3 0xC572'],
                ['p_l3', 'Active power L3', 'F', 'NRG.Watt', false, 'power', 'FC3 0xC574'],
            ]],
        ];
    }

    public function getProfiles()    { return []; }
    public function getEnumProfiles(){ return []; }

    public function readFast($mb, $hub)
    {
        // Messblock 0xC558..0xC57B (Offset = Adresse − 0xC558).
        $a = $mb->readHolding(0xC558, 36);
        if ($a === null) {
            $hub->SetVarBool('connected', false);
            return false;
        }
        $hub->SetVarBool('connected', true);

        $hub->SetVarFloat('power_total', $mb->s32($a, 16) * 10.0);       // 0xC568
        $hub->SetVarFloat('voltage_avg',
            ($mb->u32($a, 0) + $mb->u32($a, 2) + $mb->u32($a, 4)) * 0.01 / 3.0);
        $hub->SetVarFloat('current_avg',
            ($mb->u32($a, 8) + $mb->u32($a, 10) + $mb->u32($a, 12)) * 0.001 / 3.0);
        $hub->SetVarFloat('frequency', $mb->u32($a, 6) * 0.001);          // 0xC55E

        if ($hub->GroupActive('GroupVoltagePhase')) {
            $hub->SetVarFloat('u_l1_n', $mb->u32($a, 0) * 0.01);
            $hub->SetVarFloat('u_l2_n', $mb->u32($a, 2) * 0.01);
            $hub->SetVarFloat('u_l3_n', $mb->u32($a, 4) * 0.01);
        }
        if ($hub->GroupActive('GroupCurrentPhase')) {
            $hub->SetVarFloat('i_l1', $mb->u32($a, 8)  * 0.001);
            $hub->SetVarFloat('i_l2', $mb->u32($a, 10) * 0.001);
            $hub->SetVarFloat('i_l3', $mb->u32($a, 12) * 0.001);
        }
        if ($hub->GroupActive('GroupPowerPhase')) {
            $hub->SetVarFloat('p_l1', $mb->s32($a, 24) * 10.0); // 0xC570
            $hub->SetVarFloat('p_l2', $mb->s32($a, 26) * 10.0);
            $hub->SetVarFloat('p_l3', $mb->s32($a, 28) * 10.0);
        }
        return true;
    }

    public function readSlow($mb, $hub)
    {
        $r = $mb->readHolding(0xC702, 8); // 0xC702 Bezug, 0xC708 Abgabe
        if ($r === null) {
            return;
        }
        $hub->SetVarEnergykWh('energy_import', $mb->u32($r, 0) * 0.01); // 0xC702
        $hub->SetVarEnergykWh('energy_export', $mb->u32($r, 6) * 0.01); // 0xC708
    }
}

// ---------------------------------------------------------------------------
// MHUB_MbsProfessionalDriver — MBS Professional 3-75 = EMU Professional 3/75 TCP
// Ein Drehstromzähler der EMU Electronic AG mit TCP/IP-Modul (kein Gateway). Quelle: EMU „Modbus TCP Spezifikation“ V1.2
// (13.06.2019), die Registeradressen stimmen mit einer echten Einrichtung im Forum überein (Björn, 21.12.2026).
// FC 0x03, Big-Endian, alle Werte vorzeichenbehaftet. In der Doku zählen die Register ab 1, auf dem Draht steht eine Zahl weniger:
// Wirkleistung gesamt 4528 (INT32, W), Spannung L1–L3 4568–4570 (INT16, V/10), Netzfrequenz 4627 (INT16, Hz/10),
// Wirkenergie Bezug 4202 / Lieferung 4282 (**INT64**, Wh — vier Register!). Ein nicht vorhandener Wert steht als kleinster
// Wert des Typs da (INT32: −2147483648). Die Unit-ID ignoriert das Modul.
// Je Phase (seit 0.42.11): Wirkleistung 4522/4524/4526 (INT32, W), Strom 4592/4594/4596 (INT32, mA). Zählerstände, Leistung,
// Spannung und Frequenz sind an einem echten Gerät bestätigt (Forum #25, 21.12.2026), die Phasenwerte ebenfalls (Forum #29, 22.12.2026).
// Bis 0.42.8 las der Treiber die Energie als UInt32 und bekam dadurch nur die obere Hälfte des Werts: immer 0.
// ---------------------------------------------------------------------------

class MHUB_MbsProfessionalDriver implements MHUB_MeterDriverInterface
{
    public function getBaseVars()
    {
        return [
            ['power_total',   'Total active power', 'F', 'NRG.Watt',   true,  'total',  'FC3 4527'],
            ['voltage_avg',   'Average voltage',          'F', 'NRG.Volt',   false, 'total',  'FC3 4567/68/69 Ø'],
            ['frequency',     'Frequency',            'F', 'MHB.Hz',  false, 'total',  'FC3 4626 (×0,1)'],
            ['energy_import', 'Active energy import',    'F', 'NRG.kWh', true,  'energy', 'FC3 4201 (INT64, Wh)'],
            ['energy_export', 'Active energy export',   'F', 'NRG.kWh', true,  'energy', 'FC3 4281 (INT64, Wh)'],
            ['connected',     'Connection',          'B', '~Alert.Reversed', false, 'errors', ''],
        ];
    }

    public function getOptionalGroups()
    {
        return [
            'GroupVoltagePhase' => ['caption' => 'Voltage per phase', 'vars' => [
                ['u_l1_n', 'Voltage L1', 'F', 'NRG.Volt', false, 'voltage', 'FC3 4567 (×0,1)'],
                ['u_l2_n', 'Voltage L2', 'F', 'NRG.Volt', false, 'voltage', 'FC3 4568 (×0,1)'],
                ['u_l3_n', 'Voltage L3', 'F', 'NRG.Volt', false, 'voltage', 'FC3 4569 (×0,1)'],
            ]],
            'GroupCurrentPhase' => ['caption' => 'Current per phase', 'vars' => [
                ['i_l1', 'Current L1', 'F', 'NRG.Ampere', false, 'current', 'FC3 4591 (INT32, mA)'],
                ['i_l2', 'Current L2', 'F', 'NRG.Ampere', false, 'current', 'FC3 4593 (INT32, mA)'],
                ['i_l3', 'Current L3', 'F', 'NRG.Ampere', false, 'current', 'FC3 4595 (INT32, mA)'],
            ]],
            'GroupPowerPhase' => ['caption' => 'Active power per phase', 'vars' => [
                ['p_l1', 'Active power L1', 'F', 'NRG.Watt', false, 'power', 'FC3 4521 (INT32, W)'],
                ['p_l2', 'Active power L2', 'F', 'NRG.Watt', false, 'power', 'FC3 4523 (INT32, W)'],
                ['p_l3', 'Active power L3', 'F', 'NRG.Watt', false, 'power', 'FC3 4525 (INT32, W)'],
            ]],
        ];
    }

    public function getProfiles()    { return []; }
    public function getEnumProfiles(){ return []; }

    public function readFast($mb, $hub)
    {
        $p = $mb->readHolding(4527, 2); // Wirkleistung Int32
        $v = $mb->readHolding(4567, 3); // Spannung L1/L2/L3 UInt16
        $f = $mb->readHolding(4626, 1); // Frequenz UInt16
        if ($p === null || $v === null) {
            $hub->SetVarBool('connected', false);
            return false;
        }
        $hub->SetVarBool('connected', true);

        // „Nicht vorhanden“ = kleinster Wert des Typs (INT32 bzw. INT16): dann nichts schreiben statt −2 147 483 648 W.
        $power = $mb->s32($p, 0);
        if ($power !== -2147483648) {
            $hub->SetVarFloat('power_total', (float)$power);
        }
        $volts = [$mb->u16($v, 0), $mb->u16($v, 1), $mb->u16($v, 2)];
        if (!in_array(0x8000, $volts, true)) {
            $hub->SetVarFloat('voltage_avg', array_sum($volts) * 0.1 / 3.0);
        }
        if ($f !== null && $mb->u16($f, 0) !== 0x8000) {
            $hub->SetVarFloat('frequency', $mb->u16($f, 0) * 0.1);
        }
        if ($hub->GroupActive('GroupVoltagePhase')) {
            foreach (['u_l1_n', 'u_l2_n', 'u_l3_n'] as $k => $ident) {
                if ($volts[$k] !== 0x8000) {
                    $hub->SetVarFloat($ident, $volts[$k] * 0.1);
                }
            }
        }
        // Je Phase: eigene Blöcke, ein Fehler hier lässt die Gesamtwerte und den Verbindungsstatus unberührt.
        if ($hub->GroupActive('GroupCurrentPhase')) {
            $this->readPhases($mb, $hub, 4591, ['i_l1', 'i_l2', 'i_l3'], 0.001); // Strom Int32, mA
        }
        if ($hub->GroupActive('GroupPowerPhase')) {
            $this->readPhases($mb, $hub, 4521, ['p_l1', 'p_l2', 'p_l3'], 1.0);   // Wirkleistung Int32, W
        }
        return true;
    }

    /** Drei aufeinanderfolgende INT32-Werte (L1, L2, L3); „nicht vorhanden“ wird nicht geschrieben. */
    private function readPhases($mb, $hub, int $address, array $idents, float $factor): void
    {
        $r = $mb->readHolding($address, 6);
        if ($r === null) {
            return;
        }
        foreach ($idents as $k => $ident) {
            $raw = $mb->s32($r, 2 * $k);
            if ($raw !== -2147483648) {
                $hub->SetVarFloat($ident, $raw * $factor);
            }
        }
    }

    public function readSlow($mb, $hub)
    {
        $imp = $mb->readHolding(4201, 4); // Bezug INT64, Wh
        $exp = $mb->readHolding(4281, 4); // Lieferung INT64, Wh
        // Kleinster Wert (PHP_INT_MIN) = „nicht vorhanden“: nicht schreiben.
        if ($imp !== null && $mb->s64($imp, 0) !== PHP_INT_MIN) {
            $hub->SetVarEnergykWh('energy_import', $mb->s64($imp, 0) * 0.001);
        }
        if ($exp !== null && $mb->s64($exp, 0) !== PHP_INT_MIN) {
            $hub->SetVarEnergykWh('energy_export', $mb->s64($exp, 0) * 0.001);
        }
    }
}

// ---------------------------------------------------------------------------
// MHUB_ShellyPro3emDriver — Shelly Pro 3EM
// FC 0x04 (Input Register), Float32 mit GETAUSCHTER Wortreihenfolge (CDAB).
// Wire-Adresse = Doku-Registernummer − 30000: EM-Messwerte ab 1011
// (Gesamtleistung 1013, Frequenz 1033, Phasen 1020/40/60 …), EMData-Energie
// 1162 (Bezug) / 1164 (Einspeisung) in Wh. An echtem Shelly Pro 3EM verifiziert.
// Modbus TCP muss am Gerät aktiviert sein (Einstellungen → Modbus, tcp/502).
// ---------------------------------------------------------------------------

class MHUB_ShellyPro3emDriver implements MHUB_MeterDriverInterface
{
    public function getBaseVars()
    {
        return [
            ['power_total',   'Total active power', 'F', 'NRG.Watt',   true,  'total',  'FC4 1013'],
            ['voltage_avg',   'Average voltage',          'F', 'NRG.Volt',   false, 'total',  'FC4 1020/40/60 Ø'],
            ['current_avg',   'Average current',             'F', 'NRG.Ampere',   false, 'total',  'FC4 1022/42/62 Ø'],
            ['frequency',     'Frequency',            'F', 'MHB.Hz',  false, 'total',  'FC4 1033'],
            ['energy_import', 'Active energy import',    'F', 'NRG.kWh', true,  'energy', 'FC4 1162 (Wh)'],
            ['energy_export', 'Active energy export',   'F', 'NRG.kWh', true,  'energy', 'FC4 1164 (Wh)'],
            ['connected',     'Connection',          'B', '~Alert.Reversed', false, 'errors', ''],
        ];
    }

    public function getOptionalGroups()
    {
        return [
            'GroupVoltagePhase' => ['caption' => 'Voltage per phase', 'vars' => [
                ['u_l1_n', 'Voltage L1', 'F', 'NRG.Volt', false, 'voltage', 'FC4 1020'],
                ['u_l2_n', 'Voltage L2', 'F', 'NRG.Volt', false, 'voltage', 'FC4 1040'],
                ['u_l3_n', 'Voltage L3', 'F', 'NRG.Volt', false, 'voltage', 'FC4 1060'],
            ]],
            'GroupCurrentPhase' => ['caption' => 'Current per phase', 'vars' => [
                ['i_l1', 'Current L1', 'F', 'NRG.Ampere', false, 'current', 'FC4 1022'],
                ['i_l2', 'Current L2', 'F', 'NRG.Ampere', false, 'current', 'FC4 1042'],
                ['i_l3', 'Current L3', 'F', 'NRG.Ampere', false, 'current', 'FC4 1062'],
            ]],
            'GroupPowerPhase' => ['caption' => 'Active power per phase', 'vars' => [
                ['p_l1', 'Active power L1', 'F', 'NRG.Watt', false, 'power', 'FC4 1024'],
                ['p_l2', 'Active power L2', 'F', 'NRG.Watt', false, 'power', 'FC4 1044'],
                ['p_l3', 'Active power L3', 'F', 'NRG.Watt', false, 'power', 'FC4 1064'],
            ]],
            // Eigene Energiezähler je Phase — damit lässt sich jede Phase als
            // eigenständiger Verbraucher führen (Summe der drei = Gesamtzähler).
            'GroupEnergyPhase' => ['caption' => 'Energy per phase (import/export)', 'vars' => [
                ['energy_import_l1', 'Active energy import L1',  'F', 'NRG.kWh', true, 'energy', 'FC4 1182 (Wh)'],
                ['energy_export_l1', 'Active energy export L1', 'F', 'NRG.kWh', true, 'energy', 'FC4 1184 (Wh)'],
                ['energy_import_l2', 'Active energy import L2',  'F', 'NRG.kWh', true, 'energy', 'FC4 1202 (Wh)'],
                ['energy_export_l2', 'Active energy export L2', 'F', 'NRG.kWh', true, 'energy', 'FC4 1204 (Wh)'],
                ['energy_import_l3', 'Active energy import L3',  'F', 'NRG.kWh', true, 'energy', 'FC4 1222 (Wh)'],
                ['energy_export_l3', 'Active energy export L3', 'F', 'NRG.kWh', true, 'energy', 'FC4 1224 (Wh)'],
            ]],
        ];
    }

    public function getProfiles()    { return []; }
    public function getEnumProfiles(){ return []; }

    public function readFast($mb, $hub)
    {
        // Shelly liefert Float32 wortgetauscht (CDAB) — für diesen Treiber fest.
        $mb->setWordSwap(true);
        $a = $mb->readInput(1011, 64); // 1011..1074 (Offset = Adresse − 1011)
        if ($a === null) {
            $hub->SetVarBool('connected', false);
            return false;
        }
        $hub->SetVarBool('connected', true);

        $hub->SetVarFloat('power_total', $mb->readFloat32($a, 2));  // 1013
        $hub->SetVarFloat('frequency',   $mb->readFloat32($a, 22)); // 1033
        $hub->SetVarFloat('voltage_avg',
            ($mb->readFloat32($a, 9) + $mb->readFloat32($a, 29) + $mb->readFloat32($a, 49)) / 3.0);
        $hub->SetVarFloat('current_avg',
            ($mb->readFloat32($a, 11) + $mb->readFloat32($a, 31) + $mb->readFloat32($a, 51)) / 3.0);

        if ($hub->GroupActive('GroupVoltagePhase')) {
            $hub->SetVarFloat('u_l1_n', $mb->readFloat32($a, 9));  // 1020
            $hub->SetVarFloat('u_l2_n', $mb->readFloat32($a, 29)); // 1040
            $hub->SetVarFloat('u_l3_n', $mb->readFloat32($a, 49)); // 1060
        }
        if ($hub->GroupActive('GroupCurrentPhase')) {
            $hub->SetVarFloat('i_l1', $mb->readFloat32($a, 11)); // 1022
            $hub->SetVarFloat('i_l2', $mb->readFloat32($a, 31)); // 1042
            $hub->SetVarFloat('i_l3', $mb->readFloat32($a, 51)); // 1062
        }
        if ($hub->GroupActive('GroupPowerPhase')) {
            $hub->SetVarFloat('p_l1', $mb->readFloat32($a, 13)); // 1024
            $hub->SetVarFloat('p_l2', $mb->readFloat32($a, 33)); // 1044
            $hub->SetVarFloat('p_l3', $mb->readFloat32($a, 53)); // 1064
        }
        return true;
    }

    public function readSlow($mb, $hub)
    {
        $mb->setWordSwap(true);
        // EMData in EINEM Block: 1162..1225. Summe bei 1162/1164, danach je
        // Phase im Abstand von 20 Registern (L1 1182/1184, L2 1202/1204,
        // L3 1222/1224). Alle Werte Float wortgetauscht in Wh.
        // (Am Shelly Pro 3EM Gen3 verifiziert: L1+L2+L3 = Gesamtzähler.)
        $e = $mb->readInput(1162, 64);
        if ($e === null) {
            return;
        }
        $hub->SetVarEnergyWh('energy_import', $mb->readFloat32($e, 0)); // 1162
        $hub->SetVarEnergyWh('energy_export', $mb->readFloat32($e, 2)); // 1164

        if ($hub->GroupActive('GroupEnergyPhase')) {
            $hub->SetVarEnergyWh('energy_import_l1', $mb->readFloat32($e, 20)); // 1182
            $hub->SetVarEnergyWh('energy_export_l1', $mb->readFloat32($e, 22)); // 1184
            $hub->SetVarEnergyWh('energy_import_l2', $mb->readFloat32($e, 40)); // 1202
            $hub->SetVarEnergyWh('energy_export_l2', $mb->readFloat32($e, 42)); // 1204
            $hub->SetVarEnergyWh('energy_import_l3', $mb->readFloat32($e, 60)); // 1222
            $hub->SetVarEnergyWh('energy_export_l3', $mb->readFloat32($e, 62)); // 1224
        }
    }
}

// ---------------------------------------------------------------------------
// go-e Controller — Energiemess-Zentrale (kein Ladegerät; die Wallboxen des
// Herstellers bedient ChargerHub). Übernommen von dort am 22.07.2026.
//
// Quelle: github.com/goecharger/go-eController-API (modbus-de.md), an einem
// echten Controller verifiziert. FC 0x04 (Input), Float32/Float64 Big-Endian
// (ABCD), Wire-Adresse = Doku − 30001. Modbus TCP muss am Gerät erst
// aktiviert werden (App: Internet → Erweiterte Einstellungen → Modbus, oder
// HTTP-API men=true) — sonst bleibt Port 502 GESCHLOSSEN; nach dem Aktivieren
// ggf. die Einstellung einmal aus-/einschalten oder das Gerät neu starten.
//
// Registerbild (live bestätigt):
//   1000..1006  Spannung L1/L2/L3/N (Float32) — 1008 „Frequenz" ist NICHT
//               implementiert und liefert 0xFFFFFFFF (NaN)
//   1010..1045  Sensoren 1-6: Strom, Leistung, Leistungsfaktor (je Float32)
//   ab 1046     Kategorie-Blöcke im 26-Register-Raster: Home 1046, Grid 1072,
//               Car 1098, Relais 1124, Solar 1150, Akku 1176. Je Block:
//               +0..7 Ströme L1/L2/L3/N (F32), +8 Leistung (F32),
//               +10 Energie Ein (F64, Wh), +14 Energie Aus (F64, Wh),
//               +18..25 „Money" — nicht implementiert, wird übersprungen.
//
// Unbelegte Register beantwortet das Gerät mit 0xFFFF… (NaN) statt einer
// Modbus-Exception — Werte daher vor der Übernahme auf is_finite prüfen.
// Vorzeichen: am Gerät bestätigt − = Einspeisung, passt zur Konvention.
// ---------------------------------------------------------------------------

class MHUB_GoeControllerDriver implements MHUB_MeterDriverInterface
{
    public function getBaseVars()
    {
        return [
            ['power_total',   'Total active power (Grid)', 'F', 'NRG.Watt',   true,  'total',  'FC4 1080 (category Grid)'],
            ['voltage_avg',   'Average voltage',                 'F', 'NRG.Volt',   false, 'total',  'FC4 1000/1002/1004 Ø'],
            ['current_avg',   'Average current (Grid)',             'F', 'NRG.Ampere',   false, 'total',  'FC4 1072/1074/1076 Ø'],
            ['energy_import', 'Active energy import',           'F', 'NRG.kWh', true,  'energy', 'FC4 1082 (Grid Ein, F64 Wh)'],
            ['energy_export', 'Active energy export',          'F', 'NRG.kWh', true,  'energy', 'FC4 1086 (Grid Aus, F64 Wh)'],
            ['connected',     'Connection',                 'B', '~Alert.Reversed', false, 'errors', ''],
        ];
        // Bewusst KEINE Frequenz: Register 1008 ist laut Doku „nicht
        // implementiert" und liefert am echten Gerät NaN.
    }

    public function getOptionalGroups()
    {
        $sensors = [];
        for ($i = 1; $i <= 6; $i++) {
            $b = 1010 + ($i - 1) * 2;
            $sensors[] = ['sens' . $i . '_i',  MHUB_Text::t('Sensor %d current', $i),           'F', 'NRG.Ampere',  false, 'current', 'FC4 ' . $b];
            $sensors[] = ['sens' . $i . '_p',  MHUB_Text::t('Sensor %d power', $i),        'F', 'NRG.Watt',  false, 'power',   'FC4 ' . ($b + 12)];
            $sensors[] = ['sens' . $i . '_pf', MHUB_Text::t('Sensor %d power factor', $i), 'F', 'MHB.PF', false, 'total',   'FC4 ' . ($b + 24)];
        }
        $cats = [];
        foreach ([['home', 'Home', 1046], ['car', 'Car', 1098], ['relais', MHUB_Text::t('Relay'), 1124], ['solar', 'Solar', 1150], ['akku', MHUB_Text::t('Battery storage'), 1176]] as [$key, $lbl, $base]) {
            $cats[] = [$key . '_power',         MHUB_Text::t('%s power', $lbl),    'F', 'NRG.Watt',   false, 'power',  'FC4 ' . ($base + 8)];
            $cats[] = [$key . '_energy_import', MHUB_Text::t('%s energy in', $lbl), 'F', 'NRG.kWh', true,  'energy', 'FC4 ' . ($base + 10) . ' (F64 Wh)'];
            $cats[] = [$key . '_energy_export', MHUB_Text::t('%s energy out', $lbl), 'F', 'NRG.kWh', true,  'energy', 'FC4 ' . ($base + 14) . ' (F64 Wh)'];
        }
        return [
            'GroupVoltagePhase' => ['caption' => 'Voltage per phase (incl. N)', 'vars' => [
                ['u_l1_n', 'Voltage L1', 'F', 'NRG.Volt', false, 'voltage', 'FC4 1000'],
                ['u_l2_n', 'Voltage L2', 'F', 'NRG.Volt', false, 'voltage', 'FC4 1002'],
                ['u_l3_n', 'Voltage L3', 'F', 'NRG.Volt', false, 'voltage', 'FC4 1004'],
                ['u_n',    'Voltage N',  'F', 'NRG.Volt', false, 'voltage', 'FC4 1006'],
            ]],
            'GroupCurrentPhase' => ['caption' => 'Current per phase (category Grid, incl. N)', 'vars' => [
                ['i_l1', 'Current L1', 'F', 'NRG.Ampere', false, 'current', 'FC4 1072'],
                ['i_l2', 'Current L2', 'F', 'NRG.Ampere', false, 'current', 'FC4 1074'],
                ['i_l3', 'Current L3', 'F', 'NRG.Ampere', false, 'current', 'FC4 1076'],
                ['i_n',  'Current N',  'F', 'NRG.Ampere', false, 'current', 'FC4 1078'],
            ]],
            'GroupGoeSensors'    => ['caption' => 'Current sensors 1-6 (current/power/power factor)', 'vars' => $sensors],
            'GroupGoeCategories' => ['caption' => 'Categories Home/Car/Relays/Solar/Battery (power + energy)', 'vars' => $cats],
        ];
    }

    public function getProfiles()    { return []; }
    public function getEnumProfiles(){ return []; }

    /** NaN-sichere Übernahme — unbelegte Register liefern 0xFFFF… statt Fehler. */
    private function put($hub, string $ident, float $v)
    {
        if (is_finite($v)) {
            $hub->SetVarFloat($ident, $v);
        }
    }

    private function putWh($hub, string $ident, float $wh)
    {
        if (is_finite($wh)) {
            $hub->SetVarEnergyWh($ident, $wh);
        }
    }

    public function readFast($mb, $hub)
    {
        // Ein Block deckt Spannungen, Sensoren und die Kategorien Home/Grid/
        // Car ab (1000..1124, 125 Register = Modbus-Maximum, live geprüft).
        $a = $mb->readInput(1000, 125);
        if ($a === null) {
            $hub->SetVarBool('connected', false);
            return false;
        }
        $hub->SetVarBool('connected', true);

        $this->put($hub, 'power_total', $mb->readFloat32($a, 80));           // Grid P
        $this->put($hub, 'voltage_avg',
            ($mb->readFloat32($a, 0) + $mb->readFloat32($a, 2) + $mb->readFloat32($a, 4)) / 3.0);
        $this->put($hub, 'current_avg',
            ($mb->readFloat32($a, 72) + $mb->readFloat32($a, 74) + $mb->readFloat32($a, 76)) / 3.0);

        if ($hub->GroupActive('GroupVoltagePhase')) {
            $this->put($hub, 'u_l1_n', $mb->readFloat32($a, 0));
            $this->put($hub, 'u_l2_n', $mb->readFloat32($a, 2));
            $this->put($hub, 'u_l3_n', $mb->readFloat32($a, 4));
            $this->put($hub, 'u_n',    $mb->readFloat32($a, 6));
        }
        if ($hub->GroupActive('GroupCurrentPhase')) {
            $this->put($hub, 'i_l1', $mb->readFloat32($a, 72));
            $this->put($hub, 'i_l2', $mb->readFloat32($a, 74));
            $this->put($hub, 'i_l3', $mb->readFloat32($a, 76));
            $this->put($hub, 'i_n',  $mb->readFloat32($a, 78));
        }
        if ($hub->GroupActive('GroupGoeSensors')) {
            for ($i = 0; $i < 6; $i++) {
                $this->put($hub, 'sens' . ($i + 1) . '_i',  $mb->readFloat32($a, 10 + $i * 2));
                $this->put($hub, 'sens' . ($i + 1) . '_p',  $mb->readFloat32($a, 22 + $i * 2));
                $this->put($hub, 'sens' . ($i + 1) . '_pf', $mb->readFloat32($a, 34 + $i * 2));
            }
        }
        if ($hub->GroupActive('GroupGoeCategories')) {
            $this->put($hub, 'home_power', $mb->readFloat32($a, 54));  // 1046+8
            $this->put($hub, 'car_power',  $mb->readFloat32($a, 106)); // 1098+8
            // Relais/Solar/Akku liegen hinter Register 1124 → zweiter Block.
            $b = $mb->readInput(1124, 70); // 1124..1193
            if ($b !== null) {
                $this->put($hub, 'relais_power', $mb->readFloat32($b, 8));  // 1124+8
                $this->put($hub, 'solar_power',  $mb->readFloat32($b, 34)); // 1150+8
                $this->put($hub, 'akku_power',   $mb->readFloat32($b, 60)); // 1176+8
            }
        }
        return true;
    }

    public function readSlow($mb, $hub)
    {
        $a = $mb->readInput(1000, 125);
        if ($a === null) {
            return;
        }
        // Kategorie Grid = Netzübergabepunkt: Ein = Bezug, Aus = Einspeisung
        // (Zuordnung über die Zählerstände gegen die go-e-App geprüft).
        $this->putWh($hub, 'energy_import', $mb->readDouble64($a, 82)); // 1082
        $this->putWh($hub, 'energy_export', $mb->readDouble64($a, 86)); // 1086

        if ($hub->GroupActive('GroupGoeCategories')) {
            $this->putWh($hub, 'home_energy_import', $mb->readDouble64($a, 56));  // 1056
            $this->putWh($hub, 'home_energy_export', $mb->readDouble64($a, 60));  // 1060
            $this->putWh($hub, 'car_energy_import',  $mb->readDouble64($a, 108)); // 1108
            $this->putWh($hub, 'car_energy_export',  $mb->readDouble64($a, 112)); // 1112
            $b = $mb->readInput(1124, 70);
            if ($b !== null) {
                $this->putWh($hub, 'relais_energy_import', $mb->readDouble64($b, 10)); // 1134
                $this->putWh($hub, 'relais_energy_export', $mb->readDouble64($b, 14)); // 1138
                $this->putWh($hub, 'solar_energy_import',  $mb->readDouble64($b, 36)); // 1160
                $this->putWh($hub, 'solar_energy_export',  $mb->readDouble64($b, 40)); // 1164
                $this->putWh($hub, 'akku_energy_import',   $mb->readDouble64($b, 62)); // 1186
                $this->putWh($hub, 'akku_energy_export',   $mb->readDouble64($b, 66)); // 1190
            }
        }
    }
}

// ---------------------------------------------------------------------------
// MHUB_InexogyClient — OAuth-1.0a-Transport für die Inexogy-Cloud-API (ehem.
// Discovergy). Das Gegenstück zu MHUB_ModbusTcpClient für Cloud-Zähler: ein Treiber
// bekommt statt des Modbus-Clients diese Instanz und ruft getLastReading().
//
// Auth (an api.inexogy.com/docs geprüft, mit dem Verbund abgestimmt): Es gibt
// KEIN Basic Auth mehr (das alte Fremdmodul sprach die veraltete Domain
// discovergy.com an) und keinen Portal-API-Key — nur OAuth 1.0a HMAC-SHA1. Der
// ganze Handshake läuft programmatisch:
//   1. consumer_token  — Selbstregistrierung, liefert Consumer Key+Secret
//   2. request_token   — signiert mit dem Consumer
//   3. authorize       — E-Mail+Passwort des Nutzers → oauth_verifier
//   4. access_token    — Verifier → dauerhaftes Access-Token+Secret
// Danach wird NUR mit Consumer- und Access-Token signiert; das Passwort wird
// nach Schritt 3 sofort verworfen und nie gespeichert.
//
// Die Signierung ist in reinem PHP (hash_hmac), keine externe Bibliothek.
// ---------------------------------------------------------------------------

class MHUB_InexogyClient
{
    const BASE = 'https://api.inexogy.com/public/v1';

    private $consumerKey;
    private $consumerSecret;
    private $token;         // Access-Token (oder Request-Token im Handshake)
    private $tokenSecret;
    // Diagnosedetail des letzten http()-Aufrufs (curl-Fehler oder
    // HTTP-Status samt Antwortanfang) — für eine aussagekräftige
    // Fehlermeldung, wenn ein Handshake-Schritt fehlschlägt.
    private $lastError = '';
    /** HTTP-Statuscode des zuletzt ausgeführten http()-Aufrufs (0 = Netzwerkfehler/noch keiner). */
    private $lastHttpCode = 0;

    public function __construct(string $consumerKey = '', string $consumerSecret = '', string $token = '', string $tokenSecret = '')
    {
        $this->consumerKey    = $consumerKey;
        $this->consumerSecret = $consumerSecret;
        $this->token          = $token;
        $this->tokenSecret    = $tokenSecret;
    }

    // RFC-3986-Prozentkodierung (strenger als rawurlencode bei ~ nicht nötig,
    // aber wir folgen der Norm exakt, weil die Signatur sonst kippt).
    private static function enc($v): string
    {
        return str_replace(['+', '%7E'], ['%20', '~'], rawurlencode((string)$v));
    }

    /**
     * OAuth-1.0a-Signatur (HMAC-SHA1) für einen Request bilden und den
     * Authorization-Header zurückgeben. $extraOauth ergänzt/überschreibt
     * oauth_*-Parameter (z. B. oauth_verifier, oauth_callback).
     */
    private function authHeader(string $method, string $url, array $queryParams, array $extraOauth = []): string
    {
        $oauth = [
            'oauth_consumer_key'     => $this->consumerKey,
            'oauth_nonce'            => bin2hex(random_bytes(16)),
            'oauth_signature_method' => 'HMAC-SHA1',
            'oauth_timestamp'        => (string)time(),
            'oauth_version'          => '1.0',
        ];
        if ($this->token !== '') {
            $oauth['oauth_token'] = $this->token;
        }
        foreach ($extraOauth as $k => $v) {
            $oauth[$k] = $v;
        }

        // Signatur-Basisstring: alle oauth_- UND Query-Parameter, kodiert,
        // sortiert, verkettet.
        $all = array_merge($queryParams, $oauth);
        $pairs = [];
        foreach ($all as $k => $v) {
            $pairs[] = self::enc($k) . '=' . self::enc($v);
        }
        sort($pairs);
        $base = strtoupper($method) . '&' . self::enc($url) . '&' . self::enc(implode('&', $pairs));
        $key  = self::enc($this->consumerSecret) . '&' . self::enc($this->tokenSecret);
        $oauth['oauth_signature'] = base64_encode(hash_hmac('sha1', $base, $key, true));

        $parts = [];
        foreach ($oauth as $k => $v) {
            $parts[] = self::enc($k) . '="' . self::enc($v) . '"';
        }
        return 'OAuth ' . implode(', ', $parts);
    }

    /**
     * HTTP-Request mit optionalem OAuth-Header. Rückgabe: [httpCode, body].
     * $params geht bei GET als Query-String an die URL (korrekte GET-
     * Semantik), bei jeder anderen Methode als form-kodierter Body
     * (CURLOPT_POSTFIELDS) — vorher landete es unabhängig von der Methode
     * IMMER im Query-String, auch bei POST. Für registerConsumer() (POST
     * mit echten Nutzdaten, kein leerer signierter Body wie die übrigen
     * POST-Aufrufe) bedeutete das: Inexogy bekam eine leere Anfrage ohne
     * das erwartete "client"-Feld — Ursache eines live gemeldeten HTTP 500
     * bei der Registrierung (Schritt 1/4).
     */
    private function http(string $method, string $url, array $params = [], string $authHeader = '', array $extraHeaders = []): array
    {
        $method = strtoupper($method);
        if ($method === 'GET') {
            $full = $url . (empty($params) ? '' : '?' . http_build_query($params));
            $ch = curl_init($full);
        } else {
            $ch = curl_init($url);
            if (!empty($params)) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($params));
            }
        }
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        $headers = $extraHeaders;
        if ($authHeader !== '') {
            $headers[] = 'Authorization: ' . $authHeader;
        }
        if ($headers) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        }
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        // Netzwerkfehler (DNS, Timeout, Verbindung abgelehnt …) und eine
        // echte HTTP-Antwort brauchen unterschiedliche Diagnose — beides
        // wird sonst gleich zu "false" verworfen und ist nicht mehr
        // unterscheidbar, sobald ein Schritt fehlschlägt.
        $this->lastHttpCode = $err !== '' ? 0 : $code;
        $this->lastError = $err !== ''
            ? MHUB_Text::t('Network error: %s', $err)
            : ($body !== false && $body !== '' ? MHUB_Text::t('HTTP %s – %s', $code, substr($body, 0, 200)) : MHUB_Text::t('HTTP %s (empty response)', $code));
        return [$code, $body === false ? '' : $body];
    }

    /** Diagnosedetail des zuletzt fehlgeschlagenen http()-Aufrufs. */
    public function getLastError(): string
    {
        return $this->lastError;
    }

    /** HTTP-Statuscode des zuletzt fehlgeschlagenen http()-Aufrufs; 401 = Inexogy lehnt den Zugriffsschlüssel ab. */
    public function getLastHttpCode(): int
    {
        return $this->lastHttpCode;
    }

    // --- Handshake-Schritte (nur beim Login aufgerufen) --------------------

    /** Schritt 1: Consumer-Token selbst registrieren. Setzt Key/Secret. */
    public function registerConsumer(string $clientName): bool
    {
        // Content-Type und Accept exakt wie in der offiziellen Doku
        // (api.inexogy.com/docs) für diesen Schritt gefordert — curl würde
        // Content-Type bei einem String-Body zwar automatisch mitschicken,
        // hier aber lieber ausdrücklich statt implizit.
        [$code, $body] = $this->http('POST', self::BASE . '/oauth1/consumer_token', ['client' => $clientName], '', [
            'Content-Type: application/x-www-form-urlencoded',
            'Accept: text/html, image/gif, image/jpeg, *; q=.2, */*; q=.2',
        ]);
        $j = json_decode($body, true);
        if ($code === 200 && isset($j['key'], $j['secret'])) {
            $this->consumerKey    = $j['key'];
            $this->consumerSecret = $j['secret'];
            return true;
        }
        return false;
    }

    /** Schritt 2: Request-Token holen (form-kodierte Antwort). */
    public function fetchRequestToken(): bool
    {
        $url = self::BASE . '/oauth1/request_token';
        $hdr = $this->authHeader('POST', $url, [], ['oauth_callback' => 'oob']);
        [$code, $body] = $this->http('POST', $url, [], $hdr);
        parse_str($body, $r);
        if ($code === 200 && isset($r['oauth_token'], $r['oauth_token_secret'])) {
            $this->token       = $r['oauth_token'];
            $this->tokenSecret = $r['oauth_token_secret'];
            return true;
        }
        return false;
    }

    /**
     * Schritt 3: Autorisieren mit E-Mail+Passwort → oauth_verifier.
     * Discovergy/Inexogy weicht hier vom Redirect-Standard ab und nimmt die
     * Zugangsdaten direkt entgegen. Das Passwort wird nur hier verwendet.
     */
    public function authorize(string $email, string $password): string
    {
        [$code, $body] = $this->http('GET', self::BASE . '/oauth1/authorize', [
            'oauth_token' => $this->token,
            'email'       => $email,
            'password'    => $password,
        ]);
        parse_str($body, $r);
        return ($code === 200 && isset($r['oauth_verifier'])) ? $r['oauth_verifier'] : '';
    }

    /** Schritt 4: Access-Token holen. Setzt das dauerhafte Token/Secret. */
    public function fetchAccessToken(string $verifier): bool
    {
        $url = self::BASE . '/oauth1/access_token';
        $hdr = $this->authHeader('POST', $url, [], ['oauth_verifier' => $verifier]);
        [$code, $body] = $this->http('POST', $url, [], $hdr);
        parse_str($body, $r);
        if ($code === 200 && isset($r['oauth_token'], $r['oauth_token_secret'])) {
            $this->token       = $r['oauth_token'];
            $this->tokenSecret = $r['oauth_token_secret'];
            return true;
        }
        return false;
    }

    public function getConsumerKey(): string    { return $this->consumerKey; }
    public function getConsumerSecret(): string { return $this->consumerSecret; }
    public function getToken(): string          { return $this->token; }
    public function getTokenSecret(): string    { return $this->tokenSecret; }

    // --- Datenabruf (mit Access-Token signiert) ----------------------------

    /** Zählerliste des Kontos. Rückgabe: Liste von Meter-Objekten (Array). */
    public function getMeters(): array
    {
        $url = self::BASE . '/meters';
        $hdr = $this->authHeader('GET', $url, []);
        [$code, $body] = $this->http('GET', $url, [], $hdr);
        $j = json_decode($body, true);
        return ($code === 200 && is_array($j)) ? $j : [];
    }

    /** Letzte Messung eines Zählers. Rückgabe: values-Objekt (Array) oder null. */
    public function getLastReading(string $meterId)
    {
        $url = self::BASE . '/last_reading';
        $hdr = $this->authHeader('GET', $url, ['meterId' => $meterId]);
        [$code, $body] = $this->http('GET', $url, ['meterId' => $meterId], $hdr);
        $j = json_decode($body, true);
        return ($code === 200 && isset($j['values']) && is_array($j['values'])) ? $j['values'] : null;
    }

    /**
     * Lastgang (Intervallmessungen) eines Zählers über einen Zeitraum.
     * $fromMs/$toMs in Millisekunden (Discovergy/Inexogy-Konvention, wie
     * bei allen Zeitangaben dieser API). $resolution eines von: raw,
     * three_minutes, fifteen_minutes, one_hour, one_day, one_week,
     * one_month, one_year (live per HTTP 400 gegengeprüft, NICHT die
     * Kurzform "15min" — siehe pydiscovergy/const.py Resolution-Enum).
     * Rückgabe: Liste von ['time' => ms, 'values' => [...]] oder [] bei
     * Fehlschlag — Semantik der values (kumulativ vs. Intervalldelta)
     * noch nicht verifiziert, siehe MHUB_DiagnoseInexogyReadings().
     */
    public function getReadings(string $meterId, int $fromMs, ?int $toMs, string $resolution = 'fifteen_minutes'): array
    {
        $url = self::BASE . '/readings';
        $params = ['meterId' => $meterId, 'from' => $fromMs, 'resolution' => $resolution];
        if ($toMs !== null) {
            $params['to'] = $toMs;
        }
        $hdr = $this->authHeader('GET', $url, $params);
        [$code, $body] = $this->http('GET', $url, $params, $hdr);
        $j = json_decode($body, true);
        return ($code === 200 && is_array($j)) ? $j : [];
    }
}

// ---------------------------------------------------------------------------
// MHUB_InexogyDriver — Cloud-Zähler über die Inexogy-API. Bekommt statt des
// MHUB_ModbusTcpClient einen MHUB_InexogyClient. Feldstruktur und Skalierung aus dem
// öffentlichen Quellcode des Alt-Moduls (elueckel/Discovergy_Smartmeter)
// verifiziert und gegen die Live-Werte von Dietmars Zähler gegengeprüft:
//   energy   /10^10 → kWh (Bezug, kumulativ)
//   energyOut/10^10 → kWh (Einspeisung, kumulativ)   — CamelCase-O im JSON!
//   power    /1000  → W    (Rohwert mW; Alt-Modul beschriftet fälschlich „kW")
//   power1/2/3 bzw. phase1Power/…  /1000 → W je Phase
//   voltage1/2/3 bzw. phase1Voltage/… /1000 → V je Phase
// Nur NON-OBIS (moderne Stromzähler). Kosten/Vergütung bewusst NICHT — reine
// Messung; die Rechnung macht das EMS/Tibber.
// ---------------------------------------------------------------------------

class MHUB_InexogyDriver implements MHUB_MeterDriverInterface
{
    public function getBaseVars()
    {
        // KEINE Frequenz — die API liefert keine.
        return [
            ['power_total',   'Total active power', 'F', 'NRG.Watt',   true,  'total',  'Inexogy values.power /1000'],
            ['energy_import', 'Active energy import',    'F', 'NRG.kWh', true,  'energy', 'Inexogy values.energy /1e10'],
            ['energy_export', 'Active energy export',   'F', 'NRG.kWh', true,  'energy', 'Inexogy values.energyOut /1e10'],
            ['connected',     'Connection',          'B', '~Alert.Reversed', false, 'errors', ''],
        ];
    }

    public function getOptionalGroups()
    {
        return [
            'GroupVoltagePhase' => ['caption' => 'Voltage per phase', 'vars' => [
                ['u_l1_n', 'Voltage L1', 'F', 'NRG.Volt', false, 'voltage', 'Inexogy voltage1 /1000'],
                ['u_l2_n', 'Voltage L2', 'F', 'NRG.Volt', false, 'voltage', 'Inexogy voltage2 /1000'],
                ['u_l3_n', 'Voltage L3', 'F', 'NRG.Volt', false, 'voltage', 'Inexogy voltage3 /1000'],
            ]],
            'GroupPowerPhase' => ['caption' => 'Active power per phase', 'vars' => [
                ['p_l1', 'Active power L1', 'F', 'NRG.Watt', false, 'power', 'Inexogy power1 /1000'],
                ['p_l2', 'Active power L2', 'F', 'NRG.Watt', false, 'power', 'Inexogy power2 /1000'],
                ['p_l3', 'Active power L3', 'F', 'NRG.Watt', false, 'power', 'Inexogy power3 /1000'],
            ]],
        ];
    }

    public function getProfiles()    { return []; }
    public function getEnumProfiles(){ return []; }

    /** Ersten vorhandenen Feldnamen aus $v nehmen (Firmware-Varianten). */
    private static function pick(array $v, array $names)
    {
        foreach ($names as $n) {
            if (isset($v[$n]) && is_numeric($v[$n])) {
                return (float)$v[$n];
            }
        }
        return null;
    }

    public function readFast($client, $hub)
    {
        $v = $client->getLastReading($hub->InexogyMeterId());
        if ($v === null) {
            $hub->SetVarBool('connected', false);
            // 401 = Inexogy lehnt den gespeicherten Zugriffsschlüssel ab (laut
            // Inexogy-Doku läuft er irgendwann ab/wird ungültig, dann muss die
            // Anmeldung wiederholt werden) — vom reinen Netzwerk-/Serverfehler
            // unterscheiden, damit das Formular das sagen kann. Andere Fehler
            // melden nichts: sie dürfen die Wartezeit bis zur 401-Meldung nicht
            // zurücksetzen, das tut nur eine erfolgreiche Abfrage.
            if ($client->getLastHttpCode() === 401) {
                $hub->NoteInexogyAuth(true);
            }
            return false;
        }
        $hub->NoteInexogyAuth(false);
        $hub->SetVarBool('connected', true);

        $p = self::pick($v, ['power']);
        if ($p !== null) {
            $hub->SetVarFloat('power_total', $p / 1000.0);
        }
        if ($hub->GroupActive('GroupPowerPhase')) {
            foreach ([['p_l1', ['power1', 'phase1Power']], ['p_l2', ['power2', 'phase2Power']], ['p_l3', ['power3', 'phase3Power']]] as [$id, $names]) {
                $x = self::pick($v, $names);
                if ($x !== null) { $hub->SetVarFloat($id, $x / 1000.0); }
            }
        }
        if ($hub->GroupActive('GroupVoltagePhase')) {
            foreach ([['u_l1_n', ['voltage1', 'phase1Voltage']], ['u_l2_n', ['voltage2', 'phase2Voltage']], ['u_l3_n', ['voltage3', 'phase3Voltage']]] as [$id, $names]) {
                $x = self::pick($v, $names);
                if ($x !== null) { $hub->SetVarFloat($id, $x / 1000.0); }
            }
        }
        return true;
    }

    public function readSlow($client, $hub)
    {
        $v = $client->getLastReading($hub->InexogyMeterId());
        if ($v === null) {
            return;
        }
        // Rohwert /10^10 → kWh; SetVarEnergykWh nimmt kWh entgegen.
        $imp = self::pick($v, ['energy']);
        $exp = self::pick($v, ['energyOut']);
        foreach ([['energy_import', $imp], ['energy_export', $exp]] as [$ident, $raw]) {
            if ($raw === null) {
                continue;
            }
            $kwh = $raw / 1e10;
            // Der Live-Zählerstand hinkt 15–20 min hinterher (Befund 12.09.2026:
            // um 16:18 kam der offizielle Wert von 16:00), wird aber mit dem
            // Ankunftszeitpunkt archiviert. Liegt er nicht über dem neuesten
            // archivierten (meist offiziellen) Stand, entstünde ein Rückschritt —
            // Symcons Zähler-Verdichtung zählt jeden davon doppelt. Nicht schreiben.
            $latest = method_exists($hub, 'LatestArchivedEnergyKWh') ? $hub->LatestArchivedEnergyKWh($ident) : null;
            if ($latest !== null && $kwh <= $latest) {
                continue;
            }
            $hub->SetVarEnergykWh($ident, $kwh);
        }
    }
}

// ---------------------------------------------------------------------------
// MHUB_TasmotaClient / MHUB_TasmotaDriver — Tasmota-Geräte über die lokale HTTP-Schnittstelle (0.36.0).
//
// Dritte Transportart neben Modbus und Cloud: Tasmota (ESP8266/ESP32-Firmware) meldet seine Sensoren
// auf Anfrage als JSON, ein Abruf je Takt genügt (`/cm?cmnd=Status 8` → `StatusSNS`). Nur lesend:
// es wird nie ein Schalt- oder Konfigurationsbefehl gesendet. Zielgeräte: Zähler mit eingebauter
// Energiemessung (z. B. Nous A1T, Steckdosen mit `ENERGY`-Block) und IR-Lesekopf an einem Stromzähler
// (SML-Skript, Sensorname und Feldnamen stehen im Skript des Nutzers und sind deshalb einstellbar).
//
// EXPERIMENTELL: Das Format stammt aus der Tasmota-Dokumentation, nicht aus Messungen an echten
// Geräten (Registerkarten: erst messen, dann glauben). Die Prüfungen laufen gegen nachgebaute
// Antworten (`.tools/test-tasmota.php`). Web-Passwort des Geräts wird in dieser Version nicht unterstützt.
// ---------------------------------------------------------------------------

class MHUB_TasmotaClient
{
    private $host;
    private $port;
    private $timeout;
    private $lastError = '';

    /** Web-Passwort des Geräts (leer = keines). Tasmota kennt nur den Benutzer „admin“. Taucht in keinem Fehlertext auf. */
    private $password;
    /** true = der letzte Abruf kam gar nicht an (Netzwerkfehler), im Unterschied zu einer Fehlerantwort des Geräts. */
    public $unreachable = false;

    public function __construct(string $host, int $port = 80, float $timeout = 4.0, string $password = '')
    {
        $this->host     = trim($host);
        $this->port     = $port > 0 ? $port : 80;
        $this->timeout  = $timeout;
        $this->password = $password;
    }

    public function getLastError(): string
    {
        return $this->lastError;
    }

    /** Vom Treiber gesetzte Fehlermeldung (z. B. kein Energiesensor in der Antwort). */
    public function setError(string $text): void
    {
        $this->lastError = $text;
    }

    /**
     * Sensordaten des Geräts (`StatusSNS`) oder null. Genau ein HTTP-Aufruf; Tasmota-Geräte sind schwach
     * und vertragen keine parallelen oder schnell aufeinanderfolgenden Anfragen.
     */
    public function getSensors(): ?array
    {
        $this->lastError = '';
        if ($this->host === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $this->host)) {
            $this->lastError = MHUB_Text::t('Invalid host name or IP address.');
            return null;
        }
        $url = 'http://' . $this->host . ($this->port !== 80 ? ':' . $this->port : '');
        // Mit gesetztem Web-Passwort verlangt Tasmota Benutzer und Passwort als Parameter der Abfrage (Tasmota-Doku,
        // Commands → Web Requests: /cm?user=admin&password=…&cmnd=…). Nur im Klartext auf dem lokalen Netz.
        $url .= '/cm?' . ($this->password !== '' ? 'user=admin&password=' . rawurlencode($this->password) . '&' : '') . 'cmnd=' . rawurlencode('Status 8');
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, max(1, (int)ceil($this->timeout / 2)));
        curl_setopt($ch, CURLOPT_TIMEOUT, max(1, (int)ceil($this->timeout)));
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        $this->unreachable = $err !== '';
        if ($err !== '') {
            $this->lastError = MHUB_Text::t('Network error: %s', $err);
            return null;
        }
        if ($code === 401) {
            $this->lastError = $this->passwordHint();
            return null;
        }
        if ($code !== 200) {
            $this->lastError = MHUB_Text::t('The device answered with HTTP status %d.', $code);
            return null;
        }
        $json = json_decode((string)$body, true);
        if (is_array($json) && !isset($json['StatusSNS']) && isset($json['WARNING'])) {
            $this->lastError = $this->passwordHint();   // „Need user=<username>&password=<password>“
            return null;
        }
        if (!is_array($json)) {
            $this->lastError = MHUB_Text::t('The response is not valid JSON — is this a Tasmota device?');
            return null;
        }
        if (!isset($json['StatusSNS']) || !is_array($json['StatusSNS'])) {
            $this->lastError = MHUB_Text::t('No sensor data in the response — does the device have a sensor or an SML script?');
            return null;
        }
        return $json['StatusSNS'];
    }

    /** Erklärt, was bei einer Passwort-Antwort zu tun ist; ohne gespeichertes Passwort etwas anderes als mit. */
    private function passwordHint(): string
    {
        return $this->password === ''
            ? MHUB_Text::t('The device asks for a web password. Enter it in the form (field "Web password") and click "Save password".')
            : MHUB_Text::t('The device rejected the web password — please check it in the form and save it again.');
    }
}

class MHUB_TasmotaDriver implements MHUB_MeterDriverInterface
{
    // Feldnamen, die automatisch erkannt werden (Groß-/Kleinschreibung egal). Tasmota ENERGY: Power, Total,
    // ExportActive; SML-Skripte benennen die Felder frei — übliche Namen sind Total_in/Total_out/Power_curr.
    private const POWER_FIELDS  = ['Power', 'Power_curr', 'PowerCurr', 'Power_in'];
    private const IMPORT_FIELDS = ['Total', 'Total_in', 'TotalIn', 'ImportActive'];
    private const EXPORT_FIELDS = ['ExportActive', 'Export', 'Total_out', 'TotalOut'];

    public function getBaseVars()
    {
        return [
            ['power_total',   'Total active power',  'F', 'NRG.Watt', true,  'total',  'Tasmota ENERGY.Power / SML power field (W)'],
            ['energy_import', 'Active energy import', 'F', 'NRG.kWh', true,  'energy', 'Tasmota ENERGY.Total / SML Total_in'],
            ['energy_export', 'Active energy export', 'F', 'NRG.kWh', true,  'energy', 'Tasmota ENERGY.ExportActive / SML Total_out'],
            ['connected',     'Connection',           'B', '~Alert.Reversed', false, 'errors', ''],
        ];
    }

    public function getOptionalGroups()
    {
        return [
            'GroupElectrical' => ['caption' => 'Voltage and current (average)', 'vars' => [
                ['voltage_avg', 'Average voltage', 'F', 'NRG.Volt',   false, 'total', 'Tasmota ENERGY.Voltage'],
                ['current_avg', 'Average current', 'F', 'NRG.Ampere', false, 'total', 'Tasmota ENERGY.Current'],
            ]],
            'GroupPowerPhase' => ['caption' => 'Active power per phase', 'vars' => [
                ['p_l1', 'Active power L1', 'F', 'NRG.Watt', false, 'power', 'Tasmota ENERGY.Power[0]'],
                ['p_l2', 'Active power L2', 'F', 'NRG.Watt', false, 'power', 'Tasmota ENERGY.Power[1]'],
                ['p_l3', 'Active power L3', 'F', 'NRG.Watt', false, 'power', 'Tasmota ENERGY.Power[2]'],
            ]],
            'GroupVoltagePhase' => ['caption' => 'Voltage per phase', 'vars' => [
                ['u_l1_n', 'Voltage L1', 'F', 'NRG.Volt', false, 'voltage', 'Tasmota ENERGY.Voltage[0]'],
                ['u_l2_n', 'Voltage L2', 'F', 'NRG.Volt', false, 'voltage', 'Tasmota ENERGY.Voltage[1]'],
                ['u_l3_n', 'Voltage L3', 'F', 'NRG.Volt', false, 'voltage', 'Tasmota ENERGY.Voltage[2]'],
            ]],
            'GroupCurrentPhase' => ['caption' => 'Current per phase', 'vars' => [
                ['i_l1', 'Current L1', 'F', 'NRG.Ampere', false, 'current', 'Tasmota ENERGY.Current[0]'],
                ['i_l2', 'Current L2', 'F', 'NRG.Ampere', false, 'current', 'Tasmota ENERGY.Current[1]'],
                ['i_l3', 'Current L3', 'F', 'NRG.Ampere', false, 'current', 'Tasmota ENERGY.Current[2]'],
            ]],
        ];
    }

    public function getProfiles()    { return []; }
    public function getEnumProfiles(){ return []; }

    /** Sensorobjekt aus StatusSNS: ausdrücklich genannt, sonst ENERGY, sonst das erste Objekt mit bekannten Energiefeldern. */
    public static function findSensor(array $sns, string $wanted): ?array
    {
        if ($wanted !== '') {
            foreach ($sns as $k => $v) {
                if (is_array($v) && strcasecmp((string)$k, $wanted) === 0) {
                    return $v;
                }
            }
            return null;
        }
        if (isset($sns['ENERGY']) && is_array($sns['ENERGY'])) {
            return $sns['ENERGY'];
        }
        $known = array_merge(self::POWER_FIELDS, self::IMPORT_FIELDS, self::EXPORT_FIELDS);
        foreach ($sns as $v) {
            if (is_array($v) && self::field($v, $known) !== null) {
                return $v;
            }
        }
        return null;
    }

    /** Wert eines Feldes (erster Treffer der Namensliste, ohne Beachtung der Schreibweise); Zahl, Zahlenliste oder null. */
    public static function field(array $obj, array $names)
    {
        foreach ($names as $name) {
            foreach ($obj as $k => $v) {
                if (strcasecmp((string)$k, $name) !== 0) {
                    continue;
                }
                if (is_numeric($v)) {
                    return (float)$v;
                }
                if (is_array($v) && $v && count(array_filter($v, 'is_numeric')) === count($v)) {
                    return array_map('floatval', array_values($v));
                }
            }
        }
        return null;
    }

    private function names(array $defaults, string $override): array
    {
        return $override !== '' ? [$override] : $defaults;
    }

    private function sensor($client, $hub): ?array
    {
        $sns = $client->getSensors();
        if ($sns === null) {
            return null;
        }
        $obj = self::findSensor($sns, trim((string)$hub->HttpSetting('TasmotaSensor')));
        if ($obj === null) {
            $client->setError(MHUB_Text::t('No energy sensor found in the response — enter the sensor name from your Tasmota script.'));
        }
        return $obj;
    }

    public function readFast($client, $hub)
    {
        $obj = $this->sensor($client, $hub);
        if ($obj === null) {
            $hub->SetVarBool('connected', false);
            return false;
        }
        $hub->SetVarBool('connected', true);

        $p = self::field($obj, $this->names(self::POWER_FIELDS, trim((string)$hub->HttpSetting('TasmotaFieldPower'))));
        if (is_array($p)) {            // mehrphasig: Liste je Phase → Summe, Einzelwerte in der Phasengruppe
            if ($hub->GroupActive('GroupPowerPhase')) {
                foreach (['p_l1', 'p_l2', 'p_l3'] as $i => $id) {
                    if (isset($p[$i])) { $hub->SetVarFloat($id, $p[$i]); }
                }
            }
            $p = array_sum($p);
        }
        if ($p !== null) {
            $hub->SetVarFloat('power_total', $p);
        }
        $this->phaseValues($obj, 'Voltage', ['u_l1_n', 'u_l2_n', 'u_l3_n'], 'voltage_avg', 'GroupVoltagePhase', $hub);
        $this->phaseValues($obj, 'Current', ['i_l1', 'i_l2', 'i_l3'], 'current_avg', 'GroupCurrentPhase', $hub);
        return true;
    }

    /** Spannung/Strom: Einzelwert oder Liste je Phase; Mittelwert in die Gruppe „Spannung und Strom“, Einzelwerte in die Phasengruppe. */
    private function phaseValues(array $obj, string $field, array $phaseIds, string $avgId, string $phaseGroup, $hub): void
    {
        $v = self::field($obj, [$field]);
        if ($v === null) {
            return;
        }
        if (is_array($v)) {
            if ($hub->GroupActive($phaseGroup)) {
                foreach ($phaseIds as $i => $id) {
                    if (isset($v[$i])) { $hub->SetVarFloat($id, $v[$i]); }
                }
            }
            $v = array_sum($v) / count($v);
        }
        if ($hub->GroupActive('GroupElectrical')) {
            $hub->SetVarFloat($avgId, $v);
        }
    }

    public function readSlow($client, $hub)
    {
        $obj = $this->sensor($client, $hub);
        if ($obj === null) {
            return;
        }
        // Der ENERGY-Block meldet immer kWh; bei SML-Skripten hängt die Einheit vom Skript ab (Einstellung).
        $unitWh = strtolower((string)$hub->HttpSetting('TasmotaEnergyUnit')) === 'wh' && !self::isEnergyBlock($obj);
        foreach ([['energy_import', self::IMPORT_FIELDS, 'TasmotaFieldImport'], ['energy_export', self::EXPORT_FIELDS, 'TasmotaFieldExport']] as [$ident, $defaults, $setting]) {
            $v = self::field($obj, $this->names($defaults, trim((string)$hub->HttpSetting($setting))));
            if (is_array($v)) {
                $v = array_sum($v);
            }
            if ($v === null) {
                continue;
            }
            $hub->SetVarEnergykWh($ident, $unitWh ? $v / 1000.0 : $v);
        }
    }

    /** Ist das Sensorobjekt der Standard-ENERGY-Block (erkennbar an TotalStartTime/Today/Yesterday)? Dann ist die Einheit sicher kWh. */
    private static function isEnergyBlock(array $obj): bool
    {
        foreach (['TotalStartTime', 'Today', 'Yesterday'] as $k) {
            foreach ($obj as $key => $_) {
                if (strcasecmp((string)$key, $k) === 0) {
                    return true;
                }
            }
        }
        return false;
    }
}

// ---------------------------------------------------------------------------
// MHUB_ShellyMqttClient / MHUB_ShellyMqttDriver — Shelly Gen2+ über MQTT (experimentell, Plug S bestätigt)
//
// Nicht abgefragt, sondern mitgehört: Das Gerät sendet an den MQTT-Server von Symcon, die Brücke
// MeterHubMqttBridge führt den letzten bekannten Zustand zusammen, der Hub holt ihn im eigenen Takt ab.
// Komponenten und Felder (Shelly-Dokumentation, nicht an einem Gerät gemessen):
//   em:N     total_act_power, a/b/c_act_power, a/b/c_voltage, a/b/c_current   (Pro 3EM, 3EM Gen3 …)
//   emdata:N total_act, total_act_ret (Wh)
//   em1:N    act_power, voltage, current;  em1data:N  total_act_energy, total_act_ret_energy (Wh)
//   pm1:N / switch:N  apower, voltage, current, aenergy.total, ret_aenergy.total (Wh)
// Vorzeichen: + = Bezug, − = Einspeisung (wie in MeterHub). Nur lesend: es wird nichts veröffentlicht.
// ---------------------------------------------------------------------------

class MHUB_ShellyMqttClient
{
    /** Ältere Nachrichten gelten als „Gerät sendet nicht mehr" (Shelly sendet nur bei Änderungen, ein Takt von Minuten ist normal). */
    public const STALE_AFTER = 900;

    private $bridgeId;
    private $topic;
    private $channel;
    private $lastError = '';

    public function __construct(int $bridgeId, string $topic, int $channel = 0)
    {
        $this->bridgeId = $bridgeId;
        $this->topic    = trim($topic);
        $this->channel  = max(0, $channel);
    }

    public function getLastError(): string
    {
        return $this->lastError;
    }

    public function setError(string $text): void
    {
        $this->lastError = $text;
    }

    public function getChannel(): int
    {
        return $this->channel;
    }

    /** Letzter Zustand des Geräts ('components', 'age', 'online') oder null mit Fehlertext. */
    public function getDevice(): ?array
    {
        $this->lastError = '';
        if ($this->bridgeId <= 0) {
            $this->lastError = MHUB_Text::t('No MQTT bridge selected.');
            return null;
        }
        if ($this->topic === '') {
            $this->lastError = MHUB_Text::t('No MQTT ID of the device entered.');
            return null;
        }
        if (!function_exists('MHUBM_GetDevice') || !@IPS_InstanceExists($this->bridgeId)) {
            $this->lastError = MHUB_Text::t('The selected MQTT bridge does not exist.');
            return null;
        }
        $r = json_decode((string)@MHUBM_GetDevice($this->bridgeId, $this->topic), true);
        if (!is_array($r) || empty($r['ok'])) {
            switch (is_array($r) ? (string)($r['error'] ?? '') : '') {
                case 'not_connected':
                    $this->lastError = MHUB_Text::t('The bridge is not connected to an MQTT server.');
                    break;
                case 'parent_inactive':
                    $this->lastError = MHUB_Text::t('The MQTT server is not active.');
                    break;
                case 'no_topic':
                    $this->lastError = MHUB_Text::t('No MQTT ID of the device entered.');
                    break;
                default:
                    $this->lastError = MHUB_Text::t('No message from the device yet — is MQTT switched on at the Shelly, with this MQTT ID, towards the Symcon MQTT server?');
            }
            return null;
        }
        if (($r['online'] ?? null) === false) {
            $this->lastError = MHUB_Text::t('The device reports itself offline (MQTT last will).');
            return null;
        }
        if ((int)($r['age'] ?? 0) > self::STALE_AFTER) {
            $this->lastError = MHUB_Text::t('The last message is %d s old — the device sends nothing any more.', (int)$r['age']);
            return null;
        }
        return ['components' => is_array($r['components'] ?? null) ? $r['components'] : [], 'age' => (int)($r['age'] ?? 0)];
    }
}

class MHUB_ShellyMqttDriver implements MHUB_MeterDriverInterface
{
    public function getBaseVars()
    {
        return [
            ['power_total',   'Total active power',  'F', 'NRG.Watt', true,  'total',  'Shelly em total_act_power / em1 act_power / switch apower (W)'],
            ['energy_import', 'Active energy import', 'F', 'NRG.kWh', true,  'energy', 'Shelly emdata total_act / em1data total_act_energy / aenergy.total (Wh → kWh)'],
            ['energy_export', 'Active energy export', 'F', 'NRG.kWh', true,  'energy', 'Shelly emdata total_act_ret / em1data total_act_ret_energy / ret_aenergy.total (Wh → kWh)'],
            ['connected',     'Connection',           'B', '~Alert.Reversed', false, 'errors', ''],
        ];
    }

    public function getOptionalGroups()
    {
        return [
            'GroupElectrical' => ['caption' => 'Voltage and current (average)', 'vars' => [
                ['voltage_avg', 'Average voltage', 'F', 'NRG.Volt',   false, 'total', 'Shelly voltage (average of the phases)'],
                ['current_avg', 'Average current', 'F', 'NRG.Ampere', false, 'total', 'Shelly current (average of the phases)'],
            ]],
            'GroupPowerPhase' => ['caption' => 'Active power per phase', 'vars' => [
                ['p_l1', 'Active power L1', 'F', 'NRG.Watt', false, 'power', 'Shelly em a_act_power'],
                ['p_l2', 'Active power L2', 'F', 'NRG.Watt', false, 'power', 'Shelly em b_act_power'],
                ['p_l3', 'Active power L3', 'F', 'NRG.Watt', false, 'power', 'Shelly em c_act_power'],
            ]],
            'GroupVoltagePhase' => ['caption' => 'Voltage per phase', 'vars' => [
                ['u_l1_n', 'Voltage L1', 'F', 'NRG.Volt', false, 'voltage', 'Shelly em a_voltage'],
                ['u_l2_n', 'Voltage L2', 'F', 'NRG.Volt', false, 'voltage', 'Shelly em b_voltage'],
                ['u_l3_n', 'Voltage L3', 'F', 'NRG.Volt', false, 'voltage', 'Shelly em c_voltage'],
            ]],
            'GroupCurrentPhase' => ['caption' => 'Current per phase', 'vars' => [
                ['i_l1', 'Current L1', 'F', 'NRG.Ampere', false, 'current', 'Shelly em a_current'],
                ['i_l2', 'Current L2', 'F', 'NRG.Ampere', false, 'current', 'Shelly em b_current'],
                ['i_l3', 'Current L3', 'F', 'NRG.Ampere', false, 'current', 'Shelly em c_current'],
            ]],
        ];
    }

    public function getProfiles()    { return []; }
    public function getEnumProfiles(){ return []; }

    private static function num($v): ?float
    {
        return (is_int($v) || is_float($v) || (is_string($v) && is_numeric($v))) ? (float)$v : null;
    }

    private static function path(array $a, string $dotted): ?float
    {
        foreach (explode('.', $dotted) as $k) {
            if (!is_array($a) || !array_key_exists($k, $a)) {
                return null;
            }
            $a = $a[$k];
        }
        return self::num($a);
    }

    /**
     * Welche Komponente liefert den Zähler? Bevorzugt in der Reihenfolge em → em1 → pm1 → switch (Kanal N).
     * @return array{kind: string, data: array, energy: array}|null
     */
    public static function pick(array $components, int $channel): ?array
    {
        $n = (string)$channel;
        foreach ([['em', 'emdata'], ['em1', 'em1data'], ['pm1', ''], ['switch', '']] as [$kind, $energyKind]) {
            $key = $kind . ':' . $n;
            if (isset($components[$key]) && is_array($components[$key])) {
                $energy = $energyKind !== '' && isset($components[$energyKind . ':' . $n]) && is_array($components[$energyKind . ':' . $n])
                    ? $components[$energyKind . ':' . $n]
                    : ($energyKind === '' ? $components[$key] : []);
                return ['kind' => $kind, 'data' => $components[$key], 'energy' => $energy];
            }
        }
        return null;
    }

    private function device($client): ?array
    {
        $d = $client->getDevice();
        if ($d === null) {
            return null;
        }
        $p = self::pick($d['components'], $client->getChannel());
        if ($p === null) {
            $client->setError(MHUB_Text::t('The messages contain no energy meter (em, em1, pm1 or switch) for channel %d — check the channel number.', $client->getChannel()));
        }
        return $p;
    }

    public function readFast($client, $hub)
    {
        $p = $this->device($client);
        if ($p === null) {
            $hub->SetVarBool('connected', false);
            return false;
        }
        $hub->SetVarBool('connected', true);
        if (method_exists($hub, 'NoteShellyKind')) {
            $hub->NoteShellyKind($p['kind']);   // em = dreiphasig; switch/pm1/em1 = ein Kanal, eine Phase
        }
        $d = $p['data'];
        if ($p['kind'] === 'em') {
            $power = self::num($d['total_act_power'] ?? null);
            if ($power !== null) { $hub->SetVarFloat('power_total', $power); }
            $volt = []; $cur = [];
            foreach (['a' => 1, 'b' => 2, 'c' => 3] as $ph => $i) {
                $pp = self::num($d[$ph . '_act_power'] ?? null);
                $u  = self::num($d[$ph . '_voltage'] ?? null);
                $c  = self::num($d[$ph . '_current'] ?? null);
                if ($pp !== null && $hub->GroupActive('GroupPowerPhase'))   { $hub->SetVarFloat('p_l' . $i, $pp); }
                if ($u !== null) { $volt[] = $u; if ($hub->GroupActive('GroupVoltagePhase')) { $hub->SetVarFloat('u_l' . $i . '_n', $u); } }
                if ($c !== null) { $cur[]  = $c; if ($hub->GroupActive('GroupCurrentPhase')) { $hub->SetVarFloat('i_l' . $i, $c); } }
            }
            if ($volt && $hub->GroupActive('GroupElectrical')) { $hub->SetVarFloat('voltage_avg', array_sum($volt) / count($volt)); }
            if ($cur  && $hub->GroupActive('GroupElectrical')) { $hub->SetVarFloat('current_avg', array_sum($cur) / count($cur)); }
            return true;
        }
        $power = self::num($d[$p['kind'] === 'em1' ? 'act_power' : 'apower'] ?? null);
        if ($power !== null) { $hub->SetVarFloat('power_total', $power); }
        $u = self::num($d['voltage'] ?? null);
        $c = self::num($d['current'] ?? null);
        if ($hub->GroupActive('GroupElectrical')) {
            if ($u !== null) { $hub->SetVarFloat('voltage_avg', $u); }
            if ($c !== null) { $hub->SetVarFloat('current_avg', $c); }
        }
        return true;
    }

    public function readSlow($client, $hub)
    {
        $p = $this->device($client);
        if ($p === null) {
            return;
        }
        $e = $p['energy'];
        switch ($p['kind']) {
            case 'em':   $imp = self::num($e['total_act'] ?? null);              $exp = self::num($e['total_act_ret'] ?? null); break;
            case 'em1':  $imp = self::num($e['total_act_energy'] ?? null);       $exp = self::num($e['total_act_ret_energy'] ?? null); break;
            default:     $imp = self::path($e, 'aenergy.total');                 $exp = self::path($e, 'ret_aenergy.total');
        }
        // Zählerstände in Wh; nur setzen, was das Gerät tatsächlich gesendet hat (Shelly sendet sie seltener als die Leistung)
        if ($imp !== null) { $hub->SetVarEnergykWh('energy_import', $imp / 1000.0); }
        if ($exp !== null) { $hub->SetVarEnergykWh('energy_export', $exp / 1000.0); }
    }
}

// ---------------------------------------------------------------------------
// MHUB_SmaSpeedwireClient / MHUB_SmaSpeedwireDriver — SMA Sunny Home Manager 2.0 und SMA Energy Meter (experimentell)
//
// Die Geräte senden ihre Werte von selbst per Multicast; MeterHubSpeedwireBridge empfängt sie, hier wird nur der letzte
// Stand abgeholt. Kennungen und Auflösung laut SMA „EMETER-Protocol-TI-en-10" (siehe Brücke); die Werte kommen bereits
// in W, var, VA, A, V, Hz und kWh an. Bezug ist „+", Einspeisung „−". Noch an keinem Gerät bestätigt.
// ---------------------------------------------------------------------------

class MHUB_SmaSpeedwireClient
{
    /** Die Geräte senden mindestens jede Sekunde; so lange ohne Telegramm heißt: es kommt nichts mehr an. */
    public const STALE_AFTER = 60;

    private $bridgeId;
    private $serial;
    private $lastError = '';

    public function __construct(int $bridgeId, string $serial)
    {
        $this->bridgeId = $bridgeId;
        $this->serial   = trim($serial);
    }

    public function getLastError(): string
    {
        return $this->lastError;
    }

    /** Letzter Stand des Geräts ('serial', 'age', 'values') oder null mit Fehlertext. */
    public function getDevice(): ?array
    {
        $this->lastError = '';
        if ($this->bridgeId <= 0) {
            $this->lastError = MHUB_Text::t('No SMA Speedwire bridge selected.');
            return null;
        }
        if (!function_exists('MHUBS_GetDevice') || !@IPS_InstanceExists($this->bridgeId)) {
            $this->lastError = MHUB_Text::t('The selected SMA Speedwire bridge does not exist.');
            return null;
        }
        $r = json_decode((string)@MHUBS_GetDevice($this->bridgeId, $this->serial), true);
        if (!is_array($r) || empty($r['ok'])) {
            $serials = is_array($r) ? implode(', ', (array)($r['serials'] ?? [])) : '';
            switch (is_array($r) ? (string)($r['error'] ?? '') : '') {
                case 'not_connected':
                    $this->lastError = MHUB_Text::t('The bridge is not connected to a Multicast Socket.');
                    break;
                case 'parent_inactive':
                    $this->lastError = MHUB_Text::t('The Multicast Socket is not active.');
                    break;
                case 'several':
                    $this->lastError = MHUB_Text::t('Several SMA devices are sending — enter the serial number of the one to read (received: %s).', $serials);
                    break;
                case 'unknown_serial':
                    $this->lastError = MHUB_Text::t('Nothing received from serial number %s (received: %s).', $this->serial, $serials);
                    break;
                default:
                    $this->lastError = MHUB_Text::t('Nothing received yet — is the Home Manager or Energy Meter in the same network as Symcon?');
            }
            return null;
        }
        if ((int)($r['age'] ?? 0) > self::STALE_AFTER) {
            $this->lastError = MHUB_Text::t('The last message is %d s old — the device sends nothing any more.', (int)$r['age']);
            return null;
        }
        return ['serial' => (int)($r['serial'] ?? 0), 'age' => (int)($r['age'] ?? 0), 'values' => is_array($r['values'] ?? null) ? $r['values'] : []];
    }
}

class MHUB_SmaSpeedwireDriver implements MHUB_MeterDriverInterface
{
    public function getBaseVars()
    {
        return [
            ['power_total',   'Total active power',  'F', 'NRG.Watt', true,  'total',  'OBIS 1.4.0 − 2.4.0'],
            ['energy_import', 'Active energy import', 'F', 'NRG.kWh', true,  'energy', 'OBIS 1.8.0'],
            ['energy_export', 'Active energy export', 'F', 'NRG.kWh', true,  'energy', 'OBIS 2.8.0'],
            ['connected',     'Connection',           'B', '~Alert.Reversed', false, 'errors', ''],
        ];
    }

    public function getOptionalGroups()
    {
        $phase = function (string $ident, string $caption, string $profile, string $cat, string $obis): array {
            return [$ident, $caption, 'F', $profile, false, $cat, 'OBIS ' . $obis];
        };
        return [
            'GroupElectrical' => ['caption' => 'Voltage and current (average)', 'vars' => [
                ['voltage_avg', 'Average voltage', 'F', 'NRG.Volt',   false, 'total', 'OBIS 32/52/72.4.0'],
                ['current_avg', 'Average current', 'F', 'NRG.Ampere', false, 'total', 'OBIS 31/51/71.4.0'],
                ['frequency',   'Frequency',       'F', 'MHB.Hz',     false, 'total', 'OBIS 14.4.0'],
                ['pf_total',    'Total power factor', 'F', 'MHB.PF',  false, 'total', 'OBIS 13.4.0'],
            ]],
            'GroupPowerPhase' => ['caption' => 'Active power per phase', 'vars' => [
                $phase('p_l1', 'Active power L1', 'NRG.Watt', 'power', '21.4.0 − 22.4.0'),
                $phase('p_l2', 'Active power L2', 'NRG.Watt', 'power', '41.4.0 − 42.4.0'),
                $phase('p_l3', 'Active power L3', 'NRG.Watt', 'power', '61.4.0 − 62.4.0'),
            ]],
            'GroupVoltagePhase' => ['caption' => 'Voltage per phase', 'vars' => [
                $phase('u_l1_n', 'Voltage L1', 'NRG.Volt', 'voltage', '32.4.0'),
                $phase('u_l2_n', 'Voltage L2', 'NRG.Volt', 'voltage', '52.4.0'),
                $phase('u_l3_n', 'Voltage L3', 'NRG.Volt', 'voltage', '72.4.0'),
            ]],
            'GroupCurrentPhase' => ['caption' => 'Current per phase', 'vars' => [
                $phase('i_l1', 'Current L1', 'NRG.Ampere', 'current', '31.4.0'),
                $phase('i_l2', 'Current L2', 'NRG.Ampere', 'current', '51.4.0'),
                $phase('i_l3', 'Current L3', 'NRG.Ampere', 'current', '71.4.0'),
            ]],
            'GroupEnergyPhase' => ['caption' => 'Energy per phase (import/export)', 'vars' => [
                ['energy_import_l1', 'Active energy import L1',  'F', 'NRG.kWh', true, 'energy', 'OBIS 21.8.0'],
                ['energy_export_l1', 'Active energy export L1', 'F', 'NRG.kWh', true, 'energy', 'OBIS 22.8.0'],
                ['energy_import_l2', 'Active energy import L2',  'F', 'NRG.kWh', true, 'energy', 'OBIS 41.8.0'],
                ['energy_export_l2', 'Active energy export L2', 'F', 'NRG.kWh', true, 'energy', 'OBIS 42.8.0'],
                ['energy_import_l3', 'Active energy import L3',  'F', 'NRG.kWh', true, 'energy', 'OBIS 61.8.0'],
                ['energy_export_l3', 'Active energy export L3', 'F', 'NRG.kWh', true, 'energy', 'OBIS 62.8.0'],
            ]],
        ];
    }

    public function getProfiles()    { return []; }
    public function getEnumProfiles(){ return []; }

    private static function num(array $v, string $key): ?float
    {
        return isset($v[$key]) && (is_int($v[$key]) || is_float($v[$key])) ? (float)$v[$key] : null;
    }

    /** Bezug minus Einspeisung; null, wenn keiner von beiden gesendet wurde. */
    private static function net(array $v, int $index): ?float
    {
        $imp = self::num($v, $index . '.4');
        $exp = self::num($v, ($index + 1) . '.4');
        return ($imp === null && $exp === null) ? null : (float)$imp - (float)$exp;
    }

    public function readFast($client, $hub)
    {
        $d = $client->getDevice();
        if ($d === null) {
            $hub->SetVarBool('connected', false);
            return false;
        }
        $hub->SetVarBool('connected', true);
        $v = $d['values'];
        $power = self::net($v, 1);
        if ($power !== null) { $hub->SetVarFloat('power_total', $power); }
        $volt = []; $cur = [];
        foreach ([1 => 20, 2 => 40, 3 => 60] as $i => $off) {
            $p = self::net($v, $off + 1);
            $u = self::num($v, ($off + 12) . '.4');
            $c = self::num($v, ($off + 11) . '.4');
            if ($p !== null && $hub->GroupActive('GroupPowerPhase')) { $hub->SetVarFloat('p_l' . $i, $p); }
            if ($u !== null) { $volt[] = $u; if ($hub->GroupActive('GroupVoltagePhase')) { $hub->SetVarFloat('u_l' . $i . '_n', $u); } }
            if ($c !== null) { $cur[]  = $c; if ($hub->GroupActive('GroupCurrentPhase')) { $hub->SetVarFloat('i_l' . $i, $c); } }
        }
        if ($hub->GroupActive('GroupElectrical')) {
            if ($volt) { $hub->SetVarFloat('voltage_avg', array_sum($volt) / count($volt)); }
            if ($cur)  { $hub->SetVarFloat('current_avg', array_sum($cur) / count($cur)); }
            $hz = self::num($v, '14.4');
            if ($hz !== null) { $hub->SetVarFloat('frequency', $hz); }
            $pf = self::num($v, '13.4');
            if ($pf !== null) { $hub->SetVarFloat('pf_total', $pf); }
        }
        return true;
    }

    public function readSlow($client, $hub)
    {
        $d = $client->getDevice();
        if ($d === null) {
            return;
        }
        $v = $d['values'];
        $pairs = [['energy_import', '1.8'], ['energy_export', '2.8']];
        if ($hub->GroupActive('GroupEnergyPhase')) {
            foreach ([1 => 20, 2 => 40, 3 => 60] as $i => $off) {
                $pairs[] = ['energy_import_l' . $i, ($off + 1) . '.8'];
                $pairs[] = ['energy_export_l' . $i, ($off + 2) . '.8'];
            }
        }
        foreach ($pairs as [$ident, $key]) {
            $kwh = self::num($v, $key);
            if ($kwh !== null) { $hub->SetVarEnergykWh($ident, $kwh); }
        }
    }
}

// ---------------------------------------------------------------------------
// MHUB_BlueLogScadaInverterDriver — Meteocontrol blue'Log, SCADA-Schnittstelle
// (Lizenz 557.009), Wechselrichter-Registerblock.
//
// Ein blue'Log (Solarpark-Datenlogger) kann JEDES angeschlossene Gerät unter
// einer eigenen „SCADA-Adresse" im selben, herstellerweiten Registerschema
// anbieten — die Adresse selbst wird AUF DEM blue'Log konfiguriert
// (Geräteliste → Spalte „SCADA Adresse", Schaltflächen „SCADA Adressen
// ändern/zurücksetzen"), nicht in MeterHub. Adresse 97 ist reserviert für
// das blue'Log selbst (allgemeine Werte/Summen); jedes angeschlossene Gerät
// bekommt eine eigene, frei vergebene Adresse (an Dietmars Solarpark ab 100
// aufwärts) — diese Adresse ist die `UnitId` dieser Instanz.
//
// Live an Dietmars Solarpark verifiziert (07.09.2026, 48 Wechselrichter-
// Instanzen „WR <Feld>.1.<Kombiner>.<WR>", SCADA-Adressen 100–198): FC 0x03,
// Register 41000 (P_AC), Float32 wortgetauscht (CDAB) — `ByteOrder 3` direkt
// aus Symcons eigener ModBus-Address-Konfiguration an derselben Anlage
// abgelesen (Registerkarten: erst messen, dann glauben), nicht aus der
// Herstellerdoku angenommen. Registeradressen laut Meteocontrol „SCADA
// Interface Register V2.27.0" (557009-SCADA-interface).
// ---------------------------------------------------------------------------

class MHUB_BlueLogScadaInverterDriver implements MHUB_MeterDriverInterface
{
    /** Register 40000, Gerätetyp-Meldung — von beiden SCADA-Treibern geteilt. */
    public const DEVICE_TYPE_ENUM = [
        0 => ['Data logger (blue\'Log)', 0x808080],
        1 => ['Inverter',         0x00A000],
        2 => ['Sensor',                 0x0080C0],
        3 => ['Meter',                 0x0080C0],
        4 => ['String',                 0x808000],
        5 => ['Tracker',                0x808000],
        6 => ['Status DI external',       0x808080],
        7 => ['Genset',                 0xC08000],
        8 => ['Battery',               0x8000C0],
        9 => ['Kraftwerksregler',       0x808080],
    ];

    public function getBaseVars()
    {
        return [
            ['power_total',   'AC active power',           'F', 'NRG.Watt',   true,  'total',  'FC3 41000 (P_AC)'],
            ['energy_export', 'Total yield',             'F', 'NRG.kWh', true,  'energy', 'FC3 41066 (E_TOTAL, Wh)'],
            ['frequency',     'Grid frequency',              'F', 'MHB.Hz',  false, 'total',  'FC3 41012 (F_AC)'],
            ['device_type',   'Device type (SCADA message)', 'I', 'MHB.BlueLogDeviceType', false, 'total', 'FC3 40000'],
            ['connected',     'Connection',                'B', '~Alert.Reversed', false, 'errors', ''],
        ];
    }

    public function getOptionalGroups()
    {
        return [
            'GroupVoltagePhase' => ['caption' => 'Voltage per phase (AC)', 'vars' => [
                ['u_l1_n', 'Voltage L1', 'F', 'NRG.Volt', false, 'voltage', 'FC3 41040 (U_AC1)'],
                ['u_l2_n', 'Voltage L2', 'F', 'NRG.Volt', false, 'voltage', 'FC3 41042 (U_AC2)'],
                ['u_l3_n', 'Voltage L3', 'F', 'NRG.Volt', false, 'voltage', 'FC3 41044 (U_AC3)'],
            ]],
            'GroupCurrentPhase' => ['caption' => 'Current per phase (AC)', 'vars' => [
                ['i_l1', 'Current L1', 'F', 'NRG.Ampere', false, 'current', 'FC3 41052 (I_AC1)'],
                ['i_l2', 'Current L2', 'F', 'NRG.Ampere', false, 'current', 'FC3 41054 (I_AC2)'],
                ['i_l3', 'Current L3', 'F', 'NRG.Ampere', false, 'current', 'FC3 41056 (I_AC3)'],
            ]],
            'GroupDc' => ['caption' => 'DC side (total of all strings)', 'vars' => [
                ['p_dc', 'DC power', 'F', 'NRG.Watt',   false, 'dc', 'FC3 41080 (P_DC)'],
                ['u_dc', 'DC voltage', 'F', 'NRG.Volt',   false, 'dc', 'FC3 41082 (U_DC)'],
                ['i_dc', 'DC current',    'F', 'NRG.Ampere', false, 'dc', 'FC3 41084 (I_DC)'],
            ]],
        ];
    }

    public function getProfiles() { return []; }

    public function getEnumProfiles()
    {
        return ['MHB.BlueLogDeviceType' => self::DEVICE_TYPE_ENUM];
    }

    public function readFast($mb, $hub)
    {
        // blue'Log SCADA liefert Float32 immer wortgetauscht (CDAB) — fest für
        // dieses Interface, unabhängig vom nutzerseitigen WordSwap-Schalter.
        $mb->setWordSwap(true);

        $r = $mb->readHolding(41000, 14); // 41000..41013 (P_AC .. F_AC)
        if ($r === null) {
            $hub->SetVarBool('connected', false);
            return false;
        }
        $hub->SetVarBool('connected', true);
        $hub->SetVarFloat('power_total', $mb->readFloat32($r, 0));  // 41000
        $hub->SetVarFloat('frequency',   $mb->readFloat32($r, 12)); // 41012

        $t = $mb->readHolding(40000, 1);
        if ($t !== null) {
            $hub->SetVarInt('device_type', $mb->u16($t, 0));
        }

        if ($hub->GroupActive('GroupVoltagePhase') || $hub->GroupActive('GroupCurrentPhase')) {
            $p = $mb->readHolding(41040, 18); // 41040..41057
            if ($p !== null) {
                if ($hub->GroupActive('GroupVoltagePhase')) {
                    $hub->SetVarFloat('u_l1_n', $mb->readFloat32($p, 0));  // 41040
                    $hub->SetVarFloat('u_l2_n', $mb->readFloat32($p, 2));  // 41042
                    $hub->SetVarFloat('u_l3_n', $mb->readFloat32($p, 4));  // 41044
                }
                if ($hub->GroupActive('GroupCurrentPhase')) {
                    $hub->SetVarFloat('i_l1', $mb->readFloat32($p, 12)); // 41052
                    $hub->SetVarFloat('i_l2', $mb->readFloat32($p, 14)); // 41054
                    $hub->SetVarFloat('i_l3', $mb->readFloat32($p, 16)); // 41056
                }
            }
        }
        if ($hub->GroupActive('GroupDc')) {
            $d = $mb->readHolding(41080, 6); // 41080..41085
            if ($d !== null) {
                $hub->SetVarFloat('p_dc', $mb->readFloat32($d, 0)); // 41080
                $hub->SetVarFloat('u_dc', $mb->readFloat32($d, 2)); // 41082
                $hub->SetVarFloat('i_dc', $mb->readFloat32($d, 4)); // 41084
            }
        }
        return true;
    }

    // Energie: E_TOTAL (41066, kumulativer Ertrag in Wh). E_DAY (41064) wird
    // bewusst NICHT verwendet — springt täglich auf 0 zurück, taugt laut
    // Verbund-Konvention nicht für einen kumulativen Zähler.
    public function readSlow($mb, $hub)
    {
        $mb->setWordSwap(true);
        $r = $mb->readHolding(41066, 2);
        if ($r === null) {
            return;
        }
        $hub->SetVarEnergyWh('energy_export', $mb->readFloat32($r, 0)); // 41066
    }
}

// ---------------------------------------------------------------------------
// MHUB_BlueLogScadaMeterDriver — Meteocontrol blue'Log, SCADA-Schnittstelle,
// Zähler-Registerblock (43000) statt „Inverter" (41000) — sonst dasselbe
// Interface, dieselbe geteilte Geräteliste am blue'Log (siehe
// MHUB_BlueLogScadaInverterDriver für die volle Herleitung der SCADA-Adresse).
//
// Byte-Reihenfolge (CDAB) und der allgemeine Adress-/FC3-Mechanismus sind
// live an Dietmars Solarpark verifiziert (siehe Inverter-Treiber) — die
// konkreten 43000er-Registeradressen selbst laufen dort aber über keinen
// physisch angeschlossenen SCADA-Zähler (Gerätetyp 3); es existierte an
// dieser Anlage kein Prüfobjekt dafür. Sie stammen unverändert aus derselben
// Meteocontrol-Quelle „SCADA Interface Register V2.27.0" wie der verifizierte
// Inverter-Block — vor dem ersten produktiven Einsatz an einem echten Zähler
// gegen die Geräteanzeige abgleichen.
// ---------------------------------------------------------------------------

class MHUB_BlueLogScadaMeterDriver implements MHUB_MeterDriverInterface
{
    public function getBaseVars()
    {
        return [
            ['power_total',   'Total active power',       'F', 'NRG.Watt',   true,  'total',  'FC3 43000 (M_AC_P)'],
            ['energy_import', 'Active energy import',          'F', 'NRG.kWh', true,  'energy', 'FC3 43066 (M_AC_E_IMP, Wh)'],
            ['energy_export', 'Active energy export',         'F', 'NRG.kWh', true,  'energy', 'FC3 43064 (M_AC_E_EXP, Wh)'],
            ['frequency',     'Grid frequency',              'F', 'MHB.Hz',  false, 'total',  'FC3 43014 (M_AC_F)'],
            ['device_type',   'Device type (SCADA message)', 'I', 'MHB.BlueLogDeviceType', false, 'total', 'FC3 40000'],
            ['connected',     'Connection',                'B', '~Alert.Reversed', false, 'errors', ''],
        ];
    }

    public function getOptionalGroups()
    {
        return [
            'GroupVoltagePhase' => ['caption' => 'Voltage per phase', 'vars' => [
                ['u_l1_n', 'Voltage L1', 'F', 'NRG.Volt', false, 'voltage', 'FC3 43040 (M_AC_U1)'],
                ['u_l2_n', 'Voltage L2', 'F', 'NRG.Volt', false, 'voltage', 'FC3 43042 (M_AC_U2)'],
                ['u_l3_n', 'Voltage L3', 'F', 'NRG.Volt', false, 'voltage', 'FC3 43044 (M_AC_U3)'],
            ]],
            'GroupCurrentPhase' => ['caption' => 'Current per phase', 'vars' => [
                ['i_l1', 'Current L1', 'F', 'NRG.Ampere', false, 'current', 'FC3 43052 (M_AC_I1)'],
                ['i_l2', 'Current L2', 'F', 'NRG.Ampere', false, 'current', 'FC3 43054 (M_AC_I2)'],
                ['i_l3', 'Current L3', 'F', 'NRG.Ampere', false, 'current', 'FC3 43056 (M_AC_I3)'],
            ]],
            'GroupReactiveApparent' => ['caption' => 'Reactive/apparent power / power factor', 'vars' => [
                ['q_total',  'Total reactive power',   'F', 'MHB.var', false, 'power', 'FC3 43002 (M_AC_Q)'],
                ['s_total',  'Total apparent power',  'F', 'MHB.VA',  false, 'power', 'FC3 43004 (M_AC_S)'],
                ['pf_total', 'Total power factor', 'F', 'MHB.PF',  false, 'total', 'FC3 43006 (M_AC_PF_COSPHI)'],
            ]],
        ];
    }

    public function getProfiles() { return []; }

    public function getEnumProfiles()
    {
        return ['MHB.BlueLogDeviceType' => MHUB_BlueLogScadaInverterDriver::DEVICE_TYPE_ENUM];
    }

    public function readFast($mb, $hub)
    {
        $mb->setWordSwap(true); // blue'Log SCADA: Float32 immer CDAB, live verifiziert
        $r = $mb->readHolding(43000, 16); // 43000..43015 (M_AC_P .. M_AC_F)
        if ($r === null) {
            $hub->SetVarBool('connected', false);
            return false;
        }
        $hub->SetVarBool('connected', true);
        $hub->SetVarFloat('power_total', $mb->readFloat32($r, 0));  // 43000
        $hub->SetVarFloat('frequency',   $mb->readFloat32($r, 14)); // 43014

        $t = $mb->readHolding(40000, 1);
        if ($t !== null) {
            $hub->SetVarInt('device_type', $mb->u16($t, 0));
        }

        if ($hub->GroupActive('GroupReactiveApparent')) {
            $hub->SetVarFloat('q_total',  $mb->readFloat32($r, 2)); // 43002
            $hub->SetVarFloat('s_total',  $mb->readFloat32($r, 4)); // 43004
            $hub->SetVarFloat('pf_total', $mb->readFloat32($r, 6)); // 43006
        }

        if ($hub->GroupActive('GroupVoltagePhase') || $hub->GroupActive('GroupCurrentPhase')) {
            $p = $mb->readHolding(43040, 18); // 43040..43057
            if ($p !== null) {
                if ($hub->GroupActive('GroupVoltagePhase')) {
                    $hub->SetVarFloat('u_l1_n', $mb->readFloat32($p, 0));  // 43040
                    $hub->SetVarFloat('u_l2_n', $mb->readFloat32($p, 2));  // 43042
                    $hub->SetVarFloat('u_l3_n', $mb->readFloat32($p, 4));  // 43044
                }
                if ($hub->GroupActive('GroupCurrentPhase')) {
                    $hub->SetVarFloat('i_l1', $mb->readFloat32($p, 12)); // 43052
                    $hub->SetVarFloat('i_l2', $mb->readFloat32($p, 14)); // 43054
                    $hub->SetVarFloat('i_l3', $mb->readFloat32($p, 16)); // 43056
                }
            }
        }
        return true;
    }

    public function readSlow($mb, $hub)
    {
        $mb->setWordSwap(true);
        $r = $mb->readHolding(43064, 4); // M_AC_E_EXP (43064) + M_AC_E_IMP (43066)
        if ($r === null) {
            return;
        }
        $hub->SetVarEnergyWh('energy_export', $mb->readFloat32($r, 0)); // 43064
        $hub->SetVarEnergyWh('energy_import', $mb->readFloat32($r, 2)); // 43066
    }
}

// ---------------------------------------------------------------------------
// MHUB_BlueLogScadaLoggerDriver — Meteocontrol blue'Log, SCADA-Schnittstelle,
// Adresse 97: das blue'Log selbst (Gerätetyp 0 = Datenlogger) mit seinen
// berechneten Werten. Dietmars Vorgabe 11.09.2026: „Die 97 muss definitiv
// erscheinen, weil die 97 die Zusammenfassung des kompletten Datenloggers
// darstellt."
//
// Registerkarte laut „SCADA Interface Register V2.27.0" (2026-05-29,
// Abschnitt BLUE'LOG, Help Center → „SCADA Interface blue'Log XM/XC license
// data sheet"): 10000 P_AC_INV_SUM (Summe der AC-Leistung aller
// Wechselrichter, W; ein blue'Log XC als Master summiert auch die seiner
// Slaves), 10004/10006 PPC_INV_INST/PPC_INV_AVAIL (installierte/aktive
// Wechselrichter), 10008/10010 PPC_P_AC_AVAIL/PPC_Q_AC_AVAIL (verfügbare
// Wirk-/Blindleistung), 10100 PPC_P_SET_REL (Wirkleistungs-Sollwert, %) —
// alle F32, ab SCADA 2.25; keine Schreib-Sektion für 97. Die ältere V2.24.0
// kannte nur 10000.
//
// Live gemessen (Solarpark, 11.09.2026): blue'Log .201 (XM-3000): 40000 = 0,
// 10000/10001 = 9AD0 490A → CDAB = 567 725 W, übereinstimmend mit Dietmars
// eigener Symcon-Abfrage (#31777: FC3, Adresse 10000, Real, ByteOrder 3);
// 10004/10006 = 31/31 — per Modbus-Zählung bestätigt (31 Wechselrichter an
// SCADA-Adresse 127–157); 10008/10010/10100 NaN (keine Leistungsregelung).
// .212 (XC-10000): 2,40 MW, 276/271 WR, 3,50 MW/3,26 Mvar verfügbar,
// Sollwert 100 %. .217 (XC-20000): 4,06 MW, 440/432 WR.
//
// Kein Zählerstand im Gerät: die SCADA-Schnittstelle dokumentiert unter 97
// keine Energie. Der Ertrag wird deshalb von MeterHub aus der Park-Leistung
// hochgerechnet (MHUB_CalculatedEnergyDriverInterface, Dietmars Auftrag
// 11.09.2026). Rein lesend; Power Control/RPC bleiben eigene, bewusst von
// Hand anzulegende Zählertypen (keine zwei Schreiber).
// ---------------------------------------------------------------------------

class MHUB_BlueLogScadaLoggerDriver implements MHUB_MeterDriverInterface, MHUB_CalculatedEnergyDriverInterface
{
    public function calculatedEnergy(): array
    {
        // Park-Leistung ist Erzeugung (positiv) → Ertrag = Abgabe-Zähler,
        // wie E_TOTAL beim Wechselrichter-Treiber.
        return ['energy_export' => 'power_total'];
    }

    public function getBaseVars()
    {
        return [
            ['power_total',   'AC active power (total of all inverters)', 'F', 'NRG.Watt', true,  'total', 'FC3 10000 (P_AC_INV_SUM, address 97)'],
            // Ab SCADA 2.25 (Doku V2.27.0). Als Ganzzahl ohne Profil — der
            // Unterschied installiert/aktiv zeigt ausgefallene Wechselrichter.
            ['energy_export', 'Total yield (extrapolated)', 'F', 'NRG.kWh', true, 'energy', 'extrapolated: power × time from FC3 10000 (no meter reading in the device)'],
            ['inv_installed', 'Inverters installed',  'I', '', true,  'total', 'FC3 10004 (PPC_INV_INST)'],
            ['inv_active',    'Inverter active',        'I', '', true,  'total', 'FC3 10006 (PPC_INV_AVAIL)'],
            ['device_type',   'Device type (SCADA message)',   'I', 'MHB.BlueLogDeviceType', false, 'total', 'FC3 40000'],
            ['connected',     'Connection',                  'B', '~Alert.Reversed', false, 'errors', ''],
        ];
    }

    public function getOptionalGroups()
    {
        // Nur bei einem blue'Log mit Leistungsregelung (XC-Master) belegt —
        // an Dietmars XM-3000 NaN, an den XC-Reglern .212/.217 gefüllt.
        // Rein lesend: die Doku sieht unter 97 keinen Schreibzugriff vor.
        return [
            'GroupPpc' => ['caption' => 'Power control (blue\'Log with Power Control)', 'vars' => [
                ['p_available',    'Available active power',    'F', 'NRG.Watt',    true, 'power', 'FC3 10008 (PPC_P_AC_AVAIL)'],
                ['q_available',    'Available reactive power',   'F', 'MHB.var',     true, 'power', 'FC3 10010 (PPC_Q_AC_AVAIL)'],
                ['p_setpoint_rel', 'Active power setpoint',     'F', 'NRG.Percent', true, 'power', 'FC3 10100 (PPC_P_SET_REL)'],
            ]],
        ];
    }

    public function getProfiles() { return []; }

    public function getEnumProfiles()
    {
        return ['MHB.BlueLogDeviceType' => MHUB_BlueLogScadaInverterDriver::DEVICE_TYPE_ENUM];
    }

    public function readFast($mb, $hub)
    {
        $mb->setWordSwap(true); // blue'Log SCADA: Float32 immer CDAB, live verifiziert
        // Ein Block 10000..10011 (P_AC_INV_SUM, reserviert, INV_INST,
        // INV_AVAIL, P_AC_AVAIL, Q_AC_AVAIL) — lückenlos laut Doku, live an
        // XM-3000 und XC-10000/20000 ohne Fehler gelesen.
        $r = $mb->readHolding(10000, 12);
        if ($r === null) {
            $hub->SetVarBool('connected', false);
            return false;
        }
        $hub->SetVarBool('connected', true);
        // Fehlender Wert = 0xFFFFFFFF bzw. 0x7FC00000 (NaN) laut Datenblatt —
        // nicht als Zahl schreiben, der letzte gültige Wert bleibt stehen.
        $p = $mb->readFloat32($r, 0);
        if (is_finite($p)) {
            $hub->SetVarFloat('power_total', $p);
        }
        foreach ([4 => 'inv_installed', 6 => 'inv_active'] as $off => $ident) {
            $n = $mb->readFloat32($r, $off);
            if (is_finite($n)) {
                $hub->SetVarInt($ident, (int)round($n));
            }
        }
        if ($hub->GroupActive('GroupPpc')) {
            foreach ([8 => 'p_available', 10 => 'q_available'] as $off => $ident) {
                $v = $mb->readFloat32($r, $off);
                if (is_finite($v)) {
                    $hub->SetVarFloat($ident, $v);
                }
            }
            $s = $mb->readHolding(10100, 2);
            if ($s !== null) {
                $v = $mb->readFloat32($s, 0);
                if (is_finite($v)) {
                    $hub->SetVarFloat('p_setpoint_rel', $v);
                }
            }
        }
        $t = $mb->readHolding(40000, 1);
        if ($t !== null) {
            $hub->SetVarInt('device_type', $mb->u16($t, 0));
        }
        return true;
    }

    // Kein dokumentierter Zählerstand unter Adresse 97 — der Ertrag entsteht
    // in MeterHub::AdvanceCalculatedEnergy() nach jedem readFast().
    public function readSlow($mb, $hub)
    {
    }
}

// ---------------------------------------------------------------------------
// MHUB_BlueLogRpcDriver — Meteocontrol blue'Log, Remote Power Control (RPC),
// Slave-ID 10. Für den Direktvermarkter/„3rd party" gedachte Sollwert-
// Schnittstelle — genau diese Rolle übernimmt eine Instanz mit diesem
// Zählertyp. Ersetzt (Dietmars ausdrücklicher Auftrag, 07.09.2026, nach
// Rücksprache mit ModbusSlave/EMS) die bisher in Ad-hoc-PHP-Skripten
// vergrabene „Regelung der blue'Log Master"-Logik seines Solarparks.
//
// MeterHub übernimmt bewusst NUR das Halten/Schreiben des Sollwerts — die
// eigentliche Berechnung (z. B. kapazitätsgewichtete Aggregation mehrerer
// Direktvermarkter-Quellwerte) bleibt außerhalb: ein Skript/EMS ruft
// `MHUB_SetBlueLogTarget($id, $wert)`.
//
// ⚠️ Schreibt auf ein reales Kontrollinterface einer kommerziellen Anlage.
// Kollidiert mit jedem anderen System, das denselben Kanal (Slave-ID 10)
// bereits bedient — vor der ersten Aktivierung sicherstellen, dass kein
// zweiter Schreiber aktiv ist (siehe Formular-Warnung).
//
// Sicherheitsnetz des blue'Log selbst: ein geschriebener Sollwert bleibt nur
// die Gültigkeitszeit (Register 5006, hier konfigurierbar) lang wirksam und
// fällt danach automatisch in den Normalbetrieb zurück, wenn niemand
// nachschreibt — deshalb schreibt dieser Treiber bei JEDEM Zyklus erneut,
// auch wenn sich der Zielwert nicht geändert hat.
// ---------------------------------------------------------------------------

class MHUB_BlueLogRpcDriver implements MHUB_MeterDriverInterface, MHUB_WritableMeterDriverInterface
{
    public function getBaseVars()
    {
        return [
            // Register 2 (PPC_P_AC) ist die Wirkleistung am NETZÜBERGABEPUNKT (Netzanalyse), nicht die PV-Erzeugung. Die Erzeugung (Summe der
            // Wechselrichter-Wirkleistung) steht in Register 0 (PPC_P_AC_INV), seit 0.42.6 als eigene Variable.
            ['power_total',        'Active power (actual, grid connection point)', 'F', 'NRG.Watt', true,  'total', 'FC3 2 (PPC_P_AC)'],
            ['power_inverters',    'Inverter active power (sum)',   'F', 'NRG.Watt', true,  'total', 'FC3 0 (PPC_P_AC_INV)'],
            ['active_setpoint_rel', 'Effective setpoint (actual, %)',    'F', 'NRG.Percent', false, 'total', 'FC3 8 (PPC_P_SET_RPC_REL)'],
            ['frequency',          'Grid frequency',                   'F', 'MHB.Hz',   false, 'total', 'FC3 42 (PPC_F_AC)'],
            ['connected',          'Connection',                     'B', '~Alert.Reversed', false, 'errors', ''],
            // Schreibstatus (SUITE.md Stolperstein 31 e): das EMS wertet diese vier Idents generisch aus.
            // „hängt" heißt fail_time > ok_time.
            ['ctl_write_fail_count', 'Failed commands (count)', 'I', '', false, 'errors', 'Counts the setpoint writes that did not arrive (after both attempts), since the variable was created'],
            ['ctl_write_fail_time',  'Last failed command',     'I', '~UnixTimestamp', false, 'errors', 'Time of the last setpoint write that did not arrive'],
            ['ctl_write_fail_text',  'Last failure',            'S', '', false, 'errors', 'Reason of the last failure (connection error with errno/errstr)'],
            ['ctl_write_ok_time',    'Last successful command', 'I', '~UnixTimestamp', false, 'errors', 'Time of the last setpoint write that went through'],
        ];
    }

    public function getOptionalGroups() { return []; }
    public function getProfiles()       { return []; }
    public function getEnumProfiles()   { return []; }

    public function readFast($mb, $hub)
    {
        $mb->setWordSwap(true);
        $r = $mb->readHolding(0, 44); // 0..43, deckt FEED_IN(2)/RPC_REL(8)/F_AC(42) ab
        if ($r === null) {
            $hub->SetVarBool('connected', false);
            return false;
        }
        $hub->SetVarBool('connected', true);
        // Herstellerkonvention: negativ = Bezug, positiv = Einspeisung — genau
        // umgekehrt zu MeterHubs eigener Konvention (+ = Bezug). Fest
        // invertiert, kein Fall für den nutzerseitigen PowerInvert-Schalter
        // (der ist für Verdrahtungsfehler gedacht, nicht für eine pro
        // Schnittstelle fest umgekehrte Herstellerkonvention).
        $hub->SetVarFloat('power_total', -$mb->readFloat32($r, 2));   // 2
        // Summe der Wechselrichter-Wirkleistung (Register 0, PPC_P_AC_INV): Erzeugung, positiv — im Fenster 0..43 schon enthalten.
        $hub->SetVarFloat('power_inverters', $mb->readFloat32($r, 0));  // 0
        $hub->SetVarFloat('active_setpoint_rel', $mb->readFloat32($r, 8)); // 8
        $hub->SetVarFloat('frequency', $mb->readFloat32($r, 42));     // 42
        return true;
    }

    public function readSlow($mb, $hub) { /* keine kumulativen Energiezähler im RPC-Leseblock */ }

    public function writeSetpoint($mb, $hub): bool
    {
        $mb->setWordSwap(true);
        $reg = $hub->SetpointMode() === 'abs' ? 5002 : 5000; // ABS bzw. REL
        $ok = $mb->writeHolding($reg, $mb->packFloat32($hub->TargetSetpoint()));
        // Gültigkeitszeit (Minuten) mitschreiben — unabhängig vom Poll-Takt
        // dieser Instanz auf dem vom Nutzer gewünschten Wert gehalten.
        $ok2 = $mb->writeHolding(5006, $mb->packFloat32((float)$hub->RpcValidTimeMin()));
        return $ok && $ok2;
    }

    public function writeFailsafe($mb, $hub): void
    {
        $mb->setWordSwap(true);
        // Immer REL — ein universelles "Normalbetrieb"-Signal, unabhängig
        // vom sonst gewählten Sollwert-Modus (ABS bräuchte die vereinbarte
        // Anschlussleistung, um "voll" auszudrücken; REL 100 % ist eindeutig).
        $mb->writeHolding(5000, $mb->packFloat32($hub->FailsafeDefaultPercent()));
    }
}

// ---------------------------------------------------------------------------
// MHUB_BlueLogPowerControlDriver — Meteocontrol blue'Log, Modbus Power
// Control, Slave-ID 1. Für den NETZBETREIBER gedachte Sollwert-Schnittstelle
// — anders als RPC übernimmt diese Instanz damit eine Rolle, die eigentlich
// dem Netzbetreiber gehört. Nur aktivieren, wenn diese Rolle tatsächlich
// zutrifft (siehe Formular-Warnung).
//
// ⚠️ Kein Watchdog/Gültigkeitszeit-Mechanismus laut Herstellerdoku (anders
// als RPC) — ein gesetzter Wert bleibt stehen, bis er aktiv überschrieben
// wird. Fällt MeterHub selbst aus, gibt es hier KEIN automatisches
// Zurückfallen in den Normalbetrieb.
// ---------------------------------------------------------------------------

class MHUB_BlueLogPowerControlDriver implements MHUB_MeterDriverInterface, MHUB_WritableMeterDriverInterface
{
    public function getBaseVars()
    {
        return [
            ['power_total', 'Active power (actual, grid connection point)', 'F', 'NRG.Watt', true,  'total', 'FC3 90 (PPC_P_AC)'],
            ['frequency',   'Grid frequency',                          'F', 'MHB.Hz',   false, 'total', 'FC3 98 (PPC_F_AC)'],
            ['connected',   'Connection',                            'B', '~Alert.Reversed', false, 'errors', ''],
            // Schreibstatus, siehe MHUB_BlueLogRpcDriver (SUITE.md Stolperstein 31 e).
            ['ctl_write_fail_count', 'Failed commands (count)', 'I', '', false, 'errors', 'Counts the setpoint writes that did not arrive (after both attempts), since the variable was created'],
            ['ctl_write_fail_time',  'Last failed command',     'I', '~UnixTimestamp', false, 'errors', 'Time of the last setpoint write that did not arrive'],
            ['ctl_write_fail_text',  'Last failure',            'S', '', false, 'errors', 'Reason of the last failure (connection error with errno/errstr)'],
            ['ctl_write_ok_time',    'Last successful command', 'I', '~UnixTimestamp', false, 'errors', 'Time of the last setpoint write that went through'],
        ];
    }

    public function getOptionalGroups() { return []; }
    public function getProfiles()       { return []; }
    public function getEnumProfiles()   { return []; }

    public function readFast($mb, $hub)
    {
        $mb->setWordSwap(true);
        $r = $mb->readHolding(90, 10); // 90..99, deckt P_AC(90)/F_AC(98) ab
        if ($r === null) {
            $hub->SetVarBool('connected', false);
            return false;
        }
        $hub->SetVarBool('connected', true);
        // Herstellerkonvention: negativ = Bezug, positiv = Einspeisung — s.
        // MHUB_BlueLogRpcDriver::readFast() für die Begründung der Invertierung.
        $hub->SetVarFloat('power_total', -$mb->readFloat32($r, 0)); // 90
        $hub->SetVarFloat('frequency', $mb->readFloat32($r, 8));    // 98
        return true;
    }

    public function readSlow($mb, $hub) { /* keine kumulativen Energiezähler im gelesenen Block */ }

    public function writeSetpoint($mb, $hub): bool
    {
        $mb->setWordSwap(true);
        $reg = $hub->SetpointMode() === 'abs' ? 5006 : 5000; // ABS bzw. REL
        return $mb->writeHolding($reg, $mb->packFloat32($hub->TargetSetpoint()));
    }

    public function writeFailsafe($mb, $hub): void
    {
        $mb->setWordSwap(true);
        $mb->writeHolding(5000, $mb->packFloat32($hub->FailsafeDefaultPercent())); // immer REL
    }
}

// ---------------------------------------------------------------------------
// MeterHub — Hauptmodul, lädt den Treiber laut Meter-Property
// ---------------------------------------------------------------------------

class MeterHub extends IPSModule
{
    // Ausgelagerte Methodengruppen (0.39.5), wörtlich aus dieser Klasse verschoben: libs/MeterHubInexogy.php, libs/MeterHubArchive.php
    use MHUB_InexogyCloud;
    use MHUB_ArchiveRepair;
    use MHUB_SharedForm;
    use MHUB_SharedInstance;

    private function txt(string $text, ...$args): string
    {
        return MHUB_Text::t($text, ...$args);
    }

    private function fnPrefix(): string
    {
        return 'MHUB';
    }

    private function siblingModuleGuid(): string
    {
        return self::GUID_METER;
    }

    public function __construct($InstanceID)
    {
        parent::__construct($InstanceID);
        MHUB_Text::set(function (string $text): string {
            return $this->Translate($text);
        });
    }

    private const DRIVERS = [
        'siemens_pac2200' => 'MHUB_Pac2200Driver',
        'janitza_umg604'  => 'MHUB_JanitzaClassicDriver',
        'janitza_umg605'  => 'MHUB_JanitzaClassicDriver',
        'janitza_umg509'  => 'MHUB_JanitzaClassicDriver',
        'janitza_umg512'  => 'MHUB_JanitzaClassicDriver',
        'janitza_umg806'  => 'MHUB_JanitzaClassicDriver',
        'janitza_umg96pa' => 'MHUB_JanitzaClassicDriver',
        'janitza_umg801'  => 'MHUB_JanitzaClassicDriver',
        'janitza_umg800'  => 'MHUB_Umg800Driver',
        'eastron_sdm72d'  => 'MHUB_EastronSdmDriver',
        'eastron_sdm630'  => 'MHUB_EastronSdmDriver',
        'eastron_sdm120'  => 'MHUB_EastronSdmSinglePhaseDriver',
        'eastron_sdm220'  => 'MHUB_EastronSdmSinglePhaseDriver',
        'eastron_sdm230'  => 'MHUB_EastronSdmSinglePhaseDriver',
        'whatwatt'        => 'MHUB_WhatWattDriver',
        'phoenix_eem375'  => 'MHUB_PhoenixEem375Driver',
        'phoenix_eemxm'   => 'MHUB_PhoenixEemXmDriver',
        'carlo_gavazzi_em' => 'MHUB_CarloGavazziDriver',
        'socomec_countis'  => 'MHUB_SocomecCountisDriver',
        'mbs_professional' => 'MHUB_MbsProfessionalDriver',
        'shelly_pro3em'    => 'MHUB_ShellyPro3emDriver',
        'goe_controller'   => 'MHUB_GoeControllerDriver',
        'tasmota'          => 'MHUB_TasmotaDriver',
        'shelly_mqtt'      => 'MHUB_ShellyMqttDriver',
        'sma_speedwire'    => 'MHUB_SmaSpeedwireDriver',
        'inexogy'          => 'MHUB_InexogyDriver',
        'bluelog_scada_inverter' => 'MHUB_BlueLogScadaInverterDriver',
        'bluelog_scada_meter'    => 'MHUB_BlueLogScadaMeterDriver',
        'bluelog_scada_logger'   => 'MHUB_BlueLogScadaLoggerDriver',
        'bluelog_rpc'            => 'MHUB_BlueLogRpcDriver',
        'bluelog_powercontrol'   => 'MHUB_BlueLogPowerControlDriver',
    ];

    private const METER_LABELS = [
        'siemens_pac2200' => 'Siemens PAC2200',
        'janitza_umg604'  => 'Janitza UMG 604',
        'janitza_umg605'  => 'Janitza UMG 605',
        'janitza_umg509'  => 'Janitza UMG 509',
        'janitza_umg512'  => 'Janitza UMG 512',
        'janitza_umg806'  => 'Janitza UMG 806',
        'janitza_umg96pa' => 'Janitza UMG 96PA',
        'janitza_umg801'  => 'Janitza UMG 801',
        'janitza_umg800'  => 'Janitza UMG 800',
        'eastron_sdm72d'  => 'Eastron SDM72D-M v2',
        'eastron_sdm630'  => 'Eastron SDM630 v2',
        'eastron_sdm120'  => 'Eastron SDM120',
        'eastron_sdm220'  => 'Eastron SDM220',
        'eastron_sdm230'  => 'Eastron SDM230',
        'whatwatt'        => 'WhatWatt',
        'phoenix_eem375'  => 'Phoenix Contact EEM-EM375',
        'phoenix_eemxm'   => 'Phoenix Contact EEM-XM',
        'carlo_gavazzi_em' => 'Carlo Gavazzi EM24 / EM300 / ET340',
        'socomec_countis'  => 'Socomec Countis',
        'mbs_professional' => 'MBS Professional 3-75',
        'shelly_pro3em'    => 'Shelly Pro 3EM',
        'goe_controller'   => 'go-e Controller',
        'tasmota'          => 'Tasmota (HTTP)',
        'shelly_mqtt'      => 'Shelly (MQTT, experimental)',
        'sma_speedwire'    => 'SMA Home Manager / Energy Meter (experimental)',
        'inexogy'          => 'Inexogy / Discovergy (Cloud)',
        'bluelog_scada_inverter' => 'Meteocontrol blue\'Log SCADA – inverter',
        'bluelog_scada_meter'    => 'Meteocontrol blue\'Log SCADA – meter',
        'bluelog_scada_logger'   => 'Meteocontrol blue\'Log SCADA – data logger (total, address 97)',
        'bluelog_rpc'            => 'Meteocontrol blue\'Log RPC (direct marketer, ⚠️ write access)',
        'bluelog_powercontrol'   => 'Meteocontrol blue\'Log Power Control (grid operator, ⚠️ write access)',
    ];

    // Funktions-Vokabular für die Zuordnung „welcher Verbraucher hängt hier?".
    // [Schlüssel => [Anzeigename, IPS-Icon]]. Bewusst an den Verbraucher-Arten
    // der InverterHubTile-Kachel orientiert, damit andere Module die Zuordnung
    // direkt übernehmen können.
    private const FUNCTIONS = [
        'none'       => ['— no assignment —',      ''],
        // Anlage / Infrastruktur
        'grid'       => ['Grid connection',            'Electricity'],
        'house'      => ['House consumption',            'HollowHouse'],
        'pv'         => ['PV generation',             'Sun'],
        'battery'    => ['Battery',                 'Battery'],
        // Wärme / Klima
        'heatpump'   => ['Heat pump',               'Temperature'],
        'heater'     => ['Heating / heating element',       'Temperature'],
        'hotwater'   => ['Hot water',               'Drops'],
        'aircon'     => ['Air conditioning',              'Snowflake'],
        'ventilation'=> ['Ventilation',                  'Ventilation'],
        // Mobilität
        'wallbox1'   => ['Wallbox 1',                'Car'],
        'wallbox2'   => ['Wallbox 2',                'Car'],
        'wallbox3'   => ['Wallbox 3',                'Car'],
        'wallbox4'   => ['Wallbox 4',                'Car'],
        'wallbox5'   => ['Wallbox 5',                'Car'],
        'garage'     => ['Garage',                   'Car'],
        // Haushaltsgeräte
        'washer'     => ['Washing machine',            'Drops'],
        'dryer'      => ['Dryer',                 'Wind'],
        'dishwasher' => ['Dishwasher',             'Drops'],
        'oven'       => ['Backofen',                 'Flame'],
        'stove'      => ['Stove',                     'Flame'],
        'fridge'     => ['Refrigerator/freezer',       'Snowflake'],
        'kitchen'    => ['Kitchen (total)',           'Gear'],
        'appliances' => ['Household appliances (general)', 'Plug'],
        // Sonstige Bereiche
        'pool'       => ['Pool',                     'Waves'],
        'sauna'      => ['Sauna',                    'Flame'],
        'light'      => ['Lighting',              'Bulb'],
        'it'         => ['Server / network',        'Gear'],
        'entertainment' => ['Unterhaltungsmedien',   'TV'],
        'workshop'   => ['Werkstatt',                'Gear'],
        'other'      => ['Other consumer',    'Electricity'],
    ];

    private $driver = null;
    /** Ident => Funktionszuordnung, in RegisterVariables() aufgelöst. */
    private $funcMap = [];

    public function Create()
    {
        parent::Create();

        // ConnectParent(MHUB_ModbusGatewayClient::GATEWAY_GUID) hier NICHT
        // unbedingt aufrufen (SUITE.md 9j) — laut SDK-Doku erstellt/verbindet
        // die Funktion bei Bedarf selbst eine passende Parent-Instanz, was
        // JEDE bestehende Direktverbindungs-Instanz beim nächsten Modul-Update
        // ungefragt mit einem Modbus-Gateway verknüpfen könnte (InverterHubs
        // Fund 18.09.2026, dort aus demselben Grund bewusst weggelassen).
        // Wie eine Instanz ohne diesen Aufruf trotzdem manuell mit dem
        // nativen Gateway verbunden werden kann (module.json-Deklaration?
        // Konsole?), ist noch offen — ungeklärt lassen ist hier die
        // sicherere Wahl als eine ungetestete Vermutung auszurollen.

        $this->RegisterPropertyBoolean('Active', true);
        // Rein informativer Standort (Raum/Geschoss) — Dietmars Auftrag
        // 01.09.2026, aus MeterHubVirtual übernommen: geteilter Vorschlags-
        // pool über beide Modultypen (siehe GetConfigurationForm()).
        $this->RegisterPropertyString('Location', '');
        $this->RegisterPropertyString('FormLayout', '[]');   // Formular: Aufbau (SUITE.md 3a)
        // Merker: das EIGENE alte benutzerdefinierte Profil wird genau einmal geleert (Checkliste 28, EMS-Ausnahmeregel 09.11.2026)
        $this->RegisterAttributeBoolean('OwnCustomProfileCleared', false);
        $this->RegisterPropertyString('Meter', 'siemens_pac2200');
        // Zähler-Rolle: bestimmt nur die Vorzeichen-Semantik/Dokumentation.
        //   grid        = Netz-/NAP-Zähler (+ Bezug / − Einspeisung)
        //   consumption = Unterzähler/Verbraucher (immer positiv)
        $this->RegisterPropertyString('Role', 'grid');
        // Abrechnungsverbindlicher Zähler am Netzübergabepunkt (geeichtes iMSys/
        // mMSD)? Steuert im Vertrag das Feld `authority` — ein Konsument (EMS,
        // Auswertung) unterscheidet damit den geeichten Netzzähler von einem
        // beliebigen Hilfszähler, wenn zwei am selben Anschluss hängen.
        $this->RegisterPropertyBoolean('BillingGrade', false);
        // Invers-Schalter für die Gesamt-Wirkleistung (Einbaurichtung/Verdrahtung).
        $this->RegisterPropertyBoolean('PowerInvert', false);
        // Energie-Ausgabe in Wh statt kWh (Basiseinheit, konsistent zu W).
        $this->RegisterPropertyBoolean('EnergyUnitWh', false);
        // Float-Wortreihenfolge tauschen (CDAB statt ABCD) — für Geräte/Gateways,
        // die die 16-Bit-Wörter gedreht liefern (z. B. manche Phoenix EEM-XM).
        $this->RegisterPropertyBoolean('WordSwap', false);

        // --- Funktionszuordnung -------------------------------------------
        // Messmodus entscheidet, wie zugeordnet wird:
        //   'combined' = ein Verbraucher über alle Phasen (Netzanschluss, WP …)
        //   'perphase' = drei unabhängige einphasige Verbraucher (je Phase einer)
        $this->RegisterPropertyString('MeasureMode', 'combined');
        $this->RegisterPropertyString('FuncTotal', 'none');
        $this->RegisterPropertyString('FuncTotalLabel', '');
        foreach (['L1', 'L2', 'L3'] as $ph) {
            $this->RegisterPropertyString('Func' . $ph, 'none');
            $this->RegisterPropertyString('FuncLabel' . $ph, '');
        }
        // Zusätzliche, nach der Funktion benannte Sammel-Variablen anlegen.
        $this->RegisterPropertyBoolean('FuncMirrors', false);

        // Eingaben für den Generator „virtueller Zähler" (siehe CreateVirtual).
        $this->RegisterPropertyString('VirtualPartners', '[]');
        $this->RegisterPropertyString('VirtualRole', 'parent');

        $this->RegisterPropertyString('Host', '');
        $this->RegisterPropertyInteger('Port', 502);
        $this->RegisterPropertyInteger('UnitId', 1);
        // Verbindungsweg (SUITE.md 9j, Dietmars Auftrag 18.09.2026): zusätzlich
        // zum bisherigen direkten Weg (fsockopen, s. o.) optional über Symcons
        // natives Modbus-Gateway (eingebauter RS485-Port einer Symbox), und
        // zwar über die Brücken-Instanz MeterHubBridge (BridgeInstanceID) —
        // siehe MHUB_ModbusGatewayClient.
        $this->RegisterPropertyString('ConnectionMode', 'direct');
        // Tasmota (lokale HTTP-Schnittstelle, 0.36.0): Port und die Zuordnung der Sensorfelder (leer = automatisch erkennen)
        $this->RegisterPropertyInteger('HttpPort', 80);
        $this->RegisterPropertyString('TasmotaSensor', '');
        $this->RegisterPropertyString('TasmotaFieldPower', '');
        $this->RegisterPropertyString('TasmotaFieldImport', '');
        $this->RegisterPropertyString('TasmotaFieldExport', '');
        $this->RegisterPropertyString('TasmotaEnergyUnit', 'kwh');
        $this->RegisterPropertyInteger('MqttBridgeID', 0);
        $this->RegisterPropertyString('MqttTopic', '');
        $this->RegisterPropertyInteger('MqttChannel', 0);
        $this->RegisterPropertyInteger('SmaBridgeID', 0);
        $this->RegisterPropertyString('SmaSerial', '');
        $this->RegisterPropertyInteger('BridgeInstanceID', 0);
        $this->RegisterPropertyInteger('GatewayPick', 0); // nur Formular-Eingabe für CreateBridge()

        // Sollwert-Schreibzugriff (blue'Log RPC/Power Control, Dietmars
        // Auftrag 07.09.2026 — Ersatz für die bisher in PHP-Skripten
        // vergrabene "Regelung der blue'Log Master"). Nur bei den beiden
        // WRITABLE_METERS sichtbar/wirksam, aber unbedingt registriert (siehe
        // Begründung beim Meter-Auswahlfeld selbst weiter unten).
        $this->RegisterPropertyString('SetpointMode', 'rel'); // 'rel' (%) oder 'abs' (W)
        $this->RegisterPropertyFloat('TargetSetpoint', 100.0);
        $this->RegisterPropertyString('FailsafeMode', 'hold'); // 'hold' oder 'default'
        // Nur-lesen-Schalter (0.42.5): 'auto' = bestehende Instanzen schreiben wie bisher, neue lesen nur; 'on' = schreiben; 'off' = nur lesen.
        $this->RegisterPropertyString('SetpointWrite', 'auto');
        $this->RegisterPropertyFloat('FailsafeDefaultPercent', 100.0);
        // Nur RPC: Gültigkeitszeit in Minuten (Register 5006). Power Control
        // hat laut Herstellerdoku keinen vergleichbaren Mechanismus.
        $this->RegisterPropertyInteger('RpcValidTimeMin', 10);

        // Inexogy-Cloud-Zugang. E-Mail/Passwort dienen nur dem einmaligen
        // OAuth-Handshake; das Passwort wird danach geleert. Die Tokens liegen
        // in Attributen (nicht im Formular sichtbar, nie im Klartext-Anzeige).
        $this->RegisterPropertyString('InexogyEmail', '');
        $this->RegisterPropertyString('InexogyPassword', ''); // nur noch Altbestand, seit 0.42.14 nicht mehr beschrieben
        // Per Skript/Knopf gesetzter Zielwert (blue'Log), siehe SetBlueLogTarget()/TargetOverride().
        $this->RegisterAttributeString('BlueLogTarget', '');
        $this->RegisterPropertyString('InexogyMeterID', '');
        // Lastgang-Nachtrag ins Archiv (10.08.2026, Dietmars Abrechnungszähler).
        $this->RegisterPropertyInteger('InexogyBackfillDays', 7);
        // Automatischer wiederkehrender Nachtrag (27.08.2026, zweimal auf
        // Dietmars Rückfragen hin überarbeitet — siehe
        // DoAutoBackfillInexogyArchive()): die laufende Live-Abfrage
        // (power_total/energy_*) lief schon immer automatisch über
        // FastTimer/SlowTimer, der Archiv-Nachtrag bisher nur auf
        // Knopfdruck. 15 Minuten als Standard-Takt ist genau richtig, weil
        // Inexogys /readings ohnehin nur 15-Minuten-Werte liefert (öfter
        // fragen bringt keine frischeren Daten). InexogyAutoBackfillDays
        // ist KEIN fester Rückblick je Lauf mehr, sondern nur die
        // Obergrenze für den Fall einer größeren Lücke (z. B. nach einem
        // Ausfall) — der Normalfall ermittelt den tatsächlich fehlenden
        // Zeitraum aus dem Archiv selbst.
        $this->RegisterPropertyBoolean('InexogyAutoBackfillEnabled', false);
        $this->RegisterPropertyInteger('InexogyAutoBackfillIntervalMin', 15);
        $this->RegisterPropertyInteger('InexogyAutoBackfillDays', 3);
        $this->RegisterAttributeInteger('InexogyAutoBackfillLastRunTs', 0);
        $this->RegisterAttributeString('InexogyConsumerKey', '');
        $this->RegisterAttributeString('InexogyConsumerSecret', '');
        $this->RegisterAttributeString('InexogyToken', '');
        $this->RegisterAttributeString('InexogyTokenSecret', '');
        // Zuletzt bei Inexogy gefundene Zähler, als Formular-Optionen fertig
        // aufbereitet (JSON-Liste ['caption'=>…,'value'=>…]) — überlebt einen
        // Formular-Reload/-Neuaufbau, anders als die rein ephemere Anzeige direkt
        // nach dem Login (siehe InexogyLogin()/GetConfigurationForm()).
        $this->RegisterAttributeString('InexogyMeterOptions', '');
        // Komponentenart des Shelly (MQTT): em / em1 / pm1 / switch — steuert, ob Phasen-Optionen angeboten werden.
        $this->RegisterAttributeString('ShellyKind', '');
        // Web-Passwort der Tasmota-Geräte: nur als Attribut (nicht im Formular sichtbar, nicht in einer Einstellung).
        $this->RegisterAttributeString('TasmotaWebPassword', '');
        // true, solange Inexogy den gespeicherten Zugriffsschlüssel mit HTTP 401
        // ablehnt — nur für die Statuszeile im Formular (InexogyStatusLine()).
        $this->RegisterAttributeBoolean('InexogyAuthRejected', false);
        // Automatische Neuanmeldung bei abgelehntem Zugriffsschlüssel: Passwort
        // wird NICHT in MeterHub gespeichert, sondern bei Bedarf aus einem
        // Tresor (Community-Modul SymconSecrets, SEC_GetSecret) gelesen. Instanz
        // 0 = automatisch erkennen (genau ein Tresor mit passendem Eintrag), sonst
        // bleibt es bei der Meldung und dem manuellen Anmelden.
        // Tresor für die automatische Neuanmeldung verwenden, wenn vorhanden (Standard an) — ohne Auswahl wird er selbst erkannt.
        $this->RegisterPropertyBoolean('SecretsEnabled', true);
        $this->RegisterPropertyInteger('SecretsInstanceID', 0);
        $this->RegisterPropertyString('SecretsRecord', 'Inexogy');
        $this->RegisterPropertyString('SecretsPassField', 'Pass');
        $this->RegisterPropertyString('SecretsUserField', 'User');
        // Zeitpunkt des letzten automatischen Versuchs, Fehlversuche in Folge
        // (für den wachsenden Abstand) und Kurzbericht des letzten Versuchs.
        $this->RegisterAttributeInteger('InexogyAutoReloginLastTs', 0);
        $this->RegisterAttributeInteger('InexogyAutoReloginFails', 0);
        $this->RegisterAttributeString('InexogyAutoReloginInfo', '');
        // Rechenstand der hochgerechneten Energie (letzter Zeitpunkt + Leistung
        // je Energie-Ident), siehe AdvanceCalculatedEnergy(). Der Zählerstand
        // selbst steckt in der Variable, nicht hier.
        $this->RegisterAttributeString('CalcEnergyState', '{}');
        // Zählerschutz (0.26.6): Anzahl in Folge verworfener Rückschritte je
        // Zählervariable — ab COUNTER_RESET_CONFIRM gilt es als Zählertausch.
        $this->RegisterAttributeString('CounterGuard', '{}');
        // Energie-Archiv prüfen/reparieren: Referenzzähler für die Form
        // aufzufüllender Lücken (0 = gleichmäßig) und Prüfzeitraum in Tagen.
        $this->RegisterPropertyInteger('RepairReference', 0);
        $this->RegisterPropertyInteger('RepairDays', 14);
        // Einzelne Rückschritte mitreparieren? Standard ja (bei normalen
        // Zählern ein Messfehler). Bei Inexogy entstehen sie durch gemischte
        // Live-/Viertelstundenwerte — dort kann der tiefere Punkt der
        // offizielle Wert sein (Dietmars Entscheidung 12.09.2026: nur die
        // Lücke reparieren).
        $this->RegisterPropertyBoolean('RepairBackward', true);
        // Zeitraum für „Live-Zwischenwerte bereinigen" (Inexogy, 0.26.9).
        $this->RegisterPropertyInteger('InexogyCleanupDays', 30);
        // Richtung (0.27.0): für welche PowerInvert-Stellung die Energie-
        // Variablen gerade angeordnet sind ('' = noch nie abgeglichen, 'on'/
        // 'off'), siehe SyncInvertLayout(); Prüfzeitraum der Archiv-Korrektur;
        // zwischengespeicherte Richtungsprüfung (GetDiagnostics()).
        $this->RegisterAttributeString('InvertLayout', '');
        // '' = noch nicht entschieden, '1' = Bestandsinstanz mit schreibendem Zählertyp (schreibt bei 'auto' weiter), '0' = neu / nicht schreibend
        $this->RegisterAttributeString('WriteLegacy', '');
        // Nicht erreichbar (0.42.7): {"host":…,"since":…} ab dem dritten Fehlversuch in Folge, sonst ''
        $this->RegisterAttributeString('Unreachable', '');
        $this->RegisterPropertyInteger('DirectionRepairDays', 60);
        $this->RegisterAttributeString('DirectionDiag', '');
        // Wartende Neuberechnungen der Verdichtung (0.27.7), siehe ReAggregate().
        $this->RegisterAttributeString('ReAggQueue', '[]');
        $this->RegisterPropertyInteger('IntervalFast', 5);
        $this->RegisterPropertyInteger('IntervalSlow', 60);
        // Archiv-Verdichtung, konfigurierbar statt fest im Code (Dietmars
        // Einwand 31.08.2026: "ich bin nicht der einzigste Nutzer, andere
        // haben vielleicht andere Vorstellungen" — seine eigenen Werte
        // bleiben nur noch die VORBELEGUNG, siehe CompactionPlan()). Doppelt
        // für Leistung und Energie (Dietmars Ergänzung, noch am selben Tag:
        // „wir müssen zwischen Leistungswerten und Energiewerten
        // unterscheiden" — unabhängig vom Update-Takt können beide ganz
        // andere Aufbewahrungs-Anforderungen haben).
        foreach (['Power', 'Energy'] as $kind) {
            // Standard AUS (Store-Review-Checkliste 9k: archivbezogene Schalter starten aus, der Nutzer
            // stimmt bewusst zu). Bestehende Instanzen behalten ihren gespeicherten Wert (an) — und
            // selbst wo ein Wert fehlen sollte, fasst ein ausgeschalteter Schalter das Archiv nicht an,
            // siehe CompactionPlan(): zurückgesetzt wird nur beim Wechsel von an auf aus.
            $this->RegisterPropertyBoolean('AutoCompaction' . $kind, false);
            $this->RegisterAttributeBoolean('CompactionApplied' . $kind, false);
            $this->RegisterPropertyInteger('CompactDirect' . $kind, 0);        // direkt: 1×/Minute
            $this->RegisterPropertyInteger('CompactStage2Months' . $kind, 1);
            $this->RegisterPropertyInteger('CompactStage2Type' . $kind, 1);    // nach Stufe 2: 1×/5 Min
            $this->RegisterPropertyInteger('CompactStage3Months' . $kind, 12);
            $this->RegisterPropertyInteger('CompactStage3Type' . $kind, 2);    // nach Stufe 3: 1×/Stunde
        }

        // Optionale Gruppen aller Treiber registrieren (nicht nur des aktuell
        // gewählten) — der endgültige Meter-Wert wird oft erst nach Create()
        // gesetzt (z. B. vom Discovery-Modul). Ungenutzte Properties schaden
        // nicht. (Gleiches Muster wie InverterHub.)
        $allProps = [];
        foreach (self::DRIVERS as $driverClass) {
            $drv = new $driverClass();
            foreach ($drv->getOptionalGroups() as $propName => $group) {
                if (!array_key_exists($propName, $allProps)) {
                    $allProps[$propName] = true;
                }
            }
        }
        foreach ($allProps as $name => $default) {
            $this->RegisterPropertyBoolean($name, $default);
        }

        $this->RegisterTimer('FastTimer', 0, 'MHUB_ReadFast($_IPS[\'TARGET\']);');
        $this->RegisterTimer('SlowTimer', 0, 'MHUB_ReadSlow($_IPS[\'TARGET\']);');

        // Formular-Konvention (SUITE.md "Einheitliche Formular-Optik") — bei
        // MeterHub/MeterHubDiscovery bisher NICHT umgesetzt (siehe CLAUDE.md,
        // "nicht eilig, bei Gelegenheit nachziehen"). Nachgezogen 01.09.2026
        // im Zuge von Dietmars Manifest-Abgleich-Auftrag, Muster 1:1 aus
        // MeterHubVirtual übernommen (dort seit 31.08.2026 Referenz).
        $this->RegisterAttributeString('SeenNews', '');
        $this->RegisterAttributeBoolean('ForumHintGone', false);
        // Zweck-Einführung (Dietmars Auftrag 01.09.2026, ausgelöst durch
        // Sepps Rückmeldung — siehe MeterHubVirtual::PurposeIntro() für die
        // volle Herleitung). Einmalig dismissible, nicht pro Version.
        $this->RegisterAttributeBoolean('PurposeIntroGone', false);
    }

    // Einphasige Zähler: der Messmodus „dreiphasig/je Phase" ergibt dort keinen Sinn (Forum-Feedback 20.09.2026).
    private const SINGLE_PHASE_METERS = ['eastron_sdm120', 'eastron_sdm220', 'eastron_sdm230', 'tasmota'];
    private const NEWS_VERSION = '0.42.14';
    // Brücken-Modul (MeterHubBridge/module.json) — Gegenstelle des Verbindungswegs „Symbox-Gateway".
    private const BRIDGE_GUID = '{39E4438F-FE02-4025-973E-318355C6DC82}';
    private const FORUM_THREAD_URL = 'https://community.symcon.de/t/beta-tester-gesucht-nrg-stack-meterhub-energiezaehler-ein-modbus-tcp-modul-fuer-siemens-janitza-eastron-shelly-go-e-meteocontrol-bluelog-u-a-discovery-virtuelle-zaehler/144395';
    private const LICENSE_URL = 'https://github.com/DG65/NRGMeterHub/blob/ems-integration/LICENSE';
    private const PAYPAL_URL = 'https://paypal.me/DietmarGureth';
    // Unveränderter Symcon-Standardname (= module.json 'name') einer nie umbenannten
    // Instanz — Marker für FunctionAssignments(), ob der Instanzname aussagekräftig ist.
    private const DEFAULT_INSTANCE_NAME = 'MeterHub';

    /** Siehe MeterHubVirtual::PurposeIntro() für die volle Herleitung — steht ganz vorn, noch vor dem News-Panel. */
    private function PurposeIntro(): ?array
    {
        if ($this->ReadAttributeBoolean('PurposeIntroGone')) {
            return null;
        }
        return [
            'type' => 'ExpansionPanel', 'name' => 'PurposeIntroPanel', 'expanded' => true,
            'caption' => '👋  What is this module for?',
            'items' => [
                ['type' => 'Label', 'caption' => 'MeterHub reads real energy meters from various manufacturers directly — via Modbus TCP or cloud API — and makes power, import and feed-in available as normal Symcon variables.'],
                ['type' => 'Label', 'caption' => 'The benefit: real measurements instead of estimates — as a basis for dashboards, load management, an energy management system (EMS), or simply to see what a device really consumes.'],
                ['type' => 'Label', 'caption' => 'Is the right meter missing from the list, or do you want to set up several at once? MeterHubDiscovery searches the local network for them. If you would rather calculate a new number from existing values (e.g. the remainder of a house connection), MeterHubVirtual is the right module.'],
                ['type' => 'Label', 'caption' => '⭐ Highlight — meter groups: combine several meters into ONE node that unfolds in the NRG-Stack Dashboard, with no formula. How: MeterHubVirtual, see the README, section "Meter groups".'],
                ['type' => 'Button', 'caption' => 'Got it – don\'t show again', 'onClick' => 'MHUB_AckPurposeIntro($id);'],
            ],
        ];
    }

    public function AckPurposeIntro()
    {
        $this->WriteAttributeBoolean('PurposeIntroGone', true);
        $this->UpdateFormField('PurposeIntroPanel', 'visible', false);
        $this->PropagateDismiss('PurposeIntro');
    }

    /** Aufgeklappt und pro Version einmalig bestätigbar — Formular-Konvention, siehe MeterHubVirtual::NewsBanner(). */
    private function NewsBanner(): ?array
    {
        if ($this->ReadAttributeString('SeenNews') === self::NEWS_VERSION) {
            return null;
        }
        return [
            'type' => 'ExpansionPanel', 'name' => 'NewsPanel', 'expanded' => true,
            'caption' => '🆕  New in this version',
            'items' => [
                ['type' => 'Label', 'caption' => '• 🔐 Changed: the Inexogy password is no longer a setting of the instance. You enter it in the window that opens with "Log in and fetch meters"; it is only used for that login. The blue\'Log target value set by a script or the button no longer overwrites the field in the form.'],
                ['type' => 'Label', 'caption' => '• 🧭 New: assistant for virtual meters. In MeterHubVirtual the panel "Assistant" at the top guides you through combining meters into a group, calculating a remainder (e.g. household without the sub-meter of a tenant) or splitting a meter by shares. The buttons "Link as summand" and "Link as deduction (−100 %)" set the share for you, so you no longer change it in the table. The meters can come from any module (e.g. Homematic). You can also start it from any MeterHub meter, including Inexogy/Discovergy: panel "Virtual meter" of that meter.'],
                ['type' => 'Label', 'caption' => '• ⭐ Highlight — meter groups: combine several meters into ONE node in the NRG-Stack Dashboard, with no formula and no dashboard entry. Create a virtual meter (MeterHubVirtual), put the meters under it as members (each 100 %), choose a "Function" and click "Apply". The group appears as a collective node; a long press unfolds it, several levels deep (e.g. "Lighting" > floor > room). Switchable devices (e.g. Z-Wave actuators) additionally give the group "Group switch" and "Group state" to switch all of them at once. The step-by-step guide with pictures is in the README, section "Meter groups".'],
                ['type' => 'Label', 'caption' => '• 🧪 New (experimental): Shelly via MQTT. Shelly Gen2/Gen3/Pro (e.g. Pro 3EM, Pro EM, plugs with power metering) send their data to the MQTT server of Symcon; MeterHub listens through the new module "NRG-Stack MeterHub bridge (MQTT)" and only reads. Confirmed on a real Shelly Plus Plug S (power, voltage, meter reading); the other models are derived from the Shelly documentation and not yet tested: please compare the values with the device display and report differences.'],
                ['type' => 'Label', 'caption' => '• New: Tasmota meters. MeterHub reads Tasmota devices (e.g. Nous A1T, or an IR reading head with an SML script) over the local HTTP interface — reading only, one request per interval, also with a web password. Confirmed on Nous sockets (with and without password) and an IR reading head; other devices may differ: please compare the values with the device display and report differences.'],
                ['type' => 'Label', 'caption' => '• 🌐 New: MeterHub is now available in German and English. Texts follow the Symcon language setting: the form is translated by the console, messages are shown in the set language, and variable names are set in the language that is active when you click "Apply". Identifiers, properties and functions are unchanged — nothing is lost on existing instances.'],
                ['type' => 'Label', 'caption' => '• 📈 Important: MeterHub no longer switches archiving (logging) on by itself. Archiving and history are yours. If variables are not archived, a notice with a button "Enable archiving for these variables" appears at the top of the form. Archiving that is already running stays as it is and is never switched off. New instances only archive after you click; archive compaction and the Inexogy backfill only work on archived variables.'],
                ['type' => 'Label', 'caption' => '• 🎛️ Display: the profile (unit, decimal places) now comes as the variable\'s default presentation, no longer as a custom profile — that belongs to you. A custom profile of its own (NRG.*, MHB.*) that MeterHub set earlier is removed by MeterHub exactly once per instance (marker); the default presentation shows the same thing, and if you enter one yourself later, it stays. A different profile you chose stays as well. "Energy in Wh" switches the default profile.'],
                ['type' => 'Label', 'caption' => '• 🗂️ Tidied up: the variables now sit directly under the instance instead of in subcategories (totals, energy meters …). Categories under instances are not intended in Symcon, and the visualization does not know them. MeterHub tidies existing instances up by itself on the next "Apply": the variables keep their ID, so archive, links and scripts are not affected. Only the path in the object tree is shorter. If you put something into one of these categories yourself, it stays together with its contents.'],
                ['type' => 'Label', 'caption' => '• 🪟 New: choose the form layout yourself. In the new panel "Form: layout" (at the bottom, before the forum notice) you decide per section whether it is expanded, collapsed or hidden when opened, and at which position it sits. Symcon does not remember expanding and collapsing by itself, so the form looks the way you need it every time. Hidden sections keep their settings and keep working. No tick means "default"; "Reset to default" restores everything. Takes effect after "Apply" the next time the form is opened.'],
                ['type' => 'Label', 'caption' => '• 🗄️ Archive compaction: new instances start with "off" so you consent deliberately. Existing instances keep their setting (on) unchanged. The archive is now only reset when switching off (from on to off), no longer on every "Apply" of a switched-off setting.'],
                ['type' => 'Label', 'caption' => '• 🗝️ Inexogy: optional automatic re-login. If the access token becomes invalid, MeterHub can log in again by itself — the password is kept in a vault for this (community module "SymconSecrets"), never in MeterHub. MeterHub detects by itself whether a vault with the password is present; the line below it in "Cloud access" shows what applies. If there is none, nothing changes. "Log in" then also works without a typed-in password.'],
                ['type' => 'Label', 'caption' => '• 🔐 Inexogy: if Inexogy rejects the stored access token (HTTP 401 — according to Inexogy it can become invalid), the status line in "Cloud access" now says so clearly ("⚠️ … log in again") instead of a contradictory "✅ logged in, query failed". Then enter e-mail/password once and click "Log in and fetch meters"; the backfill fills the gap by itself afterwards. The meter list after login also stays in place instead of disappearing again on apply.'],
                ['type' => 'Button', 'caption' => 'Got it – don\'t show again', 'onClick' => 'MHUB_AckNews($id);'],
            ],
        ];
    }

    public function AckNews()
    {
        $this->WriteAttributeString('SeenNews', self::NEWS_VERSION);
        $this->UpdateFormField('NewsPanel', 'visible', false);
        $this->PropagateDismiss('News', self::NEWS_VERSION);
    }

    /** Symcon-Forum-Hinweis — einmalig dismissible, kein Versionsbezug, siehe MeterHubVirtual::ForumHint(). */
    private function ForumHint(): ?array
    {
        if ($this->ReadAttributeBoolean('ForumHintGone')) {
            return null;
        }
        return [
            'type' => 'ExpansionPanel', 'name' => 'ForumHintPanel', 'expanded' => true,
            'caption' => '💬  Feedback in the Symcon forum',
            'items' => [
                ['type' => 'Label', 'caption' => 'Feedback, especially on the 🔧/🧪 marked meter types, is explicitly welcome in the community thread.'],
                ['type' => 'Button', 'caption' => 'Go to the forum thread', 'onClick' => "echo '" . self::FORUM_THREAD_URL . "';", 'link' => true],
                ['type' => 'Button', 'caption' => 'Got it – don\'t show again', 'onClick' => 'MHUB_AckForumHint($id);'],
            ],
        ];
    }

    public function AckForumHint()
    {
        $this->WriteAttributeBoolean('ForumHintGone', true);
        $this->UpdateFormField('ForumHintPanel', 'visible', false);
        $this->PropagateDismiss('ForumHint');
    }

    /** Reiner Übernahme-Schritt für eine Geschwister-Instanz — siehe PropagateDismiss(). Kein $id-Parameter nötig, da nur intern von MHUB_ selbst aufgerufen (fixe Arität ab hier). */
    public function AdoptDismissState(string $what, string $value)
    {
        switch ($what) {
            case 'PurposeIntro':
                $this->WriteAttributeBoolean('PurposeIntroGone', true);
                $this->UpdateFormField('PurposeIntroPanel', 'visible', false);
                break;
            case 'ForumHint':
                $this->WriteAttributeBoolean('ForumHintGone', true);
                $this->UpdateFormField('ForumHintPanel', 'visible', false);
                break;
            case 'News':
                $this->WriteAttributeString('SeenNews', $value);
                $this->UpdateFormField('NewsPanel', 'visible', false);
                break;
        }
    }

    /** Für Geschwister-Instanzen, die beim erstmaligen Kontakt den Ausblenden-Stand übernehmen wollen — siehe AdoptDismissFromSibling(). */
    public function GetDismissState(): array
    {
        return [
            'purposeIntroGone' => $this->ReadAttributeBoolean('PurposeIntroGone'),
            'forumHintGone'    => $this->ReadAttributeBoolean('ForumHintGone'),
            'seenNews'         => $this->ReadAttributeString('SeenNews'),
        ];
    }

    /**
     * Übernimmt einen gewählten Standort-Vorschlag ins Freitext-Feld
     * "Location" — siehe MeterHubVirtual::ApplyLocationPreset(), identisches
     * Muster. Keine echte eigene Property: der Vorschlag ist nur ein
     * Schnellausfüller, gespeichert wird ausschließlich "Location".
     */
    public function ApplyLocationPreset(string $preset)
    {
        if (trim($preset) !== '') {
            $this->UpdateFormField('Location', 'value', $preset);
        }
    }

    /**
     * Benennt die Instanz um — siehe MeterHubVirtual::RenameInstance(),
     * identisches Muster (Dietmars Fund: Symcon zeigt kein natives
     * Namensfeld). `IPS_SetName()` ist KEINE registrierte Property, wirkt
     * sofort per `onChange`.
     */
    public function RenameInstance(string $name)
    {
        $name = trim($name);
        if ($name !== '' && $name !== IPS_GetName($this->InstanceID)) {
            IPS_SetName($this->InstanceID, $name);
        }
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        // Nach einer Pause oder geänderten Zugangsdaten beginnt die Wartezeit bis zur 401-Meldung neu.
        $this->SetBuffer('InexogyRejectedSince', '');
        // Wurde Zielwert oder Sollwert-Modus im Formular geändert, ist der per Skript gesetzte Wert überholt. Er wird
        // gelöscht, damit er nicht wieder auflebt, wenn jemand das Feld später auf den alten Wert zurückstellt.
        $this->ForgetStaleTarget();
        $this->CreateProfiles();
        // Vor RegisterVariables(): die tauscht danach Namen/Positionen passend
        // zu den neuen Idents mit.
        $this->DecideWriteLegacy();
        $this->SyncInvertLayout();
        // Richtungsprüfung neu rechnen lassen: nach Übernehmen (z. B. PowerInvert
        // umgeschaltet) und nach einem Modul-Update wäre der Zwischenspeicher
        // sonst bis zu 30 min veraltet (live 12.09.2026: nach dem Update auf
        // 0.27.3 lieferten beide Anlagen noch das Ergebnis des alten Codes).
        $this->WriteAttributeString('DirectionDiag', '');
        $this->RefreshShellyKind();
        $this->RegisterVariables();
        // Bereitschaft: Modbus-Zähler brauchen eine IP, Cloud-Zähler ein
        // gültiges Zugriffs-Token samt gewählter Zähler-UID.
        $isMqtt  = $this->IsMqttMeter();
        $ready   = $this->ConnectionConfigured();
        if ($isMqtt &&$this->ReadPropertyInteger('MqttBridgeID') > 0 && function_exists('MHUBM_Refresh')) {
            // Die Brücke baut ihren Empfangsfilter aus den Topics der zugeordneten Instanzen — nach jeder Änderung hier neu
            try {
                @MHUBM_Refresh($this->ReadPropertyInteger('MqttBridgeID'));
            } catch (\Throwable $e) {
                // Brücke gerade nicht erreichbar: der Filter wird beim nächsten Übernehmen der Brücke nachgezogen
            }
        }
        if (!$this->ReadPropertyBoolean('Active') || !$ready) {
            // Ausfallverhalten "Default-Sollwert": beim Deaktivieren (nicht
            // beim erstmaligen Anlegen ohne Host — dort gibt es nichts zu
            // schreiben) einmalig aktiv auf den Rückfallwert schreiben, statt
            // bis zu 10 Minuten auf das blue'Log-eigene Ablaufen der
            // Gültigkeitszeit zu warten. "Letzten Sollwert halten" tut hier
            // bewusst nichts weiter.
            if ($ready) {
                $this->WriteFailsafeOnDeactivate();
            }
            $this->SetStatus(104);
            $this->SetTimerInterval('FastTimer', 0);
            $this->SetTimerInterval('SlowTimer', 0);
            return;
        }

        $this->StartPolling();
    }

    /** Lese-Takte starten und Status „aktiv“ setzen (aus ApplyChanges() und nach der Inexogy-Anmeldung). */
    private function StartPolling(): void
    {
        $this->SetTimerInterval('FastTimer', $this->ReadPropertyInteger('IntervalFast') * 1000);
        $this->SetTimerInterval('SlowTimer', $this->ReadPropertyInteger('IntervalSlow') * 1000);
        $this->SetStatus(102);
    }

    /**
     * Ist die Verbindung nach dem GESPEICHERTEN Stand so weit eingestellt, dass gelesen werden kann?
     * Modbus-Zähler brauchen eine IP, Cloud-Zähler ein gültiges Zugriffs-Token samt gewählter
     * Zähler-UID. Symbox-Gateway: Host/Port entfallen, bereit ist die Instanz mit einer gewählten
     * Brücke. Ob die Brücke selbst mit einem Gateway verbunden ist, ändert sich unabhängig von
     * dieser Instanz — dann scheitert der Lesezyklus mit Status 201 und erklärendem Text, die
     * Timer laufen. Gemeinsam genutzt von ApplyChanges() und der Statuszeile des Formulars.
     */
    private function ConnectionConfigured(): bool
    {
        if ($this->IsCloudMeter()) {
            return $this->ReadAttributeString('InexogyToken') !== '' && $this->ReadPropertyString('InexogyMeterID') !== '';
        }
        if ($this->IsMqttMeter()) {
            return $this->ReadPropertyInteger('MqttBridgeID') > 0 && trim($this->ReadPropertyString('MqttTopic')) !== '';
        }
        if ($this->IsSpeedwireMeter()) {
            return $this->SpeedwireBridgeID($this->ReadPropertyInteger('SmaBridgeID')) > 0;
        }
        if ($this->IsHttpMeter()) {
            return $this->ReadPropertyString('Host') !== '';
        }
        return $this->ReadPropertyString('ConnectionMode') === 'gateway'
            ? $this->ReadPropertyInteger('BridgeInstanceID') > 0
            : $this->ReadPropertyString('Host') !== '';
    }

    /**
     * Text der Statuszeile für 104 (inaktiv). Folgt wie bisher dem GESPEICHERTEN Stand und ist in jedem
     * Verbindungsweg gleich gebaut (Forum-Feedback 20.09.2026). Neu (0.42.10, Forum 21.12.2026): nennt den
     * Grund — ausgeschaltet oder noch nicht eingestellt — und dass erst „Übernehmen“ die Eingaben speichert;
     * ein Nutzer hatte die Verbindungsdaten eingetragen, nicht übernommen und die Zeile nicht verstanden.
     */
    private function InactiveStatusCaption(): string
    {
        return !$this->ReadPropertyBoolean('Active')
            ? 'Communication is switched off. Switch on "Communication active", then apply.'
            : 'Please set up the connection, then apply.';
    }

    public function ReadFast()
    {
        if (!$this->InstanceReady()) {
            return;
        }
        if (!$this->ReadPropertyBoolean('Active')) {
            return;
        }
        $driver = $this->GetDriver();
        $ok     = false;
        $noAnswer = false;
        $reason = '';
        // Stolperstein 31: Lesen und Sollwert-Schreiben laufen unter derselben Sperre je Instanz (Modbus-Zähler);
        // bekommt der Lesezyklus die Sperre nicht, fällt er aus — ohne Fehlermeldung.
        $ran = $this->RunLocked(self::LOCK_WAIT_READ_MS, false, function () use ($driver, &$ok, &$noAnswer, &$reason) {
            $mb = $this->GetTransport();
            $ok = $driver->readFast($mb, $this);
            // Vor dem Sollwert-Schreiben festhalten, sonst überschreibt dessen Ergebnis den Grund.
            $noAnswer = !$ok && $this->UsesIpAddress() && $this->NoAnswer($mb);
            $reason = $noAnswer ? $this->NoAnswerReason($mb) : '';
            // Schreibzyklus direkt im Anschluss an den Lesezyklus — kein
            // eigener Timer nötig. Läuft bei JEDEM Takt, auch ohne geänderten
            // Zielwert (siehe Klassenkommentar MHUB_BlueLogRpcDriver: das
            // Nachschreiben IST das Sicherheitsnetz gegen das Ablaufen der
            // Gültigkeitszeit am blue'Log).
            if ($driver instanceof MHUB_WritableMeterDriverInterface && $this->SetpointWritingEnabled()) {
                $this->WriteSetpointChecked($driver, $mb, 'setpoint');
                $this->FlushTransportNotices($mb);
            }
            if ($ok && $driver instanceof MHUB_CalculatedEnergyDriverInterface) {
                $this->AdvanceCalculatedEnergy($driver->calculatedEnergy());
            }
            // Eine Verbindung je Zyklus: Lesen UND Sollwert-Schreiben liefen über
            // denselben Client, jetzt einmal schließen (siehe MHUB_ModbusTcpClient).
            if (method_exists($mb, 'close')) {
                $mb->close();
            }
        });
        if (!$ran) {
            $this->SendDebug('Lock', 'Read cycle skipped, the device is being written to', 0);
            return;
        }
        $this->SetStatus($ok ? 102 : 201);
        $this->NoteReachability($noAnswer, $reason);
        // Sammel-Variablen nur nach erfolgreichem Lesen: sonst bekämen stehengebliebene Werte einen frischen Zeitstempel.
        $this->SetBuffer('LastReadOk', $ok ? '1' : '0');
        if ($ok) {
            $this->UpdateMirrors();
        }
    }

    /** Nur Geräte, die direkt über ihre IP-Adresse angesprochen werden (Modbus TCP direkt, HTTP) — nicht Cloud, MQTT oder Gateway. */
    private function UsesIpAddress(): bool
    {
        return !$this->IsCloudMeter() && !$this->IsMqttMeter() && !$this->IsSpeedwireMeter() && ($this->IsHttpMeter() || $this->ReadPropertyString('ConnectionMode') !== 'gateway');
    }

    /** Kam vom Gerät gar keine Antwort? Eine Modbus-Ausnahme oder HTTP-Fehlerseite ist eine Antwort und zählt nicht. */
    private function NoAnswer($mb): bool
    {
        // Nur Klassen, die ihre Fehlerursache öffentlich anbieten. Die Clients für Cloud und MQTT haben sie privat: ein
        // Zugriff darauf wäre ein Fatal Error (0.42.7 stürzte so bei jedem fehlgeschlagenen Lesen eines Inexogy- oder
        // Shelly-MQTT-Zählers ab).
        if ($mb instanceof MHUB_TasmotaClient) {
            return (bool)$mb->unreachable;
        }
        if ($mb instanceof MHUB_ModbusTcpClient) {
            return in_array($mb->lastError, ['connect', 'write', 'eof', 'timeout'], true);
        }
        return false;
    }

    /** Warum keine Antwort kam, als Text für die Meldung „nicht erreichbar“ ('' = unbekannt). */
    private function NoAnswerReason($mb): string
    {
        if ($mb instanceof MHUB_TasmotaClient) {
            return $mb->getLastError();
        }
        if (!$mb instanceof MHUB_ModbusTcpClient) {
            return '';
        }
        switch ($mb->lastError) {
            case 'connect':
                $no = (int)$mb->lastErrno;
                // Fehlernummern je Betriebssystem (macOS, Linux, Windows); der Fehlertext kann auf Windows in einer
                // anderen Sprache und Kodierung kommen und wird dann weggelassen.
                if (in_array($no, [61, 111, 10061], true)) {
                    return MHUB_Text::t('connection refused');
                }
                $text = preg_match('//u', (string)$mb->lastErrstr) === 1 ? (string)$mb->lastErrstr : '';
                if (in_array($no, [60, 110, 10060], true) || stripos($text, 'timed out') !== false) {
                    return MHUB_Text::t('no connection within the time limit');
                }
                return MHUB_Text::t('no connection') . ($text !== '' ? ' (' . $no . ': ' . $text . ')' : '');
            case 'timeout':
                return MHUB_Text::t('connected, but no answer within the time limit');
            case 'eof':
                return MHUB_Text::t('the device closed the connection');
            case 'write':
                return MHUB_Text::t('the request could not be sent');
        }
        return '';
    }

    /** Ab wie vielen Lesezyklen ohne Antwort in Folge gemeldet wird (ein einzelner Aussetzer ist noch kein Adresswechsel). */
    const UNREACHABLE_AFTER = 3;

    /** Nach jedem Lesezyklus: Ausfall erst ab dem dritten Mal melden (einmal ins Protokoll), Wiederkehr ebenfalls einmal. */
    private function NoteReachability(bool $noAnswer, string $reason = ''): void
    {
        $known = $this->UnreachableState();
        if (!$noAnswer || !$this->UsesIpAddress()) {
            $this->SetBuffer('NoAnswerCount', '0');
            $this->SetBuffer('NoAnswerSince', '');
            if ($this->ReadAttributeString('Unreachable') !== '') {
                if ($known !== null) {
                    $this->LogMessage(MHUB_Text::t('The device at %s answers again (it did not since %s).', $known['host'], date('d.m.Y H:i', $known['since'])), KL_NOTIFY);
                }
                $this->WriteAttributeString('Unreachable', '');
            }
            return;
        }
        if ($known !== null) {
            return;
        }
        $count = (int)$this->GetBuffer('NoAnswerCount') + 1;
        $this->SetBuffer('NoAnswerCount', (string)$count);
        if ((int)$this->GetBuffer('NoAnswerSince') === 0) {
            $this->SetBuffer('NoAnswerSince', (string)time());
        }
        if ($count < self::UNREACHABLE_AFTER) {
            return;
        }
        $host  = trim($this->ReadPropertyString('Host'));
        $since = (int)$this->GetBuffer('NoAnswerSince');
        $this->WriteAttributeString('Unreachable', (string)json_encode(['host' => $host, 'since' => $since, 'reason' => $reason]));
        $this->LogMessage($this->UnreachableText($host, $since, $reason), KL_WARNING);
    }

    /** Gemerkter Ausfall, nur solange er zur eingestellten Adresse gehört (nach einem Adresswechsel zählt neu). */
    private function UnreachableState(): ?array
    {
        $d = json_decode((string)$this->ReadAttributeString('Unreachable'), true);
        if (!is_array($d) || !isset($d['host'], $d['since']) || $d['host'] !== trim($this->ReadPropertyString('Host'))) {
            return null;
        }
        return ['host' => (string)$d['host'], 'since' => (int)$d['since'], 'reason' => (string)($d['reason'] ?? '')];
    }

    private function UnreachableText(string $host, int $since, string $reason): string
    {
        if ($reason !== '') {
            return MHUB_Text::t('⚠️ Device at %s not reachable (since %s). Reason: %s. Has the address changed? A fixed address in the router is recommended.', $host, date('d.m.Y H:i', $since), $reason);
        }
        return MHUB_Text::t('⚠️ Device at %s not reachable (since %s). Has the address changed? A fixed address in the router is recommended.', $host, date('d.m.Y H:i', $since));
    }

    /** Hinweise der Transportklasse (Bibliotheksklasse ohne eigenes LogMessage) ins Protokoll dieser Instanz übernehmen. */
    private function FlushTransportNotices($mb): void
    {
        if (is_object($mb) && method_exists($mb, 'takeNotices')) {
            foreach ($mb->takeNotices() as $n) {
                $this->LogMessage((string)$n, KL_WARNING);
            }
        }
    }

    // -----------------------------------------------------------------------
    // Sperre je Instanz (SUITE.md Stolperstein 31, Vorlage InverterHub 0.86.0). Viele Geräte und Logger nehmen nur EINE
    // Modbus-TCP-Verbindung gleichzeitig an (blue'Log, Solis-Logger, RS485-Gateways). Öffnet ein Schreibbefehl
    // (SetBlueLogTarget(), aus einem anderen Skript-Thread) eine zweite Verbindung, während der Lese-Timer liest, weist
    // das Gerät eine der beiden ab. Deshalb laufen Lesen UND Schreiben unter einer Sperre MHUB_IO_<ID>. Schreiben wartet
    // länger (20 s) als Lesen (8 s); ein Lesezyklus, der die Sperre nicht bekommt, fällt einfach aus; ein Schreibbefehl
    // wird nach der Wartezeit trotzdem geschrieben (ein verlorener Sollwert ist teurer als eine Überlappung).
    // Nicht wiedereintrittsfähig in IPS, daher der Tiefenzähler; hält ein Lauf die Sperre länger als LOCK_STALE_SEC,
    // gilt sie als verwaist. Die Sperre gilt nur für Modbus-Zähler — Cloud-, HTTP- und MQTT-Zähler kennen das Problem
    // nicht und dürfen nicht an einem langen Inexogy-Nachtrag hängen.
    // -----------------------------------------------------------------------
    const LOCK_WAIT_READ_MS  = 8000;
    const LOCK_WAIT_WRITE_MS = 20000;
    const LOCK_STALE_SEC     = 45;
    /** Pause vor dem Wiederholversuch eines Sollwert-Schreibvorgangs nach einem Verbindungsfehler (µs). */
    const WRITE_RETRY_PAUSE_US = 1500000;
    private $mhubLockDepth = 0;

    private function LockName(): string
    {
        return 'MHUB_IO_' . $this->InstanceID;
    }

    private function LockEnter(int $waitMs): bool
    {
        if ($this->mhubLockDepth > 0) {
            $this->mhubLockDepth++;
            return true;
        }
        if (!function_exists('IPS_SemaphoreEnter') || !IPS_SemaphoreEnter($this->LockName(), $waitMs)) {
            return false;
        }
        $this->mhubLockDepth = 1;
        $this->SetBuffer('IoLockSince', (string)time());
        return true;
    }

    private function LockLeave(): void
    {
        if ($this->mhubLockDepth <= 0) {
            return;
        }
        $this->mhubLockDepth--;
        if ($this->mhubLockDepth === 0) {
            $this->SetBuffer('IoLockSince', '');
            IPS_SemaphoreLeave($this->LockName());
        }
    }

    private function LockIsStale(): bool
    {
        $since = (int)$this->GetBuffer('IoLockSince');
        return $since > 0 && (time() - $since) > self::LOCK_STALE_SEC;
    }

    /** Läuft dieser Zählertyp über Modbus (und kennt damit das Ein-Verbindungs-Problem)? */
    private function UsesModbus(): bool
    {
        $meter = $this->ReadPropertyString('Meter');
        return !$this->IsCloudMeter($meter)
            && !$this->IsHttpMeter($meter)
            && !$this->IsMqttMeter($meter)
            && !$this->IsSpeedwireMeter($meter);
    }

    /**
     * Führt $fn unter der Sperre dieser Instanz aus. Rückgabe: false = die Sperre war nicht zu bekommen und $fn lief NICHT
     * (nur bei Lesezyklen, $mustRun = false). Schreibvorgänge ($mustRun = true) laufen nach der Wartezeit trotzdem. Eine
     * verwaiste Sperre (älter als LOCK_STALE_SEC) wird ignoriert. `finally` gibt die Sperre immer frei.
     */
    private function RunLocked(int $waitMs, bool $mustRun, callable $fn): bool
    {
        if (!$this->UsesModbus() || !function_exists('IPS_SemaphoreEnter')) {
            $fn();
            return true;
        }
        $held = $this->LockEnter($waitMs);
        if (!$held) {
            if ($mustRun) {
                $this->LogMessage(MHUB_Text::t('The read cycle did not release the device within %s s, the setpoint is written anyway.', (int)($waitMs / 1000)), KL_WARNING);
            } elseif (!$this->LockIsStale()) {
                return false;
            }
        }
        try {
            $fn();
        } finally {
            if ($held) {
                $this->LockLeave();
            }
        }
        return true;
    }

    /** Rückfallwert beim Deaktivieren (Ausfallverhalten „Default-Sollwert“). Auch das ist ein Schreibzugriff: nie bei „Nur lesen“, unter der Sperre (Stolperstein 31). */
    private function WriteFailsafeOnDeactivate(): void
    {
        $driver = $this->GetDriver();
        if (!($driver instanceof MHUB_WritableMeterDriverInterface) || !$this->SetpointWritingEnabled() || $this->FailsafeMode() !== 'default') {
            return;
        }
        $this->RunLocked(self::LOCK_WAIT_WRITE_MS, true, function () use ($driver) {
            $mb = $this->GetTransport();
            $driver->writeFailsafe($mb, $this);
            if (method_exists($mb, 'close')) {
                $mb->close();
            }
        });
    }

    /**
     * Sollwert schreiben mit EINEM Wiederholversuch nach kurzer Pause bei einem Verbindungsfehler (Stolperstein 31 c),
     * Fehlergrund samt errno/errstr ins Protokoll (d) und Ergebnis in die Variablen ctl_write_* (e). Rückgabe: angekommen?
     */
    private function WriteSetpointChecked($driver, $mb, string $what): bool
    {
        $ok = (bool)$driver->writeSetpoint($mb, $this);
        if (!$ok && $this->WriteRetryable($mb)) {
            $this->SendDebug('Setpoint', 'Write failed (' . $this->WriteFailureText($mb) . '), retrying in 1.5 s', 0);
            if (method_exists($mb, 'close')) {
                $mb->close();
            }
            usleep(self::WRITE_RETRY_PAUSE_US);
            $ok = (bool)$driver->writeSetpoint($mb, $this);
        }
        $failure = $ok ? '' : $this->WriteFailureText($mb);
        $this->RecordWriteResult($what, $failure);
        if (!$ok) {
            // Höchstens einmal je Minute ins Protokoll, sonst füllt ein dauerhaft getrenntes Gerät es im 5-s-Takt.
            if (time() - (int)$this->GetBuffer('WriteFailLogTs') >= 60) {
                $this->SetBuffer('WriteFailLogTs', (string)time());
                $this->LogMessage(MHUB_Text::t('Setpoint write did not arrive (after two attempts): %s', $failure), KL_WARNING);
            }
        }
        return $ok;
    }

    /** Lohnt ein zweiter Versuch? Ja bei Verbindungsfehlern; nicht bei einer Modbus-Exception (gültige Antwort, das Gerät lehnt den Wert ab). */
    private function WriteRetryable($mb): bool
    {
        if (!is_object($mb) || !property_exists($mb, 'lastError')) {
            return true; // Gateway-Weg: keine genauere Auskunft, ein Wiederholversuch schadet nicht (derselbe Wert, FC 16)
        }
        return in_array($mb->lastError, ['connect', 'write', 'eof', 'timeout'], true);
    }

    private function WriteFailureText($mb): string
    {
        if ($this->ReadPropertyString('ConnectionMode') === 'gateway') {
            return $this->BridgeErrorText();
        }
        $t = (is_object($mb) && method_exists($mb, 'failureText')) ? $mb->failureText() : '';
        return $t !== '' ? $t : MHUB_Text::t('the device rejected the value');
    }

    /** Schreibstatus für das EMS: ctl_write_ok_time bei Erfolg, sonst Zähler, Zeit und Text des Fehlers (nur wenn die Variablen existieren). */
    private function RecordWriteResult(string $what, string $failure): void
    {
        $count = $this->FindVarByIdent('ctl_write_fail_count');
        if (!$count) {
            return;
        }
        if ($failure === '') {
            $this->SetVarInt('ctl_write_ok_time', time());
            return;
        }
        SetValueInteger($count, (int)GetValueInteger($count) + 1);
        $this->SetVarInt('ctl_write_fail_time', time());
        $vid = $this->FindVarByIdent('ctl_write_fail_text');
        if ($vid) {
            SetValueString($vid, mb_substr($what . ': ' . $failure, 0, 250));
        }
    }

    public function ReadSlow()
    {
        if (!$this->InstanceReady()) {
            return;
        }
        if (!$this->ReadPropertyBoolean('Active')) {
            return;
        }
        // Die Sperre gilt nur für den Gerätezugriff selbst (Stolperstein 31); die Nacharbeiten unten (Inexogy-Nachtrag,
        // Richtungsprüfung, Verdichtung) können lange dauern und dürfen den Lesezyklus nicht blockieren.
        $driver = $this->GetDriver();
        $ran = $this->RunLocked(self::LOCK_WAIT_READ_MS, false, function () use ($driver) {
            $mb = $this->GetTransport();
            $driver->readSlow($mb, $this);
            if (method_exists($mb, 'close')) {
                $mb->close();
            }
        });
        if (!$ran) {
            $this->SendDebug('Lock', 'Slow read cycle skipped, the device is being written to', 0);
            return;
        }
        if ($this->GetBuffer('LastReadOk') !== '0') {
            $this->UpdateMirrors();
        }
        $this->MaybeAutoBackfillInexogy();
        // Richtungsprüfung (0.27.0): höchstens alle 30 min neu gerechnet,
        // ein neuer Befund landet einmal im Log — darf das Lesen nie stören.
        try {
            $this->GetDiagnostics();
        } catch (\Throwable $e) {
            $this->SendDebug('Richtungsprüfung', $e->getMessage(), 0);
        }
        try {
            $this->ProcessReAggQueue();
        } catch (\Throwable $e) {
            $this->SendDebug('Verdichtung', $e->getMessage(), 0);
        }
    }

    /**
     * Energie aus der Leistung hochrechnen (Trapez: Mittel der letzten zwei
     * Messwerte × Zeit dazwischen) und auf den Zählerstand der Variable
     * aufaddieren. Zeitbasis ist `VariableUpdated` der Leistungsvariable —
     * ein Takt, in dem der Treiber keinen gültigen Wert geschrieben hat (NaN
     * am Gerät), ändert den Zeitstempel nicht und zählt deshalb nicht. Die
     * Summe aller Zeitabschnitte ist exakt die tatsächlich überdeckte Zeit,
     * Takt-Schwankungen heben sich auf.
     */
    private function AdvanceCalculatedEnergy(array $map): void
    {
        $state = json_decode((string)$this->ReadAttributeString('CalcEnergyState'), true);
        $state = is_array($state) ? $state : [];
        // Längere Lücken (Gerät nicht erreichbar, Symcon-Neustart, Instanz
        // deaktiviert) werden NICHT mit einem veralteten Wert überbrückt —
        // lieber etwas zu wenig als erfundener Ertrag.
        $maxGap = max(300, 5 * max(1, $this->ReadPropertyInteger('IntervalFast')));
        $sign = $this->PowerSign();
        foreach ($map as $eIdent => $pIdent) {
            $pid = $this->FindVarByIdent($pIdent);
            $eid = $this->FindVarByIdent($this->EnergyIdentForInvert($eIdent));
            if (!$pid || !$eid) {
                continue;
            }
            $p = (float)GetValue($pid);
            if ($pIdent === 'power_total') {
                $p *= $sign; // SetVarFloat() hat invertiert — für die Rechnung zurück (±1 ist seine eigene Umkehrung)
            }
            $t = (int)(IPS_GetVariable($pid)['VariableUpdated'] ?? 0);
            [$addKWh, $state[$eIdent]] = self::CalcEnergyStep($state[$eIdent] ?? null, $t, $p, $maxGap);
            if ($addKWh > 0) {
                $factor = $this->ReadPropertyBoolean('EnergyUnitWh') ? 1000.0 : 1.0;
                SetValueFloat($eid, (float)GetValue($eid) + $addKWh * $factor);
            }
        }
        $this->WriteAttributeString('CalcEnergyState', (string)json_encode($state));
    }

    /**
     * Plausibilitätssperre für CalcEnergyStep() (Pendant zu MeterHubVirtual::
     * PlausiblePower(), Solarpark-Fund 15.09.2026: ein einzelner riesiger-aber-
     * endlicher Fehl-Lesewert, z. B. eine verunglückte Modbus-Dekodierung bei
     * einem Verbindungsaussetzer, blieb bisher dauerhaft im kumulativen
     * Ertragszähler stehen — is_finite() fängt nur NaN/Unendlich).
     *
     * Der Median-Vergleich der virtuellen Zähler passt hier nicht: ein
     * Einzelzähler hat im selben Durchlauf keine Vergleichsgeräte. Stattdessen
     * (1) derselbe generische Absolutdeckel von 1 GW, den nie ein realer
     * Messpunkt erreicht, und (2) ein Sprungvergleich gegen den letzten
     * akzeptierten Wert derselben lückenlosen Messreihe. Bewusst KEIN fester
     * Watt-Grenzwert (Balkonanlage und Solarpark haben andere Maßstäbe) — der
     * Faktor ist relativ. Ein Sprung, der über CALC_JUMP_CONFIRM Takte in Folge
     * ungefähr gleich hoch bleibt, ist keine Fehllesung, sondern ein echter
     * Stufenwechsel (z. B. zugeschaltete Gruppe) und wird übernommen.
     *
     * Der Faktor ist mit 20 bewusst strenger als der 200 der virtuellen Zähler
     * (dort ein Vergleich gegen Geräte derselben Gruppe): Eine Fehlablehnung
     * kostet dank Bestätigung nur die Energie von höchstens zwei Takten, eine
     * durchgelassene Fehllesung dagegen bleibt dauerhaft im Zählerstand. Bei
     * 3,6 MW Grundlast hätte 200 noch Werte bis 720 MW durchgelassen.
     */
    private const CALC_POWER_CEILING_W = 1_000_000_000.0;
    private const CALC_JUMP_FACTOR = 20.0;
    private const CALC_JUMP_CONFIRM = 3;

    /**
     * Ein Rechenschritt, frei von Symcon-Aufrufen (Prüfstand). Rückgabe
     * [kWh dazu, neuer Rechenstand]. Negative Leistung (Eigenverbrauch der
     * Wechselrichter nachts) zählt als 0 — ein Ertragszähler läuft nie
     * rückwärts. Ungültige und unplausible Werte ändern nichts; während eines
     * abgelehnten Werts bleibt der Zeitstempel des letzten akzeptierten stehen,
     * sodass der nächste gültige Wert die Zeit dazwischen mit beiden
     * Nachbarwerten überbrückt.
     *
     * Grenze der Sprungsperre: Nach einer Lücke über $maxGap gibt es keinen
     * Vergleichswert mehr — der neue Ausgangspunkt wird nur gegen den
     * Absolutdeckel geprüft.
     */
    private static function CalcEnergyStep(?array $prev, int $t, float $p, int $maxGap): array
    {
        if (!is_finite($p) || $t <= 0) {
            return [0.0, $prev];
        }
        $p = max(0.0, $p);
        if ($p > self::CALC_POWER_CEILING_W) {
            return [0.0, $prev];
        }
        if ($prev === null || !isset($prev['t'], $prev['p'])) {
            return [0.0, ['t' => $t, 'p' => $p]];
        }
        $dt = $t - (int)$prev['t'];
        if ($dt <= 0) {
            return [0.0, $prev];
        }
        if ($dt > $maxGap) {
            return [0.0, ['t' => $t, 'p' => $p]];
        }
        $base = (float)$prev['p'];
        if ($base > 1.0 && $p > $base * self::CALC_JUMP_FACTOR) {
            $rp = (float)($prev['rp'] ?? 0.0);
            $rn = ($rp > 0.0 && $p >= $rp / 2.0 && $p <= $rp * 2.0) ? (int)($prev['rn'] ?? 0) + 1 : 1;
            if ($rn >= self::CALC_JUMP_CONFIRM) {
                return [0.0, ['t' => $t, 'p' => $p]];
            }
            return [0.0, ['t' => (int)$prev['t'], 'p' => $base, 'rp' => $p, 'rn' => $rn]];
        }
        return [(((float)$prev['p'] + $p) / 2.0) * $dt / 3600000.0, ['t' => $t, 'p' => $p]];
    }

    /**
     * Formular-Knopf „Verbindung testen / Daten sofort lesen" (Verbund-
     * Konvention „Sichtbare Rückmeldung bei jeder Aktion", 20.08.2026,
     * Muster 1 — Rückgabetext statt stillem Aufruf). Bewusst OHNE den
     * `Active`-Guard von ReadFast()/ReadSlow(): ein manueller Verbindungstest
     * soll gerade auch bei einer neu angelegten, noch inaktiven Instanz
     * funktionieren — vorher hatte der Knopf dort schlicht nichts getan (und
     * das auch noch ohne jede Rückmeldung, doppelt irreführend).
     */
    public function TestConnection(): string
    {
        $mb = null;
        $ok = false;
        $ran = $this->RunLocked(self::LOCK_WAIT_READ_MS, false, function () use (&$mb, &$ok) {
            $mb = $this->GetTransport();
            $ok = $this->GetDriver()->readFast($mb, $this);
            $this->SetStatus($ok ? 102 : 201);
            $this->GetDriver()->readSlow($mb, $this);
            if (method_exists($mb, 'close')) {
                $mb->close();
            }
        });
        if (!$ran) {
            return MHUB_Text::t('ℹ️ Read cycle skipped: a command is being written to the device. Try again in a moment.');
        }
        $this->UpdateMirrors();
        if ($ok) {
            return MHUB_Text::t('✅ Connection successful, values updated (%s).', date('H:i:s'));
        }
        if (($this->IsHttpMeter() || $this->IsMqttMeter() || $this->IsSpeedwireMeter()) && method_exists($mb, 'getLastError')) {
            return MHUB_Text::t('❌ Connection failed — %s', $mb->getLastError());
        }
        return $this->ReadPropertyString('ConnectionMode') === 'gateway'
            ? MHUB_Text::t('❌ Connection failed — %s', $this->BridgeErrorText())
            : MHUB_Text::t('❌ Connection failed — check host/port/unit ID/meter type.');
    }

    /**
     * Öffentliche Schnittstelle für Skripte/EMS — setzt den Zielwert und
     * schreibt ihn sofort, statt auf den nächsten FastTimer-Takt zu warten.
     * Der Wert steht im Attribut, nicht in der Eigenschaft „TargetSetpoint“
     * (Eigenschaften gehören dem Nutzer, SUITE.md 9l). Er gilt, bis jemand
     * das Formularfeld oder den Sollwert-Modus ändert und übernimmt.
     *
     * MeterHub berechnet den Wert NICHT selbst (z. B. keine kapazitäts-
     * gewichtete Aggregation mehrerer Quellwerte) — das bleibt bewusst
     * außerhalb, siehe Klassenkommentar MHUB_BlueLogRpcDriver.
     */
    public function SetBlueLogTarget(float $value): string
    {
        $driver = $this->GetDriver();
        if (!($driver instanceof MHUB_WritableMeterDriverInterface)) {
            return MHUB_Text::t('❌ This meter type does not support setpoint write access.');
        }
        if (!$this->SetpointWritingEnabled()) {
            return MHUB_Text::t('❌ Read only: this instance does not write setpoints. Set "Write setpoint" to "Write" in the panel "Setpoint write access" first.');
        }
        $this->StoreTargetSetpoint($value);
        if (!$this->ReadPropertyBoolean('Active')) {
            return MHUB_Text::t('⚠️ Target value saved, but the instance is inactive — nothing is written.');
        }
        // Stolperstein 31: unter der Sperre je Instanz (wartet bis zu 20 s auf einen laufenden Lesezyklus), mit
        // Wiederholversuch bei Verbindungsfehler und Ergebnis in den Variablen ctl_write_*.
        $ok = false;
        $this->RunLocked(self::LOCK_WAIT_WRITE_MS, true, function () use ($driver, &$ok) {
            $mb = $this->GetTransport();
            $ok = $this->WriteSetpointChecked($driver, $mb, 'setpoint');
            $this->FlushTransportNotices($mb);
            if (method_exists($mb, 'close')) {
                $mb->close();
            }
        });
        $unit = $this->SetpointMode() === 'abs' ? 'W' : '%';
        if (!$ok) {
            return MHUB_Text::t('❌ Target value %s (%s) saved, but writing to the device failed — see the variable "Last failure". It is tried again with the next cycle.', $value, $unit);
        }
        return MHUB_Text::t('✅ Target value %s (%s) set and written immediately.', $value, $unit);
    }

    // -----------------------------------------------------------------------
    // Brücke zu MeterHubVirtual
    //
    // Ein virtueller Zähler entsteht fast immer aus zwei, drei echten Zählern,
    // die man ohnehin gerade vor sich hat. Ihn von hier aus anzulegen erspart
    // den Umweg über eine leere Instanz, in die man die Variablen-IDs von Hand
    // zusammensucht. Angelegt wird eine EIGENE Instanz — dieses Modul rechnet
    // weiterhin nichts, es füllt nur deren Verdrahtung vor.
    // -----------------------------------------------------------------------

    private const GUID_VIRTUAL = '{ADF18291-2E60-4354-92F5-B96863C127C8}';
    private const GUID_METER   = '{BAB8E05C-9150-43B9-9F2B-E5215FA54F0A}';

    /** Variable eines MeterHub-Geräts anhand ihres Idents (liegt direkt unter der Instanz, in älteren Versionen noch in Kategorien). */
    private function MeterVarID(int $instanceID, string $ident): int
    {
        $stack = [$instanceID];
        while ($stack) {
            foreach (IPS_GetChildrenIDs((int)array_pop($stack)) as $cid) {
                $o = IPS_GetObject($cid);
                if ($o['ObjectIdent'] === $ident && $o['ObjectType'] === 2) {
                    return $cid;
                }
                if ($o['ObjectType'] === 0) {
                    $stack[] = $cid;
                }
            }
        }
        return 0;
    }

    /**
     * In welchen virtuellen Zählern taucht dieser Zähler auf?
     * Rückgabe: [instanzID => [Zeilenbezeichnung, …]]
     */
    private function VirtualMemberships(): array
    {
        $mine = [];
        foreach (['power_total', 'energy_import', 'energy_export'] as $ident) {
            $vid = $this->MeterVarID($this->InstanceID, $ident);
            if ($vid > 0) {
                $mine[$vid] = true;
            }
        }
        $out = [];
        if (!$mine) {
            return $out;
        }
        foreach (IPS_GetInstanceListByModuleID(self::GUID_VIRTUAL) as $iid) {
            $rows = json_decode((string)@IPS_GetProperty($iid, 'Nodes'), true);
            foreach (is_array($rows) ? $rows : [] as $r) {
                foreach (['PowerID', 'EnergyImportID', 'EnergyExportID'] as $f) {
                    if (isset($mine[(int)($r[$f] ?? 0)])) {
                        $label = trim((string)($r['Name'] ?? '')) ?: '?';
                        $out[$iid][$label] = $label;
                        break;
                    }
                }
            }
            // Objektbaum-Modus (seit 0.25.0 der Standard neuer Instanzen): Mitglied ist ein Link unter der virtuellen
            // Instanz, dessen Ziel dieser Zähler (oder eine seiner Messvariablen) ist.
            foreach (@IPS_GetChildrenIDs($iid) ?: [] as $cid) {
                $o = @IPS_GetObject($cid);
                if (!$o || (int)$o['ObjectType'] !== 6) {
                    continue;
                }
                $target = (int)(@IPS_GetLink($cid)['TargetID'] ?? 0);
                if ($target === $this->InstanceID || isset($mine[$target])) {
                    $label = trim((string)($o['ObjectName'] ?? '')) ?: IPS_GetName($this->InstanceID);
                    $out[$iid][$label] = $label;
                }
            }
        }
        return array_map('array_values', $out);
    }

    /**
     * Legt eine MeterHubVirtual-Instanz an und füllt ihre Formel vor.
     * $partners: Listeninhalt aus der Maske, $role: 'parent' | 'sibling'.
     *
     * MeterHubVirtual rechnet seit 0.24.0 flach (Instanz = oberste Ebene,
     * jede Zeile ein Term mit Vorzeichen +/−) statt mit einem Baum aus
     * „Kürzel"/„hängt hinter" — deshalb kein Sammelknoten und kein Kürzel
     * mehr nötig. 'parent': dieser Zähler „+", die Partner „−" (Rest = dieser
     * Zähler minus Partner). 'sibling': alle „+" (reine Summe).
     *
     * Geschrieben wird ausschließlich in die NEUE Instanz — an der eigenen
     * Konfiguration ändert der Knopf nichts.
     */
    public function CreateVirtual(string $partners = '[]', string $role = 'parent')
    {
        $say = function (string $m) {
            $this->UpdateFormField('VirtualResult', 'caption', $m);
            $this->UpdateFormField('VirtualResult', 'visible', true);
        };

        $rows = is_array($partners) ? $partners : json_decode((string)$partners, true);
        $ids  = [];
        foreach (is_array($rows) ? $rows : [] as $r) {
            $iid = (int)(is_array($r) ? ($r['InstanceID'] ?? 0) : $r);
            if ($iid > 0 && $iid !== $this->InstanceID) {
                $ids[$iid] = $iid;
            }
        }
        $ids = array_values($ids);

        if (!$ids) {
            $say(MHUB_Text::t('❌ No further meter is selected. A virtual meter only makes sense for several meters combined — please enter at least a second instance above.'));
            return 0;
        }
        foreach ($ids as $iid) {
            if (!IPS_InstanceExists($iid)) {
                $say(MHUB_Text::t('❌ Instance #%d does not exist (any more).', $iid));
                return 0;
            }
        }

        // Prüfung: Steckt dieser Zähler schon in einem virtuellen Zähler, wäre
        // ein zweiter der Anfang doppelter Buchführung. Dann lieber dort
        // ergänzen — die Struktur bleibt so eindeutig.
        $member = $this->VirtualMemberships();
        if ($member) {
            $list = [];
            foreach ($member as $iid => $labels) {
                $list[] = MHUB_Text::t('"%s" (#%d, as %s)', IPS_GetName($iid), $iid, implode('/', $labels));
            }
            $say(MHUB_Text::t('⚠️ This meter is already part of %s. A second virtual meter with the same device easily leads to double bookkeeping — please add the row there instead of creating a new one here. Nothing was created.', implode(', ', $list)));
            return 0;
        }

        // Zeilen bauen. Die Funktion bleibt am neuen Zähler bewusst auf
        // „keine Zuordnung" (Instanz-Voreinstellung): Würde der virtuelle
        // Zähler dieselbe Funktion belegen wie der echte, erschiene der
        // Verbraucher in Kachel und Sankey doppelt.
        $warn = [];
        $mk = function (int $iid, int $factor) use (&$warn) {
            $p = $this->MeterVarID($iid, 'power_total');
            $i = $this->MeterVarID($iid, 'energy_import');
            $e = $this->MeterVarID($iid, 'energy_export');
            if ($p === 0 && $i === 0) {
                $warn[] = MHUB_Text::t('"%s" delivers neither total power nor import — the row stays without a data point.', IPS_GetName($iid));
            }
            if ((string)@IPS_GetProperty($iid, 'MeasureMode') === 'perphase' && !$this->IsSinglePhaseType((string)@IPS_GetProperty($iid, 'Meter'))) {
                $warn[] = MHUB_Text::t('"%s" measures three separate consumers per phase; the sum over all phases is taken.', IPS_GetName($iid));
            }
            return ['Name' => IPS_GetName($iid), 'Factor' => $factor, 'PowerID' => $p, 'EnergyImportID' => $i, 'EnergyExportID' => $e];
        };

        $nodes   = [$mk($this->InstanceID, 100)];
        $partnerFactor = $role === 'sibling' ? 100 : -100;
        foreach ($ids as $iid) {
            $nodes[] = $mk($iid, $partnerFactor);
        }

        $iid = IPS_CreateInstance(self::GUID_VIRTUAL);
        IPS_SetName($iid, MHUB_Text::t('Virtual meter %s', IPS_GetName($this->InstanceID)));
        IPS_SetParent($iid, IPS_GetObject($this->InstanceID)['ParentID']);
        IPS_SetProperty($iid, 'Active', true);
        IPS_SetProperty($iid, 'Nodes', json_encode($nodes));
        IPS_ApplyChanges($iid);

        $msg = $role === 'sibling'
            ? MHUB_Text::t('✅ Virtual meter #%d created: all %d meters added at equal rank.', $iid, count($nodes))
            : MHUB_Text::t('✅ Virtual meter #%d created: "%s" minus %d subordinate meter(s) — the remainder is output.', $iid, IPS_GetName($this->InstanceID), count($ids));
        $msg .= MHUB_Text::t('
The function is still set to "none" there — deliberately, because otherwise the same consumer would appear twice in the tile and in the Sankey diagram. Typically you set "House consumption": the remainder is then everything not accounted for by the subtracted meters.');
        if ($warn) {
            $msg .= "\n⚠️ " . implode("\n⚠️ ", $warn);
        }
        $say($msg);
        return $iid;
    }

    /**
     * Assistent-Einstieg aus einem Zähler heraus (0.38.0): legt eine NEUE MeterHubVirtual-Instanz an, verknüpft diesen
     * Zähler als ersten Summanden (100 %) und die gewählten weiteren Zähler (beliebige Instanzen/Geräte, auch fremder
     * Module) als Summanden (role 'sibling') oder Abzüge (role 'parent', −100 %). Die neue Instanz startet im
     * Objektbaum-Modus; ihr Assistent ist dort aufgeklappt und führt weiter. Anders als CreateVirtual() entstehen also
     * Verknüpfungen statt einer Zeilentabelle, und die Partner dürfen aus jedem Modul stammen.
     *
     * Geschrieben wird nur in die NEUE Instanz, an dieser Konfiguration ändert der Knopf nichts.
     *
     * @return int ID der neuen Instanz, 0 bei Ablehnung
     */
    public function StartVirtualAssistant(string $partners = '[]', string $role = 'parent')
    {
        $say = function (string $m) {
            $this->UpdateFormField('VirtualResult', 'caption', $m);
            $this->UpdateFormField('VirtualResult', 'visible', true);
        };
        if (!function_exists('MHUBV_AddDeviceAs')) {
            $say(MHUB_Text::t('❌ The module "MeterHubVirtual" is not available — it belongs to the same library, please update the library in the module management.'));
            return 0;
        }
        $rows = json_decode((string)$partners, true);
        $ids  = [];
        foreach (is_array($rows) ? $rows : [] as $r) {
            $oid = (int)(is_array($r) ? ($r['InstanceID'] ?? 0) : $r);
            if ($oid > 0 && $oid !== $this->InstanceID) {
                $ids[$oid] = $oid;
            }
        }
        $ids = array_values($ids);
        foreach ($ids as $oid) {
            if (!IPS_ObjectExists($oid)) {
                $say(MHUB_Text::t('❌ Object #%d does not exist (any more).', $oid));
                return 0;
            }
        }
        $member = $this->VirtualMemberships();
        if ($member) {
            $list = [];
            foreach ($member as $iid => $labels) {
                $list[] = MHUB_Text::t('"%s" (#%d, as %s)', IPS_GetName($iid), $iid, implode('/', $labels));
            }
            $say(MHUB_Text::t('⚠️ This meter is already part of %s. Please add further meters there, a second virtual meter with the same device easily leads to double bookkeeping.', implode('; ', $list)));
            return 0;
        }

        $iid = IPS_CreateInstance(self::GUID_VIRTUAL);
        IPS_SetName($iid, MHUB_Text::t('Virtual meter %s', IPS_GetName($this->InstanceID)));
        IPS_SetParent($iid, IPS_GetObject($this->InstanceID)['ParentID']);
        IPS_SetProperty($iid, 'Active', true);
        IPS_ApplyChanges($iid);   // Nodes bleibt leer: neue Instanzen starten im Objektbaum-Modus

        $partnerFactor = $role === 'sibling' ? 100 : -100;
        $lines = [call_user_func('MHUBV_AddDeviceAs', $iid, $this->InstanceID, 100)];
        foreach ($ids as $oid) {
            $lines[] = call_user_func('MHUBV_AddDeviceAs', $iid, $oid, $partnerFactor);
        }
        $msg = MHUB_Text::t('✅ Virtual meter #%d created ("%s"). Open it: the assistant at the top is expanded and guides you on.', $iid, IPS_GetName($iid));
        $msg .= "\n" . implode("\n", $lines);
        $say($msg);
        return $iid;
    }

    public function GetConfigurationForm()
    {
        return json_encode($this->BuildForm());
    }

    /**
     * Baut das Formular. Mit $freeOnly nur die Fachpanels (key => Panel, Standardreihenfolge) — dient auch ResetFormLayout().
     *
     * @return array
     */
    private function BuildForm(bool $freeOnly = false)
    {
        // Abgleich mit Geschwister-Instanzen beim Öffnen des Formulars, nicht in ApplyChanges: beim Neuladen der
        // Module sind die anderen Instanzen evtl. noch nicht geladen (Store-Review Tessie, Checkliste 27).
        if (!$freeOnly) {
            $this->AdoptDismissFromSibling();
        }
        $driver = $this->GetDriver();
        $isCloud = $this->IsCloudMeter();
        $isHttp  = $this->IsHttpMeter();
        $isMqtt  = $this->IsMqttMeter();
        $isSma   = $this->IsSpeedwireMeter();
        $noModbus = $isHttp || $isMqtt || $isSma;
        $connectionMode = $noModbus ? 'direct' : $this->ReadPropertyString('ConnectionMode');   // HTTP-/MQTT-Geräte kennen den Symbox-Weg nicht

        // Vorschlagsliste für "Standort": geteilter Pool über MeterHub UND
        // MeterHubVirtual (Dietmars Auftrag 01.09.2026) — siehe
        // MeterHubVirtual::GetConfigurationForm() für dieselbe Logik.
        $locationOptions = [['caption' => '— choose a suggestion —', 'value' => '']];
        $seenLocations = [];
        foreach (array_merge(IPS_GetInstanceListByModuleID(self::GUID_METER), IPS_GetInstanceListByModuleID(self::GUID_VIRTUAL)) as $iid) {
            $loc = trim((string)@IPS_GetProperty($iid, 'Location'));
            if ($loc !== '' && !isset($seenLocations[$loc])) {
                $seenLocations[$loc] = true;
            }
        }
        $sortedLocations = array_keys($seenLocations);
        sort($sortedLocations, SORT_NATURAL | SORT_FLAG_CASE);
        foreach ($sortedLocations as $loc) {
            $locationOptions[] = ['caption' => $loc, 'value' => $loc];
        }

        // Verbindungspanel je nach Transport: Cloud-Anmeldung (Inexogy) oder
        // Modbus-TCP-Adresse. Bei Cloud sind Host/Port/UnitId gegenstandslos.
        //
        // Beide Feldgruppen stehen IMMER im Formular, nur die Sichtbarkeit
        // wechselt — und zwar sofort beim Umschalten des „Zählertyp"-Felds
        // (OnChangeMeter(), per 'onChange' an der Meter-Auswahl unten), nicht
        // erst nach „Übernehmen". Grund: GetConfigurationForm() läuft nur
        // beim Öffnen der Maske; ein reiner PHP-if/else auf den GESPEICHERTEN
        // Zählertyp hätte beim Umschalten auf „Inexogy" im selben Formular
        // weiterhin das Host-Feld samt IP-Pflichtformat gezeigt — mit nichts
        // Sinnvollem, was man dort eintragen könnte, und „Übernehmen" bliebe
        // blockiert. Das Host-Feld bekommt sein 'validate' deshalb ebenfalls
        // über OnChangeMeter() geleert, nicht nur 'visible' — falls die
        // Regex-Prüfung auch an unsichtbaren Feldern noch greifen sollte.
        // Die bei der letzten Anmeldung gefundenen Zähler aus dem Attribut
        // wiederverwenden, nicht nur den aktuell gewählten Wert — sonst würde ein
        // Formular-Reload (z. B. durch das eigene IPS_ApplyChanges() beim
        // Passwort-Löschen, InexogyLogin() unten) die gerade erst angezeigte
        // Zählerliste wieder verschlucken, bevor der Nutzer wählen konnte.
        $curUID = $this->ReadPropertyString('InexogyMeterID');
        $cachedMeterOpts = json_decode((string)$this->ReadAttributeString('InexogyMeterOptions'), true);
        $cachedMeterOpts = is_array($cachedMeterOpts) ? $cachedMeterOpts : [];
        if ($cachedMeterOpts) {
            $meterOpts = $curUID === '' ? [['caption' => '— please select —', 'value' => '']] : [];
            $meterOpts = array_merge($meterOpts, $cachedMeterOpts);
            if ($curUID !== '' && !in_array($curUID, array_column($cachedMeterOpts, 'value'), true)) {
                $meterOpts[] = ['caption' => $curUID, 'value' => $curUID];
            }
        } else {
            $meterOpts = [['caption' => '— please log in first —', 'value' => '']];
            if ($curUID !== '') {
                $meterOpts[] = ['caption' => $curUID, 'value' => $curUID];
            }
        }
        // Archiv-Wasserstand einmal beim Formularaufbau berechnen (Dietmars
        // Wunsch 27.08.2026: „Zeitstempel des letzten vorhandenen
        // Datensatzes anzeigen"). UpdateInexogyArchiveStatusField() hält das
        // danach bei jedem tatsächlichen Nachtrag aktuell — hier nur der
        // Anfangszustand beim Öffnen der Maske.
        $archiveStatusCaption = '';
        $archiveStatusVisible = false;
        if ($isCloud) {
            [$watermark, $watermarkErr] = $this->InexogyArchiveWatermark();
            if ($watermarkErr === null && $watermark > 0) {
                $ageMin = (int) round((time() - $watermark) / 60);
                $archiveStatusCaption = MHUB_Text::t('📊 Archive load profile complete up to %s (%d min ago).', date('d.m.Y H:i', $watermark), $ageMin);
                $archiveStatusVisible = true;
            }
        }
        $connectionItems = [
            ['type' => 'Label', 'name' => 'InexogyIntro', 'visible' => $isCloud, 'caption' => '🔐 Login to Inexogy (formerly Discovergy): click "Log in and fetch meters" and enter the e-mail and password of your my.inexogy.com account there. The password is only used for this one login and is not saved in the configuration — only access tokens are stored (not in plain text).'],
            ['type' => 'Label', 'name' => 'InexogyStatusLine', 'visible' => $isCloud, 'caption' => $isCloud ? $this->InexogyStatusLine() : ''],
            ['type' => 'ValidationTextBox', 'name' => 'InexogyEmail', 'visible' => $isCloud, 'caption' => 'E-mail (Inexogy account)'],
            ['type' => 'PasswordTextBox', 'name' => 'InexogyPassword', 'visible' => $isCloud && $this->ReadPropertyString('InexogyPassword') !== '', 'caption' => 'Old saved password (no longer needed: delete it and apply)'],
            ['type' => 'PopupButton', 'name' => 'InexogyLoginButton', 'visible' => $isCloud, 'caption' => '🔑  Log in and fetch meters', 'width' => '480px', 'popup' => [
                'caption' => 'Log in to Inexogy',
                'items' => [
                    ['type' => 'Label', 'caption' => 'The password is only used for this login and is not saved. If it is in the vault, leave the field empty.'],
                    ['type' => 'ValidationTextBox', 'name' => 'InexogyLoginEmail', 'caption' => 'E-mail (Inexogy account)', 'value' => $this->ReadPropertyString('InexogyEmail')],
                    ['type' => 'PasswordTextBox', 'name' => 'InexogyLoginPassword', 'caption' => 'Password'],
                    ['type' => 'Button', 'caption' => '🔑  Log in', 'onClick' => 'MHUB_InexogyLoginWithPassword($id, $InexogyLoginEmail, $InexogyLoginPassword);'],
                    ['type' => 'Label', 'name' => 'InexogyLoginResult', 'caption' => '', 'visible' => false],
                ],
            ]],
            ['type' => 'Label', 'name' => 'InexogyResult', 'caption' => '', 'visible' => false],
            // Optionales Panel (hbraun 15.11.2026: hielt den Tresor für Pflicht) — eingeklappt, nur bei Cloud-Zählern sichtbar.
            ['type' => 'ExpansionPanel', 'name' => 'SecretsPanel', 'visible' => $isCloud, 'expanded' => false, 'caption' => '🗝️ Automatic re-login (optional)', 'items' => [
                ['type' => 'Label', 'name' => 'SecretsIntro', 'visible' => $isCloud, 'caption' => '🗝️ Automatic re-login (optional): if the Inexogy access token becomes invalid, MeterHub can log in again by itself. The password for this is NOT kept in MeterHub but in a vault (community module "SymconSecrets", entry with fields for e-mail and password). MeterHub detects by itself whether such a vault with the password is present — if not, the normal way applies: log in again by hand. The line below shows what currently applies.'],
                ['type' => 'CheckBox', 'name' => 'SecretsEnabled', 'visible' => $isCloud, 'caption' => 'Use the vault for automatic re-login if present', 'onChange' => 'MHUB_OnChangeSecrets($id, $SecretsEnabled, $SecretsInstanceID, $SecretsRecord, $SecretsPassField);'],
                ['type' => 'SelectInstance', 'name' => 'SecretsInstanceID', 'visible' => $isCloud, 'caption' => 'Vault (SymconSecrets) — empty = detect automatically', 'onChange' => 'MHUB_OnChangeSecrets($id, $SecretsEnabled, $SecretsInstanceID, $SecretsRecord, $SecretsPassField);'],
                ['type' => 'ValidationTextBox', 'name' => 'SecretsRecord', 'visible' => $isCloud, 'caption' => 'Entry in the vault', 'onChange' => 'MHUB_OnChangeSecrets($id, $SecretsEnabled, $SecretsInstanceID, $SecretsRecord, $SecretsPassField);'],
                ['type' => 'ValidationTextBox', 'name' => 'SecretsPassField', 'visible' => $isCloud, 'caption' => 'Field with the password', 'onChange' => 'MHUB_OnChangeSecrets($id, $SecretsEnabled, $SecretsInstanceID, $SecretsRecord, $SecretsPassField);'],
                ['type' => 'ValidationTextBox', 'name' => 'SecretsUserField', 'visible' => $isCloud, 'caption' => 'Field with the e-mail (only used if none is entered above)'],
                ['type' => 'Label', 'name' => 'SecretsStatusLine', 'visible' => $isCloud, 'caption' => $isCloud ? $this->SecretsStatusLine() : ''],
            ]],
            ['type' => 'Select', 'name' => 'InexogyMeterID', 'visible' => $isCloud, 'caption' => 'Meter UID', 'options' => $meterOpts],
            ['type' => 'Label', 'name' => 'InexogyHintPoll', 'visible' => $isCloud, 'caption' => 'ℹ️ Cloud meters: a sensible polling interval is 60 s or more (at the bottom of the "Polling" panel). The checkbox above is recommended for billing-grade meters, so that an EMS can tell it apart from the real-time meter.'],
            ['type' => 'Label', 'name' => 'InexogyHintMigration', 'visible' => $isCloud, 'caption' => '→ Switching from another Discovergy/Inexogy module while keeping the measurement history? Create this instance with "Communication active = OFF" first and log in, then adopt it with Device swap (formerly MigrationsHub), then set "Communication active = ON". That way the target variable stays without its own history until the takeover.'],
            ['type' => 'Label', 'name' => 'InexogyHintBackfill', 'visible' => $isCloud, 'caption' => '📊 Backfill load profile (15-minute values): fills the archive of "Active energy import/export" (and "Total active power") retroactively with the real meter readings from the Inexogy load profile — more precise than the running polling interval, e.g. to check a bill. Also suitable for larger backlogs (several months) — it then runs internally in blocks and may take a while. Clicking again (e.g. weekly) only backfills the values that have arrived in the meantime.'],
            ['type' => 'NumberSpinner', 'name' => 'InexogyBackfillDays', 'visible' => $isCloud, 'caption' => 'Backfill the load profile of the last … days', 'minimum' => 1, 'maximum' => 730],
            ['type' => 'Button', 'name' => 'InexogyBackfillButton', 'visible' => $isCloud, 'caption' => '📊  Backfill load profile into the archive now', 'onClick' => 'MHUB_BackfillInexogyArchive($id);'],
            ['type' => 'Label', 'name' => 'InexogyBackfillResult', 'caption' => '', 'visible' => false],
            ['type' => 'Label', 'name' => 'InexogyArchiveStatus', 'caption' => $archiveStatusCaption, 'visible' => $archiveStatusVisible],
            ['type' => 'Label', 'name' => 'InexogyHintAutoBackfill', 'visible' => $isCloud, 'caption' => '🆕 The backfill above can also be run automatically and repeatedly — handy so that the check does not depend on manual clicking. 15 minutes is enough: Inexogy delivers the load profile in 15-minute values only anyway, asking more often brings no fresher data. Each run first looks in the archive for what is already there and fetches only what is missing — usually just the last 15 minutes, no more.'],
            ['type' => 'CheckBox', 'name' => 'InexogyAutoBackfillEnabled', 'visible' => $isCloud, 'caption' => 'Backfill load profile automatically and repeatedly'],
            ['type' => 'NumberSpinner', 'name' => 'InexogyAutoBackfillIntervalMin', 'visible' => $isCloud, 'caption' => 'every … minutes', 'minimum' => 15, 'maximum' => 1440],
            ['type' => 'NumberSpinner', 'name' => 'InexogyAutoBackfillDays', 'visible' => $isCloud, 'caption' => 'Upper limit for a larger gap (e.g. after an outage): at most … days back', 'minimum' => 1, 'maximum' => 30],
            ['type' => 'Label', 'name' => 'InexogyHintCleanup', 'visible' => $isCloud, 'caption' => '🧹 Live intermediate values: the live meter reading from Inexogy lags 15–20 min behind, but ended up in the archive with its arrival time between the official quarter-hour values. Every small step backwards created this way is counted twice by Symcon\'s counter compaction (daily values too high). Since 0.26.9 this no longer happens; here the past can be cleaned up — only outdated live values, official values are left untouched.'],
            ['type' => 'NumberSpinner', 'name' => 'InexogyCleanupDays', 'visible' => $isCloud, 'caption' => 'Period of the cleanup (at most 45 days)', 'minimum' => 1, 'maximum' => 45, 'suffix' => MHUB_Text::t(' days')],
            ['type' => 'Button', 'name' => 'InexogyCleanupCheck', 'visible' => $isCloud, 'caption' => '🔎  Check live intermediate values (dry run, changes nothing)', 'onClick' => 'echo MHUB_CheckInexogyArchiveCleanup($id, $InexogyCleanupDays);'],
            ['type' => 'Button', 'name' => 'InexogyCleanupRun', 'visible' => $isCloud, 'caption' => '🧹  Clean up live intermediate values', 'confirm' => MHUB_Text::t('Delete outdated live intermediate values from the archive? Look at the dry run first — deleting cannot be undone.'), 'onClick' => 'echo MHUB_CleanInexogyArchive($id, $InexogyCleanupDays);'],
            [
                'type'     => 'Select',
                'name'     => 'ConnectionMode',
                'visible'  => !$isCloud && !$noModbus,
                'caption'  => 'Connection path',
                'options'  => [
                    ['caption' => 'Direct (own connection)', 'value' => 'direct'],
                    ['caption' => 'Symbox gateway (built-in RS485 port)', 'value' => 'gateway'],
                ],
                'onChange' => 'MHUB_OnChangeConnectionMode($id, $ConnectionMode);',
            ],
            ['type' => 'Label', 'name' => 'ConnectionModeGatewayWarning', 'visible' => !$isCloud && $connectionMode === 'gateway', 'caption' => '⚠️ This connection path is new and has not been tried on many devices yet (SUITE.md 9j) — read access verified against the raw code of Symcon\'s own reference module. Do NOT use write-capable meter types (blue\'Log RPC/Power Control) productively over this path — their setpoint write access is only an untested derivation here. Without a selected and connected bridge this mode delivers no values.'],
            ['type' => 'Label', 'name' => 'ConnectionModeGatewayUnitIdHint', 'visible' => !$isCloud && $connectionMode === 'gateway', 'caption' => 'ℹ️ Host/port/unit ID are not needed in this mode. Procedure: create a native "ModBus gateway" for the device and set its "DeviceID" (= unit ID) to the device\'s Modbus address — select this gateway below and click "Create bridge and connect", then "Apply changes". It also works by hand: create an "NRG-Stack MeterHub bridge", connect it to the gateway via "Change gateway" and select it below. A bridge serves exactly one unit ID.'],
            ['type' => 'SelectInstance', 'name' => 'GatewayPick', 'visible' => !$isCloud && $connectionMode === 'gateway', 'caption' => 'ModBus gateway to the device', 'moduleID' => MHUB_ModbusGatewayClient::GATEWAY_GUID],
            ['type' => 'Button', 'name' => 'BtnCreateBridge', 'visible' => !$isCloud && $connectionMode === 'gateway', 'caption' => 'Create bridge and connect', 'onClick' => 'echo MHUB_CreateBridge($id, $GatewayPick);'],
            ['type' => 'SelectInstance', 'name' => 'BridgeInstanceID', 'visible' => !$isCloud && $connectionMode === 'gateway', 'caption' => 'NRG-Stack bridge to the ModBus gateway', 'moduleID' => self::BRIDGE_GUID, 'onChange' => 'MHUB_OnChangeBridge($id, $BridgeInstanceID);'],
            ['type' => 'Label', 'name' => 'BridgeStatusLine', 'visible' => !$isCloud && $connectionMode === 'gateway', 'caption' => $this->BridgeStatusLine($this->ReadPropertyInteger('BridgeInstanceID'))],
            ['type' => 'Label', 'name' => 'UnitIdAutoLine', 'visible' => !$isCloud && $connectionMode === 'gateway', 'caption' => $this->UnitIdAutoLine($this->ReadPropertyInteger('BridgeInstanceID')), 'color' => self::AutoLineColor($this->UnitIdAutoLine($this->ReadPropertyInteger('BridgeInstanceID')))],
            ['type' => 'ValidationTextBox', 'name' => 'Host', 'visible' => !$isCloud && !$isMqtt && !$isSma && $connectionMode !== 'gateway', 'caption' => 'IP address', 'validate' => ($isCloud || $noModbus || $connectionMode === 'gateway') ? '' : '^\\d{1,3}\\.\\d{1,3}\\.\\d{1,3}\\.\\d{1,3}$'],
            ['type' => 'NumberSpinner', 'name' => 'Port', 'visible' => !$isCloud && !$noModbus && $connectionMode !== 'gateway', 'caption' => 'TCP port', 'minimum' => 1, 'maximum' => 65535],
            ['type' => 'NumberSpinner', 'name' => 'UnitId', 'visible' => !$isCloud && !$noModbus && $connectionMode !== 'gateway', 'caption' => 'Unit ID', 'minimum' => 1, 'maximum' => 247],
            ['type' => 'Label', 'name' => 'MqttHint', 'visible' => $isMqtt, 'caption' => '🧪 Shelly via MQTT (experimental): the device sends its data to the MQTT server of Symcon, MeterHub only listens through the bridge — nothing is published or switched. Confirmed on a Shelly Plus Plug S; the other models are derived from the Shelly documentation and not yet tested. For Shelly Gen2/Gen3/Pro (e.g. Pro 3EM, Pro EM, Plus/Pro plugs with power metering). Set up MQTT in the Shelly web interface (Settings → MQTT), create the bridge, connect it to the MQTT server and enter the MQTT prefix of the device here. Shelly sends only changes and energy counters less often than power.'],
            ['type' => 'SelectInstance', 'name' => 'MqttBridgeID', 'visible' => $isMqtt, 'caption' => 'NRG-Stack MeterHub bridge (MQTT)', 'moduleID' => self::MQTT_BRIDGE_GUID, 'onChange' => 'MHUB_OnChangeMqtt($id, $MqttBridgeID, $MqttTopic, $MqttChannel);'],
            ['type' => 'ValidationTextBox', 'name' => 'MqttTopic', 'visible' => $isMqtt, 'caption' => 'MQTT prefix of the device (e.g. shellypro3em-aabbccddeeff)', 'onChange' => 'MHUB_OnChangeMqtt($id, $MqttBridgeID, $MqttTopic, $MqttChannel);'],
            ['type' => 'NumberSpinner', 'name' => 'MqttChannel', 'visible' => $isMqtt, 'caption' => 'Channel (0 = first meter/switch of the device)', 'minimum' => 0, 'maximum' => 7, 'onChange' => 'MHUB_OnChangeMqtt($id, $MqttBridgeID, $MqttTopic, $MqttChannel);'],
            ['type' => 'Label', 'name' => 'MqttStatusLine', 'visible' => $isMqtt, 'caption' => $this->MqttStatusLine($this->ReadPropertyInteger('MqttBridgeID'), $this->ReadPropertyString('MqttTopic'), $this->ReadPropertyInteger('MqttChannel'))],
            ['type' => 'Label', 'name' => 'SmaHint', 'visible' => $isSma, 'caption' => '🧪 SMA Home Manager 2.0 / Energy Meter (experimental): the device sends its values into the network by itself, MeterHub only listens through the bridge — nothing is switched on at the device and nothing is written. Device and Symcon must be in the same network.'],
            ['type' => 'SelectInstance', 'name' => 'SmaBridgeID', 'visible' => $isSma, 'caption' => 'NRG-Stack MeterHub bridge (SMA Speedwire)', 'moduleID' => self::SPEEDWIRE_BRIDGE_GUID, 'onChange' => 'MHUB_OnChangeSpeedwire($id, $SmaBridgeID, $SmaSerial);'],
            ['type' => 'ValidationTextBox', 'name' => 'SmaSerial', 'visible' => $isSma, 'caption' => 'Serial number (empty = the only device received)', 'onChange' => 'MHUB_OnChangeSpeedwire($id, $SmaBridgeID, $SmaSerial);'],
            ['type' => 'Label', 'name' => 'SmaStatusLine', 'visible' => $isSma, 'caption' => $this->SpeedwireStatusLine($this->ReadPropertyInteger('SmaBridgeID'), $this->ReadPropertyString('SmaSerial'))],
            ['type' => 'NumberSpinner', 'name' => 'HttpPort', 'visible' => $isHttp, 'caption' => 'HTTP port', 'minimum' => 1, 'maximum' => 65535],
            ['type' => 'Label', 'name' => 'TasmotaHint', 'visible' => $isHttp, 'caption' => 'Tasmota: MeterHub only reads — it asks the device once per interval for its sensor data (Tasmota command "Status 8") and never switches or changes anything. Confirmed on Nous sockets (with and without web password) and an IR reading head. If the device has a web password, enter it below (user "admin"); it is stored out of sight and not shown again. The sensor name and field names further down are only needed if automatic detection finds nothing (typical for an IR reading head: the names come from your own SML script).'],
            ['type' => 'ValidationTextBox', 'name' => 'TasmotaSensor', 'visible' => $isHttp, 'caption' => 'Sensor name (empty = ENERGY or the first sensor with energy fields)'],
            ['type' => 'ValidationTextBox', 'name' => 'TasmotaFieldPower', 'visible' => $isHttp, 'caption' => 'Field for the active power in W (empty = automatic)'],
            ['type' => 'ValidationTextBox', 'name' => 'TasmotaFieldImport', 'visible' => $isHttp, 'caption' => 'Field for the energy import (empty = automatic)'],
            ['type' => 'ValidationTextBox', 'name' => 'TasmotaFieldExport', 'visible' => $isHttp, 'caption' => 'Field for the energy export (empty = automatic)'],
            ['type' => 'Select', 'name' => 'TasmotaEnergyUnit', 'visible' => $isHttp, 'caption' => 'Unit of the energy fields (the standard ENERGY block is always kWh)', 'options' => [
                ['caption' => 'kWh', 'value' => 'kwh'],
                ['caption' => 'Wh', 'value' => 'wh'],
            ]],
            ['type' => 'Label', 'name' => 'TasmotaPasswordStatus', 'visible' => $isHttp, 'caption' => $this->TasmotaPasswordStatusLine()],
            ['type' => 'PasswordTextBox', 'name' => 'TasmotaPasswordInput', 'visible' => $isHttp, 'caption' => 'Web password of the device (the user is always "admin"; leave empty if the device has no web password)'],
            ['type' => 'Button', 'name' => 'TasmotaPasswordSave', 'visible' => $isHttp, 'caption' => '🔑  Save password', 'onClick' => 'echo MHUB_SetTasmotaPassword($id, $TasmotaPasswordInput);'],
            ['type' => 'Button', 'name' => 'TasmotaPasswordClear', 'visible' => $isHttp, 'caption' => 'Delete stored password', 'onClick' => 'echo MHUB_ClearTasmotaPassword($id);'],
        ];

        $groupItems = [];
        foreach ($driver->getOptionalGroups() as $propName => $group) {
            if ($this->ShellySinglePhase() && in_array($propName, self::SHELLY_PHASE_GROUPS, true)) {
                continue;   // ein Kanal, eine Phase: diese Gruppen bleiben bei einer Steckdose immer leer
            }
            $groupItems[] = [
                'type'    => 'CheckBox',
                'name'    => $propName,
                'caption' => $group['caption'],
            ];
        }

        // --- Funktionszuordnung: Messmodus ist die Weiche ---------------------
        $funcOptions = [];
        foreach (self::FUNCTIONS as $key => $def) {
            $funcOptions[] = ['caption' => $def[0], 'value' => $key];
        }
        $funcItems = [
            ['type' => 'Label', 'name' => 'MeasureModeSingle', 'visible' => $this->IsSinglePhaseMeter(), 'caption' => 'ℹ️ This meter measures only one phase — the function applies to the whole device.'],
            ['type' => 'Label', 'name' => 'MeasureModeIntro', 'visible' => !$this->IsSinglePhaseMeter(), 'caption' => 'First decide HOW this meter measures — this determines whether one function is assigned to the whole device or one per phase.'],
            [
                'type'    => 'Select',
                'name'    => 'MeasureMode',
                'visible' => !$this->IsSinglePhaseMeter(),
                'caption' => 'Measurement mode',
                'options' => [
                    ['caption' => 'Three-phase — one consumer across all 3 phases (e.g. grid connection, heat pump)', 'value' => 'combined'],
                    ['caption' => 'Single-phase separately — 3 independent consumers (one per phase)',                    'value' => 'perphase'],
                ],
            ],
            ['type' => 'Label', 'name' => 'MeasureModeHint', 'visible' => !$this->IsSinglePhaseMeter(), 'caption' => 'Click "Apply" once after switching — the matching assignment fields then appear here.'],
        ];
        if ($this->IsPerPhaseMode()) {
            $funcItems[] = ['type' => 'Label', 'caption' => '⚡ Assign one consumer per phase. For separate energy meters, also enable the group "Energy per phase" in the "Data points" panel (if the meter supports it).'];
            foreach (['L1', 'L2', 'L3'] as $ph) {
                $funcItems[] = ['type' => 'Select', 'name' => 'Func' . $ph, 'caption' => MHUB_Text::t('Phase %d — function', $ph), 'options' => $funcOptions];
                $funcItems[] = ['type' => 'ValidationTextBox', 'name' => 'FuncLabel' . $ph, 'caption' => MHUB_Text::t('Phase %d — custom label (optional, e.g. "Garage rear")', $ph)];
            }
        } else {
            $funcItems[] = ['type' => 'Select', 'name' => 'FuncTotal', 'caption' => 'Function of this meter', 'options' => $funcOptions];
            $funcItems[] = ['type' => 'ValidationTextBox', 'name' => 'FuncTotalLabel', 'caption' => 'Custom label (optional, replaces the name of the function)'];
        }
        $funcItems[] = ['type' => 'CheckBox', 'name' => 'FuncMirrors', 'caption' => 'Create additional collective variables per function (power/import/feed-in under "Functions")'];
        $funcItems[] = [
            'type' => 'PopupButton', 'caption' => 'What exactly does this create, and what for?', 'width' => '460px',
            'popup' => [
                'caption' => 'Collective variables per function',
                'items' => [
                    ['type' => 'Label', 'caption' => 'Without this switch the assigned values are only found under their technical name (e.g. "Total active power") in this instance — the function is assigned, but nowhere separately visible.'],
                    ['type' => 'Label', 'caption' => 'When switched on, the module additionally creates clearly named copies directly under the instance (e.g. "Heat pump — Active power", "Heat pump — Active energy import") — handy for a dashboard or a quick overview, without having to look up the function assignment first.'],
                    ['type' => 'Label', 'caption' => 'Other modules (EMS, tiles) do NOT need these collective variables — they read the assignment directly via MHUB_GetFunctions(). The switch is purely a convenience for your own object tree.'],
                ],
            ],
        ];
        $funcItems[] = ['type' => 'Label', 'caption' => MHUB_Text::t('The assignment renames the affected variables (e.g. "Heat pump — Active energy import") and sets a matching icon. Other modules (EMS, tiles) can read the assignment via MHUB_GetFunctions(%d).', $this->InstanceID)];

        // --- Virtueller Zähler: Hinweis und Generator ------------------------
        $virtualItems = [
            ['type' => 'Label', 'caption' => 'A virtual meter adds up several real meters — typically "main meter minus sub-meters = remainder". Each meter is a row with a share in percent (100 % = add, −100 % = subtract); the result is the sum of all shares.'],
        ];
        $member = $this->VirtualMemberships();
        if ($member) {
            foreach ($member as $iid => $keys) {
                $virtualItems[] = ['type' => 'Label', 'caption' => MHUB_Text::t('🔗 This meter is included in "%s" (#%d) as "%s".', IPS_GetName($iid), $iid, implode(MHUB_Text::t('", "'), $keys))];
            }
            $virtualItems[] = ['type' => 'Label', 'caption' => 'Further meters are best added there — a second virtual meter with the same device easily leads to double bookkeeping.'];
        } else {
            $virtualItems[] = ['type' => 'Label', 'caption' => 'This meter is not yet part of any virtual meter. You can start one right here: optionally select further meters (from any module, e.g. a Homematic energy meter), set the role and press the button. A separate "MeterHubVirtual" instance is created and its assistant guides you on — nothing changes in this configuration. This works for every meter type, including Inexogy/Discovergy.'];
            $virtualItems[] = [
                'type' => 'Select', 'name' => 'VirtualRole', 'caption' => 'Role of this meter',
                'options' => [
                    ['caption' => 'Superordinate — the selected meters are subtracted from this one (gives the remainder)', 'value' => 'parent'],
                    ['caption' => 'Equal rank — all meters are simply added (gives the total)',              'value' => 'sibling'],
                ],
            ];
            $virtualItems[] = [
                'type' => 'List', 'name' => 'VirtualPartners', 'caption' => 'Other meters involved (optional)',
                'rowCount' => 4, 'add' => true, 'delete' => true,
                'columns' => [
                    ['caption' => 'Meter instance or device', 'name' => 'InstanceID', 'width' => 'auto', 'add' => 0,
                     'edit' => ['type' => 'SelectObject']],
                ],
            ];
            $virtualItems[] = ['type' => 'Button', 'caption' => '🧭  Create virtual meter with the assistant', 'onClick' => 'MHUB_StartVirtualAssistant($id, $VirtualPartners, $VirtualRole);'];
            $virtualItems[] = ['type' => 'Label', 'name' => 'VirtualResult', 'caption' => '', 'visible' => false];
            $virtualItems[] = ['type' => 'Label', 'caption' => 'The new instance can then be extended freely — also with meters that do not come from MeterHub at all (sockets, light and blind switches). It has its own search for that.'];
        }

        // Feste Elemente oben (Zweck, Neu, Dokumentation, Grundfelder), dazwischen die wählbaren Fachpanels, unten Aufbau/Forum/Über.
        $top = [
                [
                    'type'     => 'ExpansionPanel',
                    'caption'  => '📖  Documentation & help',
                    'expanded' => false,
                    'items'    => [
                        ['type' => 'Label', 'caption' => MHUB_Text::t('MeterHub %s — version of this guide.', self::NEWS_VERSION)],
                        ['type' => 'Label', 'caption' => 'MeterHub reads energy meters from various manufacturers directly via Modbus TCP. Choose the meter type, enter the IP address (and port/unit ID if needed), and enable data point groups as required.'],
                        ['type' => 'Label', 'caption' => '🔀 Planning to switch from another meter/hub module while keeping the measurement history? Create and configure this instance with "Communication active = OFF" first, then take over the old history with Device swap (formerly MigrationsHub), then set "Communication active = ON". That way the target variable stays without values of its own that would overlap with the old history until the takeover.'],
                        ['type' => 'Label', 'caption' => 'Supported meters: Siemens SENTRON PAC2200 (FC 0x03); Janitza UMG series (UMG 604/605/509/512/806/96PA/801 classic map, UMG 800 factory map, FC 0x03); Eastron SDM72D-M v2, WhatWatt and Phoenix Contact EEM-EM375/EEM-XM (FC 0x04, input registers).'],
                        ['type' => 'Label', 'caption' => 'Note on Eastron/Phoenix: these mostly speak Modbus RTU and connect through an RTU/TCP gateway (enter its IP). The Eastron factory default device address is 1; Phoenix EEM-EM375 often uses unit ID 255, EEM-XM mostly 1. WhatWatt speaks Modbus TCP directly.'],
                        ['type' => 'Label', 'caption' => '🔌 Eastron SDM120/SDM220/SDM230 (single-phase): confirmed on real hardware by a tester. Pure RS485 devices (Modbus address 1 by factory default) — via the connection path "Symbox gateway" or an RTU/TCP gateway. No total registers as on the SDM630: the active power is at register 12.'],
                        ['type' => 'Label', 'caption' => '🧪 Experimental: Socomec Countis is derived from templates and not yet tested on real hardware — please compare the measured values with the device display. If values look implausible, the WordSwap or invert switch helps.'],
                        ['type' => 'Label', 'caption' => '🔌 Shelly Pro 3EM: Modbus TCP must be enabled on the device first (Settings → Modbus, port 502). Read via FC 0x04, float word-swapped (CDAB); wire addresses = documentation − 30000 (measurements from 1011, energy 1162/1164). Verified on a real device.'],
                        ['type' => 'Label', 'caption' => 'Tasmota (HTTP): for meters and plugs with Tasmota firmware (e.g. Nous A1T) and for an IR reading head on a meter (SML script). MeterHub asks the device over the local network and only reads. Confirmed on Nous sockets (with and without web password) and an IR reading head. Enter the device\'s IP address; the sensor is detected automatically (standard block ENERGY) — for an IR reading head enter the sensor and field names from your script. If the device has a web password, you enter it in the same panel (user "admin"). Shelly meters are not read this way: they have Modbus (Shelly Pro 3EM) and are available as their own meter type.'],
                        ['type' => 'Label', 'caption' => '🧪 Shelly (MQTT, experimental): for Shelly Gen2/Gen3/Pro that send to the MQTT server of Symcon. Needs the module "NRG-Stack MeterHub bridge (MQTT)" between the server and this instance. MeterHub only listens (nothing is published or switched); Shelly sends only changes, so values appear with the first message. Confirmed on a Shelly Plus Plug S; the other models are not yet tried on a real device — please compare with the device display. Older Gen1 devices are not supported this way.'],
                        ['type' => 'Label', 'caption' => '🔌 go-e Controller: Modbus TCP must be enabled on the device first (go-e app: Internet → Advanced settings → Modbus, or HTTP API men=true) — otherwise port 502 stays closed; after enabling, switch the setting off and on once if necessary. Core values come from the Grid category; sensors 1-6 and the categories Home/Car/Relays/Solar/Battery can be enabled. Verified on a real device. (The go-e wallboxes themselves are handled by the ChargerHub module.)'],
                        ['type' => 'Label', 'caption' => '⚠️ go-e Controller + surplus charging: the controller can regulate the go-e wallboxes BY ITSELF (PV surplus charging, load limiting — an on-device control loop). If an EMS is to control the wallboxes instead, this internal control must be disabled on the wallboxes — otherwise two controllers work against each other. This module only reads and is not affected; the control state is not visible via Modbus, only on the wallboxes themselves (go-e API: usePvSurplus, load management, modelStatus).'],
                        ['type' => 'Label', 'caption' => '🆕 Meteocontrol blue\'Log SCADA: a blue\'Log can offer EVERY connected device (inverter, meter …) under its own "SCADA address" — this address is the unit ID below, NOT 1. The assignment is on the blue\'Log itself (device list → column "SCADA address"); address 97 is the blue\'Log itself (total values). FC 0x03, float word-swapped (CDAB) — verified on a real solar park.'],
                        ['type' => 'Label', 'caption' => 'ℹ️ Sign convention: + = import from the grid, − = feed-in. If the direction does not match your own installation, the invert switch below helps.'],
                        ['type' => 'Label', 'caption' => '🔧 Connection: the meters use Modbus TCP port 502. The unit/device address is usually 1 by factory default (the PAC2200 often answers independently of the unit ID, too).'],
                        ['type' => 'Label', 'caption' => '🔌 Symbox / ModBus gateway: under "Connection" choose the path "Symbox gateway" — only then do the related fields appear. Create a native "ModBus gateway" for the device (its "DeviceID" = the device\'s Modbus address), select it here and click "Create bridge and connect", then "Apply changes". A bridge serves exactly one unit ID; several devices each need a gateway and a bridge. New path, not yet tried on many devices.'],
                        ['type' => 'Label', 'caption' => '⚠️ UMG 800: its Modbus mapping is freely configurable — this driver follows the delivered factory default. If it was changed in the device (GridVis), the addresses may not match.'],
                        ['type' => 'Label', 'caption' => 'Register addresses are in the description field of each variable (object manager, column "Description").'],
                    ],
                ],
                // Zählerbezeichnung + Standort (Dietmars Auftrag 01.09.2026,
                // aus MeterHubVirtual übernommen — identisches Muster,
                // geteilter Standort-Vorschlagspool über beide Modultypen).
                ['type' => 'ValidationTextBox', 'name' => 'InstanceName', 'caption' => '🆕 Meter name', 'value' => IPS_GetName($this->InstanceID), 'onChange' => 'MHUB_RenameInstance($id, $InstanceName);'],
                ['type' => 'Select', 'name' => 'LocationPreset', 'caption' => 'Location (apply a suggestion …)', 'options' => $locationOptions, 'value' => '', 'onChange' => 'MHUB_ApplyLocationPreset($id, $LocationPreset);'],
                ['type' => 'ValidationTextBox', 'name' => 'Location', 'caption' => '🆕 Location (room/floor, free text)'],
                [
                    'type'    => 'CheckBox',
                    'name'    => 'Active',
                    'caption' => 'Communication active',
                ],
                $this->UnreachableLine(),
                // Immer sichtbar (nicht im eingeklappten Doku-Panel versteckt):
                // Wer eine Instanz von Hand anlegt statt über MeterHubDiscovery,
                // sieht sonst ein Formular mit „Siemens SENTRON PAC2200" bereits
                // vorausgewählt — ohne diesen Hinweis liest sich das leicht als
                // Empfehlung/Standardfall statt als bloßer technischer
                // Platzhalter (19 gleichwertige Optionen, PAC2200 ist keine
                // davon ausgezeichnet). Verbund-Erkenntnis 27.07.2026 (EMS,
                // GoodWe-Netzmesspunkt-Formular): implizit ein Hersteller als
                // „der" Weg dargestellt, obwohl nur einer von mehreren.
                ['type' => 'Label', 'caption' => '👉 First choose the actual meter type — the preselection below is only a technical placeholder, not a recommendation. No Modbus meter of your own? "Inexogy / Discovergy" uses the cloud API instead. The connection fields below adapt automatically to the selection.'],
                [
                    'type'     => 'Select',
                    'name'     => 'Meter',
                    'caption'  => 'Meter type',
                    'onChange' => 'MHUB_OnChangeMeter($id, $Meter);',
                    'options' => [
                        ['caption' => 'Siemens SENTRON PAC2200', 'value' => 'siemens_pac2200'],
                        ['caption' => 'Janitza UMG 604(-PRO)',   'value' => 'janitza_umg604'],
                        ['caption' => 'Janitza UMG 605-PRO',     'value' => 'janitza_umg605'],
                        ['caption' => 'Janitza UMG 509-PRO',     'value' => 'janitza_umg509'],
                        ['caption' => 'Janitza UMG 512-PRO',     'value' => 'janitza_umg512'],
                        ['caption' => 'Janitza UMG 806',         'value' => 'janitza_umg806'],
                        ['caption' => 'Janitza UMG 96PA',        'value' => 'janitza_umg96pa'],
                        ['caption' => 'Janitza UMG 801',         'value' => 'janitza_umg801'],
                        ['caption' => 'Janitza UMG 800 (configurable register map — factory default)', 'value' => 'janitza_umg800'],
                        ['caption' => 'Eastron SDM72D-M v2',     'value' => 'eastron_sdm72d'],
                        ['caption' => 'Eastron SDM630 v2',       'value' => 'eastron_sdm630'],
                        ['caption' => 'Eastron SDM120 (single-phase)', 'value' => 'eastron_sdm120'],
                        ['caption' => 'Eastron SDM220 (single-phase)', 'value' => 'eastron_sdm220'],
                        ['caption' => 'Eastron SDM230 (single-phase)', 'value' => 'eastron_sdm230'],
                        ['caption' => 'WhatWatt',                'value' => 'whatwatt'],
                        ['caption' => 'Phoenix Contact EEM-EM375', 'value' => 'phoenix_eem375'],
                        ['caption' => 'Phoenix Contact EEM-XM',  'value' => 'phoenix_eemxm'],
                        ['caption' => 'Carlo Gavazzi EM24 / EM300 / ET340', 'value' => 'carlo_gavazzi_em'],
                        ['caption' => 'Socomec Countis (experimental)', 'value' => 'socomec_countis'],
                        ['caption' => 'MBS Professional 3-75', 'value' => 'mbs_professional'],
                        ['caption' => 'Shelly Pro 3EM', 'value' => 'shelly_pro3em'],
                        ['caption' => 'go-e Controller', 'value' => 'goe_controller'],
                        ['caption' => 'Tasmota (HTTP)', 'value' => 'tasmota'],
                        ['caption' => 'Shelly (MQTT, experimental)', 'value' => 'shelly_mqtt'],
                        ['caption' => 'SMA Home Manager / Energy Meter (experimental)', 'value' => 'sma_speedwire'],
                        ['caption' => 'Inexogy / Discovergy (cloud API, no Modbus)', 'value' => 'inexogy'],
                        ['caption' => 'Meteocontrol blue\'Log SCADA – inverter (SCADA address = unit ID)', 'value' => 'bluelog_scada_inverter'],
                        ['caption' => 'Meteocontrol blue\'Log SCADA – meter (SCADA address = unit ID)', 'value' => 'bluelog_scada_meter'],
                        ['caption' => 'Meteocontrol blue\'Log SCADA – data logger, total of all inverters (unit ID 97)', 'value' => 'bluelog_scada_logger'],
                        // Die beiden schreibenden Typen fehlten hier seit ihrer Einführung (0.26.x): der Treiber war da, aber nicht auswählbar.
                        // Dieselben englischen Quelltexte wie in METER_LABELS, damit eine Übersetzung genügt.
                        ['caption' => 'Meteocontrol blue\'Log RPC (direct marketer, ⚠️ write access)', 'value' => 'bluelog_rpc'],
                        ['caption' => 'Meteocontrol blue\'Log Power Control (grid operator, ⚠️ write access)', 'value' => 'bluelog_powercontrol'],
                    ],
                ],
                [
                    'type'    => 'Select',
                    'name'    => 'Role',
                    'caption' => 'Role of the meter',
                    'options' => [
                        ['caption' => 'Grid/connection-point meter (+ import / − feed-in)', 'value' => 'grid'],
                        ['caption' => 'Sub-meter / consumer (measures in one direction)', 'value' => 'consumption'],
                        ['caption' => 'Sub-meter / generator (measures in one direction)', 'value' => 'production'],
                    ],
                ],
                ['type' => 'Label', 'caption' => $this->RolePlausibilityFormText()],
                [
                    'type'    => 'CheckBox',
                    'name'    => 'BillingGrade',
                    'caption' => 'Billing-grade meter at the grid connection point (calibration-law-compliant smart metering system, iMSys/mMSD) — the value that appears on the electricity bill',
                ],
            ];

        // Fachpanels in Standardreihenfolge — Reihenfolge und Aufklapp-Zustand wählt der Nutzer im Panel „Formular: Aufbau“ (SUITE.md 3a).
        $free = [
                'write' => [
                    'type'     => 'ExpansionPanel',
                    'caption'  => '⚡  Setpoint write access (blue\'Log RPC/Power Control)',
                    'expanded' => true,
                    'items'    => [
                        [
                            'type' => 'Label', 'name' => 'WriteWarningPanel',
                            'caption' => '⚠️ This instance WRITES a setpoint to a real control interface. It collides with any other system already serving the same channel — before enabling, make sure no second writer (script, EMS, third-party system) accesses the same slave ID of the same blue\'Log.',
                            'visible' => $this->IsWritableMeter(),
                        ],
                        [
                            'type' => 'Label', 'name' => 'WriteWarningGridop',
                            'caption' => '⚠️ Power Control role: this instance presents itself to the blue\'Log as GRID OPERATOR. Enable only if this role actually applies. No watchdog/validity-time mechanism — a value that has been set stays until it is actively overwritten.',
                            'visible' => $this->IsWritableMeter() && $this->ReadPropertyString('Meter') === 'bluelog_powercontrol',
                        ],
                        [
                            'type' => 'Select', 'name' => 'SetpointWrite', 'caption' => 'Write setpoint',
                            'options' => [
                                ['caption' => 'Automatic (existing instances keep writing, new ones read only)', 'value' => 'auto'],
                                ['caption' => 'Write', 'value' => 'on'],
                                ['caption' => 'Read only (never write)', 'value' => 'off'],
                            ],
                            'onChange' => 'MHUB_OnChangeSetpointWrite($id, $SetpointWrite);',
                            'visible' => $this->IsWritableMeter(),
                        ],
                        ['type' => 'Label', 'name' => 'SetpointWriteStatus', 'caption' => $this->SetpointWriteStatusLine(), 'visible' => $this->IsWritableMeter()],
                        [
                            'type' => 'Select', 'name' => 'SetpointMode', 'caption' => 'Setpoint mode',
                            'options' => [
                                ['caption' => 'Relative (% of connected load)', 'value' => 'rel'],
                                ['caption' => 'Absolute (watts)',                    'value' => 'abs'],
                            ],
                            'onChange' => 'MHUB_OnChangeSetpointMode($id, $SetpointMode);',
                            'visible' => $this->IsWritableMeter(),
                        ],
                        ['type' => 'NumberSpinner', 'name' => 'TargetSetpoint', 'caption' => MHUB_Text::t('Target value (%, relative)'), 'digits' => 3, 'visible' => $this->IsWritableMeter()],
                        ['type' => 'Label', 'name' => 'TargetActiveLine', 'caption' => $this->TargetActiveLine(), 'visible' => $this->IsWritableMeter() && $this->TargetOverride() !== null],
                        [
                            'type' => 'Select', 'name' => 'FailsafeMode', 'caption' => 'Failure behavior (on deactivation)',
                            'options' => [
                                ['caption' => 'Write default setpoint', 'value' => 'default'],
                                ['caption' => 'Hold last setpoint',    'value' => 'hold'],
                            ],
                            'visible' => $this->IsWritableMeter(),
                        ],
                        ['type' => 'NumberSpinner', 'name' => 'FailsafeDefaultPercent', 'caption' => 'Default setpoint (%, always relative)', 'digits' => 1, 'minimum' => 0, 'maximum' => 125, 'visible' => $this->IsWritableMeter()],
                        ['type' => 'NumberSpinner', 'name' => 'RpcValidTimeMin', 'caption' => 'Validity time (minutes, RPC only)', 'minimum' => 1, 'maximum' => 255, 'visible' => $this->HasRpcValidTime()],
                        ['type' => 'Button', 'name' => 'BtnWriteNow', 'caption' => '▶  Write target value now', 'onClick' => 'echo MHUB_SetBlueLogTarget($id, $TargetSetpoint);', 'visible' => $this->IsWritableMeter()],
                    ],
                ],
                'func' => [
                    'type'     => 'ExpansionPanel',
                    'caption'  => '🏷️  Function assignment',
                    'expanded' => false,
                    'items'    => $funcItems,
                ],
                'virtual' => [
                    'type'     => 'ExpansionPanel',
                    'caption'  => '🧮  Virtual meter (total / remainder from several meters)',
                    'expanded' => false,
                    'items'    => $virtualItems,
                ],
                'conn' => [
                    'type'    => 'ExpansionPanel',
                    'caption' => $isCloud ? '🔐  Cloud access' : MHUB_Text::t('🔌  Connection'),
                    'expanded' => true,
                    'items' => $connectionItems,
                ],
                'polling' => [
                    'type'    => 'ExpansionPanel',
                    'caption' => '⏱️  Polling',
                    'expanded' => false,
                    'items' => [
                        ['type' => 'NumberSpinner', 'name' => 'IntervalFast', 'caption' => 'Fast interval (instantaneous values, seconds)', 'minimum' => 2, 'maximum' => 60, 'suffix' => 's'],
                        ['type' => 'NumberSpinner', 'name' => 'IntervalSlow', 'caption' => 'Slow interval (energy meters, seconds)', 'minimum' => 10, 'maximum' => 3600, 'suffix' => 's'],
                    ],
                ],
                'archPower' => [
                    // Zwei eigene Panels statt einem gemeinsamen (Dietmars
                    // Rückmeldung 31.08.2026: Symcons Formularsprache kennt
                    // kein horizontales Nebeneinander — schon bei den
                    // PopupButtons geprüft. Zwei einzeln auf-/zuklappbare
                    // Panels halten wenigstens die sichtbare Feldzahl klein.
                    'type'    => 'ExpansionPanel',
                    'caption' => '🗄️  Archive compaction: power/instantaneous values',
                    'expanded' => false,
                    'items' => array_merge(
                        [['type' => 'Label', 'name' => 'ArchiveStatusLine', 'caption' => $this->ArchiveStatusLine()]],
                        [['type' => 'Label', 'caption' => 'Automatically reduces the level of detail of older archive values (saves memory), set anew on every "Apply" — only for variables that are archived (you switch archiving on yourself, see the notice at the top of the form). Each stage only takes effect if its resolution is actually coarser than the respective polling interval above — otherwise there would be nothing to compact.']],
                        $this->CompactionFields('Power')
                    ),
                ],
                'archEnergy' => [
                    'type'    => 'ExpansionPanel',
                    'caption' => '🗄️  Archive compaction: energy meters (active energy)',
                    'expanded' => false,
                    'items' => array_merge(
                        [['type' => 'Label', 'caption' => 'Can be set independently of power — energy meter readings often have different retention requirements.']],
                        $this->CompactionFields('Energy')
                    ),
                ],
                'repairEnergy' => [
                    // Energie-Archiv prüfen/reparieren (0.26.6, Anlass: Inexogy
                    // lieferte am 10./11.09.2026 Zählerstand 0 für eine
                    // Übertragungslücke). Zuerst immer Probelauf, geändert wird
                    // nur über den zweiten Knopf mit Rückfrage.
                    'type'    => 'ExpansionPanel',
                    'caption' => '🩺  Check / repair energy archive',
                    'expanded' => false,
                    'items' => [
                        ['type' => 'Label', 'caption' => 'Searches the archived meter readings (import/feed-in) for zero values and steps backwards — e.g. when a cloud meter fills a transmission gap with 0. Such points produce huge phantom consumption in daily/monthly values.'],
                        ['type' => 'Label', 'caption' => 'Repair: delete invalid points and distribute the known quantity between the last valid reading before and the first one after — following the curve of a reference meter on the same connection (which of its meters fits, the module detects by itself from the 24 h before), otherwise evenly. The power in such gaps is recalculated from the filled-in energy. Gaps without a valid reading afterwards (possibly a meter replacement) are left untouched.'],
                        ['type' => 'SelectInstance', 'name' => 'RepairReference', 'caption' => 'Reference meter for the shape of the gap (empty = evenly)'],
                        ['type' => 'NumberSpinner', 'name' => 'RepairDays', 'caption' => 'Period (at most 45 days)', 'minimum' => 1, 'maximum' => 45, 'suffix' => MHUB_Text::t(' days')],
                        ['type' => 'CheckBox', 'name' => 'RepairBackward', 'caption' => 'Also repair individual steps backwards (better switched off for cloud meters with mixed live and quarter-hour values — the lower point there can be the official value)'],
                        ['type' => 'Button', 'caption' => '🔎  Check (dry run, changes nothing)', 'onClick' => 'echo MHUB_CheckEnergyArchive($id, $RepairReference, $RepairDays, $RepairBackward);'],
                        ['type' => 'Button', 'caption' => '🛠️  Repair', 'confirm' => MHUB_Text::t('Delete invalid archive values and fill the gaps? Look at the dry run first — deleting cannot be undone.'), 'onClick' => 'echo MHUB_RepairEnergyArchive($id, $RepairReference, $RepairDays, $RepairBackward);'],
                    ],
                ],
                'repairDirection' => [
                    // Richtung im Archiv (0.27.0): Altfälle früherer
                    // PowerInvert-Umschaltungen. Zuerst immer Probelauf.
                    'type'    => 'ExpansionPanel',
                    'caption' => '↔️  Check / correct direction in the archive',
                    'expanded' => false,
                    'items' => [
                        ['type' => 'Label', 'caption' => 'For earlier switches of "Import/feed-in swapped" (before version 0.27.0): back then import and feed-in jumped onto each other, and the stored power kept its old sign from before the switch. Since 0.27.0 none of this happens when switching.'],
                        ['type' => 'Label', 'caption' => 'Energy: each meter variable becomes a continuous series again. The module recognizes swapped sections by a reading jumping to that of the other meter. A change of unit or a meter replacement is not such a jump and stays untouched.'],
                        ['type' => 'Label', 'caption' => 'Power: for each quarter hour the direction from the meter readings (import − feed-in) is compared with the sign of the stored power. Opposing sections are flipped, the edges determined to the minute. This only works once the energy is right — so check twice if necessary.'],
                        ['type' => 'Label', 'caption' => 'Whether the direction is right today is shown by the direction check under "Data points" at the switch. This correction only makes the archive consistent in itself. Before every change a backup is saved as a JSON file in the Symcon directory.'],
                        ['type' => 'NumberSpinner', 'name' => 'DirectionRepairDays', 'caption' => 'Period (at most 120 days)', 'minimum' => 1, 'maximum' => 120, 'suffix' => MHUB_Text::t(' days')],
                        ['type' => 'Button', 'caption' => '🔎  Check (dry run, changes nothing)', 'onClick' => 'echo MHUB_CheckDirectionArchive($id, $DirectionRepairDays);'],
                        ['type' => 'Button', 'caption' => '🛠️  Correct', 'confirm' => MHUB_Text::t('Correct the sections shown in the dry run in the archive now? A backup is made first.'), 'onClick' => 'echo MHUB_RepairDirectionArchive($id, $DirectionRepairDays);'],
                    ],
                ],
                'datapoints' => [
                    'type'    => 'ExpansionPanel',
                    'caption' => '📊  Data points',
                    'expanded' => true,
                    'items' => array_merge($groupItems, [
                        [
                            'type'    => 'CheckBox',
                            'name'    => 'PowerInvert',
                            'caption' => 'Import/feed-in swapped — inverts active power and swaps the energy meters',
                        ],
                        ['type' => 'Label', 'caption' => $this->DirectionFormText()],
                        [
                            'type' => 'PopupButton', 'caption' => 'When do I need this, and what exactly does it do?', 'width' => '480px',
                            'popup' => [
                                'caption' => 'Import/feed-in swapped',
                                'items' => [
                                    ['type' => 'Label', 'caption' => 'Typical reason: the meter is connected the wrong way round (current transformer reversed) — what is actually import it reports as feed-in and vice versa.'],
                                    ['type' => 'Label', 'caption' => 'For active power a sign change (+/−) is enough; this switch does that automatically.'],
                                    ['type' => 'Label', 'caption' => 'For the energy meters that is NOT enough: "import" and "export" are two separate, always positive meter readings. A sign change would turn them into negative readings. The right approach instead is to SWAP the two target variables — a value that actually belongs to the import meter then correctly lands in the export variable and vice versa. This switch does exactly that in addition to the sign change.'],
                                    ['type' => 'Label', 'caption' => 'If this meter has only one direction (e.g. pure consumers without feed-in), the existing value simply stays on its variable — no data loss.'],
                                    ['type' => 'Label', 'caption' => 'Switching without a jump (since 0.27.0): when switching, the two energy meter variables swap their role (name and ident). Each keeps its meter reading and its history — no jumps, no phantom consumption in daily and monthly values. Switching back undoes it. Dashboard and virtual meters adopt this by themselves; please check your own scripts with hard-coded variable IDs.'],
                                    ['type' => 'Label', 'caption' => 'Whether the switch is set correctly is shown by the direction check below: it compares the power with a second grid meter or the inverter\'s grid measurement, alternatively with the PV generation. Earlier switches (before 0.27.0) are corrected by the panel "Check / correct direction in the archive".'],
                                ],
                            ],
                        ],
                        [
                            'type'    => 'CheckBox',
                            'name'    => 'EnergyUnitWh',
                            'caption' => 'Output energy in Wh instead of kWh (base unit; the new Symcon presentation then scales itself to Wh/kWh/MWh)',
                        ],
                        [
                            'type'    => 'CheckBox',
                            'name'    => 'WordSwap',
                            'caption' => 'Swap float word order (CDAB) — if measured values are implausibly large/small (e.g. some Phoenix EEM-XM)',
                        ],
                    ]),
                ],
        ];
        if ($freeOnly) {
            return $free;
        }
        $lay = $this->ApplyFormLayout($free);

        $form = [
            'elements' => array_values(array_filter(array_merge([$this->PurposeIntro(), $this->NewsBanner(), $this->ArchivingPanel()], $top, $lay['panels'],
                [$this->LayoutPanel($lay['layout'], $free), $this->ForumHint(), $this->LicenseHint()]))),
            'actions' => [
                ['type' => 'Button', 'caption' => 'Test connection / read data now', 'onClick' => 'echo MHUB_TestConnection($id);'],
                ['type' => 'Button', 'caption' => '🔄  Force apply (without a form change)', 'onClick' => MHUB_Text::t('IPS_ApplyChanges($id); echo \'✅ ApplyChanges() executed.\';'), 'confirm' => MHUB_Text::t('Apply the instance now (ApplyChanges)?')],
            ],
            // 104 bewusst neutral und in jedem Verbindungsweg gleich: die Statuszeile folgt dem GESPEICHERTEN
            // Stand, ein Wechsel des Verbindungswegs im offenen Formular ändert sie nicht (Forum-Feedback 20.09.2026).
            'status' => [
                ['code' => 104, 'icon' => 'inactive', 'caption' => $this->InactiveStatusCaption()],
                ['code' => 102, 'icon' => 'active',   'caption' => 'Connection active.'],
                ['code' => 201, 'icon' => 'error',    'caption' => ($connectionMode === 'gateway' && !$isCloud)
                    ? MHUB_Text::t('Connection error – no response via the bridge: check the bridge and the ModBus gateway (unit ID = DeviceID at the gateway).')
                    : MHUB_Text::t('Connection error – meter not reachable.')],
            ],
        ];

        return $form;
    }

    // -----------------------------------------------------------------------
    // Formular: Aufbau (SUITE.md 3a) — Aufklapp-Zustand, Reihenfolge und
    // Ausblenden der Fachpanels wählbar; Referenz Batteriewächter.
    // -----------------------------------------------------------------------

    /** Setzt Aufklapp-Zustand und Reihenfolge der Fachpanels im offenen Formular auf den Standard (gilt nach „Übernehmen“). */
    public function ResetFormLayout(): string
    {
        $rows = [];
        $i = 0;
        foreach ($this->BuildForm(true) as $key => $panel) {
            $rows[] = ['Key' => $key, 'Panel' => $this->layoutPanelName($panel, $key), 'Opened' => false, 'Closed' => false, 'Hidden' => false, 'Pos' => ++$i];
        }
        $this->UpdateFormField('FormLayout', 'values', json_encode($rows, JSON_UNESCAPED_UNICODE));
        return MHUB_Text::t('ℹ️ Reset to default. Click "Apply" below to save.');
    }

    /**
     * Blendet beim Umschalten des Zählertyps sofort die passende
     * Verbindungsart ein/aus — ohne "Übernehmen" abzuwarten. Ohne das würde
     * ein frisch auf Inexogy umgeschaltetes Formular weiterhin das
     * Host-Feld samt IP-Pflichtformat zeigen (GetConfigurationForm() läuft
     * nur beim Öffnen der Maske, nicht bei jeder Auswahländerung), mit
     * nichts Sinnvollem, was man dort eintragen könnte.
     */
    public function OnChangeMeter(string $meter)
    {
        $isCloud = $this->IsCloudMeter($meter);
        foreach (['InexogyIntro', 'InexogyStatusLine', 'SecretsPanel', 'SecretsIntro', 'SecretsEnabled', 'SecretsInstanceID', 'SecretsRecord', 'SecretsPassField', 'SecretsUserField', 'SecretsStatusLine', 'InexogyEmail', 'InexogyLoginButton', 'InexogyMeterID', 'InexogyHintPoll', 'InexogyHintMigration', 'InexogyHintBackfill', 'InexogyBackfillDays', 'InexogyBackfillButton', 'InexogyHintAutoBackfill', 'InexogyAutoBackfillEnabled', 'InexogyAutoBackfillIntervalMin', 'InexogyAutoBackfillDays', 'InexogyHintCleanup', 'InexogyCleanupDays', 'InexogyCleanupCheck', 'InexogyCleanupRun'] as $f) {
            $this->UpdateFormField($f, 'visible', $isCloud);
        }
        $this->UpdateFormField('InexogyPassword', 'visible', $isCloud && $this->ReadPropertyString('InexogyPassword') !== '');
        if (!$isCloud) {
            $this->UpdateFormField('InexogyResult', 'visible', false);
            $this->UpdateFormField('InexogyBackfillResult', 'visible', false);
            $this->UpdateFormField('InexogyArchiveStatus', 'visible', false);
        }
        $isHttp = $this->IsHttpMeter($meter);
        $isMqtt = $this->IsMqttMeter($meter);
        $isSma = $this->IsSpeedwireMeter($meter);
        $noModbus = $isHttp || $isMqtt || $isSma;
        $isGateway = !$noModbus && $this->ReadPropertyString('ConnectionMode') === 'gateway';
        foreach (['MqttHint', 'MqttBridgeID', 'MqttTopic', 'MqttChannel', 'MqttStatusLine'] as $f) {
            $this->UpdateFormField($f, 'visible', $isMqtt);
        }
        foreach (['SmaHint', 'SmaBridgeID', 'SmaSerial', 'SmaStatusLine'] as $f) {
            $this->UpdateFormField($f, 'visible', $isSma);
        }
        foreach (['HttpPort', 'TasmotaHint', 'TasmotaSensor', 'TasmotaFieldPower', 'TasmotaFieldImport', 'TasmotaFieldExport', 'TasmotaEnergyUnit', 'TasmotaPasswordStatus', 'TasmotaPasswordInput', 'TasmotaPasswordSave', 'TasmotaPasswordClear'] as $f) {
            $this->UpdateFormField($f, 'visible', $isHttp);
        }
        $this->UpdateFormField('Host', 'visible', !$isCloud && !$isMqtt && !$isSma && !$isGateway);
        // Nicht nur ausblenden, auch die Pflicht-Regex entschärfen — falls
        // sie an einem unsichtbaren Feld trotzdem noch griffe.
        $this->UpdateFormField('Host', 'validate', ($isCloud || $isGateway || $noModbus) ? '' : '^\\d{1,3}\\.\\d{1,3}\\.\\d{1,3}\\.\\d{1,3}$');
        $this->UpdateFormField('Port', 'visible', !$isCloud && !$noModbus && !$isGateway);
        $this->UpdateFormField('UnitId', 'visible', !$isCloud && !$noModbus && !$isGateway);
        $this->UpdateFormField('ConnectionMode', 'visible', !$isCloud && !$noModbus);
        $this->UpdateFormField('ConnectionModeGatewayWarning', 'visible', !$isCloud && $isGateway);
        $this->UpdateFormField('ConnectionModeGatewayUnitIdHint', 'visible', !$isCloud && $isGateway);
        $this->UpdateFormField('BridgeInstanceID', 'visible', !$isCloud && $isGateway);
        $this->UpdateFormField('BridgeStatusLine', 'visible', !$isCloud && $isGateway);
        $this->UpdateFormField('UnitIdAutoLine', 'visible', !$isCloud && $isGateway);
        $this->UpdateFormField('GatewayPick', 'visible', !$isCloud && $isGateway);
        $this->UpdateFormField('BtnCreateBridge', 'visible', !$isCloud && $isGateway);

        // Sollwert-Panel (blue'Log RPC/Power Control) — nur bei den beiden
        // schreibenden Zählertypen sichtbar.
        $isWritable = $this->IsWritableMeter($meter);
        $this->UpdateFormField('WriteWarningPanel', 'visible', $isWritable);
        $this->UpdateFormField('WriteWarningGridop', 'visible', $meter === 'bluelog_powercontrol');
        foreach (['SetpointWrite', 'SetpointWriteStatus', 'SetpointMode', 'TargetSetpoint', 'FailsafeMode', 'FailsafeDefaultPercent', 'BtnWriteNow'] as $f) {
            $this->UpdateFormField($f, 'visible', $isWritable);
        }
        $this->UpdateFormField('RpcValidTimeMin', 'visible', $this->HasRpcValidTime($meter));
        $single = $this->IsSinglePhaseType($meter) || ($meter === 'shelly_mqtt' && in_array($this->ReadAttributeString('ShellyKind'), ['switch', 'pm1', 'em1'], true));
        foreach (['MeasureMode', 'MeasureModeIntro', 'MeasureModeHint'] as $f) {
            $this->UpdateFormField($f, 'visible', !$single);
        }
        $this->UpdateFormField('MeasureModeSingle', 'visible', $single);
        $this->OnChangeSetpointMode($this->ReadPropertyString('SetpointMode'));
    }

    // Verbindungsweg-Warnung live umschalten (SUITE.md 9j) — dasselbe
    // onChange+UpdateFormField-Muster wie OnChangeMeter(), da PropertyCondition
    // laut Doku nur einen einzelnen Wert kennt, kein Negations-/Array-Fall.
    public function OnChangeConnectionMode(string $connectionMode)
    {
        $isGateway = $connectionMode === 'gateway';
        $this->UpdateFormField('ConnectionModeGatewayWarning', 'visible', $isGateway);
        $this->UpdateFormField('ConnectionModeGatewayUnitIdHint', 'visible', $isGateway);
        $this->UpdateFormField('BridgeInstanceID', 'visible', $isGateway);
        $this->UpdateFormField('BridgeStatusLine', 'visible', $isGateway);
        $this->UpdateFormField('UnitIdAutoLine', 'visible', $isGateway);
        $this->UpdateFormField('GatewayPick', 'visible', $isGateway);
        $this->UpdateFormField('BtnCreateBridge', 'visible', $isGateway);
        // Host/Port/Unit-ID entfallen im Gateway-Modus (ChargerHub-Fund 18.09.2026,
        // SUITE.md 9j): die Unit-ID sitzt dort am DeviceID-Property der
        // Gateway-Instanz hinter der Brücke, nicht an dieser Instanz.
        $this->UpdateFormField('Host', 'visible', !$isGateway);
        $this->UpdateFormField('Host', 'validate', $isGateway ? '' : '^\\d{1,3}\\.\\d{1,3}\\.\\d{1,3}\\.\\d{1,3}$');
        $this->UpdateFormField('Port', 'visible', !$isGateway);
        $this->UpdateFormField('UnitId', 'visible', !$isGateway);
    }

    /** Feldbeschriftung/Einheit des Zielwert-Felds passend zum Sollwert-Modus. */
    public function OnChangeSetpointMode(string $mode)
    {
        $isAbs = $mode === 'abs';
        $this->UpdateFormField('TargetSetpoint', 'caption', $isAbs ? MHUB_Text::t('Target value (W, absolute)') : MHUB_Text::t('Target value (%, relative)'));
        $this->UpdateFormField('TargetSetpoint', 'suffix', $isAbs ? 'W' : '%');
    }

    // -----------------------------------------------------------------------
    // Treiber-Auswahl
    // -----------------------------------------------------------------------

    private function GetDriver()
    {
        if ($this->driver !== null) {
            return $this->driver;
        }
        $key   = $this->ReadPropertyString('Meter');
        $class = self::DRIVERS[$key] ?? self::DRIVERS['siemens_pac2200'];
        $this->driver = new $class();
        return $this->driver;
    }

    /**
     * Legt die Brücke (MeterHubBridge) an, verbindet sie mit dem gewählten
     * nativen ModBus gateway und trägt sie in das (noch ungespeicherte)
     * Formular ein — Knopf statt automatischer Anlage: GetConfigurationForm()
     * und ApplyChanges() dürfen keine Instanzen erzeugen, ein Klick darf es.
     * Ist am Gateway schon eine Brücke, wird sie wiederverwendet.
     */
    public function CreateBridge(int $gatewayId): string
    {
        if ($gatewayId <= 0 || !IPS_InstanceExists($gatewayId)
            || (IPS_GetInstance($gatewayId)['ModuleInfo']['ModuleID'] ?? '') !== MHUB_ModbusGatewayClient::GATEWAY_GUID) {
            return MHUB_Text::t('❌ Please select this device\'s native "ModBus gateway" first.');
        }
        $bridgeId = 0;
        foreach (IPS_GetInstanceListByModuleID(self::BRIDGE_GUID) as $b) {
            if ((int)(IPS_GetInstance($b)['ConnectionID'] ?? 0) === $gatewayId) {
                $bridgeId = $b;
                break;
            }
        }
        $created = $bridgeId === 0;
        if ($created) {
            $bridgeId = IPS_CreateInstance(self::BRIDGE_GUID);
            IPS_SetName($bridgeId, MHUB_Text::t('MeterHub bridge %s', IPS_GetName($gatewayId)));
            IPS_SetParent($bridgeId, IPS_GetObject($this->InstanceID)['ParentID']);
            IPS_ConnectInstance($bridgeId, $gatewayId);
            IPS_ApplyChanges($bridgeId);
        }
        $this->UpdateFormField('BridgeInstanceID', 'value', $bridgeId);
        $this->UpdateFormField('BridgeStatusLine', 'caption', $this->BridgeStatusLine($bridgeId));
        $this->RefreshUnitIdAutoLine($bridgeId);
        return $created
            ? MHUB_Text::t('✅ Bridge #%d created and connected to "%s". It is entered below — now click "Apply changes".', $bridgeId, IPS_GetName($gatewayId))
            : MHUB_Text::t('✅ Existing bridge #%d reused and connected to "%s". It is entered below — now click "Apply changes".', $bridgeId, IPS_GetName($gatewayId));
    }

    // -----------------------------------------------------------------------
    // Verbund-Verbindungen im Formular sichtbar machen (SUITE.md, verbindlich seit
    // 21.09.2026): je automatischer Verbindung eine LIVE berechnete Statuszeile —
    // ✅ verbunden (Instanz, Name, welche Werte mit Quelle), ⚠️ verbunden, aber
    // nichts Brauchbares, ℹ️ nicht gefunden (was dann gilt), ⛔ Pflichtangabe fehlt.
    // Ein statischer Satz wie „wird automatisch erkannt" sagt nicht, ob es geklappt hat.
    // -----------------------------------------------------------------------

    /** Brücke (Symbox-Gateway-Weg): Instanz, Gateway, Unit-ID und Zustand. */
    private function BridgeStatusLine(int $bridgeId): string
    {
        if ($bridgeId <= 0) {
            return MHUB_Text::t('⛔ No bridge selected — select a ModBus gateway and click "Create bridge and connect". Without a bridge this instance reads nothing.');
        }
        if (!IPS_InstanceExists($bridgeId)) {
            return MHUB_Text::t('⛔ The selected bridge #%d no longer exists — create a new one or choose another. Until then this instance reads nothing.', $bridgeId);
        }
        $bridge = MHUB_Text::t('#%d "%s"', $bridgeId, IPS_GetName($bridgeId));
        if (!function_exists('MHUBB_GetState')) {
            return MHUB_Text::t('⚠️ Bridge %s selected, but the bridge module is not loaded — reload the library in the module management.', $bridge);
        }
        try {
            $st = json_decode((string)MHUBB_GetState($bridgeId), true);
        } catch (\Throwable $e) {
            $st = null;
        }
        if (!is_array($st)) {
            return MHUB_Text::t('⚠️ Bridge %s: state not readable — open the bridge and check it.', $bridge);
        }
        $gid = (int)(IPS_GetInstance($bridgeId)['ConnectionID'] ?? 0);
        $gateway = ($gid > 0 && IPS_InstanceExists($gid)) ? MHUB_Text::t('#%d "%s"', $gid, IPS_GetName($gid)) : '';
        if (empty($st['connected'])) {
            return MHUB_Text::t('⚠️ Bridge %s is not connected to any ModBus gateway — choose the device\'s gateway on the bridge via "Change gateway". Until then this instance reads nothing.', $bridge);
        }
        if (empty($st['parentActive'])) {
            return MHUB_Text::t('⚠️ Bridge %s → ModBus gateway %s is not active (status %d) — check its connection to the device.', $bridge, $gateway, (int)($st['parentStatus'] ?? 0));
        }
        $unit = isset($st['unitId']) && $st['unitId'] !== null ? (string)(int)$st['unitId'] : MHUB_Text::t('not readable');
        return MHUB_Text::t('✅ Bridge %s → ModBus gateway %s active, unit ID %s (source: property "DeviceID" at the gateway).', $bridge, $gateway, $unit);
    }

    /** Gewählte Speedwire-Brücke; ohne Auswahl die einzige vorhandene (0 = keine oder mehrere). */
    private function SpeedwireBridgeID(int $selected): int
    {
        if ($selected > 0) {
            return $selected;
        }
        $all = IPS_GetInstanceListByModuleID(self::SPEEDWIRE_BRIDGE_GUID);
        return count($all) === 1 ? (int)$all[0] : 0;
    }

    /** Statuszeile des Speedwire-Wegs (SUITE.md: Verbund-Verbindungen sichtbar machen): live aus der Brücke berechnet. */
    private function SpeedwireStatusLine(int $selected, string $serial): string
    {
        $bridgeId = $this->SpeedwireBridgeID($selected);
        if ($bridgeId <= 0) {
            return MHUB_Text::t('⛔ No SMA Speedwire bridge — create one instance "NRG-Stack MeterHub bridge (SMA Speedwire)" (if there are several, select one here). Without it this instance reads nothing.');
        }
        if (!IPS_InstanceExists($bridgeId)) {
            return MHUB_Text::t('⛔ The selected bridge #%d no longer exists — create a new one or choose another. Until then this instance reads nothing.', $bridgeId);
        }
        $bridge = MHUB_Text::t('#%d "%s"', $bridgeId, IPS_GetName($bridgeId));
        if (!function_exists('MHUBS_GetDevice')) {
            return MHUB_Text::t('⚠️ Bridge %s selected, but the bridge module is not loaded — reload the library in the module management.', $bridge);
        }
        $client = new MHUB_SmaSpeedwireClient($bridgeId, $serial);
        $dev = $client->getDevice();
        if ($dev === null) {
            return MHUB_Text::t('⚠️ Bridge %s: %s', $bridge, $client->getLastError());
        }
        return MHUB_Text::t('✅ Bridge %s receives the device with serial number %s (last message %d s ago).', $bridge, (string)$dev['serial'], $dev['age']);
    }

    /** Auswahl/Eingabe im offenen Formular geändert — die Zeile folgt der Eingabe, nicht dem Speicherstand. */
    public function OnChangeSpeedwire(int $bridgeId, string $serial)
    {
        $this->UpdateFormField('SmaStatusLine', 'caption', $this->SpeedwireStatusLine($bridgeId, $serial));
    }

    /** Statuszeile des MQTT-Wegs (SUITE.md: Verbund-Verbindungen sichtbar machen): live aus der Brücke berechnet. */
    private function MqttStatusLine(int $bridgeId, string $topic, int $channel): string
    {
        if ($bridgeId <= 0) {
            return MHUB_Text::t('⛔ No MQTT bridge selected — create one ("NRG-Stack MeterHub bridge (MQTT)"), connect it to the MQTT server and select it here. Without a bridge this instance reads nothing.');
        }
        if (!IPS_InstanceExists($bridgeId)) {
            return MHUB_Text::t('⛔ The selected bridge #%d no longer exists — create a new one or choose another. Until then this instance reads nothing.', $bridgeId);
        }
        if (trim($topic) === '') {
            return MHUB_Text::t('⛔ No MQTT ID of the device entered — enter the "MQTT prefix" from the Shelly settings (by default the device ID). Until then this instance reads nothing.');
        }
        $bridge = MHUB_Text::t('#%d "%s"', $bridgeId, IPS_GetName($bridgeId));
        if (!function_exists('MHUBM_GetDevice')) {
            return MHUB_Text::t('⚠️ Bridge %s selected, but the bridge module is not loaded — reload the library in the module management.', $bridge);
        }
        $client = new MHUB_ShellyMqttClient($bridgeId, $topic, $channel);
        $dev = $client->getDevice();
        if ($dev === null) {
            return MHUB_Text::t('⚠️ Bridge %s: %s', $bridge, $client->getLastError());
        }
        $pick = MHUB_ShellyMqttDriver::pick($dev['components'], $channel);
        if ($pick === null) {
            return MHUB_Text::t('⚠️ Bridge %s receives the device (last message %d s ago), but its messages contain no energy meter for channel %d (em, em1, pm1 or switch).', $bridge, $dev['age'], $channel);
        }
        return MHUB_Text::t('✅ Bridge %s receives the device (last message %d s ago, component "%s").', $bridge, $dev['age'], $pick['kind'] . ':' . $channel);
    }

    /** Auswahl/Eingabe im offenen Formular geändert — die Zeile folgt der Eingabe, nicht dem Speicherstand. */
    public function OnChangeMqtt(int $bridgeId, string $topic, int $channel)
    {
        $this->UpdateFormField('MqttStatusLine', 'caption', $this->MqttStatusLine($bridgeId, $topic, $channel));
    }

    /** Wird beim Ändern der Brücken-Auswahl im offenen Formular aufgerufen — die Zeile folgt der Auswahl, nicht erst dem Speicherstand. */
    public function OnChangeBridge(int $bridgeId)
    {
        $this->UpdateFormField('BridgeStatusLine', 'caption', $this->BridgeStatusLine($bridgeId));
        $this->RefreshUnitIdAutoLine($bridgeId);
    }

    /**
     * Unit-ID im Gateway-Weg: kommt automatisch vom ModBus gateway hinter der Brücke und
     * ersetzt dort das Eingabefeld „Unit ID" (SUITE.md „Wert kommt automatisch: Eingabefeld
     * ersetzen", 21.09.2026): das Feld ist ausgeblendet, statt seiner steht diese
     * schreibgeschützte Zeile. Der Wert wird bewusst NICHT in die Property „UnitId"
     * geschrieben — er soll dem Gateway folgen, nicht als eigene Eingabe erstarren.
     * 🔗 automatisch übernommen, ℹ️ nichts verfügbar.
     */
    /** Grün (SUITE.md: 🔗 = automatisch übernommen, Label-Farbe 0x2E8B3D), sonst Standardfarbe (-1). */
    private static function AutoLineColor(string $caption): int
    {
        return str_starts_with($caption, '🔗') ? 0x2E8B3D : -1;
    }

    /** Text und Farbe der Zeile zusammen setzen — die Farbe folgt dem Zustand, nicht nur dem Öffnen des Formulars. */
    private function RefreshUnitIdAutoLine(int $bridgeId): void
    {
        $line = $this->UnitIdAutoLine($bridgeId);
        $this->UpdateFormField('UnitIdAutoLine', 'caption', $line);
        $this->UpdateFormField('UnitIdAutoLine', 'color', self::AutoLineColor($line));
    }

    private function UnitIdAutoLine(int $bridgeId): string
    {
        $unit = null;
        if ($bridgeId > 0 && IPS_InstanceExists($bridgeId) && function_exists('MHUBB_GetState')) {
            try {
                $st = json_decode((string)MHUBB_GetState($bridgeId), true);
            } catch (\Throwable $e) {
                $st = null;
            }
            if (is_array($st) && isset($st['unitId']) && $st['unitId'] !== null) {
                $unit = (int)$st['unitId'];
            }
        }
        if ($unit === null) {
            return MHUB_Text::t('ℹ️ Unit ID: not available yet — it comes automatically from the ModBus gateway as soon as a bridge connected to a gateway is selected.');
        }
        $gid = (int)(IPS_GetInstance($bridgeId)['ConnectionID'] ?? 0);
        if ($gid > 0 && IPS_InstanceExists($gid)) {
            return MHUB_Text::t('🔗 Unit ID: %s (automatically from ModBus gateway %s, property "DeviceID").', $unit, MHUB_Text::t('#%d "%s"', $gid, IPS_GetName($gid)));
        }
        return MHUB_Text::t('🔗 Unit ID: %s (automatically from the ModBus gateway, property "DeviceID").', $unit);
    }

    /** So lange darf Inexogy ablehnen, ohne dass eine Abfrage gelingt, bis MeterHub es meldet und sich neu anmeldet. */
    private const INEXOGY_REJECT_HOLD_SEC = 300;

    /**
     * Vom Inexogy-Treiber nach einer gelungenen (false) oder mit HTTP 401
     * abgelehnten Abfrage (true) aufgerufen. Ein einzelnes 401 heißt nicht,
     * dass der Zugriffsschlüssel ungültig ist: am 23.12.2026 nahm Inexogy
     * denselben Schlüssel sechs Sekunden später wieder an. Gemeldet wird
     * deshalb erst, wenn seit der ersten Ablehnung INEXOGY_REJECT_HOLD_SEC
     * lang keine Abfrage gelungen ist. Schreibt das Attribut nur bei einem
     * Wechsel (kein Attribut-Schreiben je Abfragetakt) und protokolliert den
     * Wechsel auf „abgelehnt" einmal im Systemprotokoll.
     */
    public function NoteInexogyAuth(bool $rejected)
    {
        $flagged = $this->ReadAttributeBoolean('InexogyAuthRejected');
        if (!$rejected) {
            if ($this->GetBuffer('InexogyRejectedSince') !== '') {
                $this->SetBuffer('InexogyRejectedSince', '');
            }
        } elseif (!$flagged) {
            $since = (int)$this->GetBuffer('InexogyRejectedSince');
            if ($since <= 0) {
                $since = time();
                $this->SetBuffer('InexogyRejectedSince', (string)$since);
            }
            if (time() - $since < self::INEXOGY_REJECT_HOLD_SEC) {
                return;
            }
        }
        if ($flagged !== $rejected) {
            $this->WriteAttributeBoolean('InexogyAuthRejected', $rejected);
            if ($rejected) {
                $this->LogMessage($this->SecretsConfigured()
                    ? MHUB_Text::t('Inexogy rejects the stored access token (HTTP 401) — automatic re-login from the vault will be attempted.')
                    : MHUB_Text::t('Inexogy rejects the stored access token (HTTP 401) — log in again in the instance form under "Cloud access".') . $this->SecretsTip(), KL_WARNING);
            }
            $this->UpdateFormField('InexogyStatusLine', 'caption', $this->InexogyStatusLine());
        }
        // Bei jeder weiter abgelehnten Abfrage erneut prüfen — MaybeAutoRelogin()
        // hält selbst den Abstand zwischen zwei Versuchen ein.
        if ($rejected) {
            $this->MaybeAutoRelogin();
        }
    }

    /** Wird beim Ändern der Tresor-Felder im offenen Formular aufgerufen — die Zeile folgt der Eingabe, nicht dem Speicherstand. */
    public function OnChangeSecrets(bool $enabled, int $instanceId, string $record, string $passField)
    {
        $this->UpdateFormField('SecretsStatusLine', 'caption', $this->SecretsStatusLine($enabled, $instanceId, $record, $passField));
    }

    /** Factory für den Inexogy-Client des Handshakes (in Prüfständen ersetzbar, damit kein Netzzugriff nötig ist). */
    protected function NewInexogyClient()
    {
        return new MHUB_InexogyClient();
    }

    /** Archiv (Archive Control): findet MeterHub eines, und was gilt sonst? */
    /** Formularzeile, solange das Gerät unter der eingestellten Adresse nicht antwortet; sonst unsichtbar. */
    private function UnreachableLine(): array
    {
        $state = ($this->ReadPropertyBoolean('Active') && $this->UsesIpAddress()) ? $this->UnreachableState() : null;
        return ['type' => 'Label', 'name' => 'UnreachableLine', 'visible' => $state !== null,
            'caption' => $state !== null ? $this->UnreachableText($state['host'], $state['since'], $state['reason']) : ''];
    }

    private function ArchiveStatusLine(): string
    {
        $acs = IPS_GetInstanceListByModuleID('{43192F0B-135B-4CE7-A0A7-1475603F3060}');
        if (!$acs) {
            return MHUB_Text::t('ℹ️ No archive (Archive Control) found — the values of this instance are not recorded, the compaction below does not apply. Create an archive instance, then "Apply".');
        }
        $ac = (int)$acs[0];
        $more = count($acs) > 1 ? MHUB_Text::t(' (the first of %d archives is used)', count($acs)) : '';
        return ($more !== '' ? '⚠️' : '✅') . MHUB_Text::t(' Archive #%d "%s" found%s — power and energy values of this instance are recorded there and compacted according to the settings below.', $ac, IPS_GetName($ac), $more);
    }

    /** Grund des letzten Fehlschlags über die Brücke (no_bridge/not_connected/parent_inactive/no_response), für die Statustexte. */
    private ?string $lastBridgeError = null;

    /**
     * Schickt einen Request über die Brücke (MeterHubBridge) und liefert die
     * rohe Antwort — leer bei jedem Fehler, der Grund landet in $error.
     * Die Brücke antwortet immer als JSON mit base64-kodierten Daten: rohe
     * Registerbytes sind meist kein gültiges UTF-8 und sollen die
     * Instanzgrenze unbeschadet überstehen. Hinter function_exists(), damit
     * MeterHub ohne die Brücke unverändert läuft (Verbund-Grundregel).
     */
    private static function BridgeCall(int $bridgeId, string $json, ?string &$error): string
    {
        $error = null;
        if ($bridgeId <= 0 || !IPS_InstanceExists($bridgeId) || !function_exists('MHUBB_Forward')) {
            $error = 'no_bridge';
            return '';
        }
        $r = json_decode((string)MHUBB_Forward($bridgeId, $json), true);
        if (!is_array($r) || empty($r['ok'])) {
            $error = is_array($r) ? (string)($r['error'] ?? 'no_response') : 'no_response';
            return '';
        }
        $raw = base64_decode((string)($r['data'] ?? ''), true);
        if ($raw === false || $raw === '') {
            $error = 'no_response';
            return '';
        }
        return $raw;
    }

    /** Erklärender Text zum letzten Brücken-Fehlschlag. */
    private function BridgeErrorText(): string
    {
        switch ($this->lastBridgeError) {
            case 'no_bridge':
                return MHUB_Text::t('No bridge selected or the selected instance no longer exists — select the MeterHub bridge under "Connection".');
            case 'not_connected':
                return MHUB_Text::t('The selected bridge is not connected to any ModBus gateway — choose the matching gateway on the bridge via "Change gateway".');
            case 'parent_inactive':
                return MHUB_Text::t('The bridge\'s gateway is not active — check its connection to the device.');
            default:
                return MHUB_Text::t('The gateway does not answer — does the unit ID (property "DeviceID" at the gateway) match the device\'s address?');
        }
    }

    private function GetModbusClient(): MHUB_ModbusClientInterface
    {
        if ($this->ReadPropertyString('ConnectionMode') === 'gateway') {
            $bridgeId = $this->ReadPropertyInteger('BridgeInstanceID');
            $mb = new MHUB_ModbusGatewayClient(
                $this->ReadPropertyInteger('UnitId'),
                function (string $json) use ($bridgeId): string {
                    return self::BridgeCall($bridgeId, $json, $this->lastBridgeError);
                }
            );
        } else {
            $mb = new MHUB_ModbusTcpClient(
                $this->ReadPropertyString('Host'),
                $this->ReadPropertyInteger('Port'),
                $this->ReadPropertyInteger('UnitId')
            );
        }
        $mb->setWordSwap($this->ReadPropertyBoolean('WordSwap'));
        return $mb;
    }

    /**
     * Transport passend zum Zählertyp: für Cloud-Zähler der MHUB_InexogyClient (aus
     * den gespeicherten Tokens), sonst der Modbus-Client. Der Treiber bekommt
     * diesen als ersten Parameter und weiß, wie er ihn benutzt.
     */
    protected function GetTransport()
    {
        if ($this->IsCloudMeter()) {
            return new MHUB_InexogyClient(
                $this->ReadAttributeString('InexogyConsumerKey'),
                $this->ReadAttributeString('InexogyConsumerSecret'),
                $this->ReadAttributeString('InexogyToken'),
                $this->ReadAttributeString('InexogyTokenSecret')
            );
        }
        if ($this->IsSpeedwireMeter()) {
            return new MHUB_SmaSpeedwireClient($this->SpeedwireBridgeID($this->ReadPropertyInteger('SmaBridgeID')), $this->ReadPropertyString('SmaSerial'));
        }
        if ($this->IsMqttMeter()) {
            return new MHUB_ShellyMqttClient($this->ReadPropertyInteger('MqttBridgeID'), $this->ReadPropertyString('MqttTopic'), $this->ReadPropertyInteger('MqttChannel'));
        }
        if ($this->IsHttpMeter()) {
            return new MHUB_TasmotaClient($this->ReadPropertyString('Host'), $this->ReadPropertyInteger('HttpPort'), 4.0, $this->ReadAttributeString('TasmotaWebPassword'));
        }
        return $this->GetModbusClient();
    }

    /** Statuszeile zum Tasmota-Web-Passwort; nennt nur die Länge, nie den Inhalt. */
    private function TasmotaPasswordStatusLine(): string
    {
        $n = strlen($this->ReadAttributeString('TasmotaWebPassword'));
        return $n > 0
            ? MHUB_Text::t('🔒 A web password is stored (%d characters) and sent with every request. It is not shown again.', $n)
            : MHUB_Text::t('ℹ️ No web password stored — fine for devices without one.');
    }

    /**
     * Speichert das Web-Passwort des Tasmota-Geräts als Attribut (nicht im Formular sichtbar, nicht in einer Einstellung,
     * nicht im Protokoll) und leert das Eingabefeld. Ein leeres Feld ändert nichts.
     */
    public function SetTasmotaPassword(string $password): string
    {
        if ($password === '') {
            return MHUB_Text::t('ℹ️ Nothing entered — the stored password stays as it is. To remove it, use "Delete stored password".');
        }
        $this->WriteAttributeString('TasmotaWebPassword', $password);
        $this->UpdateFormField('TasmotaPasswordInput', 'value', '');
        $this->UpdateFormField('TasmotaPasswordStatus', 'caption', $this->TasmotaPasswordStatusLine());
        return MHUB_Text::t('✅ Password saved. The next reading uses it.');
    }

    public function ClearTasmotaPassword(): string
    {
        $this->WriteAttributeString('TasmotaWebPassword', '');
        $this->UpdateFormField('TasmotaPasswordInput', 'value', '');
        $this->UpdateFormField('TasmotaPasswordStatus', 'caption', $this->TasmotaPasswordStatusLine());
        return MHUB_Text::t('✅ Stored password deleted.');
    }

    /**
     * Für den Tasmota-Treiber: Einstellungen der Sensorzuordnung (Treiberklassen erreichen nur öffentliche Methoden).
     * Nur diese Schlüssel; alles andere liefert einen leeren Text.
     */
    public function HttpSetting(string $key): string
    {
        return in_array($key, ['TasmotaSensor', 'TasmotaFieldPower', 'TasmotaFieldImport', 'TasmotaFieldExport', 'TasmotaEnergyUnit'], true)
            ? $this->ReadPropertyString($key)
            : '';
    }

    /** Für den Inexogy-Treiber: die konfigurierte Zähler-UID. */
    public function InexogyMeterId(): string
    {
        return $this->ReadPropertyString('InexogyMeterID');
    }

    // Für die schreibenden blue'Log-Treiber (MHUB_WritableMeterDriverInterface)
    // — öffentliche Wrapper nach demselben Muster wie InexogyMeterId() oben,
    // da Treiberklassen nur auf PUBLIC Methoden von $hub zugreifen können.
    /**
     * Schreibt diese Instanz Sollwerte (0.42.5)? 'on' ja, 'off' nein; 'auto': Bestandsinstanzen (beim ersten Übernehmen nach dem Update schon
     * mit Variablen und schreibendem Zählertyp) schreiben wie bisher, alle anderen lesen nur. Unentschieden ('') gilt wie Bestand, damit ein
     * Lesezyklus vor dem ersten Übernehmen nie eine laufende Regelung unterbricht.
     */
    public function SetpointWritingEnabled(): bool
    {
        $mode = $this->ReadPropertyString('SetpointWrite');
        if ($mode === 'on') {
            return true;
        }
        if ($mode === 'off') {
            return false;
        }
        return $this->ReadAttributeString('WriteLegacy') !== '0';
    }

    /** Einmalig je Instanz: Bestand mit schreibendem Zählertyp und schon vorhandenen Variablen bleibt bei 'auto' schreibend. */
    private function DecideWriteLegacy(): void
    {
        if ($this->ReadAttributeString('WriteLegacy') !== '') {
            return;
        }
        $legacy = false;
        if ($this->IsWritableMeter()) {
            foreach (IPS_GetChildrenIDs($this->InstanceID) as $cid) {
                $o = IPS_GetObject($cid);
                if (is_array($o) && ($o['ObjectType'] ?? 0) === 2) {
                    $legacy = true;
                    break;
                }
            }
        }
        $this->WriteAttributeString('WriteLegacy', $legacy ? '1' : '0');
    }

    /** Statuszeile zum Schreib-Schalter: sagt, ob diese Instanz gerade Sollwerte schreibt und warum. */
    private function SetpointWriteStatusLine(?string $mode = null): string
    {
        $mode = $mode ?? $this->ReadPropertyString('SetpointWrite');
        if ($mode === 'on') {
            return MHUB_Text::t('⚠️ This instance WRITES setpoints (as soon as "Communication active" is on).');
        }
        if ($mode === 'off') {
            return MHUB_Text::t('✅ Read only: nothing is written to the blue\'Log, only measured values are read.');
        }
        return $this->ReadAttributeString('WriteLegacy') === '0'
            ? MHUB_Text::t('✅ Automatic: this is a new instance, so it reads only and writes nothing. Choose "Write" to enable setpoint writing.')
            : MHUB_Text::t('⚠️ Automatic: this instance existed before the switch and keeps WRITING setpoints, as before. Choose "Read only" to stop writing.');
    }

    /** Live-Anzeige beim Umschalten des Schreib-Schalters. */
    public function OnChangeSetpointWrite(string $mode)
    {
        $this->UpdateFormField('SetpointWriteStatus', 'caption', $this->SetpointWriteStatusLine($mode));
    }

    public function SetpointMode(): string        { return $this->ReadPropertyString('SetpointMode'); }
    public function TargetSetpoint(): float       { return $this->TargetOverride() ?? $this->ReadPropertyFloat('TargetSetpoint'); }
    public function FailsafeMode(): string         { return $this->ReadPropertyString('FailsafeMode'); }
    public function FailsafeDefaultPercent(): float{ return $this->ReadPropertyFloat('FailsafeDefaultPercent'); }
    public function RpcValidTimeMin(): int         { return $this->ReadPropertyInteger('RpcValidTimeMin'); }

    /** Der per Skript oder Knopf gesetzte Zielwert, solange Formularfeld und Sollwert-Modus seither unverändert sind. */
    private function TargetOverride(): ?float
    {
        $o = json_decode((string)$this->ReadAttributeString('BlueLogTarget'), true);
        if (!is_array($o) || !isset($o['value'], $o['field'], $o['mode'])) {
            return null;
        }
        if ((float)$o['field'] !== $this->ReadPropertyFloat('TargetSetpoint') || (string)$o['mode'] !== $this->ReadPropertyString('SetpointMode')) {
            return null;
        }
        return (float)$o['value'];
    }

    private function ForgetStaleTarget(): void
    {
        if ($this->ReadAttributeString('BlueLogTarget') !== '' && $this->TargetOverride() === null) {
            $this->WriteAttributeString('BlueLogTarget', '');
        }
    }

    private function StoreTargetSetpoint(float $value): void
    {
        $field = $this->ReadPropertyFloat('TargetSetpoint');
        $this->WriteAttributeString('BlueLogTarget', $value === $field ? '' : (string)json_encode([
            'value' => $value,
            'field' => $field,
            'mode'  => $this->ReadPropertyString('SetpointMode'),
        ]));
        $this->UpdateFormField('TargetActiveLine', 'caption', $this->TargetActiveLine());
        $this->UpdateFormField('TargetActiveLine', 'visible', $this->TargetOverride() !== null);
    }

    /** Hinweiszeile unter dem Zielwert-Feld, wenn gerade ein anderer Wert ans Gerät geht als dort steht. */
    private function TargetActiveLine(): string
    {
        $o = $this->TargetOverride();
        if ($o === null) {
            return '';
        }
        return MHUB_Text::t('ℹ️ %s (%s) is being written — set by a script or the button. The field above applies again once you change it and apply.', $o, $this->SetpointMode() === 'abs' ? 'W' : '%');
    }

    /**
     * Anmeldung ohne Parameter (Skripte, Altbestand): Passwort aus dem Tresor oder aus der früher gespeicherten
     * Eigenschaft „InexogyPassword“. Das Formular nutzt InexogyLoginWithPassword().
     */
    public function InexogyLogin()
    {
        $this->RunInexogyLogin('', '');
    }

    /** Anmeldung aus dem Anmeldefenster: das Passwort kommt als Parameter und wird nirgends gespeichert. */
    public function InexogyLoginWithPassword(string $Email, string $Password)
    {
        $this->RunInexogyLogin($Email, $Password);
    }

    /**
     * Führt den OAuth-Handshake mit E-Mail+Passwort aus und speichert danach NUR die Tokens (Attribute). Anschließend
     * wird die Zählerliste des Kontos geholt und als Auswahl angeboten. Rückgabetexte gehen nur ins Formular —
     * Passwort/Token nie in Log/Anzeige. Schreibt keine Eigenschaft und ruft kein IPS_ApplyChanges() auf (SUITE.md 9l,
     * 26.12.2026); die Zählerliste liegt zusätzlich im Attribut `InexogyMeterOptions`, damit sie ein späteres Neuöffnen
     * des Formulars übersteht.
     */
    private function RunInexogyLogin(string $email, string $pass)
    {
        // Zusätzlich ins Systemprotokoll: die Meldung im Formular verschwindet
        // mit dem Schließen der Maske, ist also für eine spätere Fehlersuche
        // (Fernwartung, andere Sitzung) nicht mehr auffindbar.
        $say = function (string $m) {
            // Zweimal: im Anmeldefenster und darunter im Formular (bleibt nach dem Schließen sichtbar).
            foreach (['InexogyResult', 'InexogyLoginResult'] as $field) {
                $this->UpdateFormField($field, 'caption', $m);
                $this->UpdateFormField($field, 'visible', true);
            }
            trigger_error('InexogyLogin #' . $this->InstanceID . ': ' . $m, E_USER_NOTICE);
        };
        $email = trim($email) !== '' ? trim($email) : trim($this->ReadPropertyString('InexogyEmail'));
        if ($pass === '') {
            $pass = (string)$this->ReadPropertyString('InexogyPassword');
        }
        // Ist ein Tresor gewählt, genügt dort das Passwort — Feld im Anmeldefenster leer lassen.
        $fromVault = false;
        if ($pass === '' && $this->SecretsConfigured()) {
            [$vp, ] = $this->ReadSecretField(trim($this->ReadPropertyString('SecretsPassField')));
            if ($vp !== null) {
                $pass = $vp;
                $fromVault = true;
            }
        }
        if ($email === '' && $fromVault) {
            [$vm, ] = $this->ReadSecretField(trim($this->ReadPropertyString('SecretsUserField')));
            $email = (string)$vm;
        }
        if ($email === '' || $pass === '') {
            $say(MHUB_Text::t('❌ Please enter e-mail and password in the window "Log in and fetch meters" — or store a password in the vault and select the vault below.'));
            return;
        }

        $c = $this->InexogyHandshake($email, $pass, $why);
        $pass = '';
        if ($c === null) {
            $say('❌ ' . $why);
            return;
        }

        // Erfolg: Tokens sichern (Attribute, unproblematisch — kein ApplyChanges nötig).
        $this->StoreInexogyTokens($c);
        // Eine von Hand geglückte Anmeldung beendet auch die Wartezeit der automatischen Versuche.
        $this->WriteAttributeInteger('InexogyAutoReloginFails', 0);

        $meters = $c->getMeters();
        $opts = [];
        if (!$meters) {
            $say(MHUB_Text::t('✅ Logged in, tokens stored, password discarded. However, no meters were found.'));
        } else {
            $lines = [MHUB_Text::t('✅ Logged in, tokens stored, password discarded. Meters found:')];
            foreach ($meters as $m) {
                $uid  = (string)($m['meterId'] ?? '');
                $sn   = (string)($m['serialNumber'] ?? ($m['fullSerialNumber'] ?? ''));
                $type = (string)($m['type'] ?? ($m['measurementType'] ?? ''));
                if ($uid === '') { continue; }
                $lines[] = '   • ' . ($sn !== '' ? $sn : $uid) . ($type !== '' ? " ($type)" : '');
                $opts[]  = ['caption' => ($sn !== '' ? $sn : $uid) . ($type !== '' ? " — $type" : ''), 'value' => $uid];
            }
            $lines[] = MHUB_Text::t('Close this window, then select the meter UID and apply.');
            $this->WriteAttributeString('InexogyMeterOptions', (string)json_encode($opts));
            $this->UpdateFormField('InexogyMeterID', 'options', json_encode($opts));
            $say(implode("\n", $lines));
        }

        $this->UpdateFormField('InexogyLoginPassword', 'value', '');
        // Die E-Mail aus dem Anmeldefenster als Vorschlag ins Formular — gespeichert wird sie erst mit „Übernehmen“.
        if ($email !== trim($this->ReadPropertyString('InexogyEmail'))) {
            $this->UpdateFormField('InexogyEmail', 'value', $email);
        }
        $this->UpdateFormField('InexogyStatusLine', 'caption', $this->InexogyStatusLine());
        // War die Instanz nur wegen des fehlenden Schlüssels inaktiv, läuft sie jetzt sofort an.
        $this->SetBuffer('InexogyRejectedSince', '');
        if ($this->ReadPropertyBoolean('Active') && $this->ConnectionConfigured()) {
            $this->StartPolling();
        }
    }

    /**
     * Einmalige Diagnose (29.07.2026): prüft live, ob /readings kumulative
     * Zählerstände liefert (wie /last_reading) oder Intervalldeltas —
     * entscheidet, wie ein künftiger Lastgang-Archiv-Nachtrag rechnen
     * muss. Nur für Inexogy-Instanzen mit vorhandenem Token. Meldet über
     * trigger_error, keine Änderung an Formular/Konfiguration.
     */
    public function DiagnoseInexogyReadings()
    {
        if (!$this->IsCloudMeter()) {
            trigger_error(MHUB_Text::t('DiagnoseInexogyReadings: no Inexogy instance.'), E_USER_WARNING);
            return;
        }
        $c = $this->GetTransport();
        $to = time() * 1000;
        // Bewusst weiter als "letzte paar Stunden" gefasst — falls die
        // API erst mit Verzögerung berichtet oder ein schmales Fenster
        // selbst schon leer/fehlerhaft beantwortet wird.
        $from = $to - 48 * 3600 * 1000;
        $readings = $c->getReadings($this->ReadPropertyString('InexogyMeterID'), $from, $to, 'fifteen_minutes');
        $out = ['count=' . count($readings) . ' letzterFehler=' . $c->getLastError()];
        foreach (array_slice($readings, 0, 4) as $r) {
            $t = date('H:i', (int)(($r['time'] ?? 0) / 1000));
            $e = $r['values']['energy'] ?? null;
            $eo = $r['values']['energyOut'] ?? null;
            $p = $r['values']['power'] ?? null;
            $out[] = "$t energy=" . var_export($e, true) . " energyOut=" . var_export($eo, true) . " power=" . var_export($p, true);
        }
        trigger_error("DIAGNOSE-INEXOGY-READINGS\n" . implode("\n", $out), E_USER_WARNING);
    }

    // Bewusst in Blöcken statt einem einzigen Abruf über den ganzen
    // Zeitraum: hält jede /readings-Anfrage handhabbar UND bleibt sicher
    // unter dem dokumentierten 10.000er-Limit von AC_GetLoggedValues()
    // je Aufruf, das sonst bei mehrmonatigen Rückständen (Dietmars
    // Anwendungsfall "seit Jahresanfang") den Dopplungsschutz unbemerkt
    // hätte lückenhaft werden lassen können.
    private const INEXOGY_BACKFILL_CHUNK_DAYS = 30;

    /**
     * Trägt den Inexogy-Lastgang rückwirkend ins Symcon-Archiv der
     * vorhandenen energy_import/energy_export/power_total-Variablen
     * nach — Dietmars Anlass: Inexogy ist sein Abrechnungszähler,
     * der laufende Abfragetakt reicht nicht für eine Rechnungskontrolle.
     * Werte sind live gegengeprüft kumulativ (wie /last_reading; die
     * Differenz zweier Nachbarwerte reproduziert exakt das separat
     * gemeldete power-Feld, siehe MHUB_DiagnoseInexogyReadings()) —
     * werden also als normale archivierte Zählerstände eingetragen,
     * kein Delta-Rechnen nötig.
     */
    public function BackfillInexogyArchive()
    {
        $days = max(1, $this->ReadPropertyInteger('InexogyBackfillDays'));
        $m    = $this->DoBackfillInexogyArchive(time() - $days * 86400, time());
        $this->UpdateFormField('InexogyBackfillResult', 'caption', $m);
        $this->UpdateFormField('InexogyBackfillResult', 'visible', true);
        $this->UpdateInexogyArchiveStatusField();
        trigger_error('BackfillInexogyArchive #' . $this->InstanceID . ': ' . $m, E_USER_NOTICE);
    }

    // Öffentlicher Wrapper, damit Treiber prüfen können, ob eine optionale
    // Gruppe aktiv ist (ReadPropertyBoolean ist protected).
    public function GroupActive(string $propName): bool
    {
        if ($this->ShellySinglePhase() && in_array($propName, self::SHELLY_PHASE_GROUPS, true)) {
            return false;
        }
        return $this->ReadPropertyBoolean($propName);
    }

    // -----------------------------------------------------------------------
    // Funktionszuordnung
    // -----------------------------------------------------------------------

    /** Phasen-Gruppen, die nur ein dreiphasiger Shelly (em) füllt. */
    private const SHELLY_PHASE_GROUPS = ['GroupPowerPhase', 'GroupVoltagePhase', 'GroupCurrentPhase'];

    /**
     * Der Treiber meldet je Lesezyklus, welche Komponente der Shelly sendet (0.38.1). Nur beim Wechsel schreiben.
     * Öffentlich, weil der Treiber den Hub direkt aufruft (wie SetVarFloat()).
     */
    public function NoteShellyKind(string $kind): void
    {
        if ($this->ReadAttributeString('ShellyKind') !== $kind) {
            $this->WriteAttributeString('ShellyKind', $kind);
        }
    }

    /**
     * Beim Übernehmen die Art aus der Brücke auffrischen: so greift die Einphasen-Einstellung auch, wenn seit dem
     * letzten Lesezyklus nichts Neues kam. Ein anderer Zählertyp löscht die Art. Kennt die Brücke das Gerät noch
     * nicht, bleibt der letzte bekannte Wert stehen.
     */
    private function RefreshShellyKind(): void
    {
        if ($this->ReadPropertyString('Meter') !== 'shelly_mqtt') {
            $this->NoteShellyKind('');
            return;
        }
        try {
            $channel = $this->ReadPropertyInteger('MqttChannel');
            $client  = new MHUB_ShellyMqttClient($this->ReadPropertyInteger('MqttBridgeID'), $this->ReadPropertyString('MqttTopic'), $channel);
            $d = $client->getDevice();
            $p = $d === null ? null : MHUB_ShellyMqttDriver::pick($d['components'], $channel);
            if ($p !== null) {
                $this->NoteShellyKind((string)$p['kind']);
            }
        } catch (\Throwable $e) {
            // Brücke gerade nicht erreichbar: letzte bekannte Art behalten
        }
    }

    /** Ein Shelly (MQTT) mit nur einem Kanal und einer Phase (Steckdose, 1PM, EM50): keine Phasen-Optionen. */
    private function ShellySinglePhase(): bool
    {
        return $this->ReadPropertyString('Meter') === 'shelly_mqtt'
            && in_array($this->ReadAttributeString('ShellyKind'), ['switch', 'pm1', 'em1'], true);
    }

    private function IsSinglePhaseMeter(): bool
    {
        return $this->IsSinglePhaseType() || $this->ShellySinglePhase();
    }

    // Einphasige Zähler kennen nur „ganzes Gerät" — ein früher gespeicherter „perphase" zählt dort nicht.
    private function IsPerPhaseMode(): bool
    {
        return !$this->IsSinglePhaseMeter() && $this->ReadPropertyString('MeasureMode') === 'perphase';
    }

    /**
     * Aktive Zuordnungen als Liste.
     * [ ['slot'=>'total|L1|L2|L3', 'key'=>'heatpump', 'label'=>'Wärmepumpe',
     *    'icon'=>'Temperature', 'power'=>ident, 'import'=>ident, 'export'=>ident] ]
     */
    private function FunctionAssignments(): array
    {
        $out = [];
        $mk = function (string $slot, string $key, string $custom, string $p, string $i, string $e) use (&$out) {
            if ($key === '' || $key === 'none' || !isset(self::FUNCTIONS[$key])) {
                return;
            }
            [$name, $icon] = self::FUNCTIONS[$key];
            $name = MHUB_Text::t($name);   // Funktionsname aus der Konstante, übersetzt an der Verwendung
            $custom = trim($custom);
            if ($custom !== '') {
                $label = $custom;
            } else {
                // Ohne eigenes Label greift der Instanzname, wenn der Nutzer ihn
                // gesetzt hat — sonst bleiben mehrere gleichfunktionale Zähler (z. B.
                // 24 einzelne WR mit Funktion 'pv') alle gleich „PV-Erzeugung“
                // beschriftet und sind auf einer Kachel nicht zu unterscheiden
                // (Dashboard-Fund am Solarpark, 14.09.2026). Rückfall auf den
                // pauschalen Funktionsnamen bleibt, solange die Instanz ihren
                // Symcon-Standardnamen trägt — der ist kein aussagekräftiger Name.
                $instName = trim(IPS_GetName($this->InstanceID));
                $label = ($instName !== '' && $instName !== self::DEFAULT_INSTANCE_NAME) ? $instName : $name;
            }
            $out[] = [
                'slot'   => $slot,
                'key'    => $key,
                'label'  => $label,
                'icon'   => $icon,
                'power'  => $p,
                'import' => $i,
                'export' => $e,
            ];
        };

        if ($this->IsPerPhaseMode()) {
            $n = 1;
            foreach (['L1', 'L2', 'L3'] as $ph) {
                $mk($ph,
                    $this->ReadPropertyString('Func' . $ph),
                    $this->ReadPropertyString('FuncLabel' . $ph),
                    'p_l' . $n, 'energy_import_l' . $n, 'energy_export_l' . $n);
                $n++;
            }
        } else {
            // blue'Log RPC: „power_total“ ist der Netzübergabepunkt, die Erzeugung steht in „power_inverters“. Eine Zuordnung „PV-Erzeugung“
            // bekommt deshalb die Wechselrichter-Summe (0.42.6; vorher bekam sie den Netzübergabepunkt, also etwa 0 statt der PV-Leistung).
            $totalPower = ($this->ReadPropertyString('FuncTotal') === 'pv' && $this->ReadPropertyString('Meter') === 'bluelog_rpc' && $this->FindVarByIdent('power_inverters'))
                ? 'power_inverters' : 'power_total';
            $mk('total',
                $this->ReadPropertyString('FuncTotal'),
                $this->ReadPropertyString('FuncTotalLabel'),
                $totalPower, 'energy_import', 'energy_export');
        }
        return $out;
    }

    // Ident -> Zuordnung, für Benennung/Icon der Quellvariablen.
    private function FunctionByIdent(): array
    {
        $map = [];
        foreach ($this->FunctionAssignments() as $a) {
            foreach (['power', 'import', 'export'] as $role) {
                if ($a[$role] !== '') {
                    $map[$a[$role]] = $a;
                }
            }
        }
        return $map;
    }

    // Idents der optionalen Sammel-Variablen (nur wenn aktiviert).
    private function MirrorDefs(): array
    {
        if (!$this->ReadPropertyBoolean('FuncMirrors')) {
            return [];
        }
        $defs = [];
        foreach ($this->FunctionAssignments() as $a) {
            $slug = preg_replace('/[^a-z0-9]+/', '_', strtolower($a['key']));
            $defs[] = ['fn_' . $slug . '_power',  MHUB_Text::t('%s — Power', $a['label']),       'F', 'NRG.Watt',   true, 'function', $a['icon'], $a['power']];
            $defs[] = ['fn_' . $slug . '_import', MHUB_Text::t('%s — Import', $a['label']),          'F', 'NRG.kWh', true, 'function', $a['icon'], $a['import']];
            $defs[] = ['fn_' . $slug . '_export', MHUB_Text::t('%s — Feed-in', $a['label']),    'F', 'NRG.kWh', true, 'function', $a['icon'], $a['export']];
        }
        return $defs;
    }

    // Spiegelt die zugeordneten Kanäle in die Sammel-Variablen.
    private function UpdateMirrors()
    {
        foreach ($this->MirrorDefs() as $d) {
            $src = $this->FindVarByIdent($d[7]);
            $dst = $this->FindVarByIdent($d[0]);
            if ($src && $dst) {
                SetValueFloat($dst, (float)GetValue($src));
            }
        }
    }

    // Zähler, deren Werte NICHT lokal-echtzeitnah, sondern über eine Cloud-API
    // mit Sekunden-Latenz kommen. Bestimmt das Vertragsfeld `latency` und den
    // Transport (MHUB_InexogyClient statt MHUB_ModbusTcpClient). Modbus-Zähler sind alle
    // 'realtime'.
    private const CLOUD_METERS = ['inexogy'];
    // Lokale HTTP-Geräte (Tasmota): Host + HTTP-Port statt Modbus-Port/Unit-ID, immer „direkt“ (kein Symbox-Gateway)
    private const HTTP_METERS = ['tasmota'];
    // Zähler, die ihre Daten per MQTT senden: nicht abgefragt, sondern über MeterHubMqttBridge mitgehört.
    private const MQTT_METERS = ['shelly_mqtt'];
    private const MQTT_BRIDGE_GUID = '{EF16A82F-4B66-4722-91C7-CB9518E2F807}';
    // Zähler, die von selbst per Multicast senden (SMA Speedwire): über MeterHubSpeedwireBridge empfangen.
    private const SPEEDWIRE_METERS = ['sma_speedwire'];
    private const SPEEDWIRE_BRIDGE_GUID = '{1D59CF46-3386-4A9D-A707-19742E592081}';
    // Zählertypen mit Sollwert-Schreibzugriff (blue'Log RPC/Power Control) —
    // steuert Formular-Sichtbarkeit des Sollwert-Panels (GetConfigurationForm()/
    // OnChangeMeter()). Ob der TREIBER tatsächlich schreibt, prüft der Code
    // separat per `instanceof MHUB_WritableMeterDriverInterface` — diese Liste
    // ist nur für die UI-Sichtbarkeit vor dem ersten "Übernehmen" nötig.
    private const WRITABLE_METERS = ['bluelog_rpc', 'bluelog_powercontrol'];
    // Nur bei diesem einen Zählertyp existiert das Gültigkeitszeit-/Watchdog-
    // Register (5006/5008) laut Herstellerdoku — Power Control hat keins.
    private const RPC_VALID_TIME_METERS = ['bluelog_rpc'];

    // Weichen nach Zählerart (0.39.8): die EINE Stelle, an der entschieden wird, zu welcher Gruppe ein Zählertyp gehört. Ohne Angabe gilt
    // der eingestellte Zählertyp, mit Angabe der übergebene Schlüssel (z. B. der gerade im Formular gewählte). Neue Zählertypen werden
    // nur in der passenden Konstante oben eingetragen; die Aufrufer fragen ausschließlich diese Methoden.
    private function MeterTypeIn(array $group, ?string $meter): bool
    {
        return in_array($meter ?? $this->ReadPropertyString('Meter'), $group, true);
    }

    /** Cloud-Zähler (Zugangsdaten statt Host, Werte mit Latenz). */
    private function IsCloudMeter(?string $meter = null): bool
    {
        return $this->MeterTypeIn(self::CLOUD_METERS, $meter);
    }

    /** Lokales HTTP-Gerät (Host und HTTP-Port statt Modbus). */
    private function IsHttpMeter(?string $meter = null): bool
    {
        return $this->MeterTypeIn(self::HTTP_METERS, $meter);
    }

    /** Zähler, der seine Werte per MQTT sendet (über die MQTT-Brücke mitgehört). */
    private function IsMqttMeter(?string $meter = null): bool
    {
        return $this->MeterTypeIn(self::MQTT_METERS, $meter);
    }

    /** Zähler, der per SMA Speedwire sendet (über die Speedwire-Brücke empfangen). */
    private function IsSpeedwireMeter(?string $meter = null): bool
    {
        return $this->MeterTypeIn(self::SPEEDWIRE_METERS, $meter);
    }

    /** Zählertyp mit Sollwert-Schreibzugriff (blue'Log). */
    private function IsWritableMeter(?string $meter = null): bool
    {
        return $this->MeterTypeIn(self::WRITABLE_METERS, $meter);
    }

    /** Zählertyp mit Gültigkeitszeit-Register (nur blue'Log RPC). */
    private function HasRpcValidTime(?string $meter = null): bool
    {
        return $this->MeterTypeIn(self::RPC_VALID_TIME_METERS, $meter);
    }

    /** Einphasiger Zählertyp nach Typschlüssel allein (ohne die Shelly-Erkennung aus IsSinglePhaseMeter()). */
    private function IsSinglePhaseType(?string $meter = null): bool
    {
        return $this->MeterTypeIn(self::SINGLE_PHASE_METERS, $meter);
    }

    /**
     * Öffentliche Abfrage der Zuordnung für andere Module (EMS, Kacheln):
     * liefert JSON mit Modus und je Zuordnung Funktion, Bezeichnung und den
     * Variablen-IDs für Leistung, Bezug und Einspeisung.
     *
     * Vertragserweiterung (abgestimmt 22.07.2026): `latency` und `authority`
     * sind ZWEI orthogonale Achsen — „darf das EMS darauf regeln?" (realtime/
     * delayed) und „steht der Wert auf der Rechnung?" (billing/auxiliary). Ein
     * Konsument mit zwei grid-Zählern am selben Anschluss wählt damit den
     * richtigen für den richtigen Zweck. `energyKind` je Zuordnung trennt
     * kumulative Zählerstände (Differenzen bilden) von Periodenwerten
     * (summieren). Alle Felder additiv; alte Konsumenten ignorieren sie.
     */
    // -----------------------------------------------------------------------
    // Zählerschutz und Energie-Archiv prüfen/reparieren (0.26.6, Dietmars
    // Auftrag 12.09.2026). Anlass: Inexogy lieferte für 10.09. 22:45 bis
    // 11.09. 10:45 Zählerstand 0 (auch in Inexogys eigenem Portal/CSV), im
    // Archiv entstanden ±10 993 kWh je Viertelstunde und ±24 MW.
    // -----------------------------------------------------------------------

    /** So viele Rückschritte in Folge, dann gilt der niedrigere Stand als Zählertausch. */
    private const COUNTER_RESET_CONFIRM = 30;

    public function CheckEnergyArchive(int $ReferenceID, int $Days, bool $WithBackward): string
    {
        return $this->EnergyArchiveRepair($ReferenceID, $Days, false, $WithBackward);
    }

    public function RepairEnergyArchive(int $ReferenceID, int $Days, bool $WithBackward): string
    {
        return $this->EnergyArchiveRepair($ReferenceID, $Days, true, $WithBackward);
    }

    // -----------------------------------------------------------------------
    // Richtung (0.27.0, Dietmars Auftrag 12.09.2026). Anlass: An Dietmars
    // PAC2200 und an zwei Solarpark-Netzanschlüssen stand PowerInvert
    // zeitweise falsch. Seit 0.22.7 tauscht der Schalter die Energie-ZIELE —
    // jedes Umschalten ließ Bezug und Einspeisung aufeinander springen, die
    // gespeicherte Leistung behielt vor dem Umschalten ihr altes Vorzeichen.
    // Die Korrektur lief als Einzelskript; das muss jeder Nutzer ohne Hilfe
    // können:
    //   1. SyncInvertLayout(): beim Umschalten tauschen die Variablen ihre
    //      Idents — jede behält ihren Zähler und Verlauf, kein Sprung.
    //   2. DirectionArchive(): Altfälle im Archiv reparieren, Probelauf zuerst.
    //   3. GetDiagnostics(): stimmt die Richtung heute? Vergleich mit einer
    //      zweiten Quelle (Diagnose-Vertrag, Anzeige im Dashboard).
    // -----------------------------------------------------------------------

    /** Unter dieser Leistung (W) ist eine Richtung nicht sicher bestimmbar. */
    private const DIR_MIN_W = 100.0;
    /** Diagnose-Vertrag (1.1 = independent/referenceIDs, 1.2 = role_plausibility). Ein Zwischenspeicher mit anderer Version gilt als veraltet. */
    private const DIAG_CONTRACT = '1.2';
    /**
     * Rollen-Plausibilität (Dietmars Auftrag 14.09.2026): Anteil der Zeit mit
     * deutlich positiver/negativer Leistung, ab dem ein Unterzähler
     * (Rolle „Verbraucher"/„Erzeuger") auffällig bzw. kritisch wird — beide
     * Anteile müssen gleichzeitig erreicht sein, ein reiner Verbraucher/
     * Erzeuger darf durchaus die eine oder andere Richtung dominant zeigen.
     */
    private const ROLE_SHARE_AUFFAELLIG = 0.05;
    private const ROLE_SHARE_KRITISCH = 0.2;

    public function CheckDirectionArchive(int $Days): string
    {
        return $this->DirectionArchive($Days, false);
    }

    public function RepairDirectionArchive(int $Days): string
    {
        return $this->DirectionArchive($Days, true);
    }

    /**
     * Diagnose-Vertrag 1.0 (0.27.0, Anregung Dashboard 12.09.2026, Format wie
     * IHUBMON_GetDiagnostics): MeterHub bewertet, der Konsument zeigt nur an.
     * Je Netz-Zuordnung ein Eintrag `meter_direction` — läuft die Leistung
     * wie eine zweite Quelle? Vergleichsquellen der Reihe nach: andere
     * MeterHub-Netzzähler (gleichläufig), InverterHub-Netzmessung (dort
     * „+ = Einspeisung", also gegenläufig), hilfsweise die PV-Erzeugung
     * (Netzleistung muss fallen, wenn PV steigt — nur Hinweis). Ergebnis
     * 30 min zwischengespeichert; ein neuer Befund landet einmal im Log.
     * `correlation` ist immer NORMIERT: +1 = Richtung passt, −1 = verkehrt —
     * bei 'opposite' und 'pv' also die umgekehrte Rohkorrelation (Netz ↔ PV
     * roh −0,998 = correlation +0,998). Alle Schwellen gelten für diesen Wert.
     */
    public function GetDiagnostics(): array
    {
        if (!$this->InstanceReady()) {
            return ['contractVersion' => self::DIAG_CONTRACT, 'instanceID' => $this->InstanceID, 'ready' => false, 'entries' => []];
        }
        $cache = json_decode((string)$this->ReadAttributeString('DirectionDiag'), true);
        if (is_array($cache) && ($cache['contractVersion'] ?? '') === self::DIAG_CONTRACT && ($cache['checkedAt'] ?? 0) > time() - 1800) {
            return $cache;
        }
        $fresh = $this->ComputeDiagnostics();
        $old = [];
        foreach ((is_array($cache) ? ($cache['entries'] ?? []) : []) as $e) {
            $old[$e['slot'] ?? ''] = $e['level'] ?? null;
        }
        foreach ($fresh['entries'] as $e) {
            if (in_array($e['level'], ['auffaellig', 'kritisch'], true) && ($old[$e['slot']] ?? null) !== $e['level']) {
                $this->LogMessage($e['label'] . ' — ' . $e['reason'], KL_WARNING);
            }
        }
        $this->WriteAttributeString('DirectionDiag', (string)json_encode($fresh));
        return $fresh;
    }

    // -----------------------------------------------------------------------
    // Inexogy: nur offizielle Viertelstundenwerte im Zähler-Archiv (0.26.9,
    // Dietmars Auftrag 12.09.2026). Live- und Viertelstundenwerte lagen
    // gemischt im Archiv; der Live-Wert hinkt hinterher, trägt aber den
    // Ankunftszeitpunkt → hunderte kleine Rückschritte, die Symcons
    // Zähler-Verdichtung jeweils doppelt zählt.
    // -----------------------------------------------------------------------

    /** Neuester archivierter Stand eines Energiezählers in kWh (für Treiber), null = keiner. */
    public function LatestArchivedEnergyKWh(string $ident): ?float
    {
        $vid = $this->FindVarByIdent($this->EnergyIdentForInvert($ident));
        $acs = IPS_GetInstanceListByModuleID('{43192F0B-135B-4CE7-A0A7-1475603F3060}');
        if (!$vid || count($acs) === 0 || !AC_GetLoggingStatus($acs[0], $vid)) {
            return null;
        }
        $r = AC_GetLoggedValues($acs[0], $vid, 0, time(), 1);
        if (!$r) {
            return null;
        }
        $v = (float)$r[0]['Value'];
        return $this->ReadPropertyBoolean('EnergyUnitWh') ? $v / 1000.0 : $v;
    }

    public function CheckInexogyArchiveCleanup(int $Days): string
    {
        return $this->InexogyCleanup($Days, false);
    }

    public function CleanInexogyArchive(int $Days): string
    {
        return $this->InexogyCleanup($Days, true);
    }

    public function GetFunctions(): string
    {
        // Während des Neuladens: leer statt Warnungen (9c). 'ready' ist rein
        // additiv; Konsumenten behalten bei leerer Antwort ihren letzten Stand.
        if (!$this->InstanceReady()) {
            return (string)json_encode(['instanceID' => $this->InstanceID, 'ready' => false, 'assignments' => []]);
        }
        // Zähler-Eigenschaften einmal bestimmen — sie gelten für die ganze
        // Instanz (ein Zähler ist als Ganzes echtzeitnah/träge bzw. abrechnungs-
        // verbindlich, auch im Drei-Phasen-Modus mit drei Zuordnungen).
        $latency      = $this->IsCloudMeter() ? 'delayed' : 'realtime';
        $authority    = $this->ReadPropertyBoolean('BillingGrade') ? 'billing' : 'auxiliary';
        $pollInterval = $this->ReadPropertyInteger('IntervalFast');
        // Nur für 'delayed' (Cloud-)Zähler sinnvoll — ein lokaler Echtzeit-
        // Zähler archiviert praktisch verzögerungsfrei, dafür extra
        // Archiv-Abfragen zu verursachen brächte keinen Erkenntnisgewinn.
        // Dietmars Wunsch (27.08.2026): der Zeitstempel des letzten
        // vollständig archivierten Datensatzes soll auch Konsumenten wie
        // dem Dashboard zur Verfügung stehen (dessen Strompreis-Diagramm
        // auf denselben archivierten Energiezählern aufbaut und deshalb
        // genau diese Verzögerung erbt) — siehe InexogyArchiveWatermark().
        $archiveWatermarkTs = null;
        if ($latency === 'delayed') {
            [$wm, $wmErr] = $this->InexogyArchiveWatermark();
            $archiveWatermarkTs = ($wmErr === null && $wm > 0) ? $wm : null;
        }

        // Hochgerechnete statt gemessene Energie (MHUB_CalculatedEnergyDriver-
        // Interface, 0.26.4) — Vertrags-Regel „Genauigkeit braucht ein eigenes
        // Flag": ein Konsument soll erkennen können, dass der Zählerstand aus
        // der Leistung gerechnet ist, statt es aus dem Namen zu erraten.
        $driver = $this->GetDriver();
        $calcIdents = $driver instanceof MHUB_CalculatedEnergyDriverInterface ? array_keys($driver->calculatedEnergy()) : [];
        // 1.4: IDs der Energie-Variablen, deren Zählerstand hochgerechnet ist —
        // additiv auf Instanz-Ebene. Grund: MeterHubVirtual bildet Summen aus
        // fremden Variablen und muss erkennen können, ob ein Term hochgerechnet
        // ist (dessen energyMeasured). Die Zuordnungs-Liste reicht dafür nicht,
        // sie kennt nur Zähler MIT Funktion. Die Variable ist die, in die der
        // Setter tatsächlich schreibt (Invers-Umleitung eingerechnet).
        $calculatedEnergyIDs = [];
        foreach ($calcIdents as $ci) {
            $cv = $this->FindVarByIdent($this->EnergyIdentForInvert($ci));
            if ($cv) {
                $calculatedEnergyIDs[$cv] = $cv;
            }
        }
        $calculatedEnergyIDs = array_values($calculatedEnergyIDs);

        // 1.5: Phasenströme des Netzanschlusses für den Phasenwächter des EMS (SUITE.md „Vertragsfeld phaseCurrentIDs“).
        $phaseCurrentIDs = $this->PhaseCurrentIDs();

        $list = [];
        foreach ($this->FunctionAssignments() as $a) {
            $list[] = [
                'contractType'    => 'meter',   // 1.6: Selbstbeschreibung (SUITE.md „Fremdanbindung“)
                'slot'            => $a['slot'],
                'function'        => $a['key'],
                'label'           => $a['label'],
                'powerID'         => $this->FindVarByIdent($a['power']),
                'energyImportID'  => $this->FindVarByIdent($a['import']),
                'energyExportID'  => $this->FindVarByIdent($a['export']),
                // Kumulative Zählerstände — auch der hochgerechnete ist einer.
                'energyKind'      => 'counter',
                // 1.3: false = Zählerstand aus der Leistung hochgerechnet
                // (Gerät liefert keinen), true = vom Gerät gemessen.
                'energyMeasured'  => !in_array($a['import'], $calcIdents, true) && !in_array($a['export'], $calcIdents, true),
                // Zähler-Eigenschaften in JEDE Zuordnung gespiegelt (identisch
                // zur Instanz-Ebene). So kann ein Konsument, der über
                // assignments[] iteriert und nach function filtert, authority/
                // latency direkt an der Zuordnung lesen, ohne zum Instanz-Objekt
                // zurückzugreifen. Beide Orte stammen aus derselben Property —
                // sie können nicht auseinanderlaufen.
                'latency'         => $latency,
                'authority'       => $authority,
                'pollInterval'    => $pollInterval,
                'archiveWatermarkTs' => $archiveWatermarkTs,
            ] + ($a['key'] === 'grid' && $a['slot'] === 'total' && $phaseCurrentIDs !== null ? ['phaseCurrentIDs' => $phaseCurrentIDs] : []);
        }
        return json_encode([
            // Vertragsversion (Verbund-Konvention): 1.0 = Ur-Vertrag,
            // 1.1 = latency/authority/pollInterval/energyKind-Erweiterung,
            // 1.2 = archiveWatermarkTs (Zeitstempel des letzten vollständig
            // archivierten Datensatzes, nur bei latency='delayed' gesetzt,
            // sonst null). Additiv; Major nur bei Bruch, volle Kompatibilität
            // innerhalb derselben Major. Fehlt das Feld, ist konservativ die
            // jeweils niedrigere Version anzunehmen.
            // 1.3 = energyMeasured je Zuordnung (0.26.4, hochgerechnete
            // Energie beim blue'Log-Datenlogger). Fehlt es, gilt true.
            // 1.4 = calculatedEnergyIDs auf Instanz-Ebene (21.09.2026): die
            // Variablen-IDs mit hochgerechnetem Zählerstand, auch ohne Funktion.
            // 1.5 = phaseCurrentIDs je Zuordnung (0.39.0, 18.11.2026): [L1, L2, L3] der echt gemessenen Phasenströme in A,
            // nur an der Netzanschluss-Zuordnung im kombinierten Modus; fehlt, wenn der Zähler keine Phasenströme liefert.
            // 1.6 = contractType 'meter' auf Instanz-Ebene und je Zuordnung (0.42.0, 20.11.2026, SUITE.md „Fremdanbindung“): Selbstbeschreibung,
            // damit Konsumenten den Vertrag auch ohne bekannte Modul-GUID erkennen. NICHT zu verwechseln mit dem Feld `meter`
            // (Zählerart/Treiber, z. B. 'siemens_pac2200'): das ist kein Vertragstyp.
            'contractVersion' => '1.6',
            'contractType' => 'meter',
            'instanceID'  => $this->InstanceID,
            'meter'       => $this->ReadPropertyString('Meter'),
            'measureMode' => $this->IsPerPhaseMode() ? 'perphase' : 'combined',
            'latency'     => $latency,
            'authority'   => $authority,
            'pollInterval'=> $pollInterval,
            'archiveWatermarkTs' => $archiveWatermarkTs,
            'calculatedEnergyIDs' => $calculatedEnergyIDs,
            'assignments' => $list,
        ]);
    }

    /**
     * Variablen-IDs der drei Phasenströme [L1, L2, L3] (Float, A) dieses Zählers — oder null, wenn es sie nicht gibt.
     * Gemessene Werte des Zählers (Treiber lesen sie aus eigenen Registern, bei jedem schnellen Lesezyklus), nie aus
     * Leistung durch Spannung geschätzt. Voraussetzung: die Gruppe „Strom je Phase“ ist aktiv und alle drei Variablen
     * existieren. Ein nicht verfügbarer Strom wird seit 0.38.7 nicht mehr als 0 A geschrieben (SetVarFloat), die Variable
     * wird dann alt und der Konsument kann das an der Aktualisierungszeit erkennen.
     */
    private function PhaseCurrentIDs(): ?array
    {
        if ($this->IsSinglePhaseMeter() || !$this->GroupActive('GroupCurrentPhase')) {
            return null;
        }
        $ids = [];
        foreach (['i_l1', 'i_l2', 'i_l3'] as $ident) {
            $vid = $this->FindVarByIdent($ident);
            if (!$vid) {
                return null;
            }
            $ids[] = $vid;
        }
        return $ids;
    }

    /**
     * Bekannte Ident-Zuordnung eines Alt-Moduls auf diese MeterHub-Instanz,
     * für MigrationsHubs zentrale Übernahme (Verbund-Vertrag 29.07.2026,
     * gemeinsam mit MigrationsHub/ChargerHub/InverterHub abgestimmt).
     * Reine Auskunft — MeterHub reparentet/benennt selbst nichts um, das
     * bleibt bei MigrationsHub (inkl. Nutzer-Review vor der Ausführung).
     * Rückgabe nur für erkannte Treffer: ['altIdent' => ['ident' =>
     * 'neuerIdent', 'type' => VARIABLETYPE_*], ...]. $foreignIdents muss
     * übergeben werden, weil manche Alt-Module dasselbe Feld je nach
     * Firmware/Version unterschiedlich benennen — ohne die tatsächlich
     * vorhandenen Idents der Alt-Instanz ließe sich das nicht auflösen.
     */
    public function GetIdentMapping(string $foreignModuleGUID, array $foreignIdents): array
    {
        // Alt-Modul-Idents live an Dietmars Installation abgelesen (Modul
        // "Discovergy_Smartmeter" von elueckel, GUID unten) — NICHT zu
        // verwechseln mit Inexogys Cloud-API-JSON-Feldnamen (teils andere
        // Schreibweise, siehe MHUB_InexogyDriver::readFast()); das hier
        // sind die Idents des tatsächlich INSTALLIERTEN Alt-Moduls.
        static $known = [
            '{C0F160B2-0B9D-2AAE-0527-C0FA4BDEE743}' => [
                'energy'    => 'energy_import',
                'energyout' => 'energy_export',
                'power'     => 'power_total',
                'phase1'    => 'p_l1',
                'phase2'    => 'p_l2',
                'phase3'    => 'p_l3',
                'voltage1'  => 'u_l1_n',
                'voltage2'  => 'u_l2_n',
                'voltage3'  => 'u_l3_n',
            ],
        ];
        if (!isset($known[$foreignModuleGUID])) {
            return [];
        }

        // Ziel-Idents dieser Instanz einsammeln (Basis + alle optionalen
        // Gruppen, unabhängig davon, ob die Gruppe aktuell aktiviert ist —
        // RegisterVar() legt die Variable bei Bedarf ohnehin neu an).
        $driver = $this->GetDriver();
        $validTypes = [];
        foreach ($driver->getBaseVars() as $v) {
            $validTypes[$v[0]] = $this->VarTypeFor($v[2]);
        }
        foreach ($driver->getOptionalGroups() as $group) {
            foreach ($group['vars'] as $v) {
                $validTypes[$v[0]] = $this->VarTypeFor($v[2]);
            }
        }

        $out = [];
        foreach ($foreignIdents as $fi) {
            $newIdent = $known[$foreignModuleGUID][$fi] ?? null;
            if ($newIdent === null || !isset($validTypes[$newIdent])) {
                continue;
            }
            $out[$fi] = ['ident' => $newIdent, 'type' => $validTypes[$newIdent]];
        }
        return $out;
    }

    // -----------------------------------------------------------------------
    // Variablen-Registrierung (generisch, treiberunabhängig)
    // -----------------------------------------------------------------------

    /**
     * Die Variablen, die diese Instanz nach den aktuellen Einstellungen hat: Basis, aktivierte Gruppen, Funktions-
     * Sammelvariablen. Gemeinsame Quelle für das Registrieren und für die Archiv-Prüfung im Formular.
     *
     * @return array ['defs' => Definitionen in Anlegereihenfolge, 'valid' => ident => true, 'mirrors' => Sammelvariablen]
     */
    private function PlannedVariables(): array
    {
        $driver = $this->GetDriver();

        // Funktionszuordnung einmalig auflösen (wird in RegisterVar genutzt).
        $this->funcMap = $this->FunctionByIdent();
        $mirrors = $this->MirrorDefs();

        $valid = [];
        $defs  = [];
        foreach ($driver->getBaseVars() as $v) {
            $valid[$v[0]] = true;
            $defs[] = $v;
        }
        foreach ($driver->getOptionalGroups() as $propName => $group) {
            if ($this->GroupActive($propName)) {
                foreach ($group['vars'] as $v) {
                    $valid[$v[0]] = true;
                    $defs[] = $v;
                }
            }
        }
        // Nur Spiegel anlegen, deren Quellkanal es beim gewählten Zähler gibt
        // (z. B. liefert Phoenix keine Einspeisung, Shelly kein L2 im
        // Dreiphasen-Modus ohne aktivierte Phasengruppe).
        $mirrors = array_values(array_filter($mirrors, function ($d) use ($valid) {
            return isset($valid[$d[7]]);
        }));
        foreach ($mirrors as $d) {
            $valid[$d[0]] = true;
            $defs[] = [$d[0], $d[1], $d[2], $d[3], $d[4], $d[5], ''];
        }
        return ['defs' => $defs, 'valid' => $valid, 'mirrors' => $mirrors];
    }

    private function RegisterVariables()
    {
        $plan    = $this->PlannedVariables();
        $mirrors = $plan['mirrors'];
        $this->PruneForeignObjects($plan['valid']);

        $pos = 0;
        foreach ($plan['defs'] as $def) {
            $this->RegisterVar($def, $pos++);
        }
        // Symbole der Sammel-Variablen je Funktion.
        foreach ($mirrors as $d) {
            $vid = $this->FindVarByIdent($d[0]);
            if ($vid && $d[6] !== '') {
                @IPS_SetIcon($vid, $d[6]);
            }
        }
        $this->WriteAttributeBoolean('OwnCustomProfileCleared', true);
        $this->RemoveLegacyCategories();
        $this->CommitCompactionState();
    }

    /**
     * Räumt die Kategorien (cat_*) ab, die frühere Versionen unter der Instanz angelegt haben
     * (Store-Review 30.10.2026: Kategorien unter Instanzen sind nicht vorgesehen). Läuft nach dem
     * Registrieren: RegisterVar() hat die eigenen Variablen schon direkt unter die Instanz gesetzt,
     * übrig sind leere Kategorien. Eine Kategorie, in der noch etwas anderes liegt (vom Nutzer
     * hineingelegt), bleibt samt Inhalt bestehen — fremde Objekte fasst das Modul nicht an.
     */
    private function RemoveLegacyCategories(): void
    {
        foreach (IPS_GetChildrenIDs($this->InstanceID) as $cid) {
            $obj = IPS_GetObject($cid);
            if ($obj['ObjectType'] === 0 && strpos($obj['ObjectIdent'], 'cat_') === 0 && count(IPS_GetChildrenIDs($cid)) === 0) {
                @IPS_DeleteCategory($cid);
            }
        }
    }

    // Entfernt Variablen eines anderen Treibers / deaktivierter Gruppe. Variablen, die
    // noch in einer alten Kategorie (cat_*) liegen, werden dabei mit eingesammelt.
    private function PruneForeignObjects(array $validIdents)
    {
        $all = [];
        $collect = function ($pid) use (&$collect, &$all) {
            foreach (IPS_GetChildrenIDs($pid) as $cid) {
                $all[] = $cid;
                if (IPS_GetObject($cid)['ObjectType'] === 0) {
                    $collect($cid);
                }
            }
        };
        $collect($this->InstanceID);

        foreach ($all as $cid) {
            if (!IPS_ObjectExists($cid)) {
                continue;
            }
            $obj = IPS_GetObject($cid);
            if ($obj['ObjectType'] !== 2 || $obj['ObjectIdent'] === '') {
                continue;
            }
            if (!isset($validIdents[$obj['ObjectIdent']])) {
                $this->RemoveVariable($cid);
            }
        }
    }

    /** Kurzcode (F/I/B/S) aus den Variablendefinitionen -> IPS-Variablentyp. */
    private function VarTypeFor(string $shortType): int
    {
        return [
            'F' => VARIABLETYPE_FLOAT,
            'I' => VARIABLETYPE_INTEGER,
            'B' => VARIABLETYPE_BOOLEAN,
            'S' => VARIABLETYPE_STRING,
        ][$shortType] ?? VARIABLETYPE_FLOAT;
    }

    /**
     * Entfernt eine eigene Variable über $this->UnregisterVariable() (Store-Review Automat, Checkliste 26) statt
     * über IPS_DeleteVariable(). UnregisterVariable() arbeitet über den Ident der Instanz; eine Variable, die noch in
     * einer alten Kategorie liegt, wird dafür zuerst unter die Instanz gesetzt.
     */
    private function RemoveVariable(int $vid): void
    {
        $obj = IPS_GetObject($vid);
        if ($obj['ObjectIdent'] === '') {
            return;
        }
        if ((int)$obj['ParentID'] !== $this->InstanceID) {
            IPS_SetParent($vid, $this->InstanceID);
        }
        $this->UnregisterVariable($obj['ObjectIdent']);
    }

    private function RegisterVar(array $def, int $pos)
    {
        [$ident, $caption, $type, $profile, $archive, $group] = $def;
        // Namen und Registerhinweise stehen im Treiber auf Englisch; einmal je Variable und Übernehmen übersetzen (nicht je Abfrage).
        $caption = MHUB_Text::t($caption);
        $reg = MHUB_Text::t(isset($def[6]) ? $def[6] : '');

        $vtype = $this->VarTypeFor($type);

        $vid = $this->FindVarByIdent($ident);
        if ($vid && IPS_GetVariable($vid)['VariableType'] !== $vtype) {
            $this->RemoveVariable($vid);
            $vid = 0;
        }
        $created = !$vid;
        // Store-Review 30.10.2026: Kategorien unter Instanzen sind nicht vorgesehen — alle Variablen liegen direkt
        // unter der Instanz. Eine Variable, die noch in einer alten Kategorie liegt, wandert hier heraus; die IDs
        // bleiben (Archiv, Verknüpfungen).
        if ($vid && (int)IPS_GetObject($vid)['ParentID'] !== $this->InstanceID) {
            IPS_SetParent($vid, $this->InstanceID);
        }
        $posBefore = $vid ? (int)IPS_GetObject($vid)['ObjectPosition'] : 0;

        // Energie in Wh: statt kWh-Profil das Wh-Profil als Standarddarstellung (×1000 macht SetVarEnergyWh beim
        // Schreiben).
        if ($profile === 'NRG.kWh' && $this->ReadPropertyBoolean('EnergyUnitWh')) {
            $profile = 'MHB.Wh';
        }
        // Store-Review Messwertrechner (Checkliste 28): das benutzerdefinierte Profil gehört dem Benutzer und wird nie
        // gesetzt. Das Profil kommt als Standarddarstellung über RegisterVariable*.
        $presentation = $profile !== '' ? ['PRESENTATION' => VARIABLE_PRESENTATION_LEGACY, 'PROFILE' => $profile] : '';
        switch ($vtype) {
            case VARIABLETYPE_BOOLEAN: $vid = $this->RegisterVariableBoolean($ident, $caption, $presentation, $pos); break;
            case VARIABLETYPE_INTEGER: $vid = $this->RegisterVariableInteger($ident, $caption, $presentation, $pos); break;
            case VARIABLETYPE_STRING:  $vid = $this->RegisterVariableString($ident, $caption, $presentation, $pos); break;
            default:                   $vid = $this->RegisterVariableFloat($ident, $caption, $presentation, $pos);
        }
        // Store-Review-Fund 9m (HeishaMon-Sitzung, 28.09.2026, von InverterHub
        // identisch gefixt): Position nur beim erstmaligen Anlegen setzen, nicht
        // bei jedem ApplyChanges() — sonst wirft eine Umsortierung im Objektbaum
        // von Hand beim nächsten „Übernehmen" die Variable automatisch wieder auf
        // die feste Treiber-Reihenfolge zurück, ohne dass der Nutzer das will.
        if (!$created && (int)IPS_GetObject($vid)['ObjectPosition'] !== $posBefore) {
            IPS_SetPosition($vid, $posBefore);
        }
        // Frühere Versionen haben ein eigenes Profil (NRG.*, MHB.*) als benutzerdefiniertes Profil gesetzt. Das gehört
        // jetzt der Standarddarstellung: ein solches EIGENES Profil wird einmalig entfernt, sonst würde es die Anzeige
        // dauerhaft überdecken (z. B. kWh nach dem Umschalten auf Wh). Ein vom Nutzer gewähltes fremdes Profil bleibt.
        // Nur EINMAL je Instanz (Merker OwnCustomProfileCleared, gesetzt am Ende von RegisterVariables()): trägt der Nutzer
        // später selbst wieder ein Profil ein, bleibt es unangetastet.
        $customProfile = (string)(@IPS_GetVariable($vid)['VariableCustomProfile'] ?? '');
        if (!$this->ReadAttributeBoolean('OwnCustomProfileCleared') && $customProfile !== '' && preg_match('/^(NRG|MHB|MHBV)\./', $customProfile) === 1) {
            IPS_SetVariableCustomProfile($vid, '');
        }

        // Funktionszuordnung: Bezeichnung voranstellen und passendes Icon
        // setzen, damit im Objektbaum direkt „Wärmepumpe — …" steht.
        if (isset($this->funcMap[$ident])) {
            $caption = $this->funcMap[$ident]['label'] . ' — ' . $caption;
            if ($this->funcMap[$ident]['icon'] !== '') {
                @IPS_SetIcon($vid, $this->funcMap[$ident]['icon']);
            }
        }
        IPS_SetName($vid, $caption);

        if ($reg !== '') {
            IPS_SetInfo($vid, $reg);
        }
        if ($archive) {
            // Kumulative Wirkarbeit-Zählerstände (Gruppe "energy") brauchen
            // den Archiv-Aggregationstyp "Zähler" (Delta je Periode), alles
            // andere (Leistung, Spannung, Strom, …) "Standard" (Min/Max/
            // Durchschnitt). Bisher wurde pauschal "Standard" gesetzt — live
            // an Dietmars Anlage verifiziert (echte Wirkarbeit-Zähler dort
            // stehen auf Aggregationstyp 1) und durch Sepps Testerfund am
            // Schwestermodul MeterHubVirtual aufgedeckt (31.08.2026).
            // Intervall für die Verdichtungs-Staffelung: "energy"-Gruppe
            // wird über readSlow() aktualisiert, alles andere über
            // readFast() (siehe die beiden Treiber-Methoden) — daher
            // IntervalSlow bzw. IntervalFast als Update-Frequenz-Signal.
            $interval = $group === 'energy' ? $this->ReadPropertyInteger('IntervalSlow') : $this->ReadPropertyInteger('IntervalFast');
            $this->SetArchive($vid, $group === 'energy', $interval);
        }
    }

    private function FindVarByIdent($ident)
    {
        return $this->FindIdentRecursive($this->InstanceID, $ident);
    }

    private function FindIdentRecursive(int $parentID, $ident)
    {
        foreach (IPS_GetChildrenIDs($parentID) as $childID) {
            $obj = IPS_GetObject($childID);
            if ($obj['ObjectIdent'] === $ident) {
                return $childID;
            }
            if ($obj['ObjectType'] === 0) {
                $found = $this->FindIdentRecursive($childID, $ident);
                if ($found) {
                    return $found;
                }
            }
        }
        return 0;
    }

    // Sekunden je Verdichtungstyp (0..6) — für den "wäre ein Leerlauf"-
    // Vergleich gegen das Roh-Intervall. Typ 7 (löschen) hat keine
    // Auflösung, wird in CompactionPlan() gesondert behandelt. Identisch
    // zum Schwestermodul MeterHubVirtual — bewusst dupliziert, Module
    // teilen sich keinen Code.
    private const COMPACTION_SECONDS = [0 => 60, 1 => 300, 2 => 3600, 3 => 86400, 4 => 604800, 5 => 2629746, 6 => 31556952];

    /** Sechs Formularfelder für eine Verdichtungs-Kategorie ('Power'/'Energy'), mit erklärender Zwischenüberschrift. */
    private function CompactionFields(string $kind): array
    {
        $opts = $this->CompactionTypeOptions();
        return [
            ['type' => 'CheckBox', 'name' => 'AutoCompaction' . $kind, 'caption' => 'Enable automatic compaction'],
            ['type' => 'Label', 'caption' => '⚠️ When switching off (from on to off), MeterHub actively deletes all three compaction stages of this category in the archive once (including ones set by hand in the console). If the switch is off from the start, MeterHub does not touch the compaction in the archive — new instances therefore start with "off".'],
            [
                'type' => 'PopupButton', 'caption' => 'What do the three compaction stages mean?', 'width' => '480px',
                'popup' => [
                    'caption' => 'Archive compaction in three stages',
                    'items' => [
                        ['type' => 'Label', 'caption' => 'Compaction subsequently reduces the level of detail of logged values so the archive does not grow without limit — the older a value, the coarser it usually can be. Three stages, each with its own point in time and its own target resolution:'],
                        ['type' => 'Label', 'caption' => '"Compact directly to" — applies immediately, from the first logged value.'],
                        ['type' => 'Label', 'caption' => '"After this many months … compact to" (two stages) — only takes effect once a value has reached the given age.'],
                        ['type' => 'Label', 'caption' => 'Example (default presets): directly 1×/minute, after 1 month 1×/5 minutes, after 12 months 1×/hour — values thus automatically become coarser over time, never finer.'],
                        ['type' => 'Label', 'caption' => 'A stage only takes effect if its target resolution is actually COARSER than the polling interval above — otherwise there would be nothing to compact there; the stage then has no effect, even if it is set.'],
                        ['type' => 'Label', 'caption' => '"— off —" on a single stage actively DELETES a rule set there before, exactly like the main switch above — not just "stop touching it".'],
                    ],
                ],
            ],
            ['type' => 'Select', 'name' => 'CompactDirect' . $kind, 'caption' => 'Compact directly to', 'options' => $opts],
            ['type' => 'NumberSpinner', 'name' => 'CompactStage2Months' . $kind, 'caption' => 'After this many months', 'minimum' => 0, 'maximum' => 120, 'suffix' => MHUB_Text::t(' month(s)')],
            ['type' => 'Select', 'name' => 'CompactStage2Type' . $kind, 'caption' => '… compact to', 'options' => $opts],
            ['type' => 'NumberSpinner', 'name' => 'CompactStage3Months' . $kind, 'caption' => 'After this many months', 'minimum' => 0, 'maximum' => 120, 'suffix' => MHUB_Text::t(' month(s)')],
            ['type' => 'Select', 'name' => 'CompactStage3Type' . $kind, 'caption' => '… compact to', 'options' => $opts],
        ];
    }

    // -----------------------------------------------------------------------
    // Archivierung (Store-Review 30.10.2026, Checkliste 19): nur auf Klick im Formular einschalten
    // -----------------------------------------------------------------------

    /**
     * Eigene Variablen, die archiviert werden sollen, aber (noch) nicht geloggt werden.
     *
     * @return array vid => [Zählerstand?, Intervall in Sekunden]
     */
    private function ArchivingMissing(): array
    {
        $ac = $this->ArchiveInstanceID();
        if ($ac <= 0) {
            return [];
        }
        $out = [];
        foreach ($this->PlannedVariables()['defs'] as $def) {
            if (!$def[4]) {
                continue;
            }
            $vid = $this->FindVarByIdent($def[0]);
            if ($vid && !@AC_GetLoggingStatus($ac, $vid)) {
                $out[$vid] = [$def[5] === 'energy', $def[5] === 'energy' ? $this->ReadPropertyInteger('IntervalSlow') : $this->ReadPropertyInteger('IntervalFast')];
            }
        }
        return $out;
    }

    /** Formular-Hinweis samt Knopf; null, wenn alles geloggt wird oder kein Archiv da ist. */
    private function ArchivingPanel(): ?array
    {
        $missing = $this->ArchivingMissing();
        if (!$missing) {
            return null;
        }
        $lines = [];
        foreach (array_keys($missing) as $vid) {
            $lines[] = ['type' => 'Label', 'caption' => sprintf('   • %s (#%d)', IPS_GetName($vid), $vid)];
        }
        return [
            'type' => 'ExpansionPanel', 'name' => 'PanelLogging', 'expanded' => true,
            'caption' => count($missing) === 1 ? MHUB_Text::t('📈  Archiving missing (1 variable)') : sprintf(MHUB_Text::t('📈  Archiving missing (%d variables)'), count($missing)),
            'items' => array_merge(
                [['type' => 'Label', 'caption' => 'These variables are not archived. Without an archive there is no history, no consumption analysis and no archive compaction. MeterHub does not switch archiving on by itself — that is your decision. The button switches it on for these variables (MeterHub sets the aggregation type and compaction appropriately). Archiving that is already running is never switched off.']],
                $lines,
                [['type' => 'Button', 'caption' => '📈  Enable archiving for these variables', 'onClick' => 'echo MHUB_EnableArchiving($id);']]
            ),
        ];
    }

    /** Schaltet die Archivierung für die fehlenden eigenen Variablen ein (Klick im Formular) und richtet Aggregationstyp und Verdichtung ein. */
    public function EnableArchiving(): string
    {
        $ac = $this->ArchiveInstanceID();
        if ($ac <= 0) {
            return MHUB_Text::t('❌ No archive instance found.');
        }
        $n = 0;
        foreach ($this->ArchivingMissing() as $vid => [$counter, $interval]) {
            AC_SetLoggingStatus($ac, $vid, true);
            $this->SetArchive($vid, $counter, $interval);
            $n++;
        }
        $this->UpdateFormField('PanelLogging', 'visible', false);
        return $n === 0 ? MHUB_Text::t('ℹ️ Nothing was missing — all variables are already archived.') : sprintf(MHUB_Text::t('✅ Archiving enabled for %d variable(s).'), $n);
    }

    private function SetArchive($vid, bool $counter = false, int $intervalSeconds = 5)
    {
        $archiveIDs = IPS_GetInstanceListByModuleID('{43192F0B-135B-4CE7-A0A7-1475603F3060}');
        if (count($archiveIDs) > 0) {
            // Das Logging einer Variablen gehört dem Benutzer (Store-Review 30.10.2026, Checkliste 19): MeterHub schaltet
            // es nie von selbst ein, sondern nur auf Klick im Formular (EnableArchiving()). Aggregationstyp und
            // Verdichtung setzt es nur dort, wo das Logging schon läuft.
            if (!AC_GetLoggingStatus($archiveIDs[0], $vid)) {
                return;
            }
            // Typwechsel (z. B. Standard → Zähler): die schon verdichteten Archivwerte stammen noch aus dem alten Typ und die
            // Zusammenfassung bliebe leer oder falsch — nur bei echter Änderung neu aggregieren (EMS-Hinweis 18.11.2026).
            $wantedType = $counter ? 1 : 0;
            $oldType = @AC_GetAggregationType($archiveIDs[0], $vid);
            AC_SetAggregationType($archiveIDs[0], $vid, $wantedType);
            if ($oldType !== $wantedType) {
                $this->ReAggregate($archiveIDs[0], $vid);
            }
            $plan = $this->CompactionPlan($intervalSeconds, $counter ? 'Energy' : 'Power');
            if ($plan === []) {
                return; // Verdichtung aus und nie angewendet — Archiv unangetastet lassen
            }
            // Verwaiste Regeln an anderen Monats-Offsets zuerst entfernen —
            // siehe MeterHubVirtual::SetArchive() für die volle Herleitung
            // (Sepps zweiter Fund 01.09.2026: "Verdichtungseinträge, die
            // näher an der Gegenwart sind, müssen lockerer als die
            // vorherigen sein"). Live verifiziert.
            $plannedOffsets = array_column($plan, 0);
            $existing = @AC_GetCompaction($archiveIDs[0], $vid);
            if (is_array($existing)) {
                foreach ($existing as $entry) {
                    $offset = (int)($entry['MonthOffset'] ?? 0);
                    if (!in_array($offset, $plannedOffsets, true)) {
                        @AC_SetCompaction($archiveIDs[0], $vid, $offset, -1);
                    }
                }
            }
            foreach ($plan as [$offset, $type]) {
                // @ ist hier bewusst und live geprüft — siehe
                // MeterHubVirtual::SetArchive() für die volle Herleitung
                // (Sepps Fund 01.09.2026: löscht man Typ -1 an einem Monats-
                // Offset ohne vorhandene Regel, wirft AC_SetCompaction() eine
                // PHP-Warnung, die ApplyChanges() als Fehler durchreicht).
                @AC_SetCompaction($archiveIDs[0], $vid, $offset, $type);
            }
        }
    }

    // -----------------------------------------------------------------------
    // Variable setzen (public, damit Treiber sie via $hub->... aufrufen können)
    // -----------------------------------------------------------------------

    public function SetVarFloat(string $ident, float $value)
    {
        // „Nicht verfügbar“ (NaN/INF, z. B. 0xFFFFFFFF im Float32-Register) wird NICHT geschrieben: Die Variable behält ihren
        // letzten Wert samt Zeitstempel, statt als 0 W/0 V/0 A zu erscheinen (0.38.7, Fund 1 der Code-Bestandsaufnahme 18.11.2026;
        // ein Strom von 0 A statt „unbekannt“ machte z. B. den Phasenwächter des EMS blind). Veraltet ist dann erkennbar.
        if (!is_finite($value)) {
            $this->SendDebug('Messwert', $ident . ': nicht verfügbar — nicht geschrieben', 0);
            return;
        }
        // Zentraler Invers-Schalter für die Gesamt-Wirkleistung (Entscheidung: PowerSign()).
        if ($ident === 'power_total') {
            $value *= $this->PowerSign();
        }
        $vid = $this->FindVarByIdent($ident);
        if ($vid) {
            SetValueFloat($vid, $value);
        }
    }

    // Energie-Setter: der Wert kommt in Wh vom Zähler. Standard-Ausgabe kWh
    // (÷1000); ist „Energie in Wh" aktiv, bleibt der Wh-Wert stehen.
    public function SetVarEnergyWh(string $ident, float $wh)
    {
        if (!is_finite($wh)) {
            $this->SendDebug('Messwert', $ident . ': nicht verfügbar — nicht geschrieben', 0);
            return;   // siehe SetVarFloat(): kein 0-Stand, die Variable behält den letzten gültigen Zählerstand
        }
        $vid = $this->FindVarByIdent($this->EnergyIdentForInvert($ident));
        if (!$vid) {
            return;
        }
        $value = $this->ReadPropertyBoolean('EnergyUnitWh') ? $wh : $wh / 1000.0;
        if ($this->AcceptCounter($vid, $value)) {
            SetValueFloat($vid, $value);
        }
    }

    // Energie-Setter für Zähler, die bereits kWh liefern (z. B. Eastron).
    // Standard-Ausgabe kWh; ist „Energie in Wh" aktiv, auf Wh hochrechnen.
    public function SetVarEnergykWh(string $ident, float $kwh)
    {
        if (!is_finite($kwh)) {
            $this->SendDebug('Messwert', $ident . ': nicht verfügbar — nicht geschrieben', 0);
            return;   // siehe SetVarFloat(): kein 0-Stand, die Variable behält den letzten gültigen Zählerstand
        }
        $vid = $this->FindVarByIdent($this->EnergyIdentForInvert($ident));
        if (!$vid) {
            return;
        }
        $value = $this->ReadPropertyBoolean('EnergyUnitWh') ? $kwh * 1000.0 : $kwh;
        if ($this->AcceptCounter($vid, $value)) {
            SetValueFloat($vid, $value);
        }
    }

    /**
     * `PowerInvert` vertauscht bisher nur das Vorzeichen von `power_total`
     * (EIN signierter Wert, Bezug/Einspeisung als +/−). Die Energiezähler
     * sind aber ZWEI getrennte, immer positive Zählerstände (Bezug/Abgabe) —
     * bei vertauschter Anschlussrichtung muss hier nicht das Vorzeichen,
     * sondern das ZIEL vertauscht werden: ein als „Bezug" gelesener Wert
     * landet dann in der Abgabe-Variable und umgekehrt. Live gefunden
     * (Dietmars Inexogy-Instanz, 21.08.2026): `PowerInvert` korrigierte die
     * Leistung, das Dashboard zeigte über die Energiezähler aber weiter
     * Einspeisung statt Bezug an.
     *
     * Betrifft ALLE Treiber mit `energy_import`/`energy_export`-Paaren
     * (inkl. Tarif-/Phasen-Varianten wie `energy_import_t1`,
     * `energy_export_l1`), nicht nur Inexogy — der Fehler lag im
     * gemeinsamen Setter, nicht im Inexogy-Treiber selbst. Nur tauschen,
     * wenn die Gegenrichtung beim aktuellen Zähler überhaupt existiert
     * (z. B. Phoenix EEM hat nur `energy_import`, keine Gegenrichtung) —
     * sonst würde der Wert ins Leere geschrieben und die Variable einfriert.
     */
    /**
     * Die EINE Stelle für die Vorzeichen-Hälfte der PowerInvert-Entscheidung (0.39.5): −1.0 bei gesetztem Haken, sonst +1.0.
     * Die Ziel-Hälfte (welcher Energie-Ident ein Register aufnimmt) liegt gleich darunter in EnergyIdentForInvert().
     * Wer ein Zählerregister schreibt, liest oder nachträgt, fragt NUR diese beiden Methoden — nie die Property selbst: Live-Pfad
     * (SetVarFloat/SetVarEnergy…), Hochrechnung (AdvanceCalculatedEnergy), Archiv-Nachtrag und Archiv-Reparatur müssen
     * dasselbe Ziel und dasselbe Vorzeichen verwenden, sonst mischen sich Live- und Nachtragswerte (Befund hbraun 17.11.2026).
     */
    private function PowerSign(): float
    {
        return $this->ReadPropertyBoolean('PowerInvert') ? -1.0 : 1.0;
    }

    private function EnergyIdentForInvert(string $ident): string
    {
        if ($this->PowerSign() > 0) {
            return $ident;
        }
        if (str_contains($ident, 'energy_import')) {
            $swapped = str_replace('energy_import', 'energy_export', $ident);
        } elseif (str_contains($ident, 'energy_export')) {
            $swapped = str_replace('energy_export', 'energy_import', $ident);
        } else {
            return $ident;
        }
        return $this->FindVarByIdent($swapped) ? $swapped : $ident;
    }

    public function SetVarInt(string $ident, int $value)
    {
        $vid = $this->FindVarByIdent($ident);
        if ($vid) {
            SetValueInteger($vid, $value);
        }
    }

    public function SetVarBool(string $ident, bool $value)
    {
        $vid = $this->FindVarByIdent($ident);
        if ($vid) {
            SetValueBoolean($vid, $value);
        }
    }

    // -----------------------------------------------------------------------
    // Profile
    // -----------------------------------------------------------------------

    private function CreateProfiles()
    {
        // Gemeinsame NRG-Stack-Profile (Verbund-Konvention 24.07.2026): nur
        // anlegen, wenn sie fehlen — MeterHub ist NICHT Eigentümer und darf
        // Digits/Suffix nicht bei jedem ApplyChanges neu erzwingen, sonst
        // "kämpft" es mit anderen NRG-Stack-Modulen um dieselbe Definition.
        $this->ensureSharedProfile('NRG.Volt',    ' V',   1, 'Electricity');
        $this->ensureSharedProfile('NRG.Ampere',  ' A',   1, 'Electricity');
        $this->ensureSharedProfile('NRG.Watt',    ' W',   0, 'Electricity');
        $this->ensureSharedProfile('NRG.kWh',     ' kWh', 1, 'Electricity');
        $this->ensureSharedProfile('NRG.Percent', ' %',   1, '');

        // Modulspezifische Profile (MeterHub bleibt Eigentümer, Digits/Suffix
        // werden bei jedem ApplyChanges durchgesetzt).
        $this->ensureProfile('MHB.VA',      ' VA',   0, '');
        $this->ensureProfile('MHB.var',     ' var',  0, '');
        $this->ensureProfile('MHB.Hz',      ' Hz',   2, '');
        $this->ensureProfile('MHB.Wh',      ' Wh',   0, 'Electricity');
        $this->ensureProfile('MHB.PF',      '',      2, '');

        // Treiber-spezifische Zusatzprofile (Wert-/Bereichsprofile).
        $driver = $this->GetDriver();
        foreach ($driver->getProfiles() as $name => $def) {
            [$type, $suffix, $min, $max, $step, $digits] = $def;
            if (!IPS_VariableProfileExists($name)) {
                IPS_CreateVariableProfile($name, $type);
            }
            IPS_SetVariableProfileDigits($name, $digits);
            IPS_SetVariableProfileText($name, '', $suffix);
            IPS_SetVariableProfileValues($name, $min, $max, $step);
        }

        // Enum-Profile (z. B. Drehfeld beim UMG604).
        foreach ($driver->getEnumProfiles() as $name => $assocs) {
            if (!IPS_VariableProfileExists($name)) {
                IPS_CreateVariableProfile($name, VARIABLETYPE_INTEGER);
            }
            foreach ($assocs as $value => $def) {
                [$label, $color] = $def;
                IPS_SetVariableProfileAssociation($name, $value, MHUB_Text::t($label), '', $color);
            }
        }
    }

    private function ensureProfile(string $name, string $suffix, int $digits, string $icon)
    {
        if (!IPS_VariableProfileExists($name)) {
            IPS_CreateVariableProfile($name, VARIABLETYPE_FLOAT);
        }
        IPS_SetVariableProfileDigits($name, $digits);
        IPS_SetVariableProfileText($name, '', $suffix);
        if ($icon !== '') {
            IPS_SetVariableProfileIcon($name, $icon);
        }
    }

    /**
     * Gemeinsames NRG-Stack-Profil: legt es nur an, wenn es fehlt, und rührt
     * eine bereits vorhandene Definition nicht mehr an. Anders als
     * `ensureProfile()` (modulspezifisch, Digits/Suffix werden durchgesetzt)
     * ist MeterHub hier nicht Eigentümer — ein anderes NRG-Stack-Modul könnte
     * dasselbe Profil bereits mit denselben Vorgaben angelegt haben, und ein
     * fortlaufendes Überschreiben wäre ein stiller Konflikt um die Deutungshoheit.
     */
    private function ensureSharedProfile(string $name, string $suffix, int $digits, string $icon)
    {
        if (IPS_VariableProfileExists($name)) {
            return;
        }
        IPS_CreateVariableProfile($name, VARIABLETYPE_FLOAT);
        IPS_SetVariableProfileDigits($name, $digits);
        IPS_SetVariableProfileText($name, '', $suffix);
        if ($icon !== '') {
            IPS_SetVariableProfileIcon($name, $icon);
        }
    }
}
