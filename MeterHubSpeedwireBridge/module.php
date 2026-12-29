<?php

declare(strict_types=1);

/**
 * MeterHubSpeedwireBridge — empfängt die Speedwire-Telegramme von SMA Sunny Home Manager 2.0 und SMA Energy Meter
 * (UDP-Multicast 239.12.255.254:9522) über den „Multicast Socket" von Symcon und hält je Gerät den letzten Stand für die
 * MeterHub-Instanzen mit dem Zählertyp „SMA Home Manager / Energy Meter" bereit (MHUBS_GetDevice). Sie sendet nichts.
 *
 * Eigene Instanz aus demselben Grund wie die MQTT-Brücke: Nur sie trägt die Datenfluss-Schnittstelle in der module.json.
 *
 * Telegrammaufbau nach SMA „EMETER-Protocol-TI-en-10" (nicht an einem Gerät erprobt):
 *   0  "SMA\0"            4  Länge 4, Tag 0x02A0, Gruppe          12 Datenlänge (ab Byte 16), 14 Tag 0x0010
 *   16 Protokoll 0x6069   18 SUSy-ID (2)   20 Seriennummer (4)    24 Messzeit ms (4)
 *   28 Folge aus Kennung (4: Kanal, Messgröße, Messart, Tarif) und Wert (Messart 4 = 4 Byte, 8 = 8 Byte; Software-
 *      Version Kanal 144 = 4 Byte), Ende 00000000. Auflösung: 0,1 W, 1 Ws, 1 mA, 1 mV, cos φ 0,001.
 */
class MHUBS_Text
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

/** Reiner Zerleger ohne Symcon-Aufrufe. */
class MHUBS_Emeter
{
    private static function u16(string $d, int $o): int
    {
        return (ord($d[$o]) << 8) | ord($d[$o + 1]);
    }

    private static function u32(string $d, int $o): int
    {
        return (self::u16($d, $o) << 16) | self::u16($d, $o + 2);
    }

    /** Kopf prüfen: Seriennummer und SUSy-ID, oder null, wenn es kein Zähler-Telegramm ist. */
    public static function head(string $d): ?array
    {
        if (strlen($d) < 28 || substr($d, 0, 4) !== "SMA\0" || self::u16($d, 14) !== 0x0010 || self::u16($d, 16) !== 0x6069) {
            return null;
        }
        return ['susy' => self::u16($d, 18), 'serial' => self::u32($d, 20)];
    }

    /**
     * Ganzes Telegramm: ['susy', 'serial', 'values' => ['<Messgröße>.<Messart>' => Wert]] in W, var, VA, A, V, Hz bzw. kWh.
     * null, wenn es kein Zähler-Telegramm ist oder gar keine Wirkleistung (1.4 oder 2.4) enthalten ist.
     */
    public static function parse(string $d): ?array
    {
        $head = self::head($d);
        if ($head === null) {
            return null;
        }
        $end = min(strlen($d), 16 + self::u16($d, 12));
        $byChannel = [];
        for ($o = 28; $o + 4 <= $end;) {
            $channel = ord($d[$o]);
            $index   = ord($d[$o + 1]);
            $type    = ord($d[$o + 2]);
            $o += 4;
            if ($channel === 0 && $index === 0 && $type === 0) {
                break;
            }
            // Herstellereigene Kennungen (Kanal 128–199, z. B. 144 = Software-Version) sind immer 4 Byte lang
            $len = ($channel >= 128 || $type === 4) ? 4 : ($type === 8 ? 8 : 0);
            if ($len === 0 || $o + $len > $end) {
                break;   // unbekannte Länge: ab hier lässt sich nichts mehr sicher zuordnen
            }
            if ($channel < 128) {
                $raw = $len === 4 ? (float)self::u32($d, $o) : self::u32($d, $o) * 4294967296.0 + self::u32($d, $o + 4);
                $byChannel[$channel][$index . '.' . $type] = $type === 8 ? $raw / 3600000.0 : $raw * self::scale($index);
            }
            $o += $len;
        }
        // Kanal 0 sind die Messungen am Messpunkt selbst; das Beispiel in der SMA-Beschreibung nutzt Kanal 1. Weitere Kanäle
        // wären zusätzliche Einzelkreise und dürfen nicht untergemischt werden.
        $values = $byChannel[0] ?? $byChannel[1] ?? [];
        if (!isset($values['1.4']) && !isset($values['2.4'])) {
            return null;
        }
        return $head + ['values' => $values];
    }

    /** Faktor des Momentanwerts: Spannung, Strom, Leistungsfaktor und Frequenz in Tausendsteln, Leistungen in 0,1. */
    private static function scale(int $index): float
    {
        if ($index === 14) {
            return 0.001;   // Frequenz: nicht in der SMA-Beschreibung 1.0, neuere Geräte senden sie
        }
        // Je Phase um 20 versetzt: Phase 1 = 21–33, Phase 2 = 41–53, Phase 3 = 61–73
        $base = $index > 20 ? (($index - 1) % 20) + 1 : $index;
        return in_array($base, [11, 12, 13], true) ? 0.001 : 0.1;
    }
}

class MeterHubSpeedwireBridge extends IPSModule
{
    public function __construct($InstanceID)
    {
        parent::__construct($InstanceID);
        MHUBS_Text::set(function (string $text): string {
            return $this->Translate($text);
        });
    }

    public function Create()
    {
        parent::Create();
        $this->RegisterAttributeInteger('Parent', 0);
        $this->RegisterMessage(0, IPS_KERNELMESSAGE);
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $this->WatchParent();
        $this->UpdateStatus();
    }

    /** Vorgaben für den Multicast Socket (dieselben wie beim Store-Modul „SMA Home Manager" von bumaas, damit beide einen Socket teilen können). */
    public function GetConfigurationForParent()
    {
        return (string)json_encode([
            'Host' => '', 'Port' => 0, 'BindPort' => 9522, 'MulticastIP' => '239.12.255.254',
            'EnableBroadcast' => false, 'EnableReuseAddress' => false, 'EnableLoopback' => false,
        ]);
    }

    private function WatchParent(): void
    {
        $parent = (int)(IPS_GetInstance($this->InstanceID)['ConnectionID'] ?? 0);
        $before = $this->ReadAttributeInteger('Parent');
        if ($before > 0 && $before !== $parent) {
            $this->UnregisterMessage($before, IM_CHANGESTATUS);
        }
        $this->WriteAttributeInteger('Parent', $parent);
        if ($parent > 0) {
            $this->RegisterMessage($parent, IM_CHANGESTATUS);
        }
    }

    private function UpdateStatus(?int $parentStatus = null): void
    {
        $s = $this->State();
        $this->SetStatus($s['connected'] && ($parentStatus ?? $s['parentStatus']) === 102 ? 102 : 104);
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if (!IPS_InstanceExists($this->InstanceID)) {
            return;
        }
        if ($Message === IPS_KERNELMESSAGE && ($Data[0] ?? null) === KR_READY) {
            $this->ApplyChanges();
            return;
        }
        if ($Message === IM_CHANGESTATUS && $SenderID === $this->ReadAttributeInteger('Parent')) {
            $this->UpdateStatus((int)($Data[0] ?? 0));
        }
    }

    public function ReceiveData($JSONString)
    {
        $json = json_decode((string)$JSONString, true);
        if (!is_array($json) || !isset($json['Buffer'])) {
            return '';
        }
        $d = self::Bytes((string)$json['Buffer']);
        $head = MHUBS_Emeter::head($d);
        if ($head === null) {
            return '';
        }
        $key = 'dev_' . $head['serial'];
        // Die Geräte senden mindestens jede Sekunde; öfter als einmal je Sekunde braucht niemand einen neuen Stand
        $old = json_decode((string)$this->GetBuffer($key), true);
        if (is_array($old) && (int)($old['rx'] ?? 0) === time()) {
            return '';
        }
        $p = MHUBS_Emeter::parse($d);
        if ($p === null) {
            $this->SendDebug('Telegramm ohne Wirkleistung', bin2hex($d), 0);
            return '';
        }
        $this->SendDebug('Telegramm ' . $head['serial'], (string)json_encode($p['values']), 0);
        $this->SetBuffer($key, (string)json_encode(['rx' => time(), 'susy' => $p['susy'], 'values' => $p['values']]));
        $sem = 'MHUBS_' . $this->InstanceID;
        if (IPS_SemaphoreEnter($sem, 500)) {
            try {
                $serials = $this->Serials();
                if (!in_array($head['serial'], $serials, true)) {
                    $serials[] = $head['serial'];
                    $this->SetBuffer('serials', (string)json_encode($serials));
                }
            } finally {
                IPS_SemaphoreLeave($sem);
            }
        }
        return '';
    }

    /** Rohbytes aus dem Datenpaket: Symcon liefert sie UTF-8-kodiert, im strikten Datenfluss hexadezimal ("534d41…"). */
    private static function Bytes(string $buffer): string
    {
        if (strncasecmp($buffer, '534d4100', 8) === 0 && strlen($buffer) % 2 === 0 && ctype_xdigit($buffer)) {
            return (string)hex2bin($buffer);
        }
        return function_exists('mb_convert_encoding') ? (string)mb_convert_encoding($buffer, 'ISO-8859-1', 'UTF-8') : utf8_decode($buffer);
    }

    /** @return int[] Seriennummern aller Geräte, von denen seit dem Laden etwas empfangen wurde. */
    private function Serials(): array
    {
        $s = json_decode((string)$this->GetBuffer('serials'), true);
        return is_array($s) ? array_map('intval', $s) : [];
    }

    /**
     * Letzter Stand eines Geräts als JSON; $serial '' = das einzige Gerät.
     * {"ok":true,"serial":…,"susy":…,"age":s,"values":{"1.4":W,"1.8":kWh,…}} oder
     * {"ok":false,"error":"not_connected"|"parent_inactive"|"no_message"|"several"|"unknown_serial","serials":[…]}.
     */
    public function GetDevice(string $serial): string
    {
        $s = $this->State();
        if (!$s['connected']) {
            return (string)json_encode(['ok' => false, 'error' => 'not_connected']);
        }
        if (!$s['parentActive']) {
            return (string)json_encode(['ok' => false, 'error' => 'parent_inactive']);
        }
        $serials = $this->Serials();
        if (!$serials) {
            return (string)json_encode(['ok' => false, 'error' => 'no_message']);
        }
        $serial = trim($serial);
        if ($serial === '' && count($serials) > 1) {
            return (string)json_encode(['ok' => false, 'error' => 'several', 'serials' => $serials]);
        }
        $want = $serial === '' ? $serials[0] : (int)$serial;
        $dev = json_decode((string)$this->GetBuffer('dev_' . $want), true);
        if (!in_array($want, $serials, true) || !is_array($dev)) {
            return (string)json_encode(['ok' => false, 'error' => 'unknown_serial', 'serials' => $serials]);
        }
        return (string)json_encode([
            'ok' => true, 'serial' => $want, 'susy' => (int)$dev['susy'],
            'age' => max(0, time() - (int)$dev['rx']), 'values' => $dev['values'],
        ]);
    }

    /** @return array{connected: bool, parentActive: bool, parentStatus: int} */
    private function State(): array
    {
        $conn = (int)(IPS_GetInstance($this->InstanceID)['ConnectionID'] ?? 0);
        $connected = $conn > 0 && IPS_InstanceExists($conn);
        $status = $connected ? (int)(IPS_GetInstance($conn)['InstanceStatus'] ?? 0) : 0;
        return ['connected' => $connected, 'parentActive' => $connected && $status === 102, 'parentStatus' => $status];
    }

    public function GetConfigurationForm()
    {
        $s = $this->State();
        $serials = $this->Serials();
        if (!$s['connected']) {
            $state = MHUBS_Text::t('⚠️ Not connected to a Multicast Socket yet — choose or create one under the connection of this instance. Until then this bridge receives nothing.');
        } elseif (!$s['parentActive']) {
            $state = MHUBS_Text::t('⚠️ The Multicast Socket is not active (status %s) — open it and switch it on.', $s['parentStatus']);
        } elseif (!$serials) {
            $state = MHUBS_Text::t('⚠️ Nothing received yet. The Home Manager or Energy Meter must be in the same network as Symcon (multicast does not cross routers). Reopen this form after a few seconds.');
        } else {
            $state = MHUBS_Text::t('✅ Receiving %d SMA device(s).', count($serials));
        }
        $rows = [];
        foreach ($serials as $serial) {
            $d = json_decode((string)$this->GetBuffer('dev_' . $serial), true);
            $v = is_array($d) ? (array)($d['values'] ?? []) : [];
            $rows[] = [
                'Serial' => (string)$serial,
                'Power'  => MHUBS_Text::t('%d W', (int)round((float)($v['1.4'] ?? 0) - (float)($v['2.4'] ?? 0))),
                'Last'   => MHUBS_Text::t('%d s ago', is_array($d) ? max(0, time() - (int)$d['rx']) : 0),
            ];
        }
        return (string)json_encode([
            'elements' => [
                ['type' => 'Label', 'caption' => $state],
                ['type' => 'Label', 'caption' => 'This bridge listens to the values that an SMA Sunny Home Manager 2.0 or SMA Energy Meter sends into the network by itself. Nothing has to be switched on at the device. Create a MeterHub instance with the meter type "SMA Home Manager / Energy Meter" to get the values.'],
                [
                    'type' => 'List', 'name' => 'Devices', 'caption' => 'Received devices', 'rowCount' => 3, 'add' => false, 'delete' => false,
                    'columns' => [
                        ['caption' => 'Serial number', 'name' => 'Serial', 'width' => '200px'],
                        ['caption' => 'Power (+ = import)', 'name' => 'Power', 'width' => '200px'],
                        ['caption' => 'Last message', 'name' => 'Last', 'width' => 'auto'],
                    ],
                    'values' => $rows,
                ],
                ['type' => 'Label', 'caption' => '🧪 Experimental: built from the SMA protocol description, not yet confirmed on a device. The bridge only listens — it sends nothing and switches nothing.'],
            ],
            'status' => [
                ['code' => 102, 'icon' => 'active', 'caption' => 'Listening on the Multicast Socket.'],
                ['code' => 104, 'icon' => 'inactive', 'caption' => 'No active Multicast Socket connected.'],
            ],
        ]);
    }
}
