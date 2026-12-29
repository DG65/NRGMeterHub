# Hinweise für die Arbeit an diesem Repository

## Verwandte Repositories

An diesen Repos wird teilweise **gleichzeitig in getrennten Sitzungen** gearbeitet:

- **MeterHub** (dieses Repo): Energiezähler per Modbus TCP — https://github.com/DG65/NRGMeterHub
- **InverterHub**: Wechselrichter per Modbus TCP — https://github.com/DG65/NRGInverterHub
  (lokale Arbeitskopie: `../InverterHub`)
- **Prognose** (Suite EnergiePrognose): PV- und Verbrauchsprognose —
  https://github.com/DG65/NRGPrognose (lokale Arbeitskopie: `../Prognose`)
- **ChargerHub**: Wallboxen per Modbus TCP — https://github.com/DG65/NRGChargerHub
- **MigrationsHub**: Übernahme von Bestandsgeräten samt Archivwerten —
  https://github.com/DG65/NRGMigrationsHub
- **EMS**: Energiemanagement, Steuerungshoheit über den Verbund
- **WPHub**: Panasonic Comfort Cloud (Wärmepumpe) — liest seit 20.08.2026 optional/lesend
  unseren `MHUB_GetFunctions($id)`-Vertrag (siehe unten)

**MeterHub koppelt direkt an InverterHub und (seit 20.08.2026, rein lesend) WPHub.** Zum
Prognose-Repo besteht derzeit keine Verbindung; es ist hier nur zur Orientierung genannt, weil
an allen dreien parallel gearbeitet wird. Die Prognose ist ihrerseits an den
`InverterHubMonitor` gekoppelt (Vertrag dort: `PVF_Get*`). Sollte MeterHub jemals
Prognosewerte einbeziehen, ist das vorher mit der Prognose-Sitzung abzustimmen — nichts
eigenmächtig in fremden Repos anlegen.

**ChargerHub und MigrationsHub** sind seit dem 21.07.2026 eigene Repos mit eigenen Sitzungen,
zunächst als Gerüst (v0.1.0) ohne Fachlogik. Für MeterHub folgt daraus vor allem eines: Ein
**Migrationswerkzeug gehört nicht hierher.** Wer von einem Fremdmodul auf MeterHub umsteigt und
seine Archivwerte behalten will, wird von MigrationsHub bedient. Anfragen in diese Richtung
also dorthin verweisen, statt hier eine zweite Lösung zu bauen. Ebenso ist ChargerHub der Ort
für Wallboxen — MeterHub misst eine Wallbox allenfalls als Zähler (Funktion `wallbox1…5`), es
steuert sie nicht.

**Koordination:** Dietmar ist der zentrale Ansprechpartner für den gesamten Verbund. Die
Modul-Sitzungen werden von ihm direkt angesprochen, wenn es um **modulspezifische** Aufgaben
geht; alles Übergreifende läuft über ihn. Sitzung-zu-Sitzung-Nachrichten bleiben deshalb dem
vorbehalten, was zwei Module technisch unmittelbar verbindet — beim MeterHub ist das die
Kopplung an InverterHub (Kachel und Sankey) und, seit 20.08.2026, WPHub als lesender
`MHUB_GetFunctions`-Konsument (siehe unten). Keine unaufgeforderten Rundnachrichten an neue
Sitzungen; wenn eine andere Sitzung etwas von hier braucht, geht das über Dietmar.

## Kopplung an InverterHub

Beide Module sind eigenständig lauffähig und koppeln nur optional aneinander. Die
Berührungspunkte:

| Berührungspunkt | Wo im Code |
|---|---|
| Kombinierte Gerätesuche (ein Scan findet WR **und** Zähler; Zähler werden als MeterHub-Instanz angeboten) | `InverterHubDiscovery/module.php` (dort `METERHUB_GUID`) |
| Verbraucher-Kreise der Stromflusskachel aus der Funktionszuordnung | `InverterHubTile/module.php` (`CONSUMER_TYPES`, `MHUB_TYPE_MAP`), Icons im `ICONS`-Objekt in `InverterHubTile/module.html` |
| Datenschnittstelle für beides | `MHUB_GetFunctions($id)` in `MeterHub/module.php` — liefert Modus, Zuordnungen und Variablen-IDs als JSON |

**Grundregel:** Keines der Module darf das andere voraussetzen. Fehlt das jeweils andere,
entfallen nur die Zusatzfunktionen — es darf nichts brechen. Auf der InverterHub-Seite sichert
das ein `function_exists('MHUB_GetFunctions')`-Guard ab.

**Wenn sich `MHUB_GetFunctions` ändert** (Feldnamen, Struktur), muss die Gegenseite in
`InverterHubTile/module.php` mitgezogen werden — das ist ein Vertrag zwischen den Repos.
Ebenso gilt: Neue Funktionen im Vokabular `FUNCTIONS` brauchen einen Eintrag in
`MHUB_TYPE_MAP` der Kachel, sonst fallen sie dort stillschweigend raus. Kernwerte (`grid`,
`house`, `pv`, `battery`, `none`) sind dort bewusst **nicht** gemappt.

**Zweiter Konsument seit 20.08.2026: WPHub.** Rein lesend, hinter
`function_exists('MHUB_GetFunctions')`, kein eigenes Vertragsfeld — sucht in allen
MeterHub-Instanzen nach `assignments[].function === 'heatpump'` und bietet dem Nutzer eine
Ein-Klick-Übernahme von `powerID`/`energyImportID` in die eigenen `Ext_PowerVariable`/
`Ext_EnergyVariable`-Felder an (nie automatisch). Genutzte Felder: `function`, `label`,
`powerID`, `energyImportID`. Eine Änderung an `MHUB_GetFunctions` betrifft also **beide**
Konsumenten (InverterHubTile **und** WPHub), nicht nur die Kachel.

Drei Invarianten der Kopplung (identisch in der CLAUDE.md von InverterHub):

1. **Verbraucher-Arten nur in `CONSUMER_TYPES` pflegen.** Die Auswahlliste der Spalte „Art"
   erzeugt `injectConsumerTypeOptions()` in `GetConfigurationForm` zur Laufzeit und
   überschreibt dabei die statischen `options` der `form.json`. Wer eine Art nur dort
   einträgt, erzeugt ein stilles Auseinanderlaufen.
2. **Vorzeichen des Netz-Kernwerts wird negiert.** MeterHub zählt `+` = Bezug, die Kachel
   `+` = Einspeisung.
3. **`form.json` nicht maschinell umformatieren** (siehe Commit-Regeln unten).

## Kopplung an MigrationsHub (Verbund-Konvention 29.07.2026)

Optionale Kopplung, mit MigrationsHub abgestimmt (kein Pflicht-Partnermodul, alles hinter
`function_exists()`) — `MeterHubDiscovery::LegacyCandidateFor()`/`PrepareMigration()` in
`MeterHubDiscovery/module.php`. Anlass: Dietmars Wunsch, dass Migration Teil des normalen
Geräte-Scans wird statt separates Werkzeug — „Wallbox/Zähler finden und Zähler bereitstellen"
muss ohne manuellen Eingriff funktionieren, für jeden Hersteller.

**Umbenennung 13.10.2026:** das Partnermodul heißt jetzt **Gerätetausch** (Repo `DG65/Geraetetausch`),
Präfix `MIGHUB_` → `GTAUSCH_` (GUID und Parameter unverändert). `MeterHubDiscovery::MigrationApiPrefix()`
nimmt `GTAUSCH_` zuerst und fällt auf `MIGHUB_` zurück; wo unten `MIGHUB_…` steht, ist beides gemeint.
Die sichtbaren Texte sagen seit 0.32.3 „Gerätetausch (vormals MigrationsHub)" (Dietmar 13.10.2026);
Code-Kommentare und ältere Changelog-Einträge nennen weiter den damaligen Namen, die Konstante
`MIGRATIONSHUB_GUID` bleibt (GUID unverändert).

**Vertrag:** `MIGHUB_FindLegacyCandidates($id, string $host, int $port, int $unitId,
int $excludeInstanceID): array` (Match-Schlüssel Host+Unit-ID, **nie über den Namen** —
MigrationsHub selbst ist zweimal auf Namens-Fallen reingelaufen; `$excludeInstanceID` =
die eigene frisch angelegte Zielinstanz, damit sie nicht als vermeintliche Alt-Instanz
zurückkommt), `MIGHUB_PrefillMigration($id, $oldInstanceID,
$newInstanceID): void` (setzt Source/Target auf einer MigrationsHub-Instanz, stößt NICHT
automatisch Simulieren/Ausführen an — bewusste Sicherheitskette bei einem destruktiven
Vorgang, bleibt Nutzeraktion im MigrationsHub-Formular).

**Live-Bruch 30.08.2026 — zwei Lehren, beide im Code verankert
(`LegacyCandidateFor()`):** Als MigrationsHub an Dietmars Anlage erstmals wirklich
installiert war, tötete unser Aufruf das komplette Konfigurationsformular
(`ArgumentCountError`): MigrationsHub hatte der veröffentlichten Funktion einen 5.
Parameter gegeben (mit PHP-Default — aber PREFIX_-Wrapper honorieren Defaults nicht,
SUITE.md-Stolperstein, alle Argumente sind Pflicht), und wir übergaben zusätzlich die
FALSCHE Dispatch-Instanz (`$this->InstanceID` statt einer MigrationsHub-Instanz — nie
aufgefallen, weil `function_exists()` bis dahin immer false war und der Fehlpfad nie
lief). Konsequenzen: (1) Aufruf jetzt in `try/catch (\Throwable)` — ein `@` hält
Fatals nachweislich nicht auf; ein künftiger Vertragsbruch des Partnermoduls degradiert
zu „kein Kandidat" statt das Formular zu töten. (2) `LegacyCandidateFor()` legt bewusst
KEINE MigrationsHub-Instanz an (GetConfigurationForm() darf keine Instanzen erzeugen);
`PrepareMigration()` legt sie beim ersten Klick VOR der Kandidatensuche an — sonst
Henne-Ei (keine Instanz → keine Kandidaten → nie eine Instanz).

**Bewusst nur ein Treffer je `PrepareMigration()`-Aufruf:** ein zweiter Aufruf vor Abschluss
der ersten Migration würde die noch unbestätigte Source/Target-Zuordnung auf derselben
MigrationsHub-Instanz überschreiben. Bei mehreren gefundenen Alt-Instanzen erst die laufende
Migration abschließen, dann erneut klicken.

**`Configurator` (das Formularelement der Fund-Liste) hat laut offizieller Doku keine
interaktiven Spalten/Buttons je Zeile** — nur Anzeige plus die eingebaute Erstellen-Aktion.
Deshalb ein eigener Button unterhalb der Liste statt eines Elements in der Zeile selbst;
`PrepareMigration()` findet die passende(n) Zeile(n) serverseitig erneut (Scan-Ergebnisse +
bereits erstellte Instanzen), nicht über eine Zeilenauswahl im Formular.

**Bei Treffer kommt die neu erstellte Instanz automatisch mit `Active=false`** — verhindert
von vornherein die überlappende Historie, die der allgemeine Migrations-Hinweis (0.20.10)
bisher nur beschrieb, ohne es zu erzwingen.

Verifiziert in `.tools/test-discovery-migration.php` (20 Prüfungen, eigener Prüfstand mit
IPSModule-Stub nach demselben Muster wie `test-virtual.php`).

**Zweiter Teil des Vertrags — `MHUB_GetIdentMapping($id, string $foreignModuleGUID, array
$foreignIdents): array`** (`MeterHub/module.php`, `GetIdentMapping()`): löst genau die
Preflight-Sonden-Fragilität, die MigrationsHub bei der eigentlichen Übernahme (Reparenting)
hatte — `PruneForeignObjects()` löscht bei uns wie bei anderen Hub-Modulen jede Kind-Variable
mit unbekanntem Ident sofort, MigrationsHub musste das bisher per Wegwerf-Variable+
`ApplyChanges()`-Testlauf erraten. Reine Auskunft, **MeterHub reparentet/benennt selbst
nichts um** — das bleibt komplett bei MigrationsHub inkl. deren Nutzer-Review vor der
Ausführung (bewusst so entschieden, nicht die zuerst diskutierte
`AdoptFromLegacyInstance($identMap)`-Variante, die MeterHub selbst hätte reparenten lassen —
Ident-Entscheidungshoheit bleibt zentral bei MigrationsHub, siehe auch die Grundsatzfrage
weiter oben im Verbund).

`$foreignIdents` (die tatsächlich vorhandenen Idents der Alt-Instanz) sind Pflicht, nicht
optional: manche Alt-Module benennen dasselbe Feld je nach Firmware/Version unterschiedlich
(unser eigener Inexogy-Treiber behandelt genau deshalb sowohl `power1/2/3` als auch
`phase1Power/2Power/3Power` als dieselbe Größe) — eine Zuordnung allein nach Modul-GUID wäre
nicht eindeutig auflösbar. Bekannte Alt-Modul-Tabelle ist bewusst **statisch im Code**
(`static $known` in `GetIdentMapping()`), nicht dynamisch — neue Alt-Module dort ergänzen,
Idents nur aus einer echten, live abgelesenen Installation übernehmen (nicht aus der
Modul-Doku raten, siehe „Registerkarten: erst messen, dann glauben" unten). Verifiziert in
`.tools/test-ident-mapping.php` (9 Prüfungen).

## Symbox-Gateway über die Brücke `MeterHubBridge` (0.30.0, 19.09.2026)

**Kein `parentRequirements`/`implemented` am Hauptmodul.** Beides an `MeterHub/module.json`
(0.29.10–0.29.14) ließ bei JEDER bestehenden Direkt-Instanz den Balken „benötigt eine
übergeordnete Instanz" erscheinen — live beim Schwestermodul InverterHub gesehen, zurückgenommen.
Damit sich eine Instanz in der Konsole an ein natives „ModBus Gateway" hängen lässt, braucht
sie BEIDES: `parentRequirements ["{E310B701-…}"]` und `implemented ["{77B31ABB-…}"]` (das
Gateway hat selbst `ChildRequirements {77B31ABB-…}`; an Symcons Referenzmodul EM24-DIN und am
Gateway per `IPS_GetModule()` gelesen). Diese Anforderung trägt allein `MeterHubBridge`.

**Vertrag (in MeterHub, InverterHub und ChargerHub identisch, je eigene Brücke in der eigenen
Bibliothek — die Hubs bleiben eigenständig):** `Forward(string $json): string` → immer JSON
`{"ok":true,"data":"<base64>"}` oder `{"ok":false,"error":"not_connected"|"parent_inactive"|
"no_response"}`; `GetState(): string` → `{connected, parentActive, parentStatus, unitId}`. Eigene
GUID, Klassenname und Prefix je Hub (bei uns `MHUBB`). Der Hub ruft `MHUBB_Forward()` hinter
`function_exists()`; fehlt die Brücke, ist nur der Gateway-Weg nicht verfügbar. **Eine Brücke =
genau eine Unit-ID** (die `DeviceID` des Gateways, nicht im Request). Antwort immer base64:
rohe Registerbytes sind meist kein gültiges UTF-8 (`0xFFFF` als Testwert, nie ein bequemer).

**Anlegen nur per Klick** (`MeterHub::CreateBridge()`), nie in `ApplyChanges()` oder
`GetConfigurationForm()`; `ConnectParent()` bleibt ungenutzt (legt laut SDK-Doku ungefragt einen
Parent an). Prüfstand `.tools/test-bridge.php`. **Unbestätigt:** das Verhalten der Konsole und
des Kernels beim Funktionsaufruf zwischen Instanzen an echter Hardware; der Schreibpfad
(Function 16) bleibt eine ungetestete Ableitung.

## Anzeigenamen im Anlege-Dialog: genau ein Alias je Modul (20.09.2026)

Jeder Eintrag in `aliases` der `module.json` ist in „Instanz hinzufügen" ein EIGENER Eintrag (und
der vorgeschlagene Instanzname): zwei Aliase heißen zwei Einträge für dasselbe Modul — ein Tester
fragte deshalb, was der Unterschied zwischen „Energiezähler Suche" und „MeterHubDiscovery" sei.
Regel: **ein Alias je Modul**, Muster „NRG-Stack MeterHub <Funktion>" (Suche, Brücke
(ModBus-Gateway), Virtueller Zähler), einheitlich deutsch. Modulname, GUID und Prefix bleiben
unangetastet (Instanzen hängen daran). Abgesichert in `.tools/test-bridge.php` 6e. Bei einem neuen
Modul denselben Weg gehen; die Schwesterhubs InverterHub/ChargerHub folgen dem Muster mit ihrem Namen.

## Verbund-Verbindungen im Formular sichtbar machen (SUITE.md, verbindlich seit 21.09.2026)

Jede automatische Verbindung eines Moduls braucht eine LIVE in `GetConfigurationForm()` berechnete
Statuszeile (✅ verbunden mit Instanz/Name und den übernommenen Werten samt Quelle, ⚠️ verbunden ohne
Brauchbares, ℹ️ nicht gefunden und was dann gilt, ⛔ Pflichtangabe fehlt) — ein statischer Satz wie
„wird automatisch erkannt" reicht nie. Hier: `BridgeStatusLine()`/`OnChangeBridge()` (Brücke),
`InexogyStatusLine()`, `ArchiveStatusLine()` im Hauptmodul, `MigrationStatusLine()` in der Suche,
Gateway-Angaben in der Brücken-Zeile, `[Quelle #ID]` je Term in `FormulaPreview()`. **Zwei Fallen:**
Elemente rekursiv über alle `items` suchen (ein Label in einem `ExpansionPanel` wurde im
Szenariorechner nie ersetzt) und im Prüfstand prüfen, dass die Zeile im ausgelieferten JSON steht,
je Zustand — Muster `$findEl` in `.tools/test-virtual.php` Block 47–50. Bei Auswahlfeldern zusätzlich
`onChange` + `UpdateFormField(..., 'caption', ...)`, damit die Zeile der Auswahl folgt und nicht dem
gespeicherten Stand. Neue Verbindungen bekommen ihre Zeile im selben Zug.

## Hilfsordner im Wurzelverzeichnis müssen mit einem Punkt beginnen

Die Store-Prüfung von IP-Symcon behandelt **jeden sichtbaren Ordner im Repo-Wurzelverzeichnis
als Modul-Kandidaten** und verlangt dort eine `module.json`. Ein Ordner `tools/` lässt die
Einreichung mit „Das Modul tools hat keine module.json" scheitern.

**Regel für alles Künftige** (Skripte, Testdaten, CI): entweder mit führendem Punkt benennen
(`.tools/`) oder unterhalb eines bestehenden Modulordners ablegen.

**Ausnahme `libs/` (seit 0.39.5):** `libs/` im Wurzelverzeichnis ist der in der Symcon-Dokumentation für Hilfsklassen vorgesehene Ordnername
(ChargerHub und InverterHub liefern so ein `libs/` durch die Store-Prüfung). Dort liegen die aus der Klasse `MeterHub` ausgelagerten Methodengruppen
als Traits: `libs/MeterHubInexogy.php` (`MHUB_InexogyCloud`: Cloud-Anmeldung, Tresor, Archiv-Nachtrag) und `libs/MeterHubArchive.php`
(`MHUB_ArchiveRepair`: Zählerschutz, Archiv prüfen/reparieren, Richtung, Live-Zwischenwerte, Diagnose). `MeterHub/module.php` lädt sie mit
`require_once __DIR__ . '/../libs/…'` und bindet sie mit `use` in die Klasse ein; die Methoden wurden **wörtlich** verschoben (Prüfung: jede Zeile
des alten Stands steht im neuen, und umgekehrt). Öffentliche Funktionen (`MHUB_…`-Funktionen, Formular-Handler) bleiben in der Klasse. Prüfstände,
die den Quelltext lesen, nehmen `mhub_source('MeterHub')` (`.tools/i18n-test-support.php`); die Mutationsproben (`.tools/ref/mutate.php`,
`test-iolock.php --mutations`) arbeiten in einer Kopie der Ordnerstruktur.

**Dritter Trait-Satz `libs/MeterHubShared.php` (0.39.7):** `MHUB_ModbusCodec` (die acht Registerumwandlungen der beiden Modbus-Clients; die Klasse behält `$wordSwap` und `setWordSwap()`), `MHUB_SharedForm` (`formLayout`, `ApplyFormLayout`, `LicenseHint` für MeterHub, MeterHubVirtual, MeterHubDiscovery; die Klasse braucht `LICENSE_URL`/`PAYPAL_URL`) und `MHUB_SharedInstance` (`InstanceReady`, `ArchiveInstanceID`, `CommitCompactionState`, `CompactionTypeOptions` für MeterHub und MeterHubVirtual). **Regel:** Ein Baustein gehört nur dorthin, wenn er in allen einbindenden Klassen Zeichen für Zeichen gleich ist. Eine Abweichung eines einzelnen Moduls (anderes Text- oder Funktionspräfix, andere GUID) bleibt in der Klasse; eine Änderung in der Datei wirkt auf alle. Öffentliche Funktionen bleiben in den Klassen. Prüfung: `php .tools/ref/mutate-shared.php` (läuft in einer Kopie der ganzen Arbeitsstruktur, weil mehrere Module im selben Prozess dieselbe Datei laden).

**Haken der gemeinsamen Formularbausteine (0.39.9):** `MHUB_SharedForm` enthält auch `layoutPanelName`, `LayoutPanel`, `PropagateDismiss`, `AdoptDismissFromSibling`; `MHUB_SharedInstance` auch `CompactionPlan`. Was je Modul abweicht, kommt über drei private Haken, die **jede einbindende Klasse selbst hat**: `txt()` (ihre Übersetzungsklasse `MHUB_Text`/`MHUBV_Text`/`MHUBD_Text`), `fnPrefix()` (Präfix der öffentlichen Funktionen) und `siblingModuleGuid()`. Texte in den Bausteinen immer als `$this->txt('…')` schreiben, nie `MHUB_Text::t` (der Prüfstand `test-i18n.php` erkennt beides). **Nicht hierher gehört** alles mit eigenem Text je Modul (`ForumHint`, `NewsBanner`, `PurposeIntro`, `ArchivingPanel`, `CompactionFields`) und alles, was sich in der Logik unterscheidet.

**Weichen nach Zählerart (0.39.8):** Ob ein Zählertyp Cloud, HTTP, MQTT, schreibend, einphasig oder mit Gültigkeitszeit ist, entscheiden nur die Methoden `IsCloudMeter()`, `IsHttpMeter()`, `IsMqttMeter()`, `IsWritableMeter()`, `IsSinglePhaseType()`, `HasRpcValidTime()` (alle in `MeterHub/module.php` bei den Konstanten, mit optionalem Typschlüssel). **Nie wieder `in_array(…, self::…_METERS, …)` an einer Aufrufstelle**; ein neuer Zählertyp wird nur in der passenden Konstante eingetragen und in `DRIVERS`. Prüfung: `test-meter-groups.php` (Gruppen je Zählertyp), `php .tools/ref/mutate.php weichen` und `php .tools/ref/mutate-weichen-stellen.php` (dreht die Antwort an jeder Aufrufstelle um). Die MQTT-Brücke (`MeterHubMqttBridge`) hat eine eigene Liste, weil sie ein eigenes Modul ist.

## Eigenständigkeit prüfen: `.tools/check-standalone.php`

```
php .tools/check-standalone.php    # 0 = sauber, 1 = ungesicherter Fremdaufruf
```

Findet Aufrufe fremder Modulfunktionen (`IHUB*_`, `PVF_`, `HEISHA_` …), denen **in derselben
Funktion** ein `function_exists()`-Wächter fehlt. Das ist kein Stilthema: Der Aufruf einer
nicht vorhandenen Funktion ist in PHP ein **Fatal Error**, und ein vorangestelltes `@`
unterdrückt ihn **nicht** — es unterdrückt nur Warnungen. Ohne Wächter bräche die Instanz
hart ab, statt die Zusatzfunktion wegzulassen.

MeterHub ist derzeit reiner **Anbieter** (`MHUB_GetFunctions`) und ruft kein fremdes Modul
auf — die Prüfung meldet also 0 Aufrufe. Sie läuft trotzdem mit, damit eine künftige Kopplung
nicht unbemerkt ungesichert hereinkommt. `MHUB`/`MHUBD` stehen bewusst **nicht** in
`FOREIGN_PREFIXES`, das sind die eigenen Präfixe.

Das Skript stammt aus dem InverterHub-Repo (dort `.tools/check-standalone.php`); Änderungen an
der Prüflogik bitte in beiden Repos gleich halten.

## Klassengrenzen prüfen: `.tools/check-class-scope.php`

```
php .tools/check-class-scope.php    # 0 = sauber, 1 = klassenfremder Aufruf
```

Meldet ein `$this->foo()`, wenn `foo()` in der aufrufenden Klasse (und ihren Vorfahren
innerhalb derselben Datei) fehlt, aber in einer **anderen** Klasse derselben Datei existiert.

Der Anlass ist ein realer Fehler aus dem InverterHub: Treiberklassen enthalten wortgleiche
Codeblöcke, weil sie dasselbe Protokoll bedienen. Ein Textersatz traf deshalb den erstbesten
Treffer statt den gemeinten — eine Methode landete im SMA-Treiber, aufgerufen wurde sie im
Fronius-Treiber. Ergebnis: **Fatal Error in jedem Lesezyklus** der betroffenen Geräte.
`php -l` sieht das nicht, denn syntaktisch ist die Datei einwandfrei.

Gegengeprüft am echten Fall: Auf dem defekten Stand (InverterHub build 146) meldet das Skript
beide Hälften des Fehlers mit Klassen- und Zeilenangabe, auf dem reparierten (build 147)
meldet es sauber.

Die Meldung ist bewusst auf „existiert woanders in der Datei" eingeschränkt. Von `IPSModule`
geerbte Methoden sind nirgends in der Datei definiert und lösen deshalb keinen Fehlalarm aus.
Die Analyse arbeitet auf PHP-Token, nicht auf Textsuche — Kommentare und Zeichenketten können
keine Fundstellen vortäuschen.

**Praktische Konsequenz für die Arbeit an Treiberdateien:** Vor einem Textersatz in
`MeterHub/module.php` (13 Treiberklassen) prüfen, in welcher Klasse die Fundstelle liegt.
`Edit` mit eindeutigem Kontext statt `replace_all`, danach dieses Skript laufen lassen.

## Globale Klassennamen brauchen einen Modul-Präfix (Verbund-Konvention 25.07.2026)

**Auslöser:** Der erste echte EMS-Discovery-Test lud MeterHub, ChargerHub und InverterHub im
selben PHP-Prozess — alle drei hatten unabhängig voneinander eine globale Klasse
`ModbusTcpClient` deklariert. Solange die Module einzeln liefen, nie ein Problem; sobald ein
Konsument mehrere lädt: `Fatal error: Cannot redeclare class ModbusTcpClient`. Ein
`class_exists()`-Guard hätte das nur kaschiert (zufällig gewinnt, wer zuerst lädt — eine
stille Fehlerquelle statt eines klaren Fehlers), deshalb Umbenennung statt Guard.

**Alle 13 globalen Nicht-Modul-Klassen/-Interfaces in diesem Repo tragen den Präfix
`MHUB_`:** `MHUB_ModbusTcpClient`, `MHUB_MeterDriverInterface`, `MHUB_InexogyClient`,
`MHUB_InexogyDriver` und die zehn `MHUB_<Hersteller>Driver`-Klassen. **Ausnahme:** die drei
Modul-Klassen `MeterHub`/`MeterHubDiscovery`/`MeterHubVirtual` bleiben unpräfixiert — ihr
Name muss exakt dem `name`-Feld der jeweiligen `module.json` entsprechen (siehe
[[ips-module-pitfalls]]), ein Präfix würde die Instanzerzeugung brechen.

**Vor jeder neuen globalen Hilfsklasse** (Modbus-/HTTP-Client, Interface, Treiber) kurz
prüfen, ob der naheliegende Name schon vergeben sein könnte, und gleich mit `MHUB_` anlegen
— nicht erst, wenn der nächste Konsument beide Module lädt und es kracht. Umbenennungen sind
mit `.tools/check-class-scope.php` (Klassengrenzen) und den `.tools/test-*.php`-Prüfständen
sicher zu verifizieren: wortgrenzen-basierter Ersatz (`\bKlassenname\b`) trifft sowohl nackte
Bezeichner (`new X`, `implements X`) als auch die Zählertyp→Treiber-Zuordnung in
`MeterHub::DRIVERS`, wo die Klassennamen als Zeichenketten stehen.

## Emoji-Regel (Verbund-Entscheidung 23.07.2026, permissiv)

Emoji sind **erwünscht, wo sie Nutzen stiften** — Dietmar schätzt sie für Fokus und
Auflockerung, und kein Symcon-Store-Review hat je eines beanstandet. Zwei Einsatzarten:

- **Panel-/Schaltflächen-Icon** als Ersatz für das fehlende `icon`-Feld der ExpansionPanels
  (`📖 Dokumentation`, `🔌 Verbindung`, `🔎 Netzwerk durchsuchen`).
- **Status-/Aufmerksamkeitssymbol** dort, wo etwas herausgestellt werden soll oder Beachtung
  braucht (`✅` `❌` `⚠️` `💡` `ℹ️` in Meldungen und Hinweistexten).

Keine feste Obergrenze, aber mit Augenmaß — als Akzent, nicht als Flächenfüller. Es gibt keinen
Zwang, Symbole durch Wörter zu ersetzen. (Zwischenzeitlich, am 23.07.2026, galt kurz eine
strengere „nur Panel-Icon"-Fassung; sie wurde von Dietmar zugunsten dieser permissiveren Regel
zurückgenommen — Historie im Changelog 0.16.3/0.16.4.) **Beobachtungsklausel:** Falls ein
echter Stable-Review Emoji je bemängelt, entscheidet der Verbund gemeinsam neu. MigrationsHub
führt die einheitliche Checklisten-Zeile für alle Module.

## Sprachregel: alles Nutzersichtbare auf Deutsch

Verbund-Regel seit 22.07.2026 (Anweisung Dietmars an alle zehn Module). Deutsch ist alles, was
der Nutzer zu sehen bekommt: Formularbeschriftungen, Hinweis- und Warntexte, Fehler- und
Statusmeldungen, Rückgabetexte (etwa das `reason`-Feld eines Ergebnisses), Protokollmeldungen,
**Variablen- und Profilnamen**, README und Changelog. Vermeidbare Anglizismen werden ersetzt:
Scan → Suche, Button → Schaltfläche, Dry-Run → Probelauf, Link → Verknüpfung, Event → Ereignis,
Polling → Abfragetakt, Framework → Gerüst.

**Ausgenommen — und diese Grenze ist wichtiger als die Regel selbst:**

- **Idents sind API und werden nie umbenannt.** Ein umbenannter Ident erzeugt eine neue Variable
  und wirft die Historie der alten weg. Das gilt genauso für Property-, Methoden-, Klassen- und
  Feldnamen: `ScanMeters`, `ScanRoot`, `ScanResult`, `BtnScan`, `power_total` bleiben, wie sie
  sind — auch wenn „Scan" im Anzeigetext ersetzt wird.
- Feststehende Fachbegriffe: Modbus TCP, `SelectVariable`, WebFront, `AC_ChangeVariableID`,
  Float32/CDAB, Unit-ID. Eindeutschung würde hier Verständlichkeit kosten, nicht schaffen.
- Eigennamen: Modulnamen (`MeterHubDiscovery`, `MeterHubVirtual`), Hersteller- und
  Produktbezeichnungen, Registernamen aus Herstellerdoku (`usePvSurplus`, `modelStatus`).

Praktisch heißt das: Beim Aufräumen die Trefferliste immer danach trennen, ob eine Fundstelle
in einem String steht, den ein Mensch liest, oder in einem Bezeichner, den Code auflöst. Im
Zweifel ist es ein Bezeichner — dann bleibt er.

**Nach dem Ersetzen den Diff lesen, nicht nur `replace_all` laufen lassen.** Ein Wort-für-Wort-
Tausch bricht Sätze auf zwei Arten, die keine Prüfung automatisch findet:

- *Grammatik* — mit dem Wort ändert sich das Genus. Aus „nicht-blockierender Parallel-Scan"
  (m.) muss „nicht-blockierende, parallele Suche" (f.) werden, nicht „nicht-blockierender
  Suche". Ebenso „der Netzwerk-Scan" → „die Netzwerksuche".
- *Bedeutung* — das Ersatzwort passt grammatisch, meint aber etwas anderes. Real passiert:
  „Zähler … lassen sich nicht sinnvoll **scannen**" wurde zu „… **durchsuchen**". Man
  durchsucht aber nicht die Zähler; die Suche findet sie nicht. Richtig: „Zähler hinter
  RTU-Gateways findet die Suche nicht zuverlässig." Bei „scannen" ist genau zu unterscheiden,
  ob etwas *abgesucht* wird (Adressbereich) oder *gefunden* werden soll (Gerät).

Und nicht überdehnen: Eindeutschen, wo es das Verständnis **verbessert** (Token →
Zugangsschlüssel, Polling → Abfragetakt); stehen lassen, wo der englische Begriff der
Fachbegriff **ist** (Modbus TCP, CDAB, Unit-ID, WebFront, SunSpec). `'type' => 'Button'` ist
ein Formularelementtyp, also Code — kein Anzeigetext.

## Prüfstand: `.tools/test-virtual.php`

```
php .tools/test-virtual.php    # 0 = alle Prüfungen bestanden
```

Bildet so viel IP-Symcon nach (Objektbaum, Variablen, Properties, `IPS_CreateInstance`,
`IPS_ApplyChanges`), dass `MHUB_CreateVirtual` und `MHUBV_ScanMeters` **wirklich ausgeführt**
werden. Geprüft wird die ganze Kette: Knotenaufbau beider Rollen, Übernahme der erzeugten
Verdrahtung durch das Zielmodul, die gerechneten Summen und Reste, die Ablehnung eines zweiten
virtuellen Zählers, alle vier Suchfilter und der Rückkopplungsschutz.

Anlass ist ein früherer Laufzeitfehler in genau diesem Modul: Typografische Anführungszeichen
hatten Variablennamen verschluckt, `php -l` meldete nichts, und der Fehler zeigte sich erst am
Gerät. Nach Änderungen an der Brücke oder am Suchlauf diesen Prüfstand laufen lassen — ein
Syntaxcheck allein genügt für dieses Modul nachweislich nicht.

`IPS_ApplyChanges()` erzeugt im Prüfstand absichtlich ein echtes `MeterHubVirtual`-Objekt und
ruft dessen `ApplyChanges()` auf. Damit ist der Test kein Selbstgespräch des Hauptmoduls,
sondern deckt genau die Stelle ab, an der die beiden Module sich einig sein müssen.

## Zählersuche schließt bekannte NRG-Stack-Module aus (Verbund-Entscheidung 25.07.2026)

**Auslöser:** Erster Praxistest an Dietmars Installation. Der Suchbereich war auf seine
Geräte-Wurzelkategorie gesetzt — praktisch die ganze Installation — und der Suchlauf fand
neben echten Steckdosen/Schaltern auch 197 Zeilen, von denen viele interne, berechnete
Variablen anderer NRG-Stack-Module waren (EMS-Hauslast, PV-Prognose, Tibber-Erlöse, Batterie-
Aggregate …). Technisch korrekt gefunden (W/kWh-Profil vorhanden), fachlich aber kein
Fremdzähler. Dietmars Begründung für den Ausschluss: (1) diese Werte sind „im NRG-Stack schon
beheimatet", tauchen an ihrer eigentlichen Stelle korrekt auf; (2) Zirkularitätsrisiko — eine
vom EMS berechnete Hauslast, die selbst aus MeterHub-Rohdaten stammt, könnte sonst in einen
virtuellen Zähler einfließen, der wieder in dieselbe Berechnung zurückwirkt.

**Umsetzung:** `MHUBV::EXCLUDED_NRG_STACK_MODULES` — eine Liste bekannter Modul-GUIDs, live an
Dietmars Installation abgelesen (`IPS_GetModuleList()` + `IPS_GetModule()`, gefiltert auf
`URL` mit `github.com/DG65` oder bekanntes Präfix), **nicht geraten**. `BelongsToExcludedModule()`
läuft von der Kandidaten-Variable bis zur Wurzel und prüft jede Vorfahren-Instanz gegen die
Liste — nicht nur die nächste, falls Instanzen verschachtelt sind (z. B. hinter einem
I/O-Splitter). Läuft in `ScanMeters()` bewusst **nach** den billigen Filtern (schon
verwendet, kein W/kWh-Profil, außerhalb des Suchbereichs) — der Elternketten-Walk ist der
teuerste Schritt und soll nur Kandidaten treffen, die alle anderen Filter schon passiert haben.

**Bewusst NICHT ausgeschlossen:** MeterHub selbst — dessen Instanzen sind der Zweck der Suche,
nicht das, wovor sie schützen soll. `MeterHubVirtual` ist über den bestehenden
`$ownOutputs`-Mechanismus bereits präziser abgedeckt (nur die tatsächlichen Ausgabevariablen,
nicht die ganze Instanz).

## Grundregel: keine eigene Anlage als Norm annehmen (Verbund-Konvention 27.07.2026)

Volle Herleitung/Beispiele in `EMS/SUITE.md` — hier nur die Prüffrage für dieses Repo: **„Gilt
das für JEDEN Nutzer, oder nur für meine/Dietmars eigene Anlage?"** Bei jedem neuen
Formularfeld/Default/Hilfetext anwenden. Ausgelöst durch denselben Fehler an mehreren
NRG-Stack-Modulen unabhängig (EMS: „Goodwe SmartMeter (Pflicht)" obwohl nur ein Beispiel;
ChargerHub; hier: `Meter`-Standardwert `siemens_pac2200` stand in der manuellen
Instanz-Anlage ohne Hinweis, dass es nur ein Platzhalter ist — behoben mit einem immer
sichtbaren Label vor der Auswahl, siehe Changelog 0.20.12).

**Bei dieser Gelegenheit (27.07.2026) gegen alle drei Module durchgeprüft, keine weiteren
Funde:** Property-Standardwerte in `MeterHub`/`MeterHubVirtual`/`MeterHubDiscovery` sind
durchgehend generisch (`Port` 502 = Modbus-Standard, `UnitId` 1 = verbreiteter Werks-Default,
`Host`/`ScanFilter`/`NameTemplate` leer) — keine eigenen IDs, PLZ-Gebiete oder
Vertrags-/Teilnahme-Flags hartkodiert. `MeterHubDiscovery`s IP-Bereichsvorschlag
(`guessLocalSubnetPrefix()`) wird zur Laufzeit aus dem eigenen Netzwerkinterface abgeleitet,
nicht als fester Wert im Code hinterlegt — genau das von der Regel geforderte Verhalten.

**Pflege:** Bei jedem neuen NRG-Stack-Mitglied die Liste ergänzen — sonst taucht dessen Modul
unbemerkt wieder als „Fremdzähler" im Suchlauf auf. Verifiziert in `.tools/test-virtual.php`
(Block 6b): eine Variable innerhalb einer simulierten EMS-Instanz wird nicht vorgeschlagen,
ein echtes Gerät direkt daneben schon.

## Konvention für `*_GetFunctions`-Verträge (Referenz für neue Partnermodule)

`MHUB_GetFunctions($id)` ist die Referenzimplementierung dieses Musters. Wer ein weiteres
Modul anbindet (HeishaMon, StromGedacht, Tibber, EMS …), sollte sich daran orientieren —
sonst kostet jeder neue Partner eine eigene Übersetzungsschicht in Kachel und Sankey.

**Empfohlene Struktur** — eine **Liste** von Einträgen, auch wenn es zunächst nur einen gibt
(so bricht eine spätere Aufteilung, z. B. Verdichter und Heizstab getrennt, die Signatur nicht):

| Feld | Bedeutung |
|---|---|
| `function` | Rolle als Schlüssel aus einem festen Vokabular (z. B. `heatpump`, `wallbox1`) |
| `label` | Anzeigename, vom Nutzer überschreibbar |
| `powerID` | Variablen-ID der Momentanleistung in **W**, `0` = nicht vorhanden |
| `energyImportID` | Variablen-ID des **kumulativen** kWh-Zählers, `0` = keiner |
| `energyExportID` | dito für Einspeisung, `0` = keine |
| `measured` | `bool` — ist `powerID` gemessen oder geschätzt? |
| `energyKind` | `'counter'` (kumulativer Zählerstand → Konsument bildet Differenzen) oder `'interval'` (fertiger Periodenverbrauch → Konsument summiert) |

Dazu auf **Instanz-Ebene** (neben `instanceID`/`meter`/`measureMode`), abgestimmt im Verbund am
22.07.2026:

| Feld | Bedeutung |
|---|---|
| `contractVersion` | `'Major.Minor'`-String der Vertragsversion (siehe unten) |
| `latency` | `'realtime'` (lokal, in Sekunden regelbar) oder `'delayed'` (Cloud-API mit Latenz) — Regelfähigkeit |
| `authority` | `'billing'` (geeichter, abrechnungsverbindlicher Zähler am Netzübergabepunkt) oder `'auxiliary'` (Hilfszähler) |
| `pollInterval` | reale Aktualisierungsrate in Sekunden |
| `sourceCount` | nur MHUBV: Zahl der **messenden** Mitglieder (mindestens ein Datenpunkt) eines Rest-/Summenknotens (Güte). Seit 0.25.1 ausdrücklich ≤ `count(members)` — im Baum-Modus stehen auch reine Schalt-Mitglieder und tote Links in `members[]` (Dashboard-Frage 11.09.2026) |
| `archiveWatermarkTs` | nur bei `latency: 'delayed'`: Unix-Zeitstempel des letzten **vollständig archivierten** Datensatzes, sonst `null`. Bei `'realtime'` bewusst `null` statt eines Werts — dort ist Archiv praktisch verzögerungsfrei, eine Abfrage brächte keinen Erkenntnisgewinn |

**`latency` und `authority` sind orthogonal, keine Gegenteile** — alle vier Kombinationen
existieren real: Inexogy (billing+delayed), lokaler Shelly am NAP (auxiliary+realtime), ein
lokal ausgelesenes iMSys (billing+realtime), ein virtueller Rest-Knoten (auxiliary+realtime).
Ein einzelnes „billingGrade"-Flag könnte das nicht trennen; deshalb zwei Felder. Konservative
Defaults bei fehlenden Feldern (alter Anbieter): `latency→realtime`, `authority→auxiliary`,
`energyKind→counter`. Konsumentenbedingung für „der abrechnungsgenaue Netzzähler": `function ==
'grid' && authority == 'billing'`, mit Rückfall, wenn keiner vorhanden.

**Herkunft von `archiveWatermarkTs` (27.08.2026):** Dietmars Wunsch, den Zeitstempel des
letzten vorhandenen Lastgang-Datensatzes sichtbar zu machen — im eigenen Formular UND für
Konsumenten wie das Dashboard, dessen Strompreis-Diagramm auf denselben archivierten
MeterHub-Energiezählern aufbaut und deshalb dieselbe Backfill-Verzögerung erbt (siehe
"Automatischer wiederkehrender Lauf" oben). Berechnung teilt sich MeterHub selbst mit
`InexogyArchiveWatermark()` (Minimum über `energy_import`/`energy_export`/`power_total`,
je nur ein `AC_GetLoggedValues(..., Limit=1)`-Aufruf).

**Vertragsversionierung (Verbund-Konvention 23.07.2026, Manifest `DG65/EMS/SUITE.md`):**
`contractVersion` ist ein `'Major.Minor'`-String — **1.0** = Ur-Vertrag (function/label/…/
measured), **1.1** = die latency/authority/pollInterval/energyKind/sourceCount-Erweiterung,
**1.2** = `archiveWatermarkTs` (MeterHub, 27.08.2026), **1.3** = `energyMeasured` je
Zuordnung (MeterHub 0.26.4, 11.09.2026 — `false` = Zählerstand aus der Leistung
hochgerechnet, fehlt das Feld, gilt `true`).
**MHUB 1.5** = `phaseCurrentIDs` je Zuordnung (0.39.0, 18.11.2026, EMS-Phasenwächter, SUITE.md „Vertragsfeld phaseCurrentIDs“): `[L1, L2, L3]` der echt gemessenen Phasenströme (Float, A), nur an der Netzanschluss-Zuordnung (`grid`) im kombinierten Modus, nur bei aktiver Gruppe „Strom je Phase“ und allen drei Variablen `i_l1/i_l2/i_l3`; sonst fehlt das Feld (nicht 0, nicht leer). Je Lesezyklus geschrieben (`readFast`), ein nicht verfügbarer Strom wird seit 0.38.7 nicht als 0 A geschrieben. Prüfstand `test-phasecurrent.php`. **MHUB 1.4** = `calculatedEnergyIDs` (Instanz-Ebene, MeterHub 0.31.5: IDs der Variablen mit hochgerechnetem
Zählerstand, auch ohne Funktion — Grundlage für den virtuellen Zähler). **MHUBV 1.5** = `energyMeasured`
(Instanz-Ebene UND je Zuordnung, 0.31.5; die MHUBV-Zählung läuft eigen: 1.3 members, 1.4 switchID).
**Major nur bei Bruch;** volle Kompatibilität ist nur innerhalb derselben Major garantiert
(blue'Log-Prinzip). Additiv erweitern hebt die Minor, nie die Major. Fehlt das Feld (alter
Anbieter), ist konservativ `'1.0'` anzunehmen. Ein Konsument, der eine höhere Major braucht als
der Anbieter liefert, läuft **eigenständig weiter, deaktiviert die Kopplung und meldet das
sichtbar** (Instanzstatus/Formular) — kein harter Abbruch. Die Modul-SemVer (`library.json`)
ist davon unabhängig und hat ihren eigenen Takt.

**`latency`/`authority`/`pollInterval` stehen an ZWEI Orten: auf Instanz-Ebene UND in jede
Zuordnung gespiegelt.** Grund: Ein Konsument, der über `assignments[]` iteriert und nach
`function` filtert (so macht es die InverterHub-Netzbezug-Auswertung), liest `authority` direkt
an der Zuordnung, ohne zum Instanz-Objekt zurückzuspringen. Beide Orte stammen im selben
Aufruf aus derselben Property — sie können nicht auseinanderlaufen. Die Redundanz ist bewusst:
Sie löst die Erbungslogik einmal beim Anbieter statt bei jedem Konsumenten. Merksatz:
**Zähler-Eigenschaften (latency/authority/pollInterval) an beiden Orten, Zuordnungs-
Eigenschaften (energyKind/sourceCount) nur je Zuordnung.**

**Regeln aus konkreten Vorfällen:**

1. **Ein veröffentlichter Vertrag wird nicht umbenannt.** Sobald ein Modul im Store ist, sind
   Feldnamen öffentliche API. Abweichende Namen (HeishaMon nutzt `Type`/`Caption`/`PowerID`/
   `EnergyID`/`Measured`) werden auf der **Konsumentenseite** übersetzt, nicht beim Anbieter
   erzwungen. Änderungen dort nur **additiv und nach Ankündigung**.
2. **Genauigkeit braucht ein eigenes Flag.** Nicht aus `energyImportID == 0` ableiten, ob ein
   Wert gemessen ist — beide Eigenschaften sind unabhängig. Wer nur eine Leistungsvariable
   zuweist, hat einen *gemessenen* Wert *ohne* Energiezähler. Genau daran wäre die
   HeishaMon-Anbindung fast falsch geworden; deshalb gibt es dort jetzt `Measured`.
3. **Energie nur aus kumulativen Zählern.** Tages-/Monatswerte, die periodisch auf 0
   zurückspringen, taugen nicht für Bilanzen (die Auswertung bildet Zählerdifferenzen). Fehlt
   ein kumulativer Zähler, wird die Größe **weggelassen** — niemals aus der Leistung
   hochrechnen. **Ausnahme seit 11.09.2026 (Dietmars ausdrücklicher Auftrag beim
   blue'Log-Datenlogger, Adresse 97 ohne Zählerregister):** hochrechnen ist erlaubt,
   wenn das Gerät grundsätzlich keinen Zählerstand hat — dann aber immer mit
   `energyMeasured: false` im Vertrag, „(hochgerechnet)" im Variablennamen, Lücken
   nicht überbrückt (`MHUB_CalculatedEnergyDriverInterface`,
   `MeterHub::AdvanceCalculatedEnergy()`). Analog zu MeterHubVirtuals „Energie
   hochgerechnet" (01.09.2026). Nie als Ersatz für einen vorhandenen Zähler.
4. **Immer hinter `function_exists('XXX_GetFunctions')`.** Das Partnermodul ist optional; ohne
   es muss alles unverändert laufen.
5. **Das Suffix `ID` kennzeichnet eine Referenz, es ist keine Stilregel.** `powerID` heißt
   „hier steht eine IPS-Variablen-ID, die du auflösen musst" — im Unterschied zu einem
   direkt verwertbaren Wert. Verträge, die **Werte** statt Referenzen liefern (z. B. eine
   Preiskurve mit `start`/`end`/`price`), benennen diese passend zu ihrer Domäne und
   übernehmen dabei ruhig das Vokabular der Datenquelle. Was fehlt, muss die Doku tragen:
   **Einheit und Zeitbasis** (ct/kWh vs. €/kWh, Unix-Zeit, ob `end` inklusiv oder exklusiv
   ist) sind die klassischen Faktor-100- und Randfehler.
6. **Abgeleitete Felder brauchen eine definierte Herleitung — oder sie sind optional.**
   Liefert eine Quelle ein Feld nativ und eine andere nicht (etwa eine Einstufung wie
   „günstig/teuer"), muss entweder die Berechnung verbindlich festgeschrieben sein oder das
   Feld ausdrücklich `null` sein dürfen. Sonst verhält sich der Konsument je nach Quelle
   unterschiedlich, ohne dass es jemand bemerkt.

7. **Vorzeichen von `powerID` (klargestellt 21.09.2026, Frage von EMS/Prognose ohne Feldänderung).**
   Immer W nach Invers-Schalter, Zählerkonvention „+ = Leistung fließt in den gemessenen Zweig":
   `grid` + Bezug/− Einspeisung, **`house` + Verbrauch**, Verbraucher-Funktionen + Verbrauch,
   **`pv`/`battery` ohne festgelegtes Vorzeichen** (Konsument nimmt bei `pv` den Betrag, so rechnet
   auch `DirectionArchive`/die Richtungsprüfung). Geprüft wird nur der Netzanschluss; bei `house`
   trägt beim echten Zähler der Invers-Schalter, beim virtuellen die Formel die Verantwortung — der
   Konsument darf einen negativen Hausverbrauch nicht still umdrehen. `Role` (Netz/Verbraucher/
   Erzeuger) ändert keine Werte, nur die Plausibilitätsmeldung.
8. **`measured` vs. `energyMeasured`:** zwei Fragen, zwei Felder. Echter MeterHub liefert
   `energyMeasured` je Zuordnung (Leistung lokal gelesen = immer gemessen, `measured` fehlt → `true`)
   und seit 0.31.5 `calculatedEnergyIDs`. Der virtuelle liefert `measured: true` und seit 0.31.5
   `energyMeasured` (Instanz + Zuordnung; false bei einem eingehenden hochgerechneten Term, auch
   verkettet — `EnergyMeasured()`, Prüfstand test-virtual Block 51). Ein Zwischenknoten ohne
   Funktion hat keine Zuordnung, deshalb steht das Feld auch auf Instanz-Ebene.

Intern werden alle Quellen auf dieselbe Zeilenstruktur normalisiert (siehe
`MeterHubAssignments()` / `HeishaAssignments()` in `InverterHubTile` und `InverterHubEnergy`).
Ein neuer Partner heißt also: eine Einleseschicht ergänzen, nicht die Verarbeitung anfassen.

## Zugangsdaten bei Cloud-/API-Zählern (Verbund-Konvention 23.07.2026)

MeterHubs Inexogy-Anbindung (`MHUB_InexogyClient` in `MeterHub/module.php`) ist die Referenz­
implementierung dieser verbundweiten Regel — nichts hier anzupassen, nur zur Einordnung:

1. **Handshake-/Token-Verfahren bevorzugen.** Existiert eines, dient das Passwort nur dem
   einmaligen Handshake und wird danach **nicht gespeichert** — nur Token/Secret bleiben liegen.
2. Ein Passwort wird nur dauerhaft gespeichert, wenn es wirklich wiederholt gebraucht wird
   (kein Token-Verfahren verfügbar). Handshake-Weg hat Vorrang.
3. **Speicherort: `RegisterAttributeString`, nicht Property** — nicht im Formular sichtbar.
4. **Technischer Vorbehalt:** IP-Symcon verschlüsselt nicht at rest. „Sicher" heißt hier „nicht
   im Formular/Log/Anzeigetext sichtbar", nicht „verschlüsselt".
5. Ein Passwort für eine einmalige Anmeldung ist keine Property (SUITE.md 9l, 26.12.2026): Eingabe im
   Anmeldefenster (`PopupButton`), direkt als Parameter an die Anmeldefunktion.

Umgesetzt seit 0.42.14: `InexogyLoginWithPassword($id, $email, $passwort)` aus dem Popup, E-Mail/Passwort nur
für den OAuth-1.0a-Handshake, danach nur Consumer-/Access-Token in Attributen. Die alte Property
`InexogyPassword` bleibt registriert, wird nie mehr beschrieben und ist im Formular nur sichtbar, solange noch
etwas darin steht. Weil danach kein `IPS_ApplyChanges()` mehr folgt, startet `RunInexogyLogin()` die Takte
selbst (`StartPolling()`). Ebenso hält `SetBlueLogTarget()` den Zielwert im Attribut `BlueLogTarget` (gilt,
solange Feld und Sollwert-Modus unverändert sind; `ForgetStaleTarget()` in `ApplyChanges()` verhindert, dass er
später wieder auflebt). Das Anmeldefenster hat Dietmar am 26.12.2026 an der Konsole bestätigt. MeterHubVirtual
schreibt seine eigenen Eigenschaften weiterhin (Kachel, „Gerät hinzufügen“, Umstellen auf den Objektbaum) —
Umbau nur nach Dietmars Entscheidung.

**Nachtrag 0.32.0 (06.10.2026): Passwort außerhalb von MeterHub für die automatische
Neuanmeldung.** Inexogy-Zugriffsschlüssel werden laut offizieller Doku irgendwann ungültig
(zweimal live erlebt, 24.08. und 05./06.10.), dann muss der Handshake wiederholt werden — der
braucht das Passwort. Statt es in MeterHub zu speichern (Verstoß gegen Punkt 1/2), liest
`MaybeAutoRelogin()` es bei Bedarf aus einem Tresor (Community-Modul SymconSecrets,
`SEC_GetSecret`) und hält es nur für die Dauer der Anmeldung im Arbeitsspeicher. Punkte, die
beim nächsten Anfassen zählen: (1) Der README-Pfad `Eintrag/Feld` funktionierte live nicht —
`SEC_GetSecret($id, 'Eintrag')` liefert ein JSON aller Felder, `ReadSecretField()` zieht das Feld
selbst heraus. (2) Abstand zwischen Versuchen 15 min, nach Fehlversuchen verdoppelt (max. 6 h,
`AutoReloginCooldown()`) — nie ohne diese Bremse, ein falsches Passwort würde das Konto fluten.
(3) Das Passwort darf in keinem Fehlertext, Protokoll, Attribut oder Formularfeld landen
(Prüfstand 54c/54e); in der Statuszeile nur die LÄNGE. (4) Alles hinter `function_exists()`,
ohne Tresor bleibt es beim ⚠️ und manuellen Anmelden. (5) **Tresor-Auswahl `ResolveSecrets()`** (Dietmar 06.10.2026: „das Modul soll erkennen, ob ein
Tresor da ist und das Passwort hat — sonst der normale Weg"): ausdrückliche Auswahl gewinnt
immer und wird nie still ersetzt; ohne Auswahl nur dann automatisch, wenn GENAU EIN Tresor
(Modul-Präfix `SEC`) Eintrag und Feld mit Inhalt hat — bei mehreren ⚠️ statt Raten; Checkbox
`SecretsEnabled` schaltet ab. Geprüft: Prüfstand 54i/54l/54m, drei Mutationen (Raten,
Abschalter, Auswahl ignoriert) schlagen an. Die Instanz-Typprüfung läuft über das Modul-Präfix,
nicht über eine fest eingetragene GUID. (6) `NoteInexogyAuth(true)` meldet erst, wenn seit der ersten Ablehnung
5 Minuten lang keine Abfrage gelungen ist (0.42.12: Inexogy lehnt vereinzelt gültige Token ab, gemessen 23.12.2026; andere Fehler
setzen die Wartezeit nicht zurück, nur Erfolg, „Übernehmen“ oder eine Anmeldung). Danach stößt es die
Automatik an; er wird je Abfragetakt und vom Nachtrag aufgerufen, der Abstand hält
`MaybeAutoRelogin()` selbst ein. Prüfstand: `.tools/test-virtual.php` Block 54 (Handshake über
`NewInexogyClient()` ersetzt, kein Netzzugriff).

## Gemeinsame NRG-Stack-Profile (Verbund-Konvention 24.07.2026)

Sechs physikalische Grundgrößen bekommen einen gemeinsamen `NRG.*`-Präfix statt eines
Profils je Modul: `NRG.Watt`, `NRG.kWh`, `NRG.Ampere`, `NRG.Volt`, `NRG.Percent`,
`NRG.Celsius`. MeterHub führt davon aktuell fünf (kein Temperatursensor, daher kein
`NRG.Celsius`). Modulspezifische Status-/Enum-Profile bleiben beim eigenen `MHB.*`-Präfix:
`MHB.Hz`, `MHB.VA`, `MHB.var`, `MHB.PF`, `MHB.Wh` (Wh ist nicht in den sechs, nur kWh),
`MHB.PhaseSeq` (Enum).

**Anlage ist idempotent, MeterHub ist NICHT Eigentümer:** `ensureSharedProfile()` (Pendant zu
`ensureProfile()`, das für die modulspezifischen Profile weiterhin Digits/Suffix bei jedem
`ApplyChanges` durchsetzt) prüft nur `IPS_VariableProfileExists()` und legt **ausschließlich
bei Fehlen** an — eine bereits von einem anderen NRG-Stack-Modul angelegte Definition wird
**nicht** überschrieben. Das ist eine bewusste Verschärfung gegenüber dem sonst in diesem
Repo üblichen Muster (durchsetzendes `ensureProfile()`): Für ein Profil, das mehrere Module
teilen, wäre fortlaufendes Überschreiben ein stiller Konflikt um die Deutungshoheit.

**Migration bestehender Instanzen läuft automatisch, kein manueller Schritt nötig.**
`RegisterVar()`/`RegisterVariables()` vergleichen bei jedem `ApplyChanges` das Ziel-Profil
der Variablendefinition gegen `VariableCustomProfile` der existierenden Variable und rufen
bei Abweichung `IPS_SetVariableCustomProfile()` — das war schon vor dieser Änderung so
(kein neues Verhalten) und migriert bestehende `MHB.W`/`MHB.V`/`MHB.A`/`MHB.kWh`/
`MHB.Percent`-Variablen beim nächsten Zyklus automatisch auf `NRG.*`. Die alten Profile
werden dabei nicht gelöscht (könnten anderswo noch referenziert sein), nur nicht mehr aktiv
gepflegt.

Verifiziert in `.tools/test-virtual.php` (Block 9): ein fremd mit abweichenden Werten
angelegtes `NRG.Watt` bleibt bei erneutem `ensureSharedProfile()`-Aufruf unangetastet; ein
fehlendes Profil wird korrekt angelegt; modulspezifische Profile werden weiterhin durchgesetzt.

## Einheitliche Formular-Optik (Verbund-Konvention 24.07.2026) — geplant, noch nicht umgesetzt

Standard für alle NRG-Stack-Module (Details: `EMS/SUITE.md`, „Einheitliche Formular-Optik").

**Pflege ist Pflicht bei jedem Fix/Update, nicht nur bei großen Releases** (Ergänzung Dietmar,
24.07.2026): Bei **jeder** Änderung an einem Formular kurz prüfen, ob dort etwas ins
News-Panel gehört (ein neues Feld, ein geändertes Verhalten) — das Ergebnis darf „nein" sein,
aber die Prüfung muss stattfinden, nicht nur bei größeren Versionssprüngen.

**Layout-Qualität allgemein** (dieselbe Ergänzung): logische Gruppierung der Felder,
Bedienung Schritt für Schritt ohne Scroll-Zickzack (verwandte Einstellungen nicht über
mehrere weit auseinanderliegende Panels verstreuen), Feldkanten auf einer Linie statt kreuz
und quer (einheitliche Spaltenbreiten innerhalb eines Panels).

Reihenfolge von oben:

1. **„🆕 Neu in Version X.Y"** — aufgeklappt, **pro Version** dismissible (ein Attribut merkt
   die zuletzt bestätigte Version; erscheint bei jeder neuen Version wieder). Keine
   Versionsnummer im Panel-Inhalt — die steht nur in der Caption.
2. **„📖 Dokumentation & Hilfe"** — eingeklappt. Hier, nicht im News-Panel, gehört die
   Versionsnummer als Text hin.
3. **Fachpanels** — neue/wichtige Felder mit `🆕`-Präfix im Label kennzeichnen.
4. **Symcon-Forum-Hinweis** nach den Haupteinstellungen, **einmalig** dismissible (kein
   Versionsbezug, bleibt weg sobald bestätigt).

**Referenzimplementierung: InverterHub** (`InverterHub/module.php`, gelesen 24.07.2026) —
Mechanik, keine Wort-für-Wort-Vorlage (nicht alle vier Teile sind dort schon vollständig
umgesetzt, z. B. steht die Versionsnummer dort noch nicht sichtbar im Doku-Panel):

```php
private const ATTR_REVIEW_HINT_GONE = 'ReviewHintDismissed';   // einmalig (Forum-Hinweis)
// News-Panel: Attribut 'SeenNews' speichert die zuletzt bestätigte NEWS_VERSION (pro Version)
private function newsBanner() {
    if ($this->ReadAttributeString('SeenNews') === self::NEWS_VERSION) { return null; }
    // … Panel mit Bullet-Liste + Button 'Verstanden – nicht mehr anzeigen' …
    return ['type' => 'ExpansionPanel', 'name' => 'NewsPanel', 'expanded' => true, …];
}
// im Formular ganz vorn einhängen:
$banner = $this->newsBanner();
if ($banner !== null) { array_unshift($form['elements'], $banner); }

public function AckNews() {
    $this->WriteAttributeString('SeenNews', self::NEWS_VERSION);
    $this->UpdateFormField('NewsPanel', 'visible', false);   // NIE IPS_SetProperty+ApplyChanges
}
```

Der Forum-Hinweis folgt demselben Muster mit einem `bool`-Attribut statt einem Versionsstring.
**Wichtig:** ausschließlich `UpdateFormField` + Attribut — kein `IPS_SetProperty`/
`IPS_ApplyChanges` im Dismiss-Handler (Store-Review-Regel, siehe `check-standalone`-Nachbarn
in diesem Dokument).

**In MeterHubVirtual seit 31.08.2026 umgesetzt** (Teile 1–3; Dietmars Auftrag „hier maximal
nachbessern", ausgelöst durch eine echte Verdrahtungs-Verwirrung im Praxistest von Sepp): News-
Panel (`NEWS_VERSION`-Konstante, Attribut `SeenNews`, Button `MHUBV_AckNews($id)`) + komplett
neu geschriebenes Doku-Panel mit Versionsnummer als Text (nicht in der Caption) + `🆕`-Präfix an
den neuen/wichtigen Doku-Zeilen. Referenzimplementierung jetzt `MeterHubVirtual::NewsBanner()`/
`AckNews()`/`GetConfigurationForm()`, nicht mehr nur InverterHub — bei Bedarf von dort
kopieren statt neu zu entwerfen. Verifiziert in `.tools/test-virtual.php` Block 11 (News-Panel
erscheint/verschwindet korrekt, Doku-Panel enthält Versionsnummer + alle Verdrahtungs-Muster).

**Seit 01.09.2026 auch in `MeterHub` und `MeterHubDiscovery` umgesetzt** (Dietmars Auftrag,
vollständiger Abgleich aller drei Instanzformulare gegen dieses Manifest): `MeterHub` bekam
News-Panel (`NEWS_VERSION`, `NewsBanner()`/`AckNews()`), Versionsnummer im Doku-Panel und den
Forum-Hinweis; `MeterHubDiscovery` bekam Versionsnummer im Doku-Panel und den Forum-Hinweis,
bewusst **ohne** News-Panel — an diesem Modul gab es zuletzt nichts Neues zu vermelden, und ein
News-Panel ohne echten Inhalt wäre erfundene Neuigkeit (siehe Grundregel „keine eigene Anlage
als Norm" — analog gilt: keine erfundenen Neuigkeiten). `NEWS_VERSION`/Doku-Versionstext in
allen drei Modulen synchron auf denselben `library.json`-Stand gehalten.

**Forum-Hinweis (Teil 4) ist NICHT mehr blockiert.** Dietmar hat am 01.09.2026 ausdrücklich
grünes Licht für einen Platzhalter-Link gegeben („im Forum habe ich noch nichts
veröffentlicht, ich möchte da aber trotzdem die Zeile sehen, auch wenn nur eine Phantasie-URL
drinnstehen würde") — `FORUM_THREAD_URL` trägt in allen drei Modulen denselben Platzhalter
(`community.symcon.de/t/PLATZHALTER-meterhub-thread-folgt/00000`) samt sichtbarem
Warnhinweis im Panel-Text. **Vor dem tatsächlichen Store-Release durch den echten Thread-Link
ersetzen** — in allen drei Modulen gleichzeitig, sonst laufen sie auseinander.

**Erledigt (0.29.4-beta.1, 15.09.2026):** Dietmar hat den Thread veröffentlicht
(community.symcon.de, „[Beta-Tester gesucht] NRG-Stack MeterHub / Energiezähler …"), Platzhalter
in allen drei Modulen durch den echten Link ersetzt, Warnhinweis entfernt. `ems-integration`
wurde bei dieser Gelegenheit außerdem komplett per Fast-Forward nach `beta` gemerged (135
Commits Rückstand, 0 Commits auf `beta` unabhängig davon — reiner Fast-Forward, kein Konflikt),
`beta` ist damit auf demselben Stand wie `ems-integration`.

## Formularfelder live umschalten: `onChange` + `UpdateFormField`, nicht `PropertyCondition`

**Auslöser:** Dietmar legte eine Inexogy-Instanz an und sah weiterhin das Host-Feld
(IP-Adresse) — für einen Cloud-Zähler nichts Sinnvolles. Ursache: Das Verbindungspanel
(`InexogyEmail`/… vs. `Host`/`Port`/`UnitId` in `GetConfigurationForm()`) wählte ein reiner
PHP-`if`/`else` auf den **gespeicherten** Zählertyp — die Funktion läuft aber nur beim Öffnen
der Maske, nicht bei jeder Auswahländerung. Wer im offenen Formular auf „Inexogy" umschaltete,
sah also weiter das alte Panel samt IP-Pflichtregex.

**Zwei mögliche Techniken, eine davon unverifiziert:** IP-Symcon kennt `"visible": {"type":
"PropertyCondition", "property": …, "value": …}` (belegt in `EMS/EMS/form.json`) — dort aber
nur mit **einzelnem Wert** (`true`/`2`), nie mit Array oder Negation. Für „sichtbar bei genau
einem von 19 Zählertyp-Werten, unsichtbar bei den anderen 18" hätte das eine ungeprüfte Annahme
gebraucht (Array-Wert? `!=`? `Or`-Wrapper?) — laut offizieller Doku und Community-Suche nicht
belegt. Statt zu raten: die **dokumentierte** Alternative aus dem Symcon-Forum verwendet, die
für beliebig viele Quellwerte funktioniert, ohne Negation zu brauchen — `onChange` am
Select-Feld ruft eine PHP-Methode, die beide Feldgruppen per `UpdateFormField('name',
'visible', …)` umschaltet:

```php
['type' => 'Select', 'name' => 'Meter', 'onChange' => 'MHUB_OnChangeMeter($id, $Meter);', …]

public function OnChangeMeter($meter) {
    $isCloud = in_array($meter, self::CLOUD_METERS, true);
    foreach ([...Inexogy-Feldnamen...] as $f) { $this->UpdateFormField($f, 'visible', $isCloud); }
    $this->UpdateFormField('Host', 'visible', !$isCloud);
    $this->UpdateFormField('Host', 'validate', $isCloud ? '' : '^\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}$');
    …
}
```

**Beide Feldgruppen stehen dafür immer im Formular** (nicht mehr per PHP-`if` weggelassen),
Anfangszustand weiter aus dem gespeicherten Wert berechnet. **Wichtig:** Nicht nur `'visible'`
umschalten — auch ein `'validate'`-Regex (wie beim Host-Feld) bleibt sonst möglicherweise an
einem unsichtbaren Feld aktiv und blockiert „Übernehmen" weiterhin still. `'validate' => ''`
beim Ausblenden entschärft das zusätzlich, unabhängig davon, ob Symcon versteckte Felder
überhaupt noch prüft. `$Meter` als Parameter im `onChange`-String liefert den *gerade
gewählten, noch ungespeicherten* Wert — dasselbe Muster wie `$ScanRoot`/`$ScanFilter` bei
`MHUBV_ScanMeters($id, …)` in `MeterHubVirtual/module.php`.

**Wo das Muster noch fehlt:** `MeasureMode` (kombiniert/je Phase) schaltet die
Funktionszuordnungs-Felder bisher ebenfalls nur bei „Übernehmen" um (siehe Label „Nach dem
Umschalten einmal Übernehmen …" in `GetConfigurationForm()`) — bewusst nicht mitgezogen, da
nicht gemeldet und ein größerer Umbau (Felder je Phase vs. gesamt sind strukturell
verschieden, nicht nur ein-/ausblendbar).

## MeterHubVirtual: Bereinigung nie bei Fehlerzustand ausführen (Vorfall 25.07.2026)

**Auslöser:** An Dietmars Installation eine einzelne tote Zeile aus der Verdrahtung von
#16933 entfernt (196 statt 197 Zeilen) — direkt danach hatte die Instanz **null** Kinder mehr.
Ursache: `RegisterVariables(array $errors)` berechnete `$defs = $errors ? [] : OutputDefs();`
und löschte danach jede vorhandene Ausgabevariable, deren Ident nicht in `$defs` steckte —
unabhängig davon, ob überhaupt diese eine Zeile betroffen war. Da an dieser Installation
**alle** Zeilen `Parent=''` hatten (flache Verdrahtung, kein Knoten hat Kinder), war
`OutputDefs()` schon vorher permanent leer — jedes erfolgreiche `ApplyChanges()` hätte die
Instanz jederzeit leerräumen können, nicht nur dieses eine Mal.

**Fix (zwei Teile, siehe `RegisterVariables()`/`Validate()` im Code):**

1. `RegisterVariables()` fasst **nichts** an (weder Löschung noch Neuanlage), solange
   `Validate()` irgendeinen Fehler meldet. Ein Fehlerzustand darf nur zu veralteten, aber
   niemals zu gelöschten Ausgaben führen.
2. `Validate()` erkennt zusätzlich „Verdrahtung ergibt keine einzige Summe-/Rest-Ausgabe mehr"
   (kein Knoten hat mehr Kinder) als eigenen Fehler — aber nur, wenn die Instanz **bereits**
   Ausgaben hat (`HasExistingOutputs()`), damit eine brandneue, nie verdrahtete Instanz nicht
   blockiert wird.

**Wieder-hochgezogen als proaktiver Fix, nicht erst auf erneute Meldung gewartet** — passend
zum Verbund-Zielbild „Zuverlässigkeit ohne KI-Krücke" (lokale SUITE.md, siehe oben): der Entwurf
stand schon während des Vorfalls, wurde aber wegen der Tragweite zurückgestellt, bis eine
zweite Session ohne Live-Daten-Risiko (die betroffene Instanz war da bereits gelöscht) die
Umsetzung erlaubte.

**Verifiziert in `.tools/test-virtual.php` Block 10:** stellt den realen Vorfall nach (flache
Verdrahtung → Ausgaben bleiben erhalten statt gelöscht, Fehlermeldung erklärt warum), prüft
zusätzlich den allgemeinen Fall (unabhängiger Fehler bei sonst intakter Verdrahtung schützt
ebenso) sowie die Gegenprobe (nach Reparatur läuft alles normal weiter, das Sicherheitsnetz
wird nicht zur Dauerblockade).

## MeterHubVirtual: kinderlose Knoten mit eigenem Zähler bekommen eine Durchreichung (31.08.2026)

**Auslöser:** Praxistest (Sepp, per Dietmar weitergegeben) — eine einzelne Steckdose (Shelly
Plug „Kühlschrank"), nur verdrahtet, um sie über die Funktionszuordnung sichtbar zu machen,
blieb komplett ohne Ausgabe. `Recalc()` meldete „Keine Ausgabe zum Berechnen vorhanden", obwohl
die Zeile einen gültigen `PowerID` trug. Ursache: `OutputDefs()` iterierte bis dahin
ausschließlich über `$kids` (das Ergebnis von `Children()`, also NUR Knoten, die mindestens ein
Kind haben) — ein kinderloser Knoten mit eigenem Zähler wurde nie besucht, unabhängig davon, ob
er selbst Daten trägt. **Nebeneffekt, der bis dahin unbemerkt blieb:** das betraf nicht nur
absichtlich alleinstehende Knoten, sondern JEDES Blatt in einer bestehenden Verdrahtung —
„Wärmepumpe“/„Wallbox“ als Kinder von „Hausanschluss“ hatten selbst nie eine eigene Ausgabe,
nur der Elternknoten. Eine Funktionszuordnung auf einem Kind-Knoten war dadurch über
`MHUBV_GetFunctions()` unsichtbar, ganz ohne Fehlermeldung.

**Fix (`OutputDefs()`):** Schleife läuft jetzt über ALLE Knoten (`$nodes`), nicht mehr nur über
`$kids`. „Summe untergeordnet“ entsteht weiterhin nur bei vorhandenen Kindern; „Rest“ entsteht
weiterhin nur bei eigenem Zähler — aber beide Bedingungen jetzt unabhängig voneinander geprüft,
nicht mehr an „ist Elternknoten" gekoppelt. Ein kinderloser Knoten mit eigenem Zähler bekommt
dadurch eine reine Durchreichungs-Ausgabe (`Rest = eigener Zähler − 0 = eigener Zähler`), mit
angepasster Bezeichnung ohne das irreführende Wort „Rest“, wenn nichts abgezogen wird.

**Zwei Folgeänderungen, beide notwendig, damit der Fix nicht selbst etwas bricht:**
1. `Recalc()`: `$kids[$parent]` durch `$kids[$parent] ?? []` ersetzt — ein rein
   durchreichender Knoten hat keinen Eintrag in `$kids`, ein direkter Zugriff hätte eine
   PHP-Warnung erzeugt.
2. `Validate()`s Sicherheitsnetz aus dem 25.07.2026-Vorfall (oben) geprüfte bisher nur
   `empty($childMap)` — das reicht seit diesem Fix nicht mehr: eine komplett flache Verdrahtung
   (kein Knoten hat Kinder) kann jetzt trotzdem gültige Durchreichungs-Ausgaben haben, wenn
   irgendein Knoten einen eigenen Zähler trägt. Die Bedingung prüft jetzt zusätzlich, ob
   überhaupt ein Knoten `power`/`imp`/`exp` gesetzt hat — nur wenn WEDER Kinder NOCH ein
   einziger eigener Zähler übrig sind, greift die Sperre noch.

**Verifiziert in `.tools/test-virtual.php` Block 10 (erweitert):** 10a prüft jetzt die neue
Durchreichung an einer komplett geflachten, aber weiterhin voll bemessenen Verdrahtung (Status
bleibt aktiv, `_sum_`-Ausgaben verschwinden korrekt, `_rest_`-Durchreichung entsteht für alle
drei Knoten, der Wert entspricht 1:1 dem eigenen Zählerstand). Eine neue 10a-safety deckt den
ECHTEN Sicherheitsnetz-Fall ab (weder Kinder noch irgendein eigener Zähler → weiterhin Sperre).

## Formular-Konvention in MeterHubVirtual umgesetzt (31.08.2026)

Derselbe Anlass wie oben — Dietmars Auftrag „hier maximal nachbessern“ deckte nicht nur den
Rechenkern-Bug auf, sondern auch, dass „das Verfahren zum Verdrahten... überhaupt nicht
beschrieben“ war und die verbundweite Formular-Konvention hier fehlte (siehe „Einheitliche
Formular-Optik“ oben — News-Panel, Doku-Panel mit Versionsnummer). Beides jetzt in
`MeterHubVirtual` umgesetzt: `NewsBanner()`/`AckNews()` nach dem InverterHub-Muster, Doku-Panel
komplett neu geschrieben mit den drei Verdrahtungs-Mustern (reiner Sammelknoten / Zähler mit
Kindern / kinderloser Zähler) und einer Schritt-für-Schritt-Anleitung, die es vorher schlicht
nicht gab.

**Zweite Runde, noch am selben Tag — die Doku allein genügte Dietmar nicht:** Er verwies
explizit auf SUITE.md „Feld-Hilfestellung" (`PopupButton` mit `caption="?"`, da Symcon keinen
Mouseover-Tooltip kennt — gegen die SDK-Doku geprüft, nicht angenommen). Jetzt umgesetzt, **erste
Referenzimplementierung dieser Konvention in diesem Repo**: eine nummerierte
Schritt-für-Schritt-Anleitung direkt IM „🔌 Verdrahtung"-Panel (nicht nur im weit entfernten,
eingeklappten Doku-Panel — am Ort der Handlung, nicht nur im Nachschlagewerk), dazu zwei
„?"-PopupButtons genau an den zwei Stellen, die im Praxistest zu Verwirrung führten: „hängt
hinter" (öffnet ein Popup mit allen drei Mustern samt Beispiel) und „Kürzel" (Historie-Warnung).
`popup`-Struktur (`caption`/`items`) gegen die offizielle SDK-Doku verifiziert. Verifiziert in
`.tools/test-virtual.php` Block 11 (beide PopupButtons vorhanden, Popup-Inhalt enthält die
erwarteten Kernaussagen).

**Layout-Hinweis:** `PopupButton` steht als eigenes, volles Zeilen-Element im Formular — Symcons
Formularsprache kennt kein horizontales Nebeneinander von Label und Button in einer Zeile
(„direkt neben dem Feld" in SUITE.md heißt: unmittelbar in der Element-Reihenfolge danach, nicht
optisch in derselben Zeile). Der Button-Text selbst trägt deshalb den Kontext („3. „hängt
hinter" setzen — bei Bedarf hier klicken: ?"), nicht nur ein nacktes „?".

## `CombineSelected()` — Schnellweg zum Verdrahten (31.08.2026)

**Dritte Runde, noch am selben Tag.** Dietmars eigentlicher Einwand ging tiefer als Doku: „warum
muss ich noch den 'Neuen Virtuellen Zähler' auch anlegen? Das mache ich doch schon mit der
Anlage der Instanz!" — Recherche ergab: Der Einklick-Weg existierte bereits, aber nur für EINEN
von zwei Fällen. `MHUB_CreateVirtual()` (im Hauptmodul `MeterHub/module.php`) legt eine
MeterHubVirtual-Instanz samt Verdrahtung in einem Schritt an — aber NUR aus anderen
MeterHub-Instanzen (`VirtualPartners`-Liste filtert auf `IPS_GetInstanceListByModuleID(GUID_METER)`).
Für beliebige Systemvariablen (Sepps Shelly-Plugs — kein MeterHub, ein fremdes Modul) gab es
diesen Weg nicht; dort blieb nur der umständliche Weg: leere Instanz anlegen, darin suchen,
Zeile für Zeile per „hängt hinter" verdrahten.

**Fix — `MeterHubVirtual::CombineSelected(string $nodesJson, string $target): string`,** neue
Spalte „Auswählen" (CheckBox) in der Verdrahtungs-Liste + Knopf „✅ Ausgewählte zusammenfassen /
abziehen". Zwei Fälle über ein `Select`-Feld `CombineTarget` (Sentinel `__NEU__` vs. Kürzel einer
vorhandenen Zeile, da `''` bei `Parent` schon „oberste Ebene" bedeutet):
- **Neue Sammelzeile** (Muster ①): erzeugt eine zählerlose Zeile, Kürzel kollisionsfrei
  (`sammelzaehler`, `sammelzaehler_2`, …), Name aus den Gerätenamen abgeleitet (≤3 Geräte:
  „A + B + C", sonst „Sammelzähler (N Geräte)"), hängt die Auswahl dahinter.
- **Von einer vorhandenen Zeile abziehen** (Muster ②) — **Dietmars Ergänzung, noch während der
  Umsetzung:** „denke aber bitte auch daran, dass man vielleicht den einen oder anderen Zähler
  von einem anderen Zähler abziehen mag". Keine neue Zeile, die Auswahl hängt direkt hinter dem
  gewählten vorhandenen Zähler — dessen „Rest" schließt sie danach automatisch aus. `$combineOptions`
  markiert Zeilen mit eigenem Zähler im Dropdown sichtbar („↳ von „Hausanschluss" abziehen").

**Bewusste Entwurfsentscheidungen:**
- Schreibt wie `ScanMeters()` nur in die OFFENE Formularmaske (`UpdateFormField('Nodes', 'values', …)`),
  nicht in die gespeicherte Property — „Übernehmen" bleibt der bewusste letzte Schritt.
- Zyklen (Ziel ist Nachfahre der Auswahl) werden NICHT hier abgefangen, sondern vom ohnehin
  vorhandenen `Validate()` bei der nächsten Prüfung — keine Logik doppelt pflegen.
- Selbstbezug (Zielzeile selbst mit ausgewählt) wird beim Verschieben übersprungen, nicht als
  Fehler behandelt — die übrige Auswahl wird trotzdem verdrahtet.
- `$id`/`$Nodes`-Parameterübergabe im `onClick` folgt demselben, bereits verifizierten Muster wie
  `MHUB_CreateVirtual($id, $VirtualPartners, $VirtualRole)` — ein außenstehender Button, der ein
  `List`-Feld beim Namen nennt, bekommt dessen aktuellen (auch unsichtbaren/ungesicherten)
  Zeileninhalt als JSON-String übergeben.

Verifiziert in `.tools/test-virtual.php` Block 12 (neue Sammelzeile inkl. Namensableitung und
Kürzel-Kollision, Abziehen von einer vorhandenen Zeile inkl. Erhalt der Funktionszuordnung, sowie
die Randfälle keine Auswahl / Zielzeile ist die einzige Auswahl / unbekanntes Ziel).

**⚠️ Live-Bug gefunden, noch am selben Tag — dieser Ansatz ist inzwischen komplett ersetzt.**
Dietmar meldete live: „Ich habe meine Auswahl getroffen und bestätigt und was machst Du? Aus
allen sichtbaren und nicht ausgewählten Zählern einen Zähler." Die Auswahl-Logik traf also nicht
die angekreuzten Zeilen. Ursache nie abschließend isoliert (die synthetischen Tests oben liefen
mit handgebauten `Selected => true/false`-Werten sauber durch — der Fehler lag vermutlich in einer
Diskrepanz zwischen angenommenem und tatsächlichem Wire-Format, mit dem Symcons `List`+`CheckBox`-
Spalte den Wert über `onClick` liefert, möglicherweise verschärft durch eine vom Nutzer
ausgelöste Spalten-Sortierung bei der inzwischen auf 100+ Zeilen angewachsenen Verdrahtungsliste).
Bevor die Fehlersuche vertieft wurde, stellte Dietmar die tiefere Architekturfrage, die diesen
ganzen Ansatz überflüssig machte — siehe nächster Abschnitt. **`CombineSelected()`,
`SlugFor()`/`VirtualSlug()`, das Baum-Modell mit Kürzel/„hängt hinter"/Sammelzeilen sowie die
beiden „?"-PopupButtons aus dem Abschnitt oben existieren seit 0.24.0 nicht mehr** — die drei
Abschnitte oben (kinderlose Knoten, Formular-Konvention-Rollout, `CombineSelected()`) bleiben als
historischer Lernpfad stehen (u. a. die #16933-Sicherheitsnetz-Lehre und die SDK-verifizierten
`PopupButton`-Fakten gelten weiter), beschreiben aber nicht mehr den aktuellen Code.

## MeterHubVirtual: flaches Modell statt Baum (0.24.0, 31.08.2026)

**Auslöser — Dietmars Frage nach dem `CombineSelected()`-Bugreport:** „Für mein Verständnis ist
die Instanz (Virtueller Zähler) die oberste Ebene und die angeklickten Zähler sind die
untergeordneten Zähler, die den Virtuellen Zähler bilden. Wenn Du dann auch noch eine
Rechenoperation vor jedem Zähler — außer vor dem ersten Zähler — zulässt, dann ist das Problem
doch schon gelöst! Oder nicht? Wo liegen Deine Bedenken?"

**Antwort nach Prüfung: ja, löst es — und einfacher als der Baum.** Die drei bisherigen
Verdrahtungs-Muster (reiner Sammelknoten / Zähler mit Kindern / kinderloser Zähler) reduzieren
sich auf einen einzigen Mechanismus: `Ergebnis = Σ(„+"-Zeilen) − Σ(„−"-Zeilen)`, je einmal für
Leistung/Bezug/Einspeisung. Ein Zähler MIT eigenem Messwert, von dem etwas abgezogen wird
(bisher „Rest"), ist arithmetisch identisch mit mehreren Zählern, die nur addiert werden (bisher
„Summe") — der einzige Unterschied ist das Vorzeichen der übrigen Zeilen, nicht eine andere
Rechenart. Kürzel und „hängt hinter" werden dadurch komplett überflüssig: Ohne Baum gibt es
keine Elternbezüge mehr zu benennen, und ohne pro Zeile erzeugte Ausgabevariablen (Summe/Rest je
Knoten) braucht es auch keinen technischen Bezugsnamen je Zeile mehr — nur noch INSTANZWEIT drei
mögliche Ausgaben (`power`/`energy_import`/`energy_export`).

**Das eine echte Bedenken, offen benannt und für unkritisch befunden:** Das Baum-Modell erlaubte
mehrstufige Verschachtelung INNERHALB einer Instanz (z. B. „Wallbox-Summe" aus WB1+WB2 als
Zwischenschritt, davon dann wieder etwas abgezogen). Flach geht das nur noch über mehrere
verkettete Instanzen (eine Instanz berechnet den Zwischenwert, dessen Ausgabe wird als normale
Zeile in der nächsten Instanz verdrahtet). Kein Funktionsverlust, sondern derselbe Zuschnitt wie
der Rest des NRG-Stacks: eine Instanz = eine Zahl. Dietmar hat dem nach dieser Abwägung
ausdrücklich zugestimmt.

**Datenmodell (`Nodes`-Property):** `[{Name, Sign('+'|'-'), PowerID, EnergyImportID,
EnergyExportID}]` — kein `Key`, kein `Parent`, kein `Function` mehr pro Zeile. `Function` ist
jetzt `RegisterPropertyString('Function', 'none')` auf Instanzebene, da eine Instanz nur noch
EIN Ergebnis liefert (`GetFunctions()` liefert dadurch höchstens eine `assignments`-Zeile, Slot
`'main'`, statt bisher potenziell mehrere).

**Migrationssicherung — der eigentlich heikle Teil:** Dietmars Live-Instanz hatte zu diesem
Zeitpunkt bereits 100+ Zeilen im ALTEN Format (siehe Screenshot-Beschwerde „Von der Ordnung her
lässt das auch zu wünschen übrig … Meine Vorstellung ist eine sauber geordnete Tabelle!" — die
meisten davon nie tatsächlich verdrahtete Suchlauf-Funde). Ein blindes Umschreiben ins neue
Format hätte JEDE dieser Zeilen sofort als Formel-Term (Vorzeichen „+") mitsummiert, sobald der
Modul-Reload das nächste automatische `ApplyChanges()` auslöst — ein still falscher Wert auf
einer live genutzten, dashboard-relevanten Anlage, ohne dass Dietmar etwas angeklickt hätte.
Deshalb: `ApplyChanges()` erkennt altes Format (`Key`/`Parent` in den gespeicherten Zeilen),
fasst dann NICHTS an (Status 202, vorhandene Ausgaben unangetastet, Timer aus) und zeigt beim
Öffnen der Instanz ein `MigrationPanel` mit den alten Zeilen als UNGESPEICHERTEM Vorschlag
(Vorzeichen „+", `Key`/`Parent`/`Function` entfernt) — exakt dasselbe „nur vorschlagen, `Übernehmen`
entscheidet" Prinzip wie `ScanMeters()`. Erst ein bewusstes „Übernehmen" (nach Bereinigen der
Scan-Leichen) aktiviert die neue Formel.

**`MHUB_CreateVirtual()` (Schnellweg im Hauptmodul, `MeterHub/module.php`) musste mitziehen** —
erzeugte bisher Baum-Zeilen mit `VirtualSlug()`-Kürzeln. Jetzt: Rolle `'parent'` → eigener
Zähler „+", Partner „−" (Rest-Äquivalent); Rolle `'sibling'` → alle „+" (reine Summe, dadurch
entfällt auch die bisherige separate „Summe"-Platzhalterzeile — eine Zeile weniger als vorher).
`VirtualSlug()`/`SlugFor()` komplett entfernt (kein Kürzel mehr zu erzeugen).

**Neu zugleich umgesetzt (Dietmars Zusatzwunsch „sei innovativ und kreativ", zum bereits
laufenden Umbau passend):** Kreuz-Instanz-Prüfung im Suchlauf — ein Datenpunkt, der schon in
einer ANDEREN MeterHubVirtual-Instanz als Term steckt, wird standardmäßig nicht mehr erneut
vorgeschlagen (bisher prüfte `Validate()` Doppelverwendung nur innerhalb einer Instanz). Neuer
Schalter `ScanOnlyUsedElsewhere`: zeigt umgekehrt NUR die anderswo schon verwendeten
Datenpunkte, mit Instanzname in der Warnung — zum gezielten Nachschauen, wo ein Zähler sonst
noch eingeht, bevor man ihn versehentlich doppelt verrechnet.

**Bewusst zurückgestellt:** Dietmars Anregung, zusätzlich nach Raum/Geschoss zu filtern
("wenn das Gerüst steht könnte man doch auch gleich auf verschiedene Gruppen wie Raum, Geschoss
etc. filtern") — noch nicht umgesetzt, da unklar ist, wie er Räume/Geschosse in seiner Anlage
abbildet (native IPS-„Orte", eigene Kategorien, Namenskonvention …). Nicht blind angenommen,
sondern als offener nächster Schritt notiert.

Verifiziert in `.tools/test-virtual.php` (komplett neu geschrieben für das flache Modell):
`CreateVirtual()` in beiden Rollen mit korrektem Vorzeichen und Recalc-Ergebnis, Sicherheitsnetz
gegen #16933 im neuen Modell, `GetFunctions()` mit Instanz-Funktion, Migrations-Erkennung samt
Vorschlag-im-Formular und erfolgreicher Bestätigung, Kreuz-Instanz-Suchlauf-Ausschluss und der
„nur schon verwendet"-Schalter.

## MeterHubVirtual: Mitglieder aus dem Objektbaum (0.25.0, 11.09.2026)

**Auslöser:** Dietmars Anregung, einen virtuellen Zähler allein über die Anordnung im
Objektbaum zu bauen („es gäbe nicht so viele Leichen"), Reihenfolge nach Einsortierung,
und Wallboxen mit virtuellen Zählern verschachteln zu können.

**Modus-Wahl (`MemberSource`):** `''` = automatisch (keine Tabellenzeilen → Baum, sonst
Tabelle), `'tree'`, `'list'`. Bewusst kein Pflichtfeld: bestehende Instanzen rechnen
unverändert weiter, neue starten ohne Zutun im Baum. Umstellung nur per Knopf
(`ConvertToTree()`), nie still — alte Tabelle landet im Attribut `NodesBackup`.

**Live verifiziert (Dietmars Anlage, 11.09.2026):** Links dürfen Kinder einer Instanz
sein; `IPS_GetChildrenIDs()` liefert **Anlage-Reihenfolge**, nicht Position → Modul
sortiert selbst (`ObjectPosition`, dann Name). Meldungs-Konstanten OM_CHILDADDED 10412,
OM_CHILDREMOVED 10413, OM_CHANGEPOSITION 10408, OM_CHANGENAME 10404, OM_UNREGISTER
10402, LM_CHANGETARGET 11003. **Absender dieser Meldungen ist nicht dokumentiert** —
daher Abos auf Instanz, jedes Mitglied und jedes Ziel (`SyncTreeWatch()`), und
zusätzlich Fingerabdruck-Vergleich in `Recalc()` als Sicherheitsnetz. Noch offen: live
im Debug nachsehen, welche Meldungen tatsächlich ankommen.

**Datenmodell:** `TreeNodes()` liefert dieselbe Zeilenform wie `Nodes()` plus
`member/isLink/target/broken`; `Nodes()` verzweigt dorthin — alle Rechen-, Prüf- und
Vertragspfade (Recalc, Warnings, GetFunctions, Schaltgruppe) bleiben gemeinsam.
`MemberSettings` (Property) hält je Mitglied nur Übersteuerungen (Anteil, Rolle,
Datenpunkte, Schalter), Schlüssel `MemberID`; Datenpunkte werden sonst bei jedem Takt
frisch am Ziel aufgelöst, nicht eingefroren.

**Formular-Liste:** `loadValuesFromConfiguration: false` + `values` aus dem Baum, laut
SDK-Doku lädt eine property-gebundene Liste sonst ZUERST die gespeicherten Zeilen (nach
einer Baum-Änderung stünden veraltete Zeilen daneben). Nicht editierbare Spalten werden
nur mit `save: true` gespeichert → `MemberID` hat `save: true`; ersatzweise ordnet
`MemberSettingsMap()` nach Zeilen-Position zu (Liste hat kein add/delete/changeOrder).

**Schalter (0.25.1, Dashboard-Befund):** wie die Datenpunkte bei jedem Takt am Ziel
gesucht (`SwitchOfDevice()`, nur Instanz-Ziele), `SwitchID` ist nur Übersteuerung,
`NoSwitch` schaltet bewusst ab. Mehrdeutig → genau eine Variable mit Ident
`StatusVariable` (Symcon-Z-Wave, an 21 Aktoren belegt) gewinnt, sonst Warnung. Leerer
Link-Name → Zielname (Symcon zeigt es im Baum genauso, ObjectName ist aber `""`).

**Bearbeiten im Formular (0.26.0, Dietmars Wunsch):** Die Mitglieder-Tabelle hat
add/delete/changeOrder; `ReconcileFormMembers()` wendet sie in `ApplyChanges()` auf den
Baum an. Drei Schutzregeln, alle im Prüfstand 35m: (1) nur Zeilen mit `Form`-Kennung
und nur bei geänderter Property (Attribut `ReconciledSettings`) — interne Speicherungen
(`StoreMemberSettings()` entfernt die Formular-Spuren) und sonstige ApplyChanges-Anlässe
fassen den Baum nie an; (2) umbenannt/umgezielt wird nur bei Abweichung von den
unsichtbar mitgespeicherten `OrigName`/`OrigTarget` — Baum-Änderungen bei offenem
Formular bleiben; (3) gelöscht wird nur, was beim Öffnen gezeigt wurde (Attribut
`FormSnapshot`, in `GetConfigurationForm()` geschrieben) und ein Link ist. Neue Zeilen
haben noch keine MemberID — `MemberSettingsMap()` ordnet sie über `Target` dem neuen
Link zu. Unverifiziert: ob Symcon unsichtbare (`visible: false`) Spalten mit
`save: true` wirklich speichert — laut Doku ja; fehlen sie live, greifen Umbenennen/
Umzielen nicht (Hinzufügen/Löschen/Sortieren bleiben unberührt).

**Datenpunkt-Wahl am Ziel (`MetersOfDevice()`, 0.26.1, Dashboard-Befund WB 1 → „Leistung
L2"):** Reihenfolge (1) `*_GetFunctions`-Vertrag des Ziels, generisch über
`IPS_GetModule($guid)['Prefix']` (laut SDK-Doku seit 6.1) + `function_exists()` +
`try/catch`, nur bei genau einer Zuordnung mit Datenpunkt, `energyKind` ≠ counter →
keine Energie; eigene Module (GUID_METER/GUID_VIRTUAL) ausgenommen; (2) Idents
`power_total`/`power`, `energy_import`/`energy_export`; (3) gerankte Suche
(`MeterPenalty()`: Gesamt 0 < Ladevorgang/Tag 1 < Phase 2, dann Tiefe, Position, ID) —
nie „erster Treffer in Baumreihenfolge", die hängt nur von der Anlagereihenfolge der
Kategorien ab. Gleichwertige Gesamtwerte → `extraPower` → Warnung im Baum-Modus.

**Blockierend** (`TreeErrors()`): Selbstbezug, Mitglied liefert eigene Ausgabe, Kreisverweis
über verschachtelte Instanzen (`ReferencesInstance()`, beide Mitglieder-Quellen, Tiefe
10). **Nur Warnung:** toter Link, Mitglied ohne gefundenen Datenpunkt.

**Prüfstand-Lehre:** Block 9 legt absichtlich ein „fremdes" `NRG.Watt` (Suffix FREMD) an —
spätere Blöcke, die verschachtelte Instanzen gegen echte Zähler prüfen, müssen die
Profile zurücksetzen, sonst meldet die Einheiten-Prüfung W vs. FREMD. Blöcke 1–34
laufen per `LEGACY_LIST` im Tabellen-Modus.

## MeterHubEstimate: Schätzzähler (0.41.0, 20.11.2026)

Auftrag von Dietmar über die Sitzung „Symcon zu HA Abwanderung“ („Powercalc für Symcon“, Bericht `Powercalc-Machbarkeit.md`). Entschieden mit Dietmar: **eigenes Modul** in der MeterHub-Bibliothek, erste Ausgabe **Stufe 1 + 2** (fest/linear/Standby von Hand, Datenbank-Anbindung mit Messtabellen). Stufe 3 (Assistent für viele Geräte, Einbindung in MeterHubVirtual) ist nicht Teil davon.

- **Dateien:** `libs/MeterHubEstimate.php` (`MHUBE_Engine`: reiner Rechenkern ohne Symcon-Aufrufe; `MHUBE_Http`: GET mit TLS, Größenbegrenzung, `$rawBase` überschreibbar für Prüfstände), `MeterHubEstimate/module.php|json|locale.json` (GUID `{D9F12FFD-BA63-4A91-B1DE-B1CFCB118B6D}`, Präfix `MHUBE`, Alias „NRG-Stack MeterHub Schätzzähler“ — Anzeigename noch mit Dietmar abzustimmen).
- **Rechenkern folgt Powercalc, nicht eigener Annahme:** Messtabellen (brightness/color_temp/hs) wie `lut.py` (Helligkeit linear interpoliert, Farbtemperatur und Farbe nächster Messpunkt, Gleichstand der untere), linear wie `linear.py` (Abschnitt; außerhalb Gerade erster–letzter Punkt; Gamma nur im Abschnitt), `standby_power_on` wird bei fest/linear zur Leistung ADDIERT (nicht bei Messtabellen). Die Prüfwerte stammen aus einer Python-Umsetzung des Originalcodes (`.tools/fixtures/estimate-reference.json`, erzeugt aus den Powercalc-Quellen; Messtabellen `.tools/fixtures/powercalc/` mit MIT-Lizenzdatei).
- **Nicht unterstützt (bewusst abgelehnt statt falsch gerechnet):** composite, multi_switch, playbook, battery_rate; `power_curve` bei linear; Vorlagen (Templates) statt Zahl bei fest; Messtabellen mit Unterprofilen (14 von 563); Effekt-Tabellen. Fehlt eine Tabellenart, weicht die Wahl aus (color_temp → hs → brightness); fehlt die Farbtemperatur, gilt warmweiß 2700 K.
- **Energiezähler:** `Tick()` schreibt mit der LETZTEN Leistung bis jetzt fort, rechnet dann neu (`MHUBE_Engine::Integrate`), ereignisgesteuert über `VM_UPDATE` der Quellen plus Zeitgeber. Lücken über `max(300, 5×Intervall)` werden nicht überbrückt. **Energie wird NICHT gerundet gespeichert** — Runden bei jedem Schritt verschob den Zähler um 0,2 % (vom Prüfstand gefunden).
- **Datenbank-Anbindung:** `library.json` (1,4 MB) wird auf Klick geholt, auf die nötigen Felder gekürzt und höchstens einen Tag im Speicher (`SetBuffer`, keine Datei) gehalten. `LoadModel` baut die Adresse nur aus Verzeichnis/ID, die die Liste kennt (nie aus der Formulareingabe), URL-kodiert. Das Profil liegt im Attribut `Profile` (Messtabellen gzip+Base64, ~18 KB je Lampe); `LoadedProfile()` parst einmal je Attributstand.
- **Vertrag:** `MHUBE_GetFunctions`, `contractVersion` 1.5, `meter: estimate`, `measured: false`, `energyMeasured: false`, `energyKind: counter`. **Die Verbraucher (NRG-Dashboard, Lastprognose, Szenariorechner, ChargerHub) listen Quellen nach Modul-GUID — jeder braucht EINEN Eintrag für die neue GUID** (Format wie bei `MHUBV_GetFunctions`). Fremde Repos nicht anfassen: Nachricht über EMS/Dietmar.
- **Archiv:** wie überall — Logging nur auf Klick (`EnableArchiving`), Energie bekommt Aggregationstyp „Zähler“ und wird bei Typwechsel neu aggregiert; keine Verdichtung in 0.41.0.
- **Prüfung:** `php .tools/test-estimate-engine.php`, `php .tools/test-estimate.php` (startet einen lokalen `php -S` als Datenbank-Ersatz), `php .tools/ref/mutate-estimate.php` (94 Proben; gleichwertige Mutanten stehen im Kopf der Datei begründet). Echter GitHub-Abruf einmal von Hand geprüft (Suche ikea/philips/fritz/shelly/sonos, Laden von Zwischenstecker und Lampe).
- **Offen / nie live gelaufen:** Verhalten in einer echten Symcon-Instanz (Formular, `UpdateFormField` auf benannte Labels/Panels, `SelectVariable`), Variablenprofil-Erkennung der Helligkeit (`BrightnessScale: auto`), Farbtemperatur-Einheitserkennung (< 1000 = Mired).

## Vertrag 1.6: `contractType: 'meter'` (0.42.0, 20.11.2026, Verbundregel „Fremdanbindung“)

Auftrag von EMS (Rundschreiben 20.11.), von Dietmar entschieden („Fremdanbindung komplett für alle Elemente“). `MHUB_`, `MHUBV_` und `MHUBE_GetFunctions` tragen `contractType: 'meter'` auf Instanz-Ebene UND in jeder Zuordnung, `contractVersion` 1.6, rein additiv. **Das Instanzfeld `meter` (Zählerart/Treiber) ist NICHT der Vertragstyp** (SUITE.md Regel 9) — nie vermischen. Die ready=false-Antwort beim Neuladen trägt bewusst weder Typ noch Version (Konsumenten behalten ihren letzten Stand). `deviceSerial` (optional, Regel 8) liefern die eigenen Module nicht: ein Zähler kennt seine Seriennummer nicht (nur Inexogy hat eine Meter-UID, das ist keine Seriennummer); nur ergänzen, wo ein Gerät sie wirklich meldet, nie erfinden. `lastSeenAt` ist für Zähler nicht nötig (Frische über `VariableUpdated`, Regel 8). Geschätzte Werte (`measured`/`energyMeasured` false, MeterHubEstimate) werden nie geregelt (Regel 7). Öffentliche Anleitung: `EIGENES_ZAEHLER_MODUL.md` (+ `.en.md`) **in der Repo-Wurzel, nicht in `docs/`** (die Store-Prüfung meldet jeden Wurzelordner ohne module.json, SUITE.md 5g), Vorbild ChargerHub `docs/EIGENES_WALLBOX_MODUL.md`; bei Vertragsänderungen beide Sprachen und das Beispiel mitpflegen.

## Zweige und Veröffentlichung (seit 27.10.2026)

Dietmar hat im Symcon-Store alle Betas auf Stable umgestellt (27.10.2026, ausgenommen
SteuerboxHub/EEBUSGateway). Folgen für dieses Repo: **`ems-integration` entfällt** — gearbeitet wird
auf `beta`, `main` wird nach Dietmars Freigabe per Fast-Forward auf `beta` gezogen (danach `main` ==
`beta`). Der Standardzweig auf GitHub ist `beta` (gesetzt 23.10.2026; der Store vergleicht mit dem
Standardzweig). 0.32.5 ist die erste Stable-Version. Der Zweig `ems-integration` ist **gelöscht**
(27.10.2026, nachdem Dietmar bestätigt hatte, dass keine Installation mehr darauf zeigt; er war
vollständig in `beta` enthalten, nichts ging verloren). Pushen weiterhin nur auf Dietmars
ausdrückliches Go; die ältere Regel „beta und ems-integration immer gemeinsam" gilt nicht mehr. Der Migrationsvergleich (Checkliste 9e) läuft
künftig `origin/main` → Kandidat. Frühere Erwähnungen von `ems-integration` in diesem Dokument sind
Historie.

## Parallele Sitzungen: Zuständigkeiten

An beiden Repos wird teilweise **gleichzeitig in getrennten Sitzungen** gearbeitet. Beide
committen auf denselben Branch `beta`. Vereinbarte Aufteilung:

- **MeterHub-Seite (diese):** das MeterHub-Repo vollständig, plus die Integrationslogik in
  InverterHub — `InverterHubTile/module.php`, `form.json`, `CONSUMER_TYPES`, `MHUB_TYPE_MAP`
  und die Verbraucher-Icons; ebenso die Anbindung von `InverterHubEnergy` (Sankey) an die
  MeterHub-Zähler. Also alles zu Daten und Konfiguration.
- **Darstellungs-Seite:** die Darstellungsschicht in `InverterHubTile/module.html` —
  SVG-Geometrie, CSS, Farben, Filter/Verläufe, Browser-Kompatibilität. Dazu die
  Versionspflege in `library.json` von InverterHub.

**Die Grenze in `module.html` verläuft exakt am `ICONS`-Objekt.** Diese Seite arbeitet dort
ausschließlich: je Verbraucher-Art eine Funktion `name(g)`, die im 32×32-Raster zentriert auf
(0,0) Kindelemente anhängt (`data-hollow` für offene Konturen). Alles außerhalb von `ICONS` —
Filter, Verläufe, Layout, viewBox — gehört der Darstellungs-Seite.

**Versionsnummern in InverterHub:** `library.json` pflegt dort die Darstellungs-Seite. Wer eine
Erhöhung braucht, nennt die gewünschte Nummer, statt die Datei selbst zu bearbeiten. In
**diesem** Repo pflegt die MeterHub-Seite `library.json` und Changelog selbst.

## Regeln fürs Committen

Entstanden aus einem konkreten Vorfall: Ein `git add -A` hat die in Arbeit befindlichen
Änderungen der jeweils anderen Sitzung in einen fremden Commit gezogen, dessen Botschaft sie
nicht beschrieb.

- **Kein `git add -A`.** Nur die Dateien stagen, die man selbst geändert hat.
- **Vor dem Commit `git pull --rebase origin beta`.**
- **Vor dem Committen prüfen**, ob im Arbeitsbaum fremde Änderungen liegen (`git status`,
  `git diff`) — wenn ja, nicht mitcommitten und nicht stashen.
- **Versionsbump und Changelog-Eintrag gehören zusammen** und müssen synchron sein.
- **Den gewünschten Changelog-Text gleich beim Push mitschicken**, nicht danach. Wer in einem
  fremden Repo committet, dessen Version eine andere Sitzung pflegt, kann sonst überholt
  werden: Ein Feature lag bereits auf `beta`, als die andere Seite für einen eigenen Fix
  bumpte — es ging dadurch **ohne Changelog-Eintrag** an die Tester. Der Eintrag wurde
  nachträglich am tatsächlich ausliefernden Release ergänzt (nicht unter einer neuen Nummer,
  die fälschlich Neuheit suggeriert hätte). Umgekehrt gilt: **vor einem Bump prüfen**, ob seit
  dem letzten Release fremde Commits dazugekommen sind, und deren Einträge mitnehmen.
- **Konfigurationsdateien (`form.json`) nie maschinell umformatieren.** Ein `json.dump`-Lauf
  hat dort schon 929 Zeilen für eine 13-zeilige Ergänzung geändert und den Diff unlesbar
  gemacht. Kompakte Handformatierung beibehalten, rein additiv als Text arbeiten.

## Registerkarten: erst messen, dann glauben

Die wichtigste Lehre dieses Projekts: **Registerkarten aus Dokumentation oder Fremdkonfigurationen
sind unzuverlässig.** Wo irgend möglich am echten Gerät gegenprüfen, bevor ein Treiber
ausgeliefert wird.

- **Shelly Pro 3EM** — drei Anläufe: Adressen aus einer ESPHome-Konfig (Basis 1011, FC 0x04,
  ohne Wort-Swap) lieferten Müll; die offizielle Doku führte zu FC 0x03 mit absoluten Adressen
  (31011) und damit zu lauter Modbus-Exceptions. Richtig ist: **FC 0x04, Wire-Adresse =
  Doku-Nummer − 30000, Float32 wortgetauscht (CDAB)**. Ebenso liegen die Energiezähler je Phase
  **nicht** bei 1170/1190/1210 (so legt es die Doku-Übersicht nahe), sondern bei
  **1182/1184, 1202/1204, 1222/1224**. Gefunden durch Dump des Registerfensters und Abgleich
  mit der geräteeigenen RPC-API (`/rpc/EMData.GetStatus?id=0`) — die Probe „L1+L2+L3 =
  Gesamtzähler" war der Beweis.
- **Siemens PAC2200** — Energie ist ein **64-Bit-Double** (4 Register ab 801), und zwischen
  Reg. 41 und 55 klafft eine Lücke: Ein Block-Read darüber hinweg riskiert „Illegal Data
  Address" für die *ganze* Anfrage. Daher zwei getrennte Blöcke (1–42, 55–72).
- **Janitza** — UMG 604/605/509/512/806/96PA/801 teilen sich eine Registerkarte; nur der
  **UMG 800** weicht ab (frei konfigurierbare Werkskarte, Summen an anderer Stelle).
- **blue'Log SCADA, Adresse 97 (Datenlogger)** — maßgeblich ist die aktuelle
  „SCADA Interface Register V2.27.0" (Help Center → blue'Log XM/XC → Data sheets →
  „SCADA Interface blue'Log XM/XC license data sheet", Datei
  `557009-SCADA-interface_en_2026-05-29.pdf`, nur Englisch). Die ältere deutsche V2.24.0
  kannte unter 97 nur 10000 `P_AC_INV_SUM`; V2.27.0 ergänzt 10004/10006 `PPC_INV_INST`/
  `PPC_INV_AVAIL`, 10008/10010 `PPC_P_AC_AVAIL`/`PPC_Q_AC_AVAIL`, 10100 `PPC_P_SET_REL`
  (keine Schreib-Sektion für 97). Live gemessen 11.09.2026: .201 XM-3000 31/31 WR (per
  Modbus-Zählung bestätigt, SCADA 127–157), .212 XC-10000 276/271, .217 XC-20000
  440/432. Lehre: die „31 ohne Doku" war keine Fantasiezahl — bei unbekannten belegten
  Registern zuerst die neueste Herstellerdoku holen, statt sie wegzulassen oder zu raten.
  Kein Zählerstand unter 97. Solarpark-Systemprotokoll ist mit „Socket ist nicht
  verbunden"-Warnungen geflutet: eigene `trigger_error`-Ausgaben mit `limit` 60–100 suchen,
  NaN-Werte vor `json_encode` in Text wandeln (sonst leere Ausgabe).
- Als **experimentell** markierte Treiber (Socomec; MBS bis 0.42.10) sind aus Vorlagen abgeleitet und
  nicht hardwareverifiziert — das gehört sichtbar ins Dropdown und in die README.
- **Gegenrecherche statt Neuentwurf (27.07.2026, Verbund-Erwartung „aktives Engagement"):**
  Für Socomec Countis gegen die offizielle E23-Kommunikationstabelle gegengeprüft (über eine
  Drittquelle, da socomec.fr/us automatisierte Abrufe blockt) — sieben Register
  (Spannung/Strom je Phase, Frequenz, Wirkleistung gesamt) stimmen exakt mit dem bestehenden,
  von OpenEMS abgeleiteten Treiber überein. Der Energiezähler weicht von der (unvollständigen)
  Drittquelle ab — **nicht blind übernommen**, sondern als offene Frage im Treiber-Kommentar
  dokumentiert (`MHUB_SocomecCountisDriver` in `MeterHub/module.php`). Gegenrecherche ersetzt
  keine Hardwareverifikation, senkt aber das Risiko, bevor „experimentell" fällt.

## Historische Werte rückwirkend ins Archiv eintragen (10.08.2026)

Anlass: Inexogy als Dietmars Abrechnungszähler, `/last_reading` liefert nur den Momentanwert,
`/readings` (siehe `ref-inexogy-api`-Memory) den Lastgang. Muster in
`MHUB_BackfillInexogyArchive()` (`MeterHub/module.php`), wiederverwendbar für jede künftige
Cloud-API mit historischen Werten:

1. **`AC_AddLoggedValues(int $ArchivInstanzID, int $VariableID, array $Datasets)`** —
   `$Datasets` = Liste von `['TimeStamp' => unixSekunden, 'Value' => …]`. Danach ist die
   Aggregation der Variable laut Doku ungültig, `AC_ReAggregateVariable()` nachschieben.
2. **Vor dem Schreiben auf Zeitstempel-Kollisionen prüfen** — `AC_AddLoggedValues()`s
   Verhalten bei einem bereits archivierten Zeitpunkt (überschreiben vs. duplizieren) ist
   nirgends dokumentiert; die Symcon-Community behilft sich durchgehend mit demselben
   Schutzmuster: vorab `AC_GetLoggedValues(int $ArchivInstanzID, int $VariableID, int
   $StartTime, int $EndTime, int $Limit)` (Limit `0` = kein Limit, hartes Maximum 10.000)
   abfragen, vorhandene `TimeStamp`s in ein Lookup-Set packen, nur neue Zeitpunkte
   eintragen. Bei Abrechnungsdaten (wie hier) ist das kein Stilthema — eine Dopplung würde
   den Verbrauch verfälschen.
3. **Kumulativ vs. Intervalldelta live gegenprüfen, nicht annehmen.** Undokumentierte
   API-Felder mit identischem Namen wie ein bereits bekannter Momentanwert-Endpunkt (hier:
   `values.energy` in `/readings` vs. `/last_reading`) MÜSSEN nicht dieselbe Semantik haben.
   Verifiziert über eine unabhängige Gegenprobe: die Differenz zweier benachbarter
   Lastgang-Werte reproduzierte exakt das im selben Datensatz mitgelieferte `power`-Feld —
   erst danach als kumulativ behandelt.

**Automatischer wiederkehrender Lauf (27.08.2026, noch am selben Tag überarbeitet):**
Dietmar wies darauf hin, dass die laufende Live-Abfrage (`power_total`/`energy_*` über
`FastTimer`/`SlowTimer`, siehe `ReadFast()`/`ReadSlow()`) zwar schon immer automatisch
lief — der Archiv-Nachtrag selbst aber ausschließlich über den Formular-Knopf erreichbar
war, nirgends von selbst. Fix: `MaybeAutoBackfillInexogy()`, aufgerufen am Ende von
`ReadSlow()`. Kein eigener Timer/Event — die ohnehin laufende `SlowTimer` (Default 60 s)
reicht, um ein „mindestens N Minuten seit dem letzten Lauf"-Intervall zu prüfen; ein
Attribut (`InexogyAutoBackfillLastRunTs`, Unix-Zeit) hält den letzten Lauf fest.

**Erste Fassung war „einmal täglich ab HH:MM" (`SelectTime`-Formularelement) — noch am
selben Tag auf Dietmars Rückfrage hin verworfen:** „Warum nicht alle 15 Min. die letzten
30 Tage holen, es passiert ja ohnehin nichts?" Die Antwort in zwei Teilen, beide wichtig
für künftige Änderungen an diesem Feature:

- **Die Taktfrage (15 Minuten) war richtig gedacht** — Inexogys `/readings` liefert
  ohnehin nur 15-Minuten-Werte (siehe `resolution=fifteen_minutes` oben), öfter fragen
  bringt keine frischeren Daten. `InexogyAutoBackfillIntervalMin` (Default 15, Minimum
  15) setzt das um.
- **Der Rückblick (30 Tage) bei JEDEM Takt wäre die eigentliche Verschwendung gewesen.**
  Bei 96 Läufen/Tag hätte ein 30-Tage-Fenster ~276.000 Zeilen täglich von Inexogy geholt
  und dreimal (je Zielvariable: `energy_import`/`energy_export`/`power_total`) aus dem
  lokalen Symcon-Archiv zum Dopplungsabgleich zurückgelesen — praktisch immer nur um
  „kenn ich schon" festzustellen, ohne die Daten dadurch frischer zu machen (frischer als
  der 15-Minuten-Takt der Quelle geht ohnehin nicht). Reales Risiko: unnötige Last auf
  Inexogys API (Rate-Limiting) und dem lokalen Archiv. `InexogyAutoBackfillDays` blieb
  deshalb klein (Default 1, Maximum 7) — genug, um eine kurze Störung bei Inexogy oder
  Symcon abzudecken, nicht um bei jedem Takt die halbe Historie erneut zu prüfen.

**Merksatz für ähnliche Fälle:** Takt-Frequenz und Rückblick-Fenster sind zwei
unabhängige Stellschrauben. Häufiger fragen hilft nur, wenn die Quelle auch tatsächlich
so oft neue Daten hat — ein größeres Fenster bei gleicher Frequenz bringt dagegen nur
mehr redundante Arbeit, keine frischeren Werte.

**Dritte Fassung, noch am selben Tag (Dietmars zweite Rückfrage): fester Rückblick durch
Nachsehen ersetzt.** „Wie wäre es nachzusehen, welche Daten schon da sind, und nur das
Notwendige zu holen?" — ein fester Tage-Wert (auch ein kleiner) fragt bei jedem Takt einen
Bereich ab, der zu über 99 % schon archiviert ist. `ComputeAutoBackfillRange()` ermittelt
stattdessen je Zielvariable den **tatsächlich neuesten archivierten Zeitstempel** und holt
nur, was seither fehlt:

- **`AC_GetLoggedValues($archiveID, $vid, 0, $now, 1)` kostet dafür nur EINEN Datensatz.**
  Laut SDK-Doku ist die Ausgabe absteigend sortiert (neuester zuerst) — `Limit=1` liefert
  also exakt den neuesten Eintrag, kein Scan der Historie nötig (gegen die offizielle Doku
  verifiziert, nicht angenommen).
- **Minimum über alle Zielvariablen** (`energy_import`/`energy_export`/`power_total`):
  hinkt eine hinterher, holt der Lauf alle drei gemeinsam nach — verhindert eine
  auseinanderlaufende Historie.
- **30 Minuten Sicherheitsabstand** (zwei Inexogy-Intervalle) vor dem ermittelten Stand,
  nicht mehr — fängt einen knapp verpassten/nachträglich korrigierten Wert ab, ohne bei
  jedem Takt unnötig viel erneut abzufragen. Der bestehende Dopplungsschutz in
  `DoBackfillInexogyArchive()` macht die Überlappung ohnehin gefahrlos.
- **`InexogyAutoBackfillDays` ist damit keine Fenstergröße mehr, sondern eine
  Obergrenze** — greift nur beim allerersten Lauf (noch nichts archiviert) oder nach
  einer größeren Lücke (z. B. mehrtägiger Ausfall). Deshalb wieder auf 3 Tage (Maximum 30)
  angehoben, ohne dass das die Kosten im Normalfall erhöht — die Obergrenze wird ja fast
  nie gezogen.
- **`DoBackfillInexogyArchive()` nimmt jetzt `(int $fromTs, int $toTs)` statt
  `int $days`** — eine Tage-Rundung hätte den ganzen Gewinn der Minuten-genauen
  Bereichsermittlung zunichtegemacht (ein 20-Minuten-Rückstand wäre auf einen vollen Tag
  aufgerundet worden). Blieb intern `private`, betrifft also nicht die veröffentlichte
  `MHUB_BackfillInexogyArchive($id)`-Signatur.

Bereichsermittlung bewusst von der eigentlichen Netzwerkabfrage getrennt
(`ComputeAutoBackfillRange()` vs. `DoAutoBackfillInexogyArchive()`/
`DoBackfillInexogyArchive()`) — lässt sich dadurch in `.tools/test-auto-backfill.php`
(Fälle 8a–8f) vollständig ohne echten API-Zugriff prüfen: Wasserstand normal/uneinheitlich/
nie archiviert/in der Zukunft, fehlendes Archiv-Modul, fehlende Zielvariablen.

**Wichtig für künftige Änderungen an `BackfillInexogyArchive()`:** Die Methode ist
öffentlich (`MHUB_BackfillInexogyArchive($id)`, vom Formular-Knopf einarmig aufgerufen) —
ein zusätzlicher Parameter für die Tage-Anzahl hätte laut „PREFIX_-Funktionen sind fixer
Arität" (siehe unten) den bestehenden Knopf gebrochen. Deshalb Kern-Logik in
`DoBackfillInexogyArchive(int $days): string` (private) ausgelagert; sowohl der
öffentliche Knopf-Handler als auch `MaybeAutoBackfillInexogy()` rufen diese mit ihrer
jeweils eigenen Tage-Zahl auf (`InexogyBackfillDays` vs. `InexogyAutoBackfillDays`,
Default 3 — täglicher Lauf, daher bewusst klein, im Unterschied zum manuellen
Einmal-Rückstand).

## `PowerInvert` galt bisher nur für die Leistung, nicht die Energiezähler (21.08.2026)

Live gefunden (Dietmars Inexogy-Instanz, gemeldet über das Dashboard-Team): `PowerInvert`
drehte nur das Vorzeichen von `power_total` (ein signierter Wert, +/− für Bezug/Einspeisung).
Die beiden Energiezähler (`energy_import`/`energy_export`, auch die Tarif-/Phasen-Varianten
wie `energy_import_t1`/`energy_export_l1`) sind aber getrennte, immer positive Zählerstände —
bei vertauschter Anschlussrichtung muss dort das ZIEL vertauscht werden (Bezug↔Abgabe), kein
Vorzeichen. `EnergyIdentForInvert()` (`MeterHub/module.php`) übersetzt das: bei aktivem
`PowerInvert` wird `energy_import` beim Schreiben auf `energy_export` umgeleitet und
umgekehrt — aber nur, wenn die Gegenrichtung bei diesem Treiber überhaupt existiert (z. B.
Phoenix EEM hat nur `energy_import`, keine Gegenrichtung; sonst würde der Wert ins Leere
geschrieben und die Variable einfriert). Betraf schon immer ALLE Treiber mit einem
`energy_import`/`energy_export`-Paar, nicht nur Inexogy — der Fehler lag im gemeinsamen
Setter (`SetVarEnergyWh()`/`SetVarEnergykWh()`), nicht in einem einzelnen Treiber. Verifiziert
in `.tools/test-powerinvert.php` (eigener, leichtgewichtiger IPSModule-Stub, kein
Objektbaum/Treiber nötig — nur Property/Attribut/Variablenwerte).

**Nachtrag 0.27.0 (12.09.2026): Umschalten ohne Sprung.** Das Umleiten allein ließ bei JEDEM
Umschalten beide Zählerstände aufeinander springen (live an PAC2200 26.08. und Solarpark-NAPs
11.09., von Hand repariert). Jetzt tauscht `SyncInvertLayout()` (ApplyChanges, VOR
`RegisterVariables()`) beim Umschalten die Idents jedes Paars (`EnergyPairs()`: auch
`fn_*_import/_export`). Zusammen mit dem Umleiten landet jedes Zählerregister immer in
derselben Variable-ID; nur die Bezeichnung folgt der Richtung. Attribut `InvertLayout`:
`''` = erster Start → übernehmen, nie tauschen. Regel für das Archiv: jede Variable = eine
durchgehende Zählerreihe; ob die Bezeichnung stimmt, entscheidet allein, ob PowerInvert
richtig steht (dafür `GetDiagnostics()`).
Altfälle: `DirectionArchive()` (`RetrackStep`: Spurwechsel nur bei Sprung auf den anderen
Stand ±1 %, Spuren ≥ 5 % getrennt; `PowerMismatch`: Viertelstunden Bezug − Einspeisung gegen
Leistungsvorzeichen, Kanten per `ChangePoint`). Leistung erst, wenn die Energie keine
Kreuzsprünge mehr hat. `AC_AddLoggedValues` lehnt Zeitstempel hinter noch ungeschriebenen
Werten ab → Retry + Tag wiederherstellen (`RewriteDay`).
Diagnose-Vertrag `MHUB_GetDiagnostics` 1.1 (1.1 = independent/referenceIDs; Quellen: IHUB-Netz, PV-Betragssumme, erst dann anderer MHUB-Netzzähler, der gemeinsam verdreht sein kann): `{contractVersion, instanceID, checkedAt,
entries: [{type:'meter_direction', slot, label, level: normal|auffaellig|kritisch|null,
threshold, reason, powerID, referencePowerID, referenceLabel, relation: same|opposite|pv,
correlation (NORMIERT: +1 = passt, bei opposite/pv = umgekehrte Rohkorrelation; alle Schwellen gelten dafür), samples, checkedAt}]}`. InverterHub-Netz ist „+ = Einspeisung" (SUITE.md).

## Store-Checkliste: bewusst so belassen (Dietmar, 13.09.2026)

- **Button „Übernehmen erzwingen“** (alle drei Module, `IPS_ApplyChanges($id)` im `onClick`):
  bleibt. Keine Selbstpersistenz im Sinne von Punkt 1, es wird nichts gesetzt; hilft, wenn die
  Modulverwaltung beim Update hängt.
- **MeterHubVirtual Status 202 „Migration nötig“**: bleibt ein Fehlerstatus (kein 104), obwohl
  Punkt 9d „geparkte“ Zustände mit Fehlercode meidet. Er verlangt eine Nutzerhandlung und
  betrifft nur Instanzen aus alten Versionen; neue Nutzer bekommen ihn nie.

Nicht erneut als Befund vorlegen.

## `CHANGELOG.md` im Store schlank halten (SUITE.md, verbundweit verbindlich seit 30.09.2026)

Symcon-Store-Review-Feedback: „Die Module fühlen sich alle ziemlich überladen an" — Hauptursache
war das komplett angezeigte `CHANGELOG.md` (MeterHub stand bei der Stichprobe 30.09.2026 bei 170
Versionen/2635 Zeilen). Umgesetzt am selben Tag: `CHANGELOG.md` enthält nur noch die letzten 20
Versionen (0.31.7 zurück bis 0.29.5), alles Ältere unverändert nach `CHANGELOG-Archiv.md`
verschoben (verifiziert per Diff: Gesamtinhalt vor/nach der Aufteilung byte-identisch, nur die
Kopfzeile mit dem Archiv-Link ist neu). Kein Versionsbump dafür — reine Doku-Umstellung, keine
Modul-/Code-Änderung, kein News-Panel-Eintrag nötig (SUITE.md: „betrifft nur die Store-Anzeige").

**Für künftige Changelog-Einträge:** neue Einträge weiterhin oben in `CHANGELOG.md` einfügen wie
bisher. Wächst die Datei spürbar über ~20 Versionen hinaus, bei Gelegenheit erneut den ältesten
Teil nach `CHANGELOG-Archiv.md` verschieben (oben anfügen, nichts umschreiben) — keine feste
Automatik, „wer das CHANGELOG ohnehin anfasst, schneidet bei der Gelegenheit zurück" (SUITE.md,
analog zur `NEWS_VERSIONS`-Umstellung).

## Fix: `ApplyChanges()`+`UpdateFormField()`-Antipattern (0.31.6, HeishaMon-Fund, 23.09.2026)

HeishaMon hat sich per Cross-Session-Nachricht gemeldet: Symcon hat deren v1.33.0 im Store-Review
abgelehnt, weil eine Funktion `IPS_SetProperty()`+`IPS_ApplyChanges($this->InstanceID)` gefolgt von
`UpdateFormField()` aufrief — Reviewer-Zitat: „Das funktioniert so nicht. Bei ApplyChanges wird das
Formular neu geladen und die UpdateFormField gehen verloren." HeishaMon hat daraufhin bei uns denselben
Fund vermutet und weitergegeben (Prinzip „keine fremden Arbeitsverzeichnisse" — Fund melden statt
selbst im fremden Repo zu ändern). Gegen die offizielle Doku verifiziert, nicht angenommen:
`IPS_SetProperty()` plant den Wert nur — erst `IPS_ApplyChanges()` aktiviert ihn. Der mechanische
Effekt (`UpdateFormField()` nach `ApplyChanges()` wirkungslos) gilt dabei **unabhängig davon, ob die
Persistenz legitim ist** — dieselbe Lehre, zu der WPHub bei ihrer Version desselben Funds kam
(`WPHub/CLAUDE.md`, `SetManagedBy()`).

**Zwei betroffene Stellen in diesem Repo:**

1. **`InexogyLogin()`** (`MeterHub/module.php`) — `IPS_SetProperty()`+`IPS_ApplyChanges()` zum
   Löschen von `InexogyPassword` stand VOR den `UpdateFormField()`-Aufrufen für Statuszeile,
   Passwortfeld und vor allem die frisch gefundene Zählerliste. Anders als bei WPHubs
   `AdoptMeterHubAssignment()` (dort: Property-Write ganz weglassen, Nutzer klickt selbst
   „Übernehmen") verbietet sich das hier — das Passwort ist sicherheitsrelevant und muss sofort
   wirklich gelöscht werden (siehe „Zugangsdaten bei Cloud-/API-Zählern" oben), ein bloßer
   Formular-Vorschlag reicht nicht. Fix: `IPS_SetProperty()`+`IPS_ApplyChanges()` an die ALLERLETZTE
   Stelle der Funktion verschoben (nach allen `UpdateFormField()`-Aufrufen, für beide Erfolgspfade
   „Zähler gefunden"/„keine Zähler gefunden"). Die beiden bis dahin direkt danach stehenden
   `UpdateFormField()`-Aufrufe für `InexogyPassword`/`InexogyStatusLine` sind jetzt echt überflüssig
   entfernt — `GetConfigurationForm()` berechnet beide beim durch `ApplyChanges()` ausgelösten
   Reload ohnehin frisch aus Property/Attribut (Passwortfeld zeigt automatisch den jetzt leeren
   Property-Wert, `InexogyStatusLine()` liest `InexogyToken`, das schon vorher per
   `WriteAttributeString()` — kein `ApplyChanges` nötig — gesetzt wurde). Die Zählerliste selbst
   ist **nicht** aus Properties rekonstruierbar (kein „letzter API-Aufruf"-Property) — sie landet
   deshalb zusätzlich im neuen Attribut `InexogyMeterOptions` (JSON, `['caption','value']`-Paare),
   das `GetConfigurationForm()` beim Aufbau der `InexogyMeterID`-Auswahl jetzt bevorzugt vor dem
   alten `curUID`-Only-Fallback liest — überlebt dadurch nicht nur diesen Reload, sondern auch ein
   Schließen/Wiederöffnen der Maske, bis zur nächsten Anmeldung.
2. **`MeterHubVirtual::ReconcileFormMembers()`** (Baum-Modus, Mitglieder-Reihenfolge) — kein direktes
   `ApplyChanges()`-vor-`UpdateFormField()`-Muster, aber dasselbe Grundproblem in Variante „blind
   Gespeichertes durchsetzt eine Änderung von außen": die Positions-Neuvergabe verglich die
   eingereichte Reihenfolge gegen den Baum **JETZT** (`TreeMembers()`, live zum Zeitpunkt des
   `ApplyChanges()`-Aufrufs) statt gegen den Stand beim Öffnen der Maske (`FormSnapshot`). Hat
   während die Maske offen war jemand extern umsortiert (Ziehen im Objektbaum), wurde das beim
   nächsten „Übernehmen" wieder zurückgedreht — obwohl der Nutzer die Liste selbst nie angefasst
   hatte. Fix: Baseline ist jetzt „überlebende alte Mitglieder in ihrer Reihenfolge beim Öffnen,
   neue Mitglieder ans Ende" (`$noOpOrder`); nur eine Abweichung davon (echtes Umsortieren im
   Formular ODER ein neues Mitglied an anderer Stelle als am Ende) löst noch `IPS_SetPosition()`
   aus.

Verifiziert in `.tools/test-virtual.php` Block 50b2 (alle drei Cache-Zustände der Zählerliste, plus
ein Quelltext-Check, dass `IPS_ApplyChanges()` in `InexogyLogin()` nach jedem `UpdateFormField()`
steht) und Block 35m2 (externe Umsortierung bleibt bei unverändertem Übernehmen erhalten, ein
echtes Umsortieren im Formular wirkt weiterhin — Gegenprobe mit einer zufällig zusammenfallenden
Zielreihenfolge hätte den Test beinahe verfälscht, siehe Kommentar dort).

**Nachtrag (0.31.7, EMS-Nachtrag zur systematischen Verbund-Suche, 28.09.2026):** dasselbe
9m-Muster, aber ohne `changeOrder`-Liste — `MeterHub::RegisterVar()` setzte `IPS_SetPosition()`
außerhalb des Neuanlage-Zweigs, bei JEDEM `ApplyChanges()` erneut für jede bereits vorhandene
Variable (im Gegensatz zu `EnsureCategory()` im selben Modul, das es schon immer nur bei Neuanlage
tut — der Unterschied fiel bislang nie auf, weil dieser Codepfad in `.tools/test-virtual.php` vor
0.31.7 nie wirklich durchlaufen wurde). Beim eigenen Durchsehen aller `IPS_SetPosition()`-Aufrufe
aus demselben Anlass denselben Bug zusätzlich in `MeterHubVirtual::RegisterVariables()` (die drei
Ausgabevariablen `power`/`energy_import`/`energy_export`) und `EnsureGroupVariables()`
(Gruppenschalter/-status) gefunden. Fix an allen vier Stellen identisch: `$created`-Flag, Position
nur setzen, wenn die Variable in diesem Aufruf neu angelegt wurde — 1:1 dasselbe Muster, mit dem
InverterHub denselben Fund an eigener Stelle behoben hat (`RegisterVariable*()`, Kommentar dort
„Position nur beim erstmaligen Anlegen setzen"). Verifiziert in `.tools/test-virtual.php` Block 52
(`RegisterVar()`, inkl. Gegenprobe: eine wirklich neue Variable bekommt weiterhin ihre Position)
und Block 53 (`MeterHubVirtual`s eigene Ausgaben). Für Block 52 musste die Test-Infrastruktur um
`IPS_CreateCategory()` und die Konstante `VARIABLETYPE_STRING` ergänzt werden — dieser Codepfad
lief vorher noch nie in `.tools/test-virtual.php`.

## Zählerschutz und Archiv-Reparatur (0.26.6, 12.09.2026)

Inexogy füllt Übertragungslücken des Smart-Meter-Gateways mit **Zählerstand 0** (live
10./11.09.2026, auch im Inexogy-Portal/CSV, dort ±24 MW). **Regel für alle Zählertypen:**
ein kumulativer Zählerstand ist nie 0 und läuft nie rückwärts — `CounterGuardStep()` in
den Energie-Settern; Zählertausch = niedrigerer Stand `COUNTER_RESET_CONFIRM` (30)
Lesungen in Folge. Der Inexogy-Nachtrag prüft gegen Inexogys EIGENE Reihe, nicht gegen
das Archiv (dort liegen Live-Werte, die minimal vom offiziellen 15-min-Wert abweichen →
sonst würden gültige Punkte verworfen). Reparatur `EnergyArchiveRepair()`: Referenzzähler
wird über die Zunahme der 24 h vor der Lücke zugeordnet, nie über den Namen (PAC2200 bei
Dietmar hatte Bezug/Abgabe vertauscht); Leistung in Nullwert-Lücken aus Bezug −
Einspeisung neu berechnet (kein Vorzeichenproblem). **Live- und 15-min-Werte (0.26.9, gelöst):** Der Inexogy-Live-Stand hinkt 15–20 min
hinterher, trägt aber den Ankunftszeitpunkt → Rückschritte zwischen den offiziellen Werten,
die Symcons Zähler-Verdichtung jeweils DOPPELT zählt (10.09.: Tageswert 3,973 statt 2,454
kWh). Regeln: Live nur schreiben, wenn > neuester Archivstand (`LatestArchivedEnergyKWh`);
nach jedem Nachtrag `CleanStaleLivePoints()` — offizielle Werte erkennt man am
Viertelstunden-Raster (`ts % 900 === 0`), entfernt werden nur Live-Punkte, die offizielle
eng umschließen (≤ 30 min je Seite) oder die am Ende unter dem letzten offiziellen Stand
liegen. Maß für den Schaden: `CounterOvercount()` (Summe positiver Schritte − Nettozunahme).

## MeterHubVirtual: Plausibilitätssperre gegen Fehl-Lesewerte bei hochgerechneter Energie (0.29.5, 15.09.2026)

**Auslöser:** Dietmar prüfte live die „errechneten Energiewerte" der Solarpark-Trafo-Gruppen und
fand sie offensichtlich falsch (eine 24-WR-Gruppe mit ~350 kW Momentanleistung zeigte 1,66 Mio.
kWh kumulierte Einspeisung). Untersuchung ergab: `AdvanceCalculatedEnergy()` prüfte bis dahin nur
`is_finite($deltaKWh)` — das fängt NaN/Unendlich ab, aber keinen einzelnen riesigen-aber-
endlichen Fehl-Lesewert. Live gefunden: eine Gruppe sprang in 591 s um 998.698 kWh (≈ 6 GW,
vermutlich eine verunglückte Modbus-Dekodierung bei einem der bekannten „Socket ist nicht
verbunden"-Aussetzer). Betroffen waren ausschließlich die vier großen 24-WR-Gruppen — die acht
kleinen Gruppen (1–2 Mitglieder) waren sauber, was zur Ursache passt: mehr Mitglieder = mehr
Gelegenheiten für einen einzelnen Fehl-Lesewert während eines Verdrahtungs-/Reload-Vorgangs.

**Fix:** `PlausiblePower()`/`PlausiblePowerMedian()` — jeder Leistungswert wird vor dem
Verrechnen gegen den **robusten Median der anderen Mitglieder DESSELBEN Durchlaufs** geprüft
(200-facher Deckel), erst ab drei Mitgliedern mit gültiger Leistung sinnvoll auswertbar. Bewusst
KEIN fester Watt-Grenzwert (verstieße gegen „keine eigene Anlage als Norm" — Balkonanlage und
Solarpark haben andere Maßstäbe) und kein Verlaufsgedächtnis nötig (der Median berechnet sich
aus den aktuellen Werten desselben Aufrufs, passt sich also automatisch an Tag/Nacht an). Darunter
und bei nahe Null liegendem Median (nachts) greift nur ein genereller Absolut-Deckel (1 GW) — kein
realer Einzel-Messpunkt dieser Art erreicht das. Anders als `CounterGuardStep()` bei echten
Zählern gibt es hier keine „Bestätigung nach N Malen"-Logik: ein abgelehnter Wert wird beim
nächsten Durchlauf einfach erneut geprüft, ohne Strafe.

Verifiziert in `.tools/test-virtual.php` Block 45: normale Werte laufen unverändert durch, ein
einzelner Fehl-Lesewert wird bei ≥3 Mitgliedern verworfen (die anderen rechnen unbeeinflusst
weiter), keine Dauersperre sobald der Wert wieder plausibel ist, unter drei Mitgliedern greift
nur der Absolut-Deckel.

**Einzelzähler-Pendant seit 0.29.14:** `MeterHub::CalcEnergyStep()` (blue'Log-Datenlogger, Adresse 97) hat Absolutdeckel 1 GW plus Sprungvergleich gegen den letzten akzeptierten Wert (Faktor 20, Bestätigung nach 3 Takten) — ohne Median, weil ein Einzelzähler keine Vergleichsgeräte hat; Prüfstand Block 46.

**Noch offen:** die bereits im Solarpark-Archiv stehenden Fehl-Sprünge selbst — das ist eine
separate, mit Dietmar abzustimmende Bereinigung der Live-Daten (kommerzielle Anlage, kein
automatischer Zugriff ohne seine Bestätigung), nicht Teil dieses Fixes.

## Modbus: eine Verbindung je Zyklus (0.26.5, 12.09.2026)

`MHUB_ModbusTcpClient` öffnet die TCP-Verbindung bei der ersten Anfrage und hält sie,
bis MeterHub am Ende von `ReadFast()`/`ReadSlow()`/`TestConnection()` `close()` ruft
(sonst der Destruktor). Anlass: im Solarpark 2 666 Verbindungen im Wartezustand, 2 333
davon zu blue'Log .204 (48 Instanzen × jede Anfrage eigene Verbindung). **Regeln für
künftige Treiber/Änderungen:** Antworten exakt nach MBAP-Länge lesen (nie „bis zu 512
Byte"), Transaktions-ID prüfen, einmal neu verbinden nur bei weggebrochener Verbindung
(`lastError` write/eof), nie bei Timeout/Exception. Neuer Transport (z. B. Cloud) ohne
`close()` ist erlaubt — Aufrufer prüfen `method_exists($mb, 'close')`. Prüfstand
`.tools/test-modbus-client.php` (echter Server per `proc_open`).

## Nützliches beim Testen am Live-IPS

- `php_eval` (MCP `ips-automation`) **gibt Rückgabewerte nicht aus**. Zuverlässigster Weg zur
  Ausgabe: `trigger_error('TEXT', E_USER_WARNING)` — erscheint sofort im Systemprotokoll und
  ist über `system_log` mit den Standardtypen lesbar.
- Ergebnisse in eine IPS-Variable zu schreiben und deren ID über eine bekannte Variable
  durchzureichen funktioniert ebenfalls, ist aber fragil: Laufende Modul-Timer überschreiben
  solche Marker-Variablen.
- Angelegte Hilfsvariablen hinterher wieder **löschen**.
- Die Weboberfläche eines Geräts sagt nichts über Modbus: Der PAC2200 antwortet auf Port 80,
  während Port 502 separat freigeschaltet sein kann. Beim Shelly muss Modbus TCP erst per
  `Modbus.SetConfig` aktiviert werden.


## Verbund-Manifest SUITE.md — Bezugsquelle (geändert 31.08.2026)

SUITE.md liegt seit 31.08.2026 NICHT mehr in einem GitHub-Repo (die
Modul-Repos sind öffentlich, SUITE.md enthält das komplette Architektur-/
Debugging-Know-how des Verbunds — Dietmars Entscheidung). Primärquelle ist
ausschließlich die lokale Datei `/Users/dietmar/Nextcloud/Claude/SUITE.md`
auf Dietmars Maschine, versioniert in einem eigenen lokalen Git-Repo ohne
Remote. Frühere Kopien dieses Dokuments wurden zusätzlich aus der Historie
aller Modul-Repos entfernt (`git filter-repo` + Force-Push). Kein
Fallback-Link mehr — ohne lokalen Zugriff auf Dietmars Maschine ist SUITE.md
nicht einsehbar.

## Symcon-Recherche: Tree+multiAdd als Mehrfachauswahl (31.08.2026)

Dietmars Frage nach dem schlechten „So wird verdrahtet"-Text: „Gibt es da nicht Schlaueres
von Symcon?" — gegen die offizielle SDK-Doku geprüft (`konfigurationsformulare/tree`,
`konfigurationsformulare/selectvariable`), nicht geraten:

- Symcon hat seit 5.0 ein `Tree`-Formularelement. Mit `multiAdd: true` UND genau EINER
  editierbaren Spalte vom Typ `SelectObject`/`SelectVariable`/… lässt sich beim Klick auf „+"
  aus dem echten Objektbaum MEHRFACH auswählen — kommt der Idee „Auswahlliste, Klick
  verschiebt in Berechnungsliste" sehr nahe.
- **Der Haken:** `SelectVariable` filtert nur nach Variablentyp (Bool/Int/Float/String),
  `requiredAction`, `requiredLogging` — NICHT nach Profil/Suffix (kein Watt/kWh-Filter) und
  NICHT nach Modul (keine NRG-Stack-Ausschlussliste). Ein nativer `multiAdd`-Picker hätte
  JEDE Zahl-Variable der ganzen Anlage gezeigt, meine ganze Vorprüfung (Einheit, NRG-Stack-
  Ausschluss, Kreuz-Instanz-Warnung) wäre verloren gegangen.
- **Entscheidung (Dietmar, „Machen wir 1"):** `ScanMeters()` bleibt mit seiner vollen
  Vorprüfung bestehen, schreibt aber nichts mehr automatisch in die Formel-Tabelle — reine
  Fundstellen-Übersicht im Ergebnistext. Aufgenommen wird über das normale „+" der Liste mit
  dem eingebauten `SelectVariable`-Picker (der wiederum den normalen Symcon-Objektbaum samt
  Suche bietet, nur eben ohne meine Zusatzfilter — die sind ja beim vorherigen Anschauen der
  Fundliste schon eingeflossen).
- **Bei künftigem Bedarf für „echtes Ein-Klick-Mehrfachauswählen":** Weg 2 (`multiAdd`-Tree,
  separat je Feld Leistung/Energie) bleibt eine Option, dann aber ohne Einheiten-/Modul-
  Vorfilterung — Prüfung müsste NACH dem Hinzufügen laufen statt VORHER auszublenden.

## `Factor`: Zähler aufteilen statt nur addieren/abziehen (31.08.2026)

**Auslöser:** Dietmars Praxisfall — „wenn eine PV-Anlage mehrere PV-Anlagen mit
unterschiedlichem Baujahr hat, dann bekommt sie die Einspeisevergütung aus der Quotierung.
Ich würde hier gerne die Möglichkeit schaffen, einen Zähler aufzuteilen … z. B. 50 % der
Energie jenem Mieter zuordnen." Das bisherige `Sign` ('+'/'-') konnte nur ganz oder gar nicht.

**Fix:** `Sign` zu `Factor` (Prozent, float) verallgemeinert. 100 = wie bisheriges „+", −100 =
wie bisheriges „−", jeder Wert dazwischen ein echter Teil-Anteil. `Recalc()`/`FormulaPreview()`
rechnen `sum += (factor/100) * wert`. Rückwärtskompatibel OHNE Migration: `Nodes()` liest
`Factor`, falls vorhanden, sonst leitet es aus einem alten `Sign`-Feld 100/−100 ab — anders als
der Baum→Flach-Sprung (0.24.0) ist das nur ein Zahlenfeld-Default, kein strukturell
inkompatibles Format, das eine Bestätigungsmaske bräuchte.

**Wichtige Konsequenz:** Dieselbe Quellvariable darf jetzt ABSICHTLICH in mehreren Instanzen
stehen (z. B. 60 % Mieter A, 40 % Mieter B) — `Validate()`s Duplikat-Prüfung bleibt bewusst auf
EINE Instanz beschränkt (Doppelzählung INNERHALB einer Formel ist immer ein Fehler, dieselbe
Variable ANTEILIG über mehrere Instanzen ist jetzt der Regelfall für Aufteilung). Ob die
Anteile über alle Instanzen sinnvoll addieren (z. B. nicht über 100 % hinaus), prüft das Modul
NICHT automatisch — die Kreuz-Instanz-Warnung im Suchlauf (siehe oben, „schon verwendet in")
gibt dafür den nötigen Hinweis, mehr nicht.

**UI:** `NumberSpinner`-Spalte „Anteil (%)" (−1000..1000, großzügig für Korrekturfälle) statt
`Select` mit zwei Werten. `changeOrder: true` an der Liste (Drag & Drop zum Umsortieren, rein
organisatorisch — das Ergebnis ist ordnungsunabhängig, Symcon erlaubt `changeOrder` nicht
zusammen mit Spalten-Sortierung, wird hier nicht vermisst).

Verifiziert in `.tools/test-virtual.php` Block 15 (60/40-Aufteilung derselben Variable über
zwei Instanzen, Gegenprobe Doppelzählung INNERHALB einer Instanz bleibt Fehler, Vorschau zeigt
Anteil + anteiligen Beitrag) und Block 16 (Brücke `MHUB_CreateVirtual()` erzeugt `Factor`).

## Lehre: Symcon-UI-Verhalten nicht aus der Erinnerung behaupten (31.08.2026)

Auf Dietmars Frage „sollte man im Konfigurationsformular nicht den Namen der Instanz setzen
können?" hatte ich aus der Erinnerung behauptet, Symcon zeige dafür bereits ein natives,
modulunabhängiges Namensfeld am Kopf jeder Instanzseite — ungeprüft. Dietmar fand es live
nicht („ich finde nichts!"). Ob das an seinem Client (Symcon-App vs. Browser-Konsole/
WebFront) lag oder die Behauptung schlicht falsch war, blieb ungeklärt — korrigiert wurde
direkt im Modul: neues Feld `InstanceName` im Formular, `RenameInstance()` ruft `IPS_SetName()`
sofort per `onChange` auf (keine Modul-Property, nimmt nicht an „Übernehmen" teil).

**Lehre:** Aussagen über natives Symcon-UI-Verhalten (welche Felder eine Instanzseite von sich
aus zeigt, wie ein Picker-Dialog aussieht/reagiert) gehören zur selben Kategorie wie API-
Verhalten — siehe [[feedback-symcon-api-verifizieren]] bzw. „Registerkarten: erst messen, dann
glauben" oben. Ohne Live-Zugriff auf Dietmars Anlage oder eine echte Doku-Quelle gilt: lieber
offen als unsicher kennzeichnen oder eine unabhängig vom UI-Verhalten funktionierende Lösung
bauen (wie hier: das Feld einfach selbst ins Formular), statt eine Vermutung als Tatsache zu
verkaufen.

## Geräte-Picker statt drei Variablen-Picker (31.08.2026)

**Auslöser:** Dietmars Live-Fund am neuen `SelectVariable`-Picker in der „Listenelement
bearbeiten"-Maske (Konsole) — „man klickt sich dann doch direkt zu Tode", er wollte eine
Zähler-Instanz/ein Gerät wählen müssen und den Rest (Leistung/Bezug/Einspeisung) automatisch
finden lassen, dazu das Ergebnis sofort sehen. Kurz danach ergänzt: Suchlauf-Funde sollen sich
auch direkt übernehmen lassen, nicht nur als Text angezeigt werden.

**`MetersOfDevice(int $deviceId): array`** — zwei Stufen, absteigend in der Sicherheit:
1. Bekannte NRG-Stack-Idents (`power_total`/`energy_import`/`energy_export`, wie `MeterVarID()`
   im Hauptmodul sie schon nutzt) — eindeutig, kein Raten.
2. Sonst: Kinder wie im Suchlauf per `Classify()` (W-/kWh-Profil) durchsuchen. Ein W-Fund ist
   immer eindeutig Leistung. Bei kWh ist NICHT unterscheidbar, ob Bezug oder Einspeisung
   gemeint ist (beide sind einfach „kWh", ein reines Einheiten-Problem, keine Symcon- oder
   Implementierungslücke) — der ERSTE Fund wird als Bezug vorgeschlagen (der weit häufigere
   Fall bei Nicht-PV-Geräten), jeder weitere kommt als Warnung im Ergebnistext, statt ihn
   stillschweigend zu verwerfen oder falsch zu raten.
3. Sonderfall: `$deviceId` ist selbst schon eine Variable (Suchlauf-Fund ohne erkennbaren
   Geräte-Container, `DeviceOf()`-Fallback) — dann direkt klassifizieren statt erfolglos nach
   Kindern zu suchen.

**`AddDevice(int $deviceId): string`** — schreibt wie `ScanMeters()` nur in die OFFENE
Formularmaske (`UpdateFormField('Nodes', 'values', …)`), nicht in die gespeicherte Property.
Anders als der frühere automatische Suchlauf-Eintrag (bis 0.24.4, siehe oben) ist das hier
unkritisch: genau EIN Gerät, das der Nutzer selbst gezielt ausgewählt hat, kein blindes
Einsammeln vieler Funde auf einmal.

**Zwei Zugänge zu `AddDevice()`, dieselbe Funktion:**
- `DevicePick` (`SelectObject`) + eigener Knopf — ohne vorherige Suche, wenn das Gerät schon
  bekannt ist.
- `ScanPick` (`Select`) + eigener Knopf — `ScanMeters()` füllt dessen `options` bei jedem
  Suchlauf neu (`value` = dieselbe ID, die `AddDevice()` bekommt), Funde sind damit sofort aus
  dem Suchergebnis heraus übernehmbar, kein Wechsel zu einem separaten Picker nötig.

Verifiziert in `.tools/test-virtual.php` Block 18 (Idents, Profil-Heuristik, zwei-kWh-
Warnung, Fehlerfälle, Variable-ohne-Container-Fallback) und Block 19 (durchgängig: Suchen →
„Fund auswählen" → Übernehmen, mit einem Gerät, das noch in keiner anderen Instanz steckt —
„Wallbox 2" aus Block 5 eignete sich dafür NICHT mehr, weil die Kreuz-Instanz-Prüfung es seit
Block 6d standardmäßig aus dem Suchlauf ausblendet).

## Archiv-Aggregationstyp: Zähler vs. Standard (31.08.2026)

**Auslöser:** Sepps Testerfund an einer manuell gebauten `MeterHubVirtual`-Instanz: „Bei
„Bezug" ist der falsche Zähler Typ, ist Standard, muss Zähler sein." Recherche ergab: Es gibt
KEINEN eigenen „Zähler"-Darstellungstyp (`IPS_SetVariableCustomPresentation`) — die
Symcon-SDK-Doku listet nur Aufzählung/Datum/Dauer/Farbe/Rollladen/Schalter/Schieberegler/
Webinhalt/Wertanzeige/Werteingabe. Gemeint war `AC_SetAggregationType()` (Archive Control):
„Standard" = Min/Max/Durchschnitt je Aggregationsstufe, „Zähler" = Delta der Werte als Min/
Max/Summe — letzteres ist für kumulative Wirkarbeit-Zählerstände richtig, ersteres für
Momentanwerte wie Leistung.

**Werte NICHT geraten, sondern live an Dietmars Anlage verifiziert** (`AC_GetAggregationType()`
über mehrere echte Wirkarbeit-Bezug/-Abgabe-Variablen): Tarif-Summenwerte („Wirkarbeit Bezug
Tarif 1") stehen auf `1`, reine Momentanwerte auf `0` — bestätigt `1` = Zähler, `0` = Standard.

**Fix:** Beide Module (`MeterHub` und `MeterHubVirtual`) hatten denselben Bug — `SetArchive()`
setzte pauschal `AC_SetAggregationType(..., 0)` für JEDE archivierte Ausgabe, unabhängig davon,
ob sie eine Momentanleistung oder ein kumulativer Zählerstand ist. `SetArchive()` bekommt jetzt
einen `$counter`-Parameter: `MeterHubVirtual` unterscheidet nach Ausgabefeld (`power` → false,
`imp`/`exp` → true), `MeterHub` nach der schon vorhandenen Variablengruppe (`$group ===
'energy'`). Da `SetArchive()` bei JEDEM `ApplyChanges()` erneut läuft (nicht nur bei
Neuanlage), heilt der Fix bereits bestehende Instanzen automatisch beim nächsten
„Übernehmen"/Modul-Reload — keine gesonderte Migration nötig.

**Testinfrastruktur-Lücke geschlossen:** `.tools/test-virtual.php` registrierte bis dahin
KEINE Archive-Control-Instanz — `AC_SetAggregationType()`/`AC_SetLoggingStatus()` liefen
dadurch in JEDEM bisherigen Testlauf niemals wirklich (der `count($ids) > 0`-Zweig griff nie),
der Bug wäre auch mit vollständiger Testabdeckung des restlichen Moduls unentdeckt geblieben.
Jetzt registriert der Prüfstand eine Fake-Archive-Control-Instanz und der
`AC_SetAggregationType`-Stub zeichnet Aufrufe auf, damit Block 2 den Aggregationstyp je
Ausgabe wirklich verifizieren kann.

## Automatische Archiv-Verdichtung aus dem Update-Intervall (31.08.2026)

**Auslöser:** Sepps Rückmeldung zur eben behobenen Aggregationstyp-Frage: „Bei 100 Zählern und
anderen Werten... ist der Konfigurationsaufwand schon riesig... Je Datenpunkt solltest Du von
1 Minute ausgehen bis die Verdichtung eingestellt ist" (Screenshot der Konsole: „Verdichte
geloggte Werte" mit „Direktes Verdichten" + „Verdichtung nach Monatsende"-Liste). Erst dachte
ich, „Verdichtung" sei eine Instanz-weite Archive-Control-Einstellung — Dietmars Screenshot
widerlegte das direkt: es ist eine PRO-VARIABLE-Einstellung, keine zentrale.

**API verifiziert, nicht geraten** (SDK-Doku `AC_SetCompaction`):
`AC_SetCompaction(int $InstanzID, int $VariablenID, int $MonatsVersatz, int $Verdichtungstyp): bool`
— `$MonatsVersatz`: `-1` = sofort, `0` = nach Abschluss des aktuellen Monats, `N` = nach N
Monaten. `$Verdichtungstyp`: `0`=1×/Min, `1`=1×/5 Min, `2`=1×/Std, `3`=1×/Tag, `4`=1×/Woche,
`5`=1×/Monat, `6`=1×/Jahr, `7`=löschen, `-1`=aus.

**Dietmars bevorzugte Staffelung** (für Datenpunkte mit „richtig vielen Werten"): direkt 1×/Min,
nach 1 Monat 1×/5 Min, nach 12 Monaten 1×/Std — entspricht `[[-1,0],[1,1],[12,2]]`.

**Warum aus dem Intervall abgeleitet statt aus der Archiv-Historie geschätzt** (Dietmars
eigentliche Frage — „kann man die im Archiv eintreffenden Datensätze benützen"): Beide Module
kennen ihre Update-Frequenz bereits mit Sicherheit über eine eigene Property
(`Interval`/`IntervalFast`/`IntervalSlow`) — das aus der Historie zu schätzen hätte zwei echte
Nachteile gehabt: eine frisch angelegte Instanz hat noch KEINE Historie (nichts zum Schätzen),
und bei „nur Änderungen aufzeichnen" wäre die tatsächliche Log-Dichte bei ruhigen Werten (z. B.
nachts) niedriger als die wahre Update-Frequenz — eine Fehlerquelle, die das bekannte
Intervall gar nicht erst hat.

**`CompactionPlan(int $intervalSeconds): array`** — jede Stufe nur, wenn ihre Ziel-Auflösung
GRÖBER ist als das Roh-Intervall (sonst Leerlauf, unnötiger Eintrag in der Archiv-Maske):
< 60 s → alle drei Stufen; 60–299 s → „direkt" entfällt; 300–3599 s → nur die 12-Monats-Stufe;
≥ 3600 s → gar keine (Rohdaten sind bereits gröber als jede Stufe). In beiden Modulen
identisch dupliziert (kein Code-Sharing zwischen IPS-Modulen möglich).

**Wo genau eingebaut:** dieselbe `SetArchive()`-Methode, die eben schon für den
Aggregationstyp-Fix erweitert wurde — läuft bei jedem `ApplyChanges()`, kein neuer Trigger
nötig. `MeterHub` übergibt `IntervalFast` für alles außer der Gruppe `"energy"` (die läuft
über `readSlow()`, siehe die beiden Treiber-Methoden), sonst `IntervalSlow`.

Verifiziert in `.tools/test-virtual.php` Block 20 (`CompactionPlan()` an allen vier
Intervall-Grenzen, in BEIDEN Modulen identisch) — Block 2 prüft zusätzlich, dass die volle
Staffelung bei `MeterHubVirtual`s Standard-Intervall (10 s) tatsächlich über
`AC_SetCompaction()` ankommt.

**Nachtrag, noch am selben Tag — konfigurierbar statt fest im Code:** Dietmars berechtigter
Einwand: „ich bin nicht der einzigste Nutzer, andere Nutzer haben vielleicht andere
Vorstellungen für seine Einstellungen." Seine eigene Staffelung als unveränderlichen
PHP-Default für JEDEN Nutzer zu hinterlegen widersprach der Grundregel „keine eigene Anlage
als Norm annehmen" (siehe unten). Fix: sechs neue Properties je Modul
(`AutoCompaction`, `CompactDirect`, `CompactStage2Months`/`CompactStage2Type`,
`CompactStage3Months`/`CompactStage3Type`) in einem eigenen Formular-Panel „🗄️ Archiv-
Verdichtung" — Dietmars Werte bleiben nur noch die VORBELEGUNG (`RegisterProperty*`-Defaults),
`CompactionPlan()` liest sie jetzt aus den Properties statt sie hart zu verdrahten. Jede Stufe
lässt sich einzeln auf „aus" stellen; Typ 7 (löschen) wird — anders als 0–6 — unabhängig vom
Intervall immer übernommen, wenn gewählt (hat keine vergleichbare Auflösung). Verifiziert in
Block 20f/20g: eigene Werte kommen unverändert an, „aus" wird respektiert, das
Formular-Panel mit allen sechs Feldern ist vorhanden.

**Zweiter Nachtrag, noch am selben Tag — getrennt für Leistung/Energie:** Dietmar: „wir müssen
zwischen Leistungswerten und Energiewerten unterscheiden. Wir bräuchten deshalb diese
Einstellungen doppelt." Aus den sechs Properties wurden zwölf — `CompactionPlan()` nimmt jetzt
einen `$kind`-Parameter ('Power'|'Energy') als Suffix der gelesenen Property-Namen
(`AutoCompactionPower`/`AutoCompactionEnergy` usw.). `SetArchive()` übergibt `$kind` anhand
desselben `$counter`-Flags, das schon die Aggregationstyp-Wahl steuert (`$counter ? 'Energy' :
'Power'`) — keine zusätzliche Fallunterscheidung nötig. Formular: `CompactionFields(string
$kind, string $label): array` erzeugt die sechs Felder je Kategorie mit erklärender
Zwischenüberschrift, im Panel per `array_merge()` zweimal eingebunden (⚡ Leistung, 🔋 Energie).
Beide Kategorien starten mit identischen Vorbelegungen (Dietmars ursprüngliche Werte) — er hat
zu diesem Zeitpunkt keine unterschiedlichen Zahlen für die beiden Kategorien genannt, nur die
strukturelle Trennung gefordert.

## Archiv-Verdichtung: Standard „aus", Reset nur beim Wechsel an → aus (0.32.6, 27.10.2026)

Checkliste 9k verlangt bei archivbezogenen Schaltern den Standard „aus". Dietmars Vorgabe: Bestand
bleibt an, nur neue Instanzen starten aus. Umsetzung ohne Raten, ob ein Wert „gespeichert" oder
„Standard" ist (das lässt sich über `ReadProperty…` nicht unterscheiden): `CompactionPlan()` liefert bei
ausgeschaltetem Schalter `[]` (und `SetArchive()` fasst die Verdichtung dann gar nicht an), solange das
Attribut `CompactionApplied<kind>` nicht „war angewendet" sagt; `CommitCompactionState()` setzt es am
Ende jedes vollständigen Registrierungsdurchlaufs auf den Schalterwert. Erst der beobachtete Wechsel
an → aus löst das aktive Zurücksetzen (alle drei Stufen auf −1) aus. Folge: auch eine Bestandsinstanz,
deren gespeicherter Wert fehlen sollte, verliert nie still ihre Regeln. Prüfstand Block 58 (Bestand
simuliert der `IPS_CreateInstance`-Stub mit gespeichert AN). Der folgende Abschnitt (01.09.2026) gilt
weiter für den bewussten Ausschaltfall.

## Verdichtung „aus" muss die Archiv-Regel aktiv löschen (01.09.2026)

**Auslöser:** Dietmar prüfte die neue Verdichtungs-Automatik live an einer echten Instanz
(#40325) und ihrem Energiezähler-Kind, fand die Staffelung dort korrekt (Leistung: alle drei
Stufen, Energie: „direkt" fehlt zu Recht — 1×/Minute wäre bei `IntervalSlow`=60s ein echter
Leerlauf). Danach der eigentliche Fund: „nach so viel Monaten = aus" eingestellt, aber die
Monate standen weiter in den Verdichtungseinstellungen.

**Root Cause, live verifiziert statt vermutet:** `CompactionPlan()` hat eine ausgeschaltete
Stufe (`Verdichtungstyp === -1`) bisher einfach mit `continue` übersprungen — kein
`AC_SetCompaction()`-Aufruf für diesen Monats-Offset. Test direkt an Dietmars Anlage
(`AC_SetCompaction($ac, $vid, 1, -1)`, davor/danach `AC_GetCompaction()` verglichen, anschließend
per `IPS_ApplyChanges()` wiederhergestellt): Verdichtungstyp `-1` an einem SPEZIFISCHEN
Monats-Offset **löscht diese eine Regel aktiv** aus der Liste — das ist also keine
Sonderbedeutung "nichts tun", sondern eine funktionierende, gezielte Lösch-Operation der API.
„Nichts aufrufen" und „aktiv auf -1 setzen" sind NICHT dasselbe — nur Letzteres räumt eine
bereits vorhandene Regel weg.

**Fix:** Jede der drei Stufen bekommt jetzt IMMER einen `AC_SetCompaction()`-Aufruf — mit ihrem
echten Verdichtungstyp, wenn er sinnvoll ist (gröber als das Intervall), sonst mit `-1`. Das
deckt sowohl ein bewusstes „aus" als auch den rechnerischen Leerlauf-Fall ab (z. B. wenn ein
Intervall nachträglich vergrößert wurde und eine vorher sinnvolle Stufe jetzt keinen Sinn mehr
ergibt — auch dort blieb bisher eine Regel aus einem früheren, kleineren Intervall stehen).

**Nachtrag — Hauptschalter:** Dietmars Nachfrage „und wie sieht es mit den anderen
Einstellungen aus" führte zur Prüfung von `AC_SetLoggingStatus`/`AC_SetAggregationType` (beide
unbedingte Skalar-Zuweisungen bei jedem Aufruf, kein Leerlauf-Risiko) und zur offenen Frage
beim `AutoCompaction`-Hauptschalter: der gab bei „aus" bisher `[]` zurück, die `foreach`-Schleife
lief dann gar nicht — auch hier blieben vorhandene Regeln unangetastet. Dietmars Entscheidung:
**aktiv zurücksetzen**, konsistent zur Einzelstufen-Regel — `CompactionPlan()` liefert bei
ausgeschaltetem Hauptschalter jetzt `[[-1,-1], [Stage2Months,-1], [Stage3Months,-1]]` statt `[]`.
Auf Dietmars ausdrücklichen Wunsch trägt der Schalter jetzt eine Warn-Label direkt daneben: das
Ausschalten überschreibt auch von Hand in der Konsole gesetzte Verdichtungsregeln, kein
"einfach nicht mehr anfassen".

Verifiziert in `.tools/test-virtual.php` Block 20b–20d (jede Stufe liefert IMMER drei Paare,
Leerlauf-Stufen mit `-1`), 20f (Hauptschalter aus → alle drei aktiv auf `-1`, eigene „aus"-Wahl
bei einer Einzelstufe ebenso) und 20h (Warntext am Schalter vorhanden).

## Formular: Aufbau (0.33.0, 29.10.2026, SUITE.md 3a)

MeterHub, MeterHubVirtual und MeterHubDiscovery haben das Panel „🪟 Formular: Aufbau" (Auftrag Dietmar über
die EMS-Sitzung, Referenz Batteriewächter). MeterHubBridge hat kein Fachpanel und bekommt es nicht.
`GetConfigurationForm()` ruft nur noch `BuildForm(bool $freeOnly = false)`; der baut `$top` (feste Elemente:
Zweck, Neu, Doku, Grundfelder), `$free` (Fachpanels als `key => Panel` in Standardreihenfolge) und danach
Aufbau-Panel, Forum-Hinweis, „Über dieses Modul". Mit `$freeOnly` liefert er nur `$free` — das nutzt
`ResetFormLayout()` für Schlüssel und Namen. Gemeinsame Hilfsfunktionen (je Modul dupliziert, Muster wie
ForumHint/LicenseHint): `formLayout()`, `layoutPanelName()`, `ApplyFormLayout()`, `LayoutPanel()`,
`ResetFormLayout()`. Property `FormLayout` (String, `'[]'`), Zeilen `{Key, Panel, Opened, Closed, Hidden,
Pos}`. Schlüssel: MeterHub `write, func, virtual, conn, polling, archPower, archEnergy, repairEnergy,
repairDirection, datapoints`; MeterHubVirtual `meters, check, calc, archPower, archEnergy`; Discovery
`range, scada, create`. **Neues Fachpanel = neuer Schlüssel in `$free`**, sonst nichts (Standard greift
automatisch); Schlüssel nie umbenennen (gespeicherte Auswahl wäre weg). Ausgeblendet ist `visible:false`,
nie weglassen. Die Statuszeile `ArchiveStatusLine` steht im Panel `archPower`, damit sie beim Verschieben
mitwandert. Prüfstand: `.tools/test-virtual.php` Block 59 (MeterHub + Virtual), `.tools/test-discovery-
migration.php` Abschnitt 9. Die Sortierung nach `idx` ist unter PHP 8 ohnehin stabil — die Mutation
„Sortierschlüssel entfällt" bleibt deshalb ungefangen (gleichwertige Mutation, kein Prüflücke).

## Keine Kategorien unter Instanzen (0.33.1, 30.10.2026, Store-Review)

Symcon-Review: Kategorien unter Instanzen sind nicht vorgesehen, die Visualisierung unterstützt sie nicht.
MeterHub legt deshalb **nie** `IPS_CreateCategory()` an; `RegisterVar()` setzt jede Variable direkt unter
die Instanz (der Parent-Wechsel behält die Objekt-ID). `RemoveLegacyCategories()` räumt am Ende von
`RegisterVariables()` die leeren `cat_*`-Kategorien alter Versionen ab; enthält eine noch ein fremdes
Objekt (vom Nutzer hineingelegt, ohne Ident), bleibt sie. `FindVarByIdent()` sucht weiterhin rekursiv —
gebraucht für genau diesen Umzug. Der Reviewer nannte als zweiten Weg „mehrere Instanzen über einen
Konfigurator": verworfen (ein Zähler würde mehrere Instanzen, Datenpunkt-Gruppen und `GetFunctions()`
müssten umgebaut werden). Neue Gruppen/Variablen also nie in Unterkategorien sortieren. Prüfstand
`.tools/test-virtual.php` Block 60. Die Test-Fixtures mit `cat_*` in `test-powerinvert.php`/`test-virtual.php`
bilden bewusst den Altbestand nach.

## Store-Checkliste 19/26/27/28 (0.34.0, 09.11.2026)

- **19 Archivierung nur auf Klick:** `AC_SetLoggingStatus()` steht nur in `EnableArchiving()` (MeterHub und
  MeterHubVirtual). `ArchivingMissing()` listet eigene, zu archivierende Variablen ohne Logging; `ArchivingPanel()`
  zeigt das Panel `PanelLogging` mit Knopf nur, solange etwas fehlt (steht fest oben, nicht im „Formular: Aufbau“).
  `SetArchive()` setzt Aggregationstyp und Verdichtung nur bei Variablen mit laufendem Logging und kehrt sonst
  zurück; Logging wird NIE abgeschaltet. Der Inexogy-Nachtrag (`DoBackfillInexogyArchive()`) schreibt nur in
  geloggte Variablen. Vorbild: EMS 0.94.0 (`archivingMissing()`, `EnableArchiving()`).
- **26** `$this->UnregisterVariable($ident)` über `RemoveVariable()` (MeterHub) bzw. direkt (Virtual).
- **27** `AdoptDismissFromSibling()` nur in `BuildForm()` (nicht bei `$freeOnly`), nie in `ApplyChanges()`.
- **28** Variablen über `RegisterVariable*()` mit `['PRESENTATION' => VARIABLE_PRESENTATION_LEGACY, 'PROFILE' => …]`
  (MeterHub: `RegisterVar()`, Virtual: Ausgaben, Gruppenvariablen, `EnsureCalculatedEnergyVar()`); kein
  `IPS_SetVariableCustomProfile` mit Profil. Alt-Bestand: ein EIGENES benutzerdefiniertes Profil (`NRG|MHB|MHBV`)
  wird einmal geleert (`IPS_SetVariableCustomProfile($vid, '')`), fremde bleiben. **Abweichung von der EMS-Vorgabe**
  („vorhandene Custom-Profile nicht wegnehmen"): ein bleibendes `NRG.kWh` würde nach „Energie in Wh" kWh anzeigen,
  obwohl der Wert in Wh steht. Das Leeren betrifft nur Profile mit unserem Präfix. Prüfstand-Stub in
  `.tools/test-virtual.php`: `RegisterVariable*`/`UnregisterVariable`, `$GLOBALS['PRELOGGED']` (Standard an =
  Nutzer hat das Logging schon eingeschaltet; für Block 61 aus).
- **0.34.1:** Das Leeren des eigenen alten Custom-Profils geschieht nur einmal je Instanz (Attribut
  `OwnCustomProfileCleared`, am Ende des ersten vollständigen `RegisterVariables()`-Durchlaufs gesetzt) — EMS-Ausnahmeregel
  zu Punkt 28 mit den drei Bedingungen: nur einmal (Merker), fremde Profile bleiben, im CHANGELOG und im „Neu"-Panel benannt.

## Zweisprachigkeit Deutsch/Englisch (0.35.0, 09.11.2026, SUITE.md Konvention 9, Checkliste 25)

**Regel für alles Neue:** Quelltexte im Code sind ENGLISCH, die deutsche Fassung steht in der `locale.json` des Moduls
(`{"translations":{"de":{"<English>":"<Deutsch>"}}}`, nur `de`). Nie deutschen Text neu in den Code schreiben.
- **Formular nicht selbst übersetzen** (Checkliste 25, Review WPModbusHub): `caption`/`label`/`title`/Optionen und
  `UpdateFormField`-Texte bleiben englischer Klartext, die Konsole übersetzt über `locale.json`.
- **Selbst übersetzen** (`MHUB_Text::t()`, `MHUBV_Text::t()`, `MHUBD_Text::t()`, `MHUBB_Text::t()`): Texte mit Werten
  (`::t('… %s …', $x)`), Rückgaben/Meldungen, `confirm`-Texte, onClick-`echo`-Texte, Variablennamen, Profil-Assoziationen,
  Werte in Listenzeilen und Konfigurator-Namen, `LogMessage`. Nicht übersetzt: `SendDebug`, Exception-Texte,
  `trigger_error`-Diagnose (Entwicklertexte, bleiben deutsch), Dateinamen, Idents, Suchbegriffe zur Erkennung deutscher
  Objektnamen (`.tools/test-i18n.php`, Liste `$keepGerman`).
- **Fassade statt `$this->Translate()`:** die Modulklasse hinterlegt im Konstruktor `Xxx_Text::set(fn)`; so geht es auch in
  Treiber-/Client-Klassen und statischen Methoden. Eingebettete Sätze nie zerstückeln — ganze Formattexte mit `%s/%d`.
- **Texte in Konstanten/Eigenschaftsvorgaben/Parameter-Defaults** (z. B. `FUNCTIONS`, `METER_LABELS`, `BLUELOG_TYPE_LABELS`,
  Treiber-Definitionen `getBaseVars()`/`getOptionalGroups()`/`getEnumProfiles()`) bleiben englischer Klartext und
  werden an der Verwendung übersetzt (Konstantenausdrücke dürfen keine Aufrufe enthalten): Variablennamen in `RegisterVar()`,
  Funktionsnamen in `FunctionsAssigned`/`GetFunctions`, Gerätetyp-Beschriftungen in der Discovery.
- **Englische Quelltexte eindeutig halten** (zwei deutsche Texte dürfen nicht auf denselben englischen abgebildet werden).
- **Prüfstand:** `.tools/test-i18n.php` (statisch) muss grün sein; die anderen Prüfstände simulieren Deutsch
  (`Translate()` aus `locale.json`, `cf()` übersetzt das Formular wie die Konsole), Englisch gezielt per `putenv('I18N_LANG=en')` in einzelnen Blöcken (Block 62); die älteren Prüfungen erwarten deutsche Texte.
- **Werkzeug zum Umstellen/Prüfen:** `.tools/i18n-extract.php` (listet alle Textliterale, `--all`). Die deutsche Erkennung ist
  heuristisch — nach jeder größeren Textänderung zusätzlich die Beschriftungen ohne `locale.json`-Eintrag durchsehen.
- Aliase in `module.json` bleiben genau EIN deutscher Eintrag je Modul (Test 6e: jeder Alias wäre ein eigener Eintrag im
  Anlege-Dialog).

## Tasmota (HTTP), experimentell (0.36.0, 14.11.2026)

Erster Zählertyp ohne Modbus und ohne Cloud: `MHUB_TasmotaClient` (ein `curl`-GET auf `/cm?cmnd=Status 8`, liest `StatusSNS`)
und `MHUB_TasmotaDriver`. Auslöser Forum-Anfrage (Dirk: Nous A1T/A8T, IR-Lesekopf); **Shelly bekommt bewusst keinen HTTP-Weg**
(Dietmar: Shelly hat Modbus, das gibt es schon). Transportwahl in `GetTransport()` über `HTTP_METERS`; Host/`HttpPort`
statt Modbus-Port/Unit-ID (Formular blendet beides aus, `ConnectionMode` ist fest „direkt“). Der Treiber erreicht Einstellungen
nur über `MeterHub::HttpSetting()` (Whitelist). **Formate stammen aus der Tasmota-Dokumentation, nicht von echten Geräten** —
daher „experimentell“ im Dropdown und in der README; Web-Passwort (liefert keine `StatusSNS`) bewusst nicht in v1. Käme es später,
gilt: Attribut mit eigenem Eingabefeld und Knopf, nie Property. Nicht erneut anbieten: Shelly-HTTP. Offen als Idee (Dietmar): MQTT
für Shelly/Tasmota — wäre ein eigenes, push-basiertes Modul mit MQTT-Parent, nicht Teil von MeterHub. Prüfstand
`.tools/test-tasmota.php` (echter `php -S`-Server, Fake-Hub).

## Shelly über MQTT, experimentell (0.37.0, 14.11.2026)

Auftrag Dietmar („Doch, Shelly über MQTT bauen“, gegen meinen Vorschlag „erst bei konkretem Bedarf“). Architektur wie bei der
Symbox-Brücke: nur das neue Modul `MeterHubMqttBridge` (Präfix `MHUBM`, GUID `{EF16A82F-4B66-4722-91C7-CB9518E2F807}`) trägt
`parentRequirements {043EA491-…}`/`implemented {7F7632D9-…}`; der Hub bleibt ohne Elternteil. **MeterHub fragt weiter selbst ab**
— die Brücke ist nur ein Zwischenspeicher je Geräte-Topic (`MHUBM_GetDevice($id, $topic)`), deshalb funktionieren Archiv, Funktionszuordnung,
Invers-Schalter und Vertrag unverändert. Eigenschaften am Hub: `MqttBridgeID` (nicht `BridgeInstanceID`, das ist die Gateway-Brücke),
`MqttTopic`, `MqttChannel`. Die Brücke liest sie aus allen MeterHub-Instanzen mit `Meter = shelly_mqtt` für ihren Empfangsfilter und ruft der Hub
über `MHUBM_Refresh()` nach jedem Übernehmen neu auf.

**Shelly-Fakten (Dokumentation, nicht gemessen):** `events/rpc` (`rpc_ntf`, Standard an) enthält in `NotifyStatus` NUR GEÄNDERTE
Felder — deshalb das Zusammenführen; `status/<Komponente>` (nur mit `status_ntf`, Standard aus) ist vollständig; Energie `emdata`/`em1data` in Wh (ob
und wie oft per MQTT gesendet, unbekannt); `aenergy.total` in Wh. Gen1 (`shellies/<id>/emeter/0/power` …, Wh/Watt-Minuten) nicht
umgesetzt: Formate nur aus Drittquellen. **Nicht erprobt:** Nachrichtenfrequenz des Pro 3EM, Verhalten mit MQTT-Client statt -Server, ob der Kernel die
Slashes im Topic maskiert (Filter erlaubt beides, HeishaMon-Erfahrung), Payload-Kodierung (`utf8_decode` ab Kernel 1670886000).
Beim ersten echten Test zuerst die Debug-Ausgabe der Brücke ansehen (`SendDebug 'Receive <topic>'`).
Mutationsprobe: Zusammenführen durch Ersetzen → zwei Prüfungen schlagen an.

## SMA Home Manager / Energy Meter über Speedwire, experimentell (0.43.0, 29.12.2026)

Auftrag Dietmar (erster Tester: sein Nachbar mit Sunny Home Manager 2.0), ausdrücklich ohne Ankündigung: kein
Forumsbeitrag, kein Eintrag im „Neu“-Panel. Modul `MeterHubSpeedwireBridge` (Präfix `MHUBS`, GUID
`{1D59CF46-3386-4A9D-A707-19742E592081}`, Elternteil Multicast Socket) + Zählertyp `sma_speedwire`
(`SPEEDWIRE_METERS`/`IsSpeedwireMeter()`); der Hub fragt `MHUBS_GetDevice($id, $serial)` im eigenen Takt ab.

**Speedwire, nicht Modbus:** Die Modbus-Schnittstelle des HM 2.0 (SMA „HM-20-Modbus-NSD-TI“) ist für die
Fernsteuerung durch Netzbetreiber gedacht, muss im Sunny Portal freigeschaltet werden und hat schreibbare
Sollwertregister; nicht dafür verwenden. **Protokoll:** SMA „EMETER-Protocol-TI-en-10“, Protokoll-ID 0x6069,
Kennung [Kanal, Größe, Art, Tarif], Art 4 = 4 Byte Momentanwert, Art 8 = 8 Byte Zähler in Ws; Bezug und
Einspeisung sind getrennte Größen (1/2, je Phase 21/22, 41/42, 61/62). Frequenz (14) steht nicht in der
Beschreibung. Widerspruch dort: Text sagt 0,1 W, das Beispiel liest wie 1 W — umgesetzt ist 0,1 W.
**Noch an keinem Gerät gelaufen:** Kodierung des Empfangspuffers, Auflösung, Kanalnummer (0 oder 1), ob das
Symcon-Modul von bumaas am selben Multicast Socket mitlaufen kann. Beim ersten Test zuerst gegen das Sunny
Portal vergleichen. Prüfstand `.tools/test-sma-speedwire.php` (Telegramme nach Beschreibung gebaut).

## Rückschrittschutz für Mitgliedszähler und Neuaggregation (0.40.0, 18.11.2026)

**Auslöser (EMS, Privat):** Die virtuelle Instanz „Außen“ (Licht-Gruppe) hatte als einziges Mitglied mit Zähler eine Z-Wave-Steckdose, deren kWh-Wert jede Stunde von 0,01 auf 0 und zurück sprang; die Summe folgte, das Archiv (Aggregation „Zähler“) zählte 0,14 kWh Verbrauch am Tag. **Regel:** Ein kumulativer Zählerstand läuft nie rückwärts, auch nicht als Mitglied eines virtuellen Zählers. `MeterHubVirtual::MemberGuardStep()` (rein, ohne Symcon-Aufrufe) hält den höchsten angenommenen Stand je Mitglied (Attribut `MemberGuard`, `{<id>: {a, o, t}}`); ein niedrigerer Wert wird nicht übernommen. **Bleibt er `MEMBER_RESET_HOLD_SEC` (6 h) ununterbrochen niedriger, gilt er als Zählertausch:** der Ausgleich `o` hält die Summe stetig, der Verbrauch dieser Stunden geht verloren (ein echter Tausch ist von einem Aussetzer nicht zu unterscheiden). Nur für Bezug/Einspeisung, nie für die Leistung; Schalter `MemberCounterGuard` (Standard an) im Panel „Berechnung“. **Nicht verwechseln** mit `ContinuityStep()` (stetige Summe bei geänderter ZUSAMMENSETZUNG) und mit `CounterGuardStep()` (echte MeterHub-Zähler, 30 Lesungen in Folge, dort ohne Zeitbezug).

**Archiv-Neuaggregation:** `SetArchive()` (MeterHub und MeterHubVirtual) setzt den Aggregationstyp bei jedem „Übernehmen“; nur wenn er sich dadurch **ändert**, ruft es `ReAggregate()` (Warteschlange gegen die Sperre „Eine andere Aggregation wird aktuell durchgeführt“; seit 0.40.0 in `MHUB_SharedInstance`, Attribut `ReAggQueue` in beiden Modulen). Die Warteschlange arbeitet MeterHub in `ReadSlow()`, MeterHubVirtual in `Recalc()` ab. Prüfung: `test-virtual.php` 2a bis 2e, Mutationsproben in `mutate-shared.php`.

## Sprung nach oben und „neu aus den Mitgliedern setzen“ (0.42.13, 25.12.2026)

**Auslöser (Archiv-Doktor, Privat):** „Licht WC“ (#40083) meldete am 20.12. einmal 4198522 statt 42,18 kWh. `MemberGuardStep()` nahm jeden höheren
Wert sofort an, wertete die Rückkehr nach 6 h als Zählertausch und schrieb die Differenz über den Ausgleich `o` in zwei verschachtelten virtuellen
Zählern fest. **Regel:** Ein Anstieg > `MEMBER_JUMP_MIN_KWH` (100, in der Einheit des Mitglieds: Wh/MWh umgerechnet) UND > `MEMBER_JUMP_SHARE` (1 %)
wird zurückgehalten (Zustand `j`, `u`), bis eine NEUE Meldung der Variable (`VariableUpdated` > `u`) nach 6 h immer noch so hoch ist; bei Stand 0
genügt die neue Meldung (sonst fehlte ein frisch angelegtes Mitglied 6 h in der Summe). Zeit allein bestätigt nie — ein selten meldender Zähler würde
den Fehlwert sonst durch Schweigen bestätigen. `ResetEnergyTotals()` (Knopf, Rückfrage) leert `MemberGuard` und `EnergyContinuity` und rechnet neu;
bei fehlendem Mitglied passiert nichts. Verschachtelt: jeder Zähler darüber braucht den Knopf selbst (sein Rückschrittschutz hält sonst den alten
Stand und würde ihn nach 6 h als Ausgleich festschreiben) — die Rückgabe nennt sie. Abgeschalteter Schutz leert `MemberGuard`. Prüfstand
`test-virtual.php` Block 70, Proben „Sprung:“ in `mutate-shared.php`. **Offen:** echte Zähler (`CounterGuardStep()`) nehmen Sprünge nach oben weiter
ungeprüft an.

## Monotone Ausgabe der Zählerstände im virtuellen Zähler (0.40.2, 18.11.2026)

**Auslöser (Privat, „Hausverbrauch ohne Wallboxen“ #49585):** Der Tageswert der Archiv-Aggregation „Zähler“ war 16,93 kWh, der Zählerstand stieg aber nur um 8,92 kWh (Rohpunkte: 1.276 Anstiege = 16,9 kWh, 1.841 Rückgänge = −8,0 kWh). **Regel:** Symcons Aggregation „Zähler“ summiert nur Anstiege; eine Ausgabe, die wippt, wird um die Wippgröße zu hoch gezählt. Eine Differenz mehrerer Zähler (Haus − Abzüge) wippt von selbst, weil die Quellen zu verschiedenen Zeiten aktualisieren. `MeterHubVirtual::MonotoneStep()` (rein) hält deshalb den zuletzt ausgegebenen Stand, solange die neue Summe darunter liegt; **kein Zustand = nichts halten** (`$hadState` aus `EnergyContinuity`, sonst bliebe ein negativer Anfangsstand auf dem Ausgabewert 0 hängen). Reihenfolge in `Recalc()`: Rückschrittschutz je Mitglied → Summe → `ContinuityStep()` → `MonotoneStep()`. Nur Bezug/Einspeisung, nie die Leistung; Schalter `MonotoneOutput` (Standard an). **Nicht** nachträglich auf Archivwerte anwenden (Tages-/Monatswerte vor 0.40.2 bleiben zu hoch). Dieselbe Falle besteht überall, wo ein Zählerstand als Differenz oder Summe asynchron aktualisierter Quellen gebildet wird.

## MQTT-Brücke: Status folgt dem Server (0.40.3, 20.11.2026)

**Auslöser (Forum Dirk):** Nach einem Symcon-Absturz meldete sich die Brücke mit „Kein aktiver MQTT-Server verbunden.“ (Status 104) und blieb so, obwohl der Shelly weiter sendete; ein Modul-Update (= neues `ApplyChanges()`) stellte sie auf 102. **Ursache:** `MeterHubMqttBridge::ApplyChanges()` setzte den Status einmal; beim Start ist der Server noch nicht aktiv, und die Brücke hörte nicht auf seine Statusänderungen. **Regel für jedes Kind-Modul mit Elternteil (Splitter/IO):** Status aus dem Elternstatus ableiten UND `RegisterMessage($eltern, IM_CHANGESTATUS)` + `MessageSink` (Status aus `$Data[0]`, nicht aus dem noch alten gelesenen Wert), plus `IPS_KERNELMESSAGE`/`KR_READY` für den Start; beim Wechsel des Elternteils die alte Anmeldung lösen (Attribut `Parent`). Muster wie ESPHomeHub/RoboHub (live bestätigt). Die Datenwege (`GetDevice()`, `ReceiveData()`) lesen den Serverstatus schon immer live; nur die **Anzeige** war betroffen. Prüfung: `test-shelly-mqtt.php` 7, Mutationsproben „Brücke:“ in `mutate-shared.php`. **Noch nicht an einem echten Neustart gesehen.**
