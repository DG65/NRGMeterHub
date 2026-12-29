Deutsch | [English](README.en.md)

# MeterHub

![Symcon](https://img.shields.io/badge/Symcon-PHPModul-blue)
![Modul Version](https://img.shields.io/badge/Modul_Version-0.38.4-blue)
![Symcon Version](https://img.shields.io/badge/Symcon_Version-9.0%2B-blue)
![License](https://img.shields.io/badge/License-PolyForm_Noncommercial_1.0.0-lightgrey)
[![Check Style](https://github.com/DG65/NRGMeterHub/actions/workflows/check-style.yml/badge.svg)](https://github.com/DG65/NRGMeterHub/actions/workflows/check-style.yml)
[![PayPal](https://img.shields.io/badge/PayPal-Me-blue?logo=paypal)](https://paypal.me/DietmarGureth)

Symcon-Modul, das Energiezähler verschiedener Hersteller direkt per **Modbus TCP**
ausliest — ein gemeinsames Treibergerüst statt eines Moduls pro Hersteller, analog
zum [InverterHub](https://github.com/DG65/NRGInverterHub).

**Teil des NRG-Stack** — dem Energie-Modulverbund von DG65.

**Status: stabil.** MeterHub ist seit Version 0.32.5 im stabilen Kanal des Symcon-Stores. Die
Register-Zuordnungen basieren auf den öffentlich verfügbaren Modbus-Protokolldokumenten der
Hersteller (Siemens Gerätehandbuch L1V30415167A, Janitza Modbus-Adressenliste UMG 604-PRO) und
wurden teils an echten Geräten bestätigt; Zähler, die noch nicht an echter Hardware geprüft sind,
stehen unten ausdrücklich als experimentell. Rückmeldungen zu falschen/fehlenden Werten sind
weiter willkommen — bitte mit Zählertyp und betroffenem Register melden.

## Zähler-Gruppen: viele Zähler, ein Knoten im Energiefluss

> **Der schnellste Weg zu einem aufgeräumten Energiefluss.** Statt dutzende Einzelzähler im Dashboard zu
> zeigen, fasst du sie zu Gruppen zusammen — und klappst sie bei Bedarf wieder auf. Verbrauch je Raum,
> Geschoss, Mietpartei oder Gerätegruppe auf einen Blick, Licht oder Steckdosen einer Gruppe mit einem
> Klick schalten. Ohne Formel, ohne Konfiguration im Dashboard.


Mehrere Zähler, die zusammengehören (zum Beispiel jede Leuchte eines Geschosses, eine Klimaanlage und
eine Wärmepumpe, alle Zähler einer Mietpartei), lassen sich zu **einem** Knoten im Energiefluss des
NRG-Stack Dashboards zusammenfassen. Ein langer Druck darauf klappt die Gruppe auf und zeigt die
einzelnen Geräte, auf Wunsch mehrere Ebenen tief. **Dafür brauchst du keine Formel und keinen Eintrag
im Dashboard.** Die Gruppe ist ein virtueller Zähler (`MeterHubVirtual`); das Dashboard findet ihn
von selbst.

![Der Sammelknoten „Heizung / Klima“ im Energiefluss](.docs/zaehler-gruppieren/dashboard-ebene-1.jpg)

**In vier Schritten:**

1. **Virtuellen Zähler anlegen:** Instanz hinzufügen, im Schnellfilter „Virtueller“ eintippen, das Modul
   „NRG-Stack MeterHub Virtueller Zähler“ wählen. Unter „Zählerbezeichnung“ den Namen der Gruppe eintragen.
2. **Die Zähler einsortieren:** Im Bereich „Zähler“ bei „Zähler-Instanz oder Gerät“ den ersten Zähler wählen
   und „Als Mitglied verknüpfen“ klicken, für jeden weiteren Zähler ebenso. Das legt Verknüpfungen
   (Links) unter der Gruppe im Objektbaum an. Alles, was dort hängt, ist Mitglied; jedes zählt mit 100 %,
   die Gruppe ist also die Summe. Ein Anteil von −100 % zieht ab.
3. **Funktion wählen:** Bei „Funktion (fürs Dashboard)“ die passende Funktion einstellen (Wärmepumpe,
   Beleuchtung, Klimaanlage …). Danach „Übernehmen“. Im Bereich „Prüfung & Vorschau“ steht die fertige
   Formel mit den aktuellen Werten.
4. **Im Dashboard** steht die Gruppe als Knoten mit einem Abzeichen, das die Zahl der Mitglieder zeigt.
   Ein **langer Druck**, bis der Ring grün wird, klappt sie auf. Ein langer Druck auf den Mittelknoten
   geht eine Ebene zurück.

![Aufgeklappt: „Heizung / Klima“ in der Mitte, die Mitglieder darum](.docs/zaehler-gruppieren/dashboard-aufgeklappt.jpg)

**Der Assistent führt dich durch (ab 0.38.0).** Ganz oben im virtuellen Zähler steht das Panel „Assistent“: Du wählst
„Gruppe“, „Rest berechnen“ oder „Aufteilen“ und verknüpfst Zähler mit **„Als Summand“** oder **„Als Abzug (−100 %)“**,
der Anteil wird für dich gesetzt. Er startet auch aus jedem MeterHub-Zähler (auch Inexogy/Discovergy), und die Zähler dürfen
aus jedem Modul stammen, zum Beispiel Homematic.

**Gruppen lassen sich verschachteln.** Ein Mitglied darf selbst ein virtueller Zähler sein („Licht
Gesamt“ enthält „OG“, „EG“ und „Außen“, jede davon ihre Leuchten). Kommt ein Gerät dazu, legst du einen
Link unter die Gruppe, die Kachel zieht von selbst nach.

![Objektbaum mit zwei Ebenen](.docs/zaehler-gruppieren/objektbaum-zwei-ebenen.png)

**Gruppen schalten.** Messen die Geräte nicht nur, sondern lassen sich auch schalten (zum Beispiel ein
Z-Wave-Aktor je Leuchte), bekommt die Gruppe von selbst zwei Variablen: **„Gruppe schalten“** (Ein/Aus
für alle Mitglieder) und **„Gruppenstatus“** (aus, teilweise, an). Im Dashboard erscheint unter dem
Knoten ein kleiner Ein/Aus-Knopf. Mitgeschaltet werden nur Mitglieder mit positivem Anteil.

Die vollständige Anleitung mit allen Bildern, den Spalten der Mitglieder-Tabelle und den typischen
Stolpersteinen steht in der [Anleitung: Zähler-Gruppen](Anleitung-Zaehler-Gruppen.md).

## Dank

Ein herzliches Dankeschön an **Sepp Lausch** ([seppm im Symcon-Forum](https://community.symcon.de/u/seppm/summary)) — als aufmerksamer Betatester und mit seinem fundierten Fachwissen rund um KNX-Zählertechnik hat er maßgeblich dazu beigetragen, MeterHubVirtual praxistauglich zu machen: von der automatischen Erkennung ganzer Geräte-Familien über die korrekte Verdrahtung bidirektionaler KNX-Zähler (Lingg&Janke P14/P23/A14/A23) bis zu zahlreichen Praxis-Funden, die das Modul insgesamt robuster und verständlicher gemacht haben.

## Unterstützte Zähler

| Zähler | Umfang | Anmerkung |
|---|---|---|
| **Siemens SENTRON PAC2200** | Summen-Wirkleistung, Ø Spannung/Strom, Frequenz, Energie Bezug/Abgabe (Tarif 1+2), optional U/I/P/Q/S je Phase, Leistungsfaktor | Float32-Messgrößen ab Register 1, Energiezähler als **64-Bit-Double** ab Register 801. FC 0x03. |
| **Janitza UMG 604 / 605 / 509 / 512 / 806 / 96PA / 801** | Summen-Wirkleistung, Ø Spannung/Strom, Frequenz, Energie Bezug/Abgabe, optional U/I/P/Q/S je Phase, cos φ, Netzqualität (THD, Drehfeld) | Gemeinsame **klassische Janitza-Registerkarte**: Float32 ab Register 19000, Energie in Wh bei 19068/19076, THD ab 19110, Drehfeld 19052. Ø-Werte werden aus den Phasen berechnet. FC 0x03. |
| **Janitza UMG 800** | wie oben | Eigene, **frei konfigurierbare** Modbus-Karte — der Treiber folgt der ausgelieferten Werksvorgabe (Summe P 19030, Frequenz 19054, Bezug 19072, Abgabe 19080). Wurde die Zuordnung im Gerät (GridVis) geändert, stimmen die Adressen ggf. nicht. FC 0x03. |
| **Eastron SDM72D-M v2 / SDM630 v2** | Summen-Wirkleistung, Ø U/I, Frequenz, Energie Bezug/Abgabe, optional U/I/P/Q/S je Phase, Leistungsfaktor, L-L-Spannung, Neutralleiterstrom | **FC 0x04** (Input-Register), Float32 Big-Endian ab Reg. 0, Energie in kWh (Reg. 72/74). SDM630 nutzt dieselbe Karte. Modbus RTU → über RTU/TCP-Gateway. |
| **Eastron SDM120 / SDM220 / SDM230** (einphasig) | Wirkleistung, Spannung, Strom, Frequenz, Energie Bezug/Abgabe, optional Blind-/Scheinleistung und Leistungsfaktor | **FC 0x04**, Float32 Big-Endian, Modbus-Adresse ab Werk 1; die drei Geräte teilen dieselbe Registerkarte (Spannung 0, Strom 6, Wirkleistung 12, Scheinleistung 18, Blindleistung 24, Leistungsfaktor 30, Frequenz 70, Bezug 72, Abgabe 74). Reine RS485-Geräte — über die **Symbox-Brücke** oder ein RTU/TCP-Gateway. Anders als beim SDM630 keine Summenregister; jede Größe wird einzeln gelesen. Gegen nmakel/sdm_modbus, evcc und volkszaehler/mbmd gegengelesen und **von einem Tester an echter Hardware bestätigt**. Einphasig: kein Messmodus „dreiphasig/je Phase". |
| **Carlo Gavazzi EM24 / EM300 / ET340** | Summen-Wirkleistung, Ø U/I, Frequenz, Energie Bezug/Abgabe, optional U/I/P/Q/S je Phase | **FC 0x04**, Int32 **wortgetauscht (CDAB)** mit Skalierung (U ×0,1 · I ×0,001 · P ×0,1 · f ×0,1 · Energie ×0,1 kWh). Registerkarte nach OpenEMS. |
| **WhatWatt** | Summen-Wirkleistung (Bezug − Abgabe), Ø U/I, Energie Bezug/Abgabe (+ Tarif 1/2), optional U/I/P je Phase | **FC 0x04**, Float32 + 64-Bit-Double (Tarif-Energie), Big-Endian. Modbus TCP direkt. Getrennte Bezugs-/Abgabeleistung (501/505). |
| **Phoenix Contact EEM-EM375 / EEM-XM** | Summen-Wirkleistung, Ø U/I, Bezugsenergie, optional U/I/P je Phase | **FC 0x04**, Float32. EM375 ab Reg. 4096 (Unit-ID oft 255), EEM-XM ab Reg. 32774 (Unit-ID meist 1). Bei EEM-XM ggf. den WordSwap-Schalter nutzen. |
| **Shelly Pro 3EM** | Summen-Wirkleistung, Ø U/I, Frequenz, Energie Bezug/Abgabe, optional U/I/P je Phase sowie **Energiezähler je Phase** | **FC 0x04**, Float32 **wortgetauscht (CDAB)**; Wire-Adressen = Doku − 30000 (Messwerte ab 1011, Energie-Summe 1162/1164, je Phase 1182/1184 · 1202/1204 · 1222/1224). An echtem Gerät (Gen3) verifiziert. **Modbus TCP am Gerät aktivieren** (Einstellungen → Modbus, Port 502). |
| **Tasmota (HTTP)** | Zähler/Steckdosen mit Tasmota-Firmware (z. B. Nous A1T) und IR-Lesekopf mit SML-Skript: Wirkleistung (bei mehreren Phasen Summe), Energie Bezug/Abgabe, Ø U/I bzw. je Phase | **Kein Modbus**: eine HTTP-Abfrage (`Status 8`) je Takt im lokalen Netz, nur lesend. Standardblock `ENERGY` wird automatisch erkannt; bei SML-Skripten Sensor- und Feldnamen eintragen. **An echten Geräten bestätigt:** Nous-Steckdosen (mit und ohne Web-Passwort) und ein IR-Lesekopf mit SML-Skript (Test dallard, 15.11.2026). Das Format stammt sonst aus der Tasmota-Dokumentation, andere Geräte und Firmware-Stände können abweichen. Ein Web-Passwort am Gerät (Benutzer `admin`) trägst du im Formular ein; es wird nicht sichtbar abgelegt und als Parameter der Abfrage mitgeschickt (im lokalen Netz im Klartext, so verlangt es Tasmota). |
| **Shelly (MQTT, experimentell)** | Shelly Gen2/Gen3/Pro: Pro 3EM, Pro EM, Plus-/Pro-Steckdosen mit Leistungsmessung (`em`, `em1`, `pm1`, `switch`): Wirkleistung (bei Dreiphasen Summe), Energie Bezug/Abgabe, Spannung/Strom, optional je Phase | **Kein Abfragen, sondern Mithören:** Das Gerät sendet per MQTT an den MQTT-Server von Symcon, die Brücke `MeterHubMqttBridge` führt die Änderungsmeldungen (`events/rpc`) zusammen. Nur lesend, es wird nichts veröffentlicht. **An einer Shelly Plus Plug S bestätigt** (Transport, Leistung, Spannung, Zählerstand; Test dallard, 15.11.2026). Alle übrigen Modelle, darunter Pro 3EM und Pro EM, sind aus der Shelly-Dokumentation abgeleitet und noch nicht an echten Geräten gemessen, deshalb bleibt der Zählertyp „experimentell“. Geräte mit nur einem Kanal (Steckdose, 1PM, EM50) gelten als einphasig. Gen1 wird nicht unterstützt. Für den Pro 3EM bleibt Modbus der bessere Weg (Energiezähler je Phase). |
| **SMA Home Manager / Energy Meter (experimentell)** | SMA Sunny Home Manager 2.0 und SMA Energy Meter: Gesamtleistung (Bezug „+“, Einspeisung „−“), Energie Bezug/Einspeisung, optional Spannung/Strom/Leistung/Energie je Phase, Frequenz, Leistungsfaktor | **Kein Abfragen, sondern Mithören:** Das Gerät sendet seine Werte von selbst ins Netzwerk (Speedwire, Multicast 239.12.255.254, Port 9522), die Brücke `MeterHubSpeedwireBridge` empfängt sie. Nur lesend, am Gerät wird nichts eingestellt. Aus der SMA-Protokollbeschreibung „EMETER“ abgeleitet, **noch an keinem Gerät bestätigt**. Symcon muss im selben Netz sein wie das Gerät. |
| **go-e Controller** | Kern aus der Kategorie **Grid** (Wirkleistung, Energie Bezug/Abgabe), Ø U/I, optional U je Phase + N, I je Phase + N, **Stromsensoren 1–6** (I/P/cos φ) und die Kategorien **Home/Car/Relais/Solar/Akku** (Leistung + Energie Ein/Aus) | **FC 0x04**, Float32/Float64 Big-Endian; Wire-Adresse = Doku − 30001 (Spannungen ab 1000, Sensoren ab 1010, Kategorie-Blöcke im 26er-Raster ab 1046). Keine Frequenz (Register nicht implementiert); unbelegte Register liefern NaN statt Fehler und werden verworfen. An echtem Gerät verifiziert. **Modbus TCP am Gerät aktivieren** (go-e-App: Internet → Erweiterte Einstellungen → Modbus; danach ggf. einmal aus-/einschalten). Die go-e-**Wallboxen** bedient das Schwestermodul ChargerHub. |

| **Inexogy / Discovergy** (Cloud) | Bezug/Einspeisung (kumulativ, kWh), Gesamtleistung, optional Leistung und Spannung je Phase | **Kein Modbus** — Cloud-API (`api.inexogy.com`) über **OAuth 1.0a**. E-Mail und Passwort einmal im Fenster „Anmelden und Zähler abrufen“ eingeben; das Passwort wird nicht gespeichert, danach reichen die Zugriffs-Token. Skripte nutzen `MHUB_InexogyLoginWithPassword($id, $email, $passwort)`. Wird ein Token ungültig (HTTP 401, laut Inexogy-Doku möglich), meldet das Formular das klar — aber erst, wenn 5 Minuten lang keine Abfrage gelingt, denn Inexogy lehnt vereinzelt auch gültige Token ab; optional meldet sich MeterHub dann selbst neu an, wenn das Passwort in einem Tresor (Community-Modul „SymconSecrets") liegt — nie in MeterHub selbst. Für das abrechnungsverbindliche iMSys am Netzübergabepunkt; als solches kennzeichnen (Checkbox oben). Skalierung aus dem Alt-Modul verifiziert und gegen echte Zählerwerte geprüft; der OAuth-Handshake ist am eigenen Konto zu bestätigen. |
| **Meteocontrol blue'Log SCADA – Wechselrichter** | Wirkleistung AC, Ertrag gesamt (kumulativ), Netzfrequenz, Gerätetyp-Rückmeldung, optional U/I je Phase (AC) und Gleichstromseite (P/U/I) | **FC 0x03**, Float32 **wortgetauscht (CDAB)**, Registerblock ab 41000. Liest **ein** Gerät hinter einem blue'Log-Solarpark-Datenlogger über dessen **SCADA-Adresse** (= `UnitId` dieser Instanz — steht am blue'Log selbst: Geräteliste → Spalte „SCADA Adresse", NICHT 1). Byte-Reihenfolge und Momentanwert live an einer echten Solarpark-Anlage gegen unabhängig konfigurierte Verdrahtung verifiziert. |
| **Meteocontrol blue'Log SCADA – Zähler** | Wirkleistung gesamt, Bezug/Abgabe (kumulativ), Netzfrequenz, Gerätetyp-Rückmeldung, optional U/I je Phase, Blind-/Scheinleistung, Leistungsfaktor | **FC 0x03**, Float32 wortgetauscht (CDAB), Registerblock ab 43000 — gleiches Adressprinzip wie oben. Byte-Reihenfolge/Adress-Mechanismus verifiziert, die konkreten Registeradressen dieses Blocks hatten an der Test-Anlage aber kein eigenes Prüfobjekt (kein einzeln adressierter SCADA-Zähler vorhanden) — vor produktivem Einsatz gegen die Geräteanzeige abgleichen. |
| **Meteocontrol blue'Log SCADA – Datenlogger (Adresse 97)** | Wirkleistung AC als **Summe aller Wechselrichter** (beim blue'Log XC als Master inkl. der Slaves), **installierte und aktive Wechselrichter**, Gerätetyp-Rückmeldung; optional Leistungsregelung: verfügbare Wirk-/Blindleistung und wirksamer Wirkleistungs-Sollwert (%) | **FC 0x03**, Float32 wortgetauscht (CDAB), Register 10000–10010 und 10100 (P_AC_INV_SUM, PPC_INV_INST/AVAIL, PPC_P/Q_AC_AVAIL, PPC_P_SET_REL; SCADA ≥ 2.25 laut „SCADA Interface Register V2.27.0") unter der festen SCADA-Adresse **97** (= `UnitId`). Rein lesend. Die Suche bietet Adresse 97 bei jedem gefundenen blue'Log automatisch mit an. Live an einer echten Solarpark-Anlage gegen deren eigene Symcon-Abfrage verifiziert. **Kein Zählerstand im Gerät** — die SCADA-Schnittstelle dokumentiert unter 97 keine Energie. MeterHub rechnet deshalb **„Ertrag gesamt (hochgerechnet)"** aus der Park-Leistung hoch (Leistung × Zeit, Trapez zwischen zwei Messwerten, Lücken über 5 Abfragetakte bzw. mindestens 5 Minuten werden nicht überbrückt, negative Nachtwerte zählen als 0) und archiviert ihn wie einen Zählerstand. Genauer als die Hochrechnung ist die Summe der Wechselrichter-Zähler (E_TOTAL, z. B. per MeterHubVirtual). |
| **Meteocontrol blue'Log RPC** ⚠️ schreibend | Wirkleistung am Netzübergabepunkt (Ist, Register 2), **Wechselrichter-Wirkleistung (Summe, Register 0, Erzeugung)**, wirksamer Sollwert (Ist, %), Netzfrequenz — UND schreibt kontinuierlich einen Sollwert (relativ % oder absolut W) auf Slave-ID 10 | **FC 0x03 lesend / FC 0x10 (Preset Multiple Registers) schreibend**, Float32 wortgetauscht (CDAB). Direktvermarkter-/„3rd party"-Rolle laut Hersteller — dafür ist die Schnittstelle gedacht. Watchdog/Gültigkeitszeit (Register 5006) wird bei jedem Zyklus mitgeschrieben. **Vor der ersten Aktivierung sicherstellen, dass kein anderes System denselben Kanal bedient** — siehe Warnhinweis im Formular. **Nur lesen (ab 0.42.5):** Im Panel „Sollwert-Schreibzugriff“ steht die Auswahl „Sollwert schreiben“: „Nur lesen“ misst nur und schreibt nie (auch keinen Rückfallwert beim Deaktivieren). „Automatisch“ lässt bestehende Instanzen wie bisher schreiben und neue nur lesen; „Schreiben“ schaltet das Schreiben ausdrücklich ein. |
| **Meteocontrol blue'Log Power Control** ⚠️ schreibend | Wirkleistung (Ist, Netzübergabepunkt), Netzfrequenz — UND schreibt kontinuierlich einen Sollwert auf Slave-ID 1 | **FC 0x03 lesend / FC 0x10 schreibend**, Float32 wortgetauscht (CDAB). Diese Rolle gehört eigentlich dem **Netzbetreiber** — nur aktivieren, wenn das tatsächlich zutrifft. **Kein Watchdog/Gültigkeitszeit-Mechanismus** laut Herstellerdoku (anders als RPC): ein gesetzter Wert bleibt stehen, bis er aktiv überschrieben wird. Auch hier gilt die Auswahl „Sollwert schreiben“ (siehe RPC). |

Bei beiden Sollwert-Zählertypen lässt sich der Modus (relativ %/absolut W) umschalten, ein
Ausfallverhalten beim Deaktivieren wählen (Default-Sollwert vs. letzten Sollwert halten) und
`MHUB_SetBlueLogTarget($id, $wert)` von Skripten/EMS aus aufrufen. Ein so gesetzter Wert gilt, ohne das Feld im Formular zu überschreiben, bis du das Feld oder den Sollwert-Modus änderst und übernimmst. MeterHub berechnet den
Sollwert nicht selbst — eine etwaige Aggregationslogik (z. B. mehrere Direktvermarkter-
Quellwerte) bleibt außerhalb.

> ⚠️ **go-e Controller und Überschussladen — Zwei-Regler-Warnung:** Der Controller ist nicht
> nur Messzentrale. Je nach Konfiguration regelt er die go-e-Wallboxen **selbst**
> (PV-Überschussladen, Lastbegrenzung — eine geräteinterne Regelschleife). Wer stattdessen ein
> Energiemanagement die Wallboxen steuern lässt, muss die interne Regelung bewusst deaktivieren
> — sonst arbeiten zwei Regler gegeneinander an derselben Wallbox. Umgekehrt gilt: Regelt der
> Controller, darf das Energiemanagement die betroffenen Wallboxen nur **lesend** einbinden.
> Dieses Modul liest ausschließlich und ist von dem Konflikt nicht betroffen. Der Regelzustand
> ist über die Modbus-Karte des Controllers **nicht** sichtbar — er liegt an den Wallboxen
> selbst (go-e-Charger-API: `fup` = usePvSurplus, `loe` = Lastmanagement, `modelStatus` mit
> Klartextgrund wie *ChargingBecausePvSurplus*). Die passende Statusvariable gehört daher in
> ChargerHub, nicht hierher.

Die Janitza-Modelle mit klassischer Karte sind funktional identisch — der Zählertyp im
Formular dient nur der richtigen Beschriftung.

### Experimentell (noch nicht an echter Hardware geprüft)

| Zähler | Anmerkung |
|---|---|
| **Socomec Countis** (E23/E24/E27/E28/E34/E44) | FC 0x03; U/I/f als UInt32, P/Q als Int32, Energie UInt32. Skalen aus OpenEMS abgeleitet — **v. a. die Leistungs-Skala am Gerät prüfen**. |
| **MBS Professional 3-75** | EMU Professional 3/75 TCP (Drehstromzähler mit TCP/IP-Modul), FC 0x03. Bezug/Abgabe (kWh, 64-Bit-Zählerstand), Wirkleistung, Spannung, Frequenz, dazu Strom und Wirkleistung je Phase. Register nach der EMU-Spezifikation „Modbus TCP“ V1.2; An einem echten Gerät bestätigt. |

Bei experimentellen Zählern die Messwerte gegen die Geräteanzeige abgleichen; bei
unplausiblen Werten helfen der **WordSwap**- bzw. **Invers**-Schalter.

Registeradressen stehen im **Beschreibungsfeld** jeder Variable (Objekt-Manager, Spalte
„Beschreibung") — praktisch zum Abgleich mit dem Herstellerhandbuch.

## Module in diesem Repository

### MeterHub

Die eigentliche Datenauslese-Instanz. Ein Modul, ein `Zählertyp`-Auswahlfeld — je nach
gewähltem Zähler werden die passenden Datenpunkt-Gruppen (Schalter) und Register
freigeschaltet. Architektur:

- **`MHUB_ModbusTcpClient`** — gemeinsame Modbus-TCP-Grundfunktionen (Read Holding/Input
  Register, Datentyp-Hilfen inkl. Float32 und 64-Bit-Double), von allen Treibern genutzt.
- **`MHUB_MeterDriverInterface`** — Vertrag, den jeder Zähler-Treiber erfüllt (Basisvariablen,
  optionale Gruppen, Profile, `readFast`/`readSlow`). Zähler werden nur gelesen (Ausnahme: die beiden
  schreibenden blue'Log-Typen RPC/Power Control).
- **Treiber je Registerkarte** — `MHUB_Pac2200Driver` (Siemens), `MHUB_JanitzaClassicDriver`
  (klassische Janitza-Karte, deckt UMG 604/605/509/512/806/96PA/801 ab) und `MHUB_Umg800Driver`
  (UMG 800). Jeder Treiber kapselt Registeradressen, Datentypen und Blockaufteilung.

Alle globalen Klassennamen tragen bewusst den `MHUB_`-Präfix (Verbund-Konvention seit
25.07.2026) — ohne Präfix kollidieren gleichnamige Hilfsklassen, sobald ein Konsument (das
EMS) mehrere NRG-Stack-Module im selben PHP-Prozess lädt.

Einrichtung: Instanz anlegen, Zählertyp wählen, IP-Adresse (und bei Bedarf Port/Unit-ID)
eintragen, gewünschte Datenpunkt-Gruppen aktivieren, übernehmen.

**Rolle des Zählers:** Über „Rolle des Zählers" wird die Vorzeichen-Semantik festgelegt —
*Netz-/NAP-Zähler* (+ Bezug / − Einspeisung, als Eingang fürs EMS gedacht) oder
*Unterzähler / Verbraucher* (immer positiv). Stimmt die Richtung an der eigenen Anlage
nicht, dreht der Schalter **„Wirkleistung invertieren"** das Vorzeichen der
Gesamt-Wirkleistung um.

**Energie-Einheit (kWh/Wh):** Standardmäßig werden Energiewerte in kWh ausgegeben. Der
Schalter „Energie in Wh statt kWh ausgeben" stellt sie auf die Basiseinheit Wh um —
konsistent zur Leistung (W); die neue Symcon-Darstellung skaliert dann selbst auf
Wh/kWh/MWh. Bestehende Instanzen bleiben ohne Umschalten bei kWh (kein Sprung in der
Historie).

**Abfragetakt:** Momentanwerte (Leistung, Spannung, Strom, Frequenz) werden im Schnell-
Intervall gelesen, die Energiezähler im Langsam-Intervall.

**Variablen, Anzeige und Archiv:** Alle Variablen liegen direkt unter der Instanz (keine
Unterkategorien). Das Profil (Einheit, Nachkommastellen) kommt als Standarddarstellung der Variable,
nicht als benutzerdefiniertes Profil — das gehört dem Nutzer. Das Archiv (Logging) schaltet MeterHub
nicht von selbst ein: Sind eigene Variablen nicht archiviert, zeigt das Formular oben den Hinweis
„Archivierung fehlt" mit dem Knopf „Archivierung für diese Variablen einschalten" (bereits laufendes
Logging wird nie abgeschaltet). Archiv-Verdichtung und der Inexogy-Nachtrag wirken nur bei
archivierten Variablen; die Verdichtung ist für neue Instanzen standardmäßig aus. Welche Bereiche
des Formulars beim Öffnen auf-/zugeklappt, ausgeblendet und in welcher Reihenfolge sichtbar sind,
legt das Panel „Formular: Aufbau" fest.

### MeterHubDiscovery

Ein **Configurator**-Modul, das einen IP-Bereich im lokalen Netz nach Zählern auf
Modbus-TCP-Port 502 durchsucht:

1. Start- und End-IP eintragen (wird beim Anlegen anhand des eigenen Netzwerks vorbelegt,
   bleibt aber änderbar), optional eine Namens-Vorlage für neu anzulegende Instanzen.
2. „Netzwerk durchsuchen" klicken — nicht-blockierende, parallele Suche auf Port 502.
3. Für jede offene IP wird der Zählertyp anhand dokumentierter Standard-Unit-IDs und einer
   Plausibilitätsprüfung (Netzfrequenz 45–65 Hz **und** eine plausible Spannung) erkannt:
   PAC2200 (Frequenz auf Reg. 55), klassische Janitza-Karte (Frequenz auf 19050) und
   UMG 800 (Frequenz auf 19054) liegen jeweils auf unterschiedlichen Registern und lassen
   sich so trennen. Die klassischen Janitza-Modelle teilen sich eine Signatur — Discovery
   schlägt stellvertretend „Janitza UMG (klassische Map)" vor; das exakte Modell lässt sich
   danach in der Instanz einstellen (die Registerkarte ist ohnehin identisch).
4. Treffer erscheinen in der Ergebnistabelle — Klick auf „Erstellen" legt eine
   `MeterHub`-Instanz mit vorausgefüllter IP-Adresse, Unit-ID und Zählertyp an.

**Nicht automatisch gefunden:** Zähler hinter RTU/TCP-Gateways mit frei wählbarer Unit-ID (z. B. Socomec, MBS),
Zähler an einem ModBus Gateway wie dem RS485-Port der Symbox (z. B. die reinen RS485-Geräte Eastron
SDM120/220/230 — die Suche scannt nur TCP), der Phoenix EEM-XM, Inexogy (Cloud) und die schreibenden
blue'Log-Typen RPC/Power Control. Dort die MeterHub-Instanz von Hand anlegen, bei der Symbox mit dem
Verbindungsweg „Symbox-Gateway".

**IPs ignorieren:** Adressen in dieser Liste werden bei der Suche komplett übersprungen —
gedacht für andere Modbus-Geräte, die sonst Probe-Zeit kosten. Mehrere IPs Komma-getrennt.

**Namens-Vorlage:** leer lassen für den Standard „Zählertyp + laufende Nummer", oder ein
eigenes Muster mit den Platzhaltern `{zaehler}` `{ip}` `{unitid}` `{nr}` eintragen (z. B.
`{zaehler} Keller ({ip})`). Bei Funden der blue'Log-SCADA-Suche steht zusätzlich `{busaddr}`
(RS485-Busadresse) zur Verfügung, sonst bleibt er leer.

**Zweiter Suchmodus — blue'Log SCADA-Adressbereich:** für Meteocontrol-blue'Log-Solarpark-
Datenlogger. Statt eines IP-Bereichs (ein Gerät je IP) EIN fest bekannter blue'Log, aber viele
dahinter angeschlossene Geräte — jedes über seine eigene, am blue'Log selbst frei vergebene
SCADA-Adresse (Geräteliste am blue'Log → Spalte „SCADA Adresse"). blue'Log-IP, Port und
SCADA-Adressbereich eintragen, „blue'Log-Adressbereich durchsuchen" klicken — jede erkannte,
unterstützte Adresse (Wechselrichter/Zähler) erscheint in derselben Ergebnistabelle wie beim
normalen Netzwerk-Suchlauf. Nicht unterstützte Gerätetypen (Sensor, Tracker, Genset, Batterie,
Kraftwerksregler, das blue'Log selbst) werden gefunden, aber bewusst nicht vorgeschlagen.

Die blue'Log-IP muss nicht jedes Mal neu gesucht werden — „Bekannten Host übernehmen" schlägt
die Hosts bereits bestehender MeterHub-Instanzen vor. Vor dem eigentlichen Adressbereich-
Suchlauf lohnt sich „Schnittstellen prüfen": eine SCADA-Lizenz ist ein teures Zusatzmodul und
in der Praxis selten, die blue'Log-Standardlizenz enthält weder sie noch RPC — die Schaltfläche
zeigt, welche der drei Rollen (Power Control/RPC/SCADA) an dieser IP überhaupt antworten.

### MeterHubBridge (Brücke zum ModBus-Gateway, Symbox)

Wer Zähler über den eingebauten RS485-Port einer Symcon-Symbox (oder ein anderes native
„ModBus Gateway") anbindet, nutzt statt „Direkt" den Verbindungsweg **Symbox-Gateway**. Die
Anbindung läuft über dieses kleine Modul, das als einziges an das Gateway gehängt wird — die
MeterHub-Instanzen selbst bleiben ohne Elternteil, bestehende Direkt-Instanzen ändern sich
nicht.

1. Für das Gerät ein natives **„ModBus Gateway"** anlegen, dessen **DeviceID** (= Unit-ID) auf
   die Modbus-Adresse des Geräts stellen.
2. In der MeterHub-Instanz den Verbindungsweg „Symbox-Gateway" wählen, das Gateway auswählen
   und **„Brücke anlegen und verbinden"** klicken, dann „Änderungen übernehmen". (Von Hand
   geht es auch: eine „MeterHub Brücke" anlegen, über „Gateway ändern" mit dem Gateway
   verbinden und in der Instanz auswählen.)

**Eine Brücke bedient genau eine Unit-ID.** Mehrere Geräte mit verschiedenen Unit-IDs am selben
Bus brauchen je ein eigenes Gateway und je eine eigene Brücke. Die Brücke reicht Anfragen
unverändert durch (Lesen wie Schreiben) und liefert die Antwort base64-kodiert zurück. Der
Weg ist lesend am Rohcode von Symcons Referenzmodul (SymconBC, EM24-DIN) verifiziert, aber
noch nicht an vielen Geräten erprobt; das Schreiben (blue'Log RPC/Power Control) ist eine
ungetestete Ableitung und gehört nicht auf diesen Weg.

### MeterHubMqttBridge (Brücke zum MQTT-Server, Shelly)

Der Zählertyp **Shelly (MQTT, experimentell)** liest Shelly Gen2/Gen3/Pro, die ihre Daten per MQTT
senden. Wie bei der Symbox-Brücke trägt nur dieses kleine Modul die MQTT-Schnittstelle; die
MeterHub-Instanzen bleiben ohne Elternteil.

1. Den **„MQTT Server"** von Symcon anlegen (mit seinem Server-Socket).
2. Am Shelly (Weboberfläche → Einstellungen → MQTT) MQTT einschalten, IP und MQTT-Port des
   Symcon-Rechners eintragen und den **MQTT-Präfix** notieren (ab Werk die Geräte-ID, z. B.
   `shellypro3em-aabbccddeeff`).
3. Eine **„NRG-Stack MeterHub Brücke (MQTT)"** anlegen und mit dem MQTT-Server verbinden.
4. In der MeterHub-Instanz den Zählertyp „Shelly (MQTT, experimentell)" wählen, die Brücke
   auswählen und den MQTT-Präfix eintragen (bei Geräten mit mehreren Kanälen auch den Kanal).

Shelly sendet in `NotifyStatus` nur **Änderungen**; die Brücke führt sie je Gerät zusammen und
MeterHub holt den letzten Stand im eigenen Takt ab. Wer länger als 15 Minuten nichts sendet,
gilt als nicht verbunden; meldet sich das Gerät per Last Will offline, ebenso. Energiezähler
kommen bei manchen Geräten seltener als die Leistung — bis dahin bleibt die Variable leer. Die
Brücke hört nur zu (kein Veröffentlichen). Vorgesehen ist der MQTT-**Server** von Symcon; ob ein
MQTT-Client mit eigenem Broker funktioniert, ist nicht geprüft. Ungetestet an echtem Gerät.

### MeterHubSpeedwireBridge (SMA Home Manager / Energy Meter)

Der Zählertyp **SMA Home Manager / Energy Meter (experimentell)** liest die Werte, die diese Geräte
von selbst per Multicast ins Netzwerk senden.

1. Eine **„NRG-Stack MeterHub Brücke (SMA Speedwire)“** anlegen. Der dazugehörige **Multicast Socket**
   wird mit den passenden Werten vorbelegt (Empfangsport 9522, Multicast-Adresse 239.12.255.254) und
   muss aktiv sein.
2. In der Brücke prüfen, ob unter „Empfangene Geräte“ das Gerät mit seiner Seriennummer erscheint.
3. In einer MeterHub-Instanz den Zählertyp „SMA Home Manager / Energy Meter (experimentell)“ wählen.
   Bei mehreren Geräten zusätzlich die Seriennummer eintragen.

Kommt nichts an: Symcon und das Gerät müssen im selben Netz sein (Multicast geht in der Regel nicht
über Netzgrenzen, VPN oder Docker ohne Host-Netzwerk), und Netzwerkschalter mit „IGMP Snooping“ können
die Pakete zurückhalten. Die Auflösung der Werte folgt der SMA-Beschreibung (Leistung 0,1 W); bitte
beim ersten Gerät mit der Anzeige im Sunny Portal vergleichen.

## Funktionszuordnung (welcher Verbraucher hängt hier?)

Im Panel **„Funktionszuordnung"** lässt sich festlegen, *was* ein Zähler eigentlich misst.
Ausgangspunkt ist der **Messmodus** — er entscheidet, wie zugeordnet wird:

| Messmodus | Bedeutung | Zuordnung |
|---|---|---|
| **Dreiphasig** | ein Verbraucher über alle 3 Phasen (Netzanschluss, Wärmepumpe, …) | **eine** Funktion für den ganzen Zähler |
| **Einphasig getrennt** | 3 unabhängige einphasige Verbraucher | **je Phase** eine eigene Funktion |

Zur Auswahl stehen, nach Bereichen gruppiert:

- **Anlage:** Netzanschluss, Hausverbrauch, PV-Erzeugung, Batterie
- **Wärme/Klima:** Wärmepumpe, Heizung/Heizstab, Warmwasser, Klimaanlage, Lüftung
- **Mobilität:** Wallbox 1–5, Garage
- **Haushaltsgeräte:** Waschmaschine, Trockner, Spülmaschine, Backofen, Herd,
  Kühl-/Gefriergerät, Küche (gesamt)
- **Weitere Bereiche:** Pool, Sauna, Beleuchtung, Server/Netzwerk, Werkstatt,
  Sonstiger Verbraucher

Jeweils mit optionaler **eigener Bezeichnung** (z. B. „Garage hinten").

Die Zuordnung bewirkt dreierlei:

1. **Benennung + Icon** — betroffene Variablen heißen dann z. B. „Wärmepumpe — Wirkarbeit
   Bezug" und bekommen ein passendes Icon.
2. **Maschinenlesbar** — `MHUB_GetFunctions($id)` liefert Modus, Zuordnungen und die
   Variablen-IDs (Leistung/Bezug/Einspeisung) als JSON, sodass EMS oder Kacheln die
   Zuordnung automatisch übernehmen können.
3. **Optionale Sammel-Variablen** je Funktion (direkt unter der Instanz), die den zugeordneten
   Kanal spiegeln — praktisch für Charts und Automationen.

Für getrennte Energiezähler je Phase zusätzlich im Panel „Datenpunkte" die Gruppe
**„Energie je Phase"** aktivieren (beim Shelly Pro 3EM verfügbar).

## Gerät nicht erreichbar (ab 0.42.7)

Antwortet ein per IP angesprochener Zähler (Modbus TCP direkt oder HTTP) nicht, steht die Instanz sofort auf Fehlerstatus 201, und es werden keine Werte neu geschrieben. Ab dem dritten Lesezyklus ohne Antwort in Folge steht zusätzlich eine Zeile im Formular („Gerät unter … nicht erreichbar (seit …)“) und eine Meldung im Protokoll. Beide nennen ab 0.42.15 den Grund, zum Beispiel „Verbindung abgelehnt“ oder „verbunden, aber keine Antwort innerhalb der Wartezeit“; antwortet das Gerät wieder, kommt eine zweite Meldung. Häufigste Ursache: Der Router hat dem Gerät eine neue Adresse gegeben — eine feste Adresse im Router vermeidet das. Der virtuelle Zähler rechnet mit den letzten Werten weiter, nennt in seiner Prüfung, welches Mitglied einen Fehler meldet, und schreibt es einmal ins Protokoll.

## Vorzeichen-Konvention

Modulweit gilt: **+ = Bezug** aus dem Netz, **− = Einspeisung**. PAC2200 und UMG604 melden
ihre Summen-Wirkleistung bereits vorzeichenbehaftet; passt die Richtung durch Einbaulage
oder Verdrahtung nicht, hilft der Invers-Schalter.

### Vorzeichen und „gemessen" im Vertrag `MHUB_GetFunctions` / `MHUBV_GetFunctions`

*Seit 0.42.0 (Vertrag 1.6):* Die Verträge von MeterHub, virtuellem Zähler und Schätzzähler tragen `contractType: 'meter'` (Instanz und Zuordnung). Das Feld `meter` ist die Zählerart, nicht der Vertragstyp. Wer ein **eigenes Zähler-Modul** anbinden möchte, findet die Pflichtfelder in der [Anleitung](EIGENES_ZAEHLER_MODUL.md).

Für Konsumenten (Prognose, Dashboard, EMS, Stromflusskachel) ist das verbindlich, damit niemand raten muss:

- **`powerID`** zeigt immer auf die Leistung in **W**, nach Anwendung des Invers-Schalters. Die Richtung
  folgt der Zählerkonvention **+ = Leistung fließt in den gemessenen Zweig hinein**:
  - **`grid` (Netzanschluss): + = Bezug, − = Einspeisung.**
  - **`house` (Hausverbrauch): + = Verbrauch.** Im Normalbetrieb nie dauerhaft negativ. Ein dauerhaft
    negativer Hausverbrauch ist eine falsche Richtung am Zähler (Invers-Schalter) bzw. in der Formel des
    virtuellen Zählers, kein Messwert — Konsumenten sollen ihn nicht stillschweigend umdrehen.
  - **Verbraucher-Funktionen** (Wärmepumpe, Wallbox, Sonstiger Verbraucher …): + = Verbrauch.
  - **`pv` und `battery`: kein festgelegtes Vorzeichen.** Ein Erzeuger-Unterzähler misst je nach
    Einbau mit + oder −; Konsumenten verwenden bei `pv` den Betrag (so rechnet auch die eigene
    Richtungsprüfung).
- **Geprüft** wird die Richtung nur beim Netzanschluss (Diagnose `MHUB_GetDiagnostics`, Richtungsprüfung).
  Für `house` prüft MeterHub sie nicht; beim **virtuellen Zähler** trägt der Nutzer die Verantwortung
  über die Anteile (+/−) der Formel: Ergebnis = Σ (Anteil × Wert), „Hausverbrauch" heißt, dass dabei
  positiver Verbrauch herauskommt.
- **`measured` und `energyMeasured` sind zwei getrennte Fragen.** `measured` = ist die *Leistung* gemessen
  (Vertrag 1.0); `energyMeasured` = ist der *Zählerstand* gemessen oder aus der Leistung hochgerechnet
  (Vertrag 1.3, `false` nur beim blue'Log-Datenlogger Adresse 97). Der **echte MeterHub liefert nur
  `energyMeasured`** — eine lokal gelesene Leistung ist immer gemessen, ein eigenes Feld dafür wäre
  Ballast; fehlt `measured`, gilt `true`. Seit **0.31.5** meldet er zusätzlich `calculatedEnergyIDs`
  (Vertrag 1.4, Instanz-Ebene): die Variablen-IDs, deren Zählerstand hochgerechnet ist — auch für Zähler
  ohne Funktion. Der **virtuelle Zähler liefert `measured: true`** (Rechenergebnis gemessener Zähler)
  und seit **0.31.5** `energyMeasured` (Vertrag 1.5, an der Instanz **und** an der Zuordnung): `false`,
  sobald ein eingehender Term (Anteil ≠ 0, nicht ausgesetzt) einen hochgerechneten Zählerstand hat —
  eine eigene „Energie hochgerechnet"-Variable, eine Variable aus `calculatedEnergyIDs` eines MeterHub oder
  ein verketteter virtueller Zähler, der selbst `false` meldet. Fremdvariablen ohne bekannte Hochrechnung
  zählen als gemessen (Vertragsstandard, wenn das Feld fehlt).

### MeterHubVirtual (virtuelle Zähler)

Bildet **virtuelle Zähler aus einer Formel**. Diese Instanz ist die oberste Ebene, jedes Mitglied
ein Term mit einem **Anteil in Prozent**: Ergebnis = Σ (Anteil × Wert), getrennt für Leistung,
Bezug und Einspeisung. 100 % addiert voll, −100 % zieht voll ab, jeder Wert dazwischen ist ein
Teil-Anteil (bis zu zwei Nachkommastellen, z. B. exakt ein Drittel).

*Beispiel:* „Hausanschluss" (+100 %), „Wärmepumpe" (−100 %) und „Wallbox" (−100 %) ergeben
den unbekannten Rest des Hauses — alles, was weder Wärmepumpe noch Wallbox verbraucht. Weitere
Muster: *Sammeln* (Kühlschrank + Brunnenpumpe, je +100 %), *Durchreichen* (nur eine Zeile) und
*Aufteilen* (dieselbe Variable mit 60 % in der einen und 40 % in einer zweiten Instanz, z. B. für
zwei Mieter).

**Neu entdecken:** Eine Gruppe aus mehreren Zählern erscheint im NRG-Stack Dashboard als ein
aufklappbarer Knoten, ganz ohne Formel — siehe [Zähler-Gruppen](#zähler-gruppen-viele-zähler-ein-knoten-im-energiefluss).

**Mitglieder:** Neue Instanzen beziehen ihre Mitglieder aus dem **Objektbaum**: Alles, was als
Verknüpfung (Link) oder direkt unter der Instanz hängt, ist Mitglied, in der Reihenfolge seiner
Position dort. Ein Link auf eine andere virtuelle Zähler-Instanz verschachtelt sie (z. B. mehrere
Wallbox-Zähler unter „Fahrzeugbeladung"); Kreisverweise werden erkannt und blockiert, ein Link mit
gelöschtem Ziel erscheint als „Ziel fehlt". Instanzen mit der früheren Zeilentabelle rechnen
unverändert weiter und lassen sich per Knopf in Objektbaum-Mitglieder umwandeln (die alte Tabelle
wird gesichert). Instanzen aus der Zeit des Kürzel-/„hängt hinter"-Modells (vor 0.24.0) werden nicht
blind übernommen: Ein Migrations-Panel zeigt die bisherigen Zeilen als Vorschlag, nichts wird
automatisch übernommen.

**Prüfung statt Raten:** Was die Formel nicht verhindert, meldet die Prüfung: derselbe Datenpunkt
in zwei Zeilen derselben Instanz (würde doppelt gezählt), ein Mitglied, das auf die Instanz selbst
zeigt, Kreisverweise und **gemischte Einheiten** (W neben kW ergäbe still falsche Werte). Über
mehrere Instanzen hinweg darf dieselbe Variable bewusst anteilig vorkommen (*Aufteilen*). Ist
dasselbe Gerät zweimal Mitglied (z. B. eine Wallbox über ChargerHub **und** OCPPHub), nennt die
Prüfung beide samt Grund; bis zur Entscheidung zählt nur die erste Anbindung. Zieht eine Formel einen Unterzähler von einem **Zähler am Netzanschluss** ab (Cloud-Zähler wie Inexogy oder ein MeterHub mit der Funktion „Netzanschluss“) und gibt es im System PV oder eine Batterie, weist die Prüfung darauf hin: Der Netzzähler misst netto und steht bei Deckung durch PV bei etwa 0 W, die Differenz wird dann negativ. Als Ausgangswert eignet sich der Gesamtverbrauch besser. Ein Hinweis, keine Sperre.
Bei blockierenden
Fehlern wird bewusst **nicht gerechnet** — lieber kein Wert als ein falscher.

Die Instanz kann eine **Funktion** bekommen (Netzanschluss, Hausverbrauch, Wärmepumpe …), einmal für
die ganze Instanz. Über `MHUBV_GetFunctions($id)` — denselben Vertrag wie das Hauptmodul — erscheinen
virtuelle Zähler damit automatisch in der InverterHub-Stromflusskachel und im Sankey.

**Mitglieder nach außen (`members`, Vertrag 1.3):** Jede Zuordnung — und unabhängig von der
Funktion auch die Instanz selbst — liefert die Liste ihrer Terme (`name`, `factor` in Prozent,
`powerID`, `energyImportID`, `energyExportID`). Damit kann ein Konsument wie das NRG-Dashboard
einen Sammelknoten „aufschachteln": Ist ein Term selbst wieder ein virtueller Zähler, liefert
dessen `MHUBV_GetFunctions()` die nächste Ebene — MeterHubVirtual liefert bewusst nur die
eigene Ebene, die Rekursion macht der Konsument. Negative Anteile werden **nicht** weggelassen
(„Hausverbrauch ohne Wallboxen" besteht aus Hausanschluss +100 % und Wallboxen −100 %); der
Konsument erkennt „abgezogen" am Vorzeichen von `factor`. Die Instanzebene ist der Grund, warum
ein reiner Zwischenknoten (z. B. „Licht OG") keine Funktion braucht: `assignments` bleibt dort
leer, `members` nicht.

**Schaltgruppe (`switchID`/`switchStateID`, Vertrag 1.4):** Viele Mitglieder sind Aktoren, die
schalten UND messen (z. B. Z-Wave-Schaltaktoren mit Leistungsmessung) — ein virtueller Zähler
wie „Licht OG" ist damit fachlich nicht nur eine Summe, sondern auch eine Schaltgruppe. In der
Zeilentabelle trägt die Spalte „Schalter" die Bool-Variable des jeweiligen Mitglieds (`SwitchID`
in `Nodes`, `switchID` im Vertrag) — wird beim Übernehmen eines Geräts automatisch vorgeschlagen
(eindeutige Bool-Variable mit Aktion am selben Gerät), bei mehreren Schaltkanälen bewusst NICHT
geraten, sondern als Hinweis gemeldet; der Knopf „🔀 Schalter für vorhandene Zeilen suchen"
trägt das für ältere Zeilen nach. Gibt es mindestens ein Mitglied mit **positivem** Anteil und
Schalter, entstehen an der Instanz zwei weitere Variablen: „Gruppe schalten" (Bool, schaltbar)
und „Gruppenstatus" (0 aus / 1 teilweise / 2 an). **Nur positive Anteile werden mitgeschaltet**
— ein „Aus" auf „Hausverbrauch ohne Wallboxen" darf keine Wallbox (−100 %) abwerfen; einzeln
bleibt so ein abgezogenes Mitglied trotzdem über sein eigenes `switchID` schaltbar. Auch für
verkettete virtuelle Zähler gedacht: der Gruppenschalter einer Untergruppe ist für die
Elterngruppe ein ganz normales schaltbares Mitglied. `MHUBV_SwitchGroup($id, $on)` steht auch
für Skripte offen.

**Zähler automatisch finden:** Der Knopf „🔎 Zähler im System suchen" durchsucht die
Installation nach Datenpunkten mit W-/kW- bzw. kWh-Profil — also nach den Messwerten von
Steckdosen, Licht- und Jalousieschaltern, Zwischenzählern usw. Die Funde werden **je Gerät
gruppiert** (Leistung und Energie desselben Geräts landen in einer Zeile), und die
**Bezeichnung kommt aus dem Gerätenamen**.

Dabei wird geprüft: Datenpunkte ohne verwertbare Einheit werden übersprungen, bereits
eingetragene nicht doppelt vorgeschlagen, und **Ausgaben virtueller Zähler bleiben
ausgeschlossen** — sonst flösse ein berechneter Wert wieder als Quelle ein. Ebenso bleiben
**Variablen aus bekannten NRG-Stack-Modulen** außen vor (EMS, InverterHub, ChargerHub,
Prognose, Tibber Grid Rewards, StromGedacht, HeishaMon, Tessie, Gerätetausch (vormals MigrationsHub), Gleitender
Mittelwert, SteuerboxHub, GoodweET) — sie sind dort schon korrekt eingebunden, und ein
berechneter Wert (z. B. eine vom EMS ermittelte Hauslast) dürfte sonst versehentlich in eine
Berechnung zurückfließen, aus der er selbst stammt. Zusätzlich wird gemeldet, wenn ein
Energiezähler nicht archiviert ist oder eine Leistung seit über einer Woche nicht aktualisiert
wurde.

**Bezug und Einspeisung laufen nie rückwärts (seit 0.40.2).** Zieht ein virtueller Zähler Zähler ab (z. B. Haus minus
Wallboxen), ist sein Stand eine Differenz mehrerer Zähler, die zu leicht verschiedenen Zeiten aktualisieren, und wippt um
wenige Wh. Die Archiv-Aggregation „Zähler“ zählt nur Anstiege und würde jeden Rückgang beim nächsten Anstieg ein zweites
Mal zählen — Tages- und Monatswerte kämen etwa doppelt so hoch heraus. Deshalb gibt der virtuelle Zähler einen niedrigeren
Wert nicht aus: Der letzte Stand bleibt, bis die Summe ihn wieder übersteigt. Werte, die schon im Archiv stehen, bleiben, wie
sie waren. Im Panel „Berechnung“ abschaltbar.

**Schutz vor rückwärts laufenden Zählerständen (seit 0.40.0).** Ein kumulativer Zähler sinkt nie. Meldet ein Mitglied
trotzdem plötzlich einen niedrigeren Stand (typisch: eine Z-Wave-Steckdose, die zeitweise auf 0 fällt), hält der virtuelle
Zähler den letzten Stand, statt den Rückgang in die Summe zu rechnen — sonst sieht das Archiv daraus Verbrauch. Bleibt der
Stand 6 Stunden lang ununterbrochen niedriger, gilt der Zähler als getauscht, und die Summe läuft ohne Sprung weiter; der
Verbrauch dieser Stunden geht dabei verloren. Der Schutz gilt nur für Bezug und Einspeisung, nie für die Leistung. Im Panel
„Berechnung“ lässt er sich abschalten, etwa für ein Mitglied, das absichtlich neu startet (ein Tageszähler).

**Schutz vor unplausiblen Sprüngen (seit 0.42.13).** Meldet ein Mitglied auf einen Schlag mehr als 100 kWh **und** mehr als
1 % über seinem letzten Stand, wird der Wert zurückgehalten. Er zählt erst, wenn der Zähler danach noch einmal gemeldet hat,
der Stand immer noch so hoch ist und 6 Stunden vergangen sind; vom Stand 0 aus genügt die nächste Meldung. Fällt der Wert
vorher zurück, war es ein Fehlwert und wird verworfen. Ein echter großer Sprung kommt damit nur später an. Der Schalter ist
derselbe wie beim Rückschrittschutz.

**Falschen Zählerstand berichtigen (seit 0.42.13).** Ist eine Summe schon falsch, setzt der Knopf „Bezug und Einspeisung neu
aus den Mitgliedern setzen“ (Panel „Berechnung“, mit Rückfrage) die Stände auf die aktuelle Summe der Mitglieder und verwirft
zurückgehaltene Werte und Ausgleiche. Virtuelle Zähler, die diesen verwenden, brauchen danach denselben Knopf; die Meldung
nennt sie. Werte, die schon im Archiv stehen, ändert der Knopf nicht.

In einer gewachsenen Installation findet der Suchlauf schnell dreistellig viele Datenpunkte.
Vier **Filter** engen ihn ein — Suchbereich (nur unterhalb eines Objekts), Namensbestandteil,
„nur Geräte mit Energiezähler" (blendet Schalter aus, die bloß die Momentanleistung melden) und
„nur in den letzten 7 Tagen aktualisiert" (blendet Karteileichen aus). Sie wirken **sofort beim
Klick**, auch ohne vorher zu übernehmen. Das Ergebnis nennt den verwendeten Suchbereich und
zählt auf, was woran gescheitert ist — wurde alles wegfiltriert, sagt es das ausdrücklich.

Die Funde sind nur ein **Vorschlag**. Aufgenommen werden sie über „Fund auswählen", über „Zähler-
Instanz oder Gerät" (Leistung, Bezug und Einspeisung werden am Gerät automatisch gefunden) oder
über „Geräte-Familie erkennen" (mehrere gleichartige Geräte einer Kategorie auf einmal, z. B. MDT AZI
oder bidirektionale KNX-Zähler). Im Objektbaum-Modus legt „Als Mitglied verknüpfen" sofort einen
Link an; im Tabellen-Modus wird erst mit „Übernehmen" gespeichert. Welche Anteile gelten und was
abgezogen wird, entscheidet die Anlage — das Modul rät nicht.

Geliefert werden die Ausgaben `power` (W), `energy_import` und `energy_export` (kWh), soweit die
Mitglieder entsprechende Datenpunkte haben. Fehlt einer Zeile der Bezug (z. B. reine
Wirkleistungs-Aktoren), rechnet „Fehlende Energiewerte aus der Leistung hochrechnen" Leistung ×
Berechnungs-Intervall zu einer eigenen, als hochgerechnet gekennzeichneten Variable auf — keine
Schätzung, aber ungenauer als ein echter Zähler. Die Archivierung schaltet das Modul nicht von
selbst ein: Fehlt sie, bietet das Formular oben den Knopf „Archivierung für diese Variablen
einschalten".

**Aus einer Zählerinstanz heraus anlegen:** Meist entsteht ein virtueller Zähler aus zwei, drei
echten Zählern, die man ohnehin gerade vor sich hat. Deshalb hat jede MeterHub-Instanz das Panel
„🧮 Virtueller Zähler": die weiteren beteiligten Instanzen auswählen, die Rolle festlegen —
*übergeordnet* (der eigene Zähler zählt +100 %, die gewählten −100 % — ergibt den Rest) oder
*gleichrangig* (alle +100 % — ergibt die Summe) — und anlegen. Die Formel wird fertig vorbelegt,
die Variablen-IDs muss man nicht von Hand zusammensuchen.

Zwei Dinge macht der Generator bewusst *nicht*: Er legt **keinen zweiten** virtuellen Zähler an,
wenn dieses Gerät schon in einem steckt — dann ist die richtige Stelle die vorhandene Instanz,
sonst beginnt doppelte Buchführung. Und er überträgt **keine Funktionszuordnung**, denn belegte
der virtuelle Knoten dieselbe Funktion wie der echte Zähler, erschiene der Verbraucher in Kachel
und Sankey doppelt. Typisch ist, der übergeordneten Instanz anschließend „Hausverbrauch" zu
geben: der Rest ist dann alles, was nicht auf die untergeordneten Zähler entfällt.

Umgekehrt zeigt das Panel bei einem bereits eingebundenen Zähler an, **in welchem virtuellen
Zähler er steckt**.

### MeterHubEstimate (Schätzzähler)

Schätzt **Leistung und Energie von Geräten ohne eigene Messung**: Lampen, Unterputzaktoren, Zwischenstecker,
Lautsprecher, Router. Aus Schaltzustand, Helligkeit und Farbe (oder einer festen Angabe) entsteht eine
Leistung in W und ein fortlaufender Energiezähler in kWh — als ganz normale Variablen, die das NRG-Stack
Dashboard, Zählergruppen (MeterHubVirtual), das Symcon-Energie-Dashboard und die Prognose lesen können. Der
Vertrag `MHUBE_GetFunctions` ist derselbe wie bei den anderen Quellen, trägt aber `measured: false` und
`energyMeasured: false`: Wer die Werte weiterverarbeitet, kann sie von echten Messungen unterscheiden.

Drei Betriebsarten:

- **Feste Leistung:** ein Wert für „an“, einer für „aus“ (Standby). Für alles, was entweder läuft oder nicht.
- **Linear:** die Leistung steigt mit einer Stufe (Helligkeit, Lüfterstufe …) zwischen zwei Werten; optional mit
  Kurve (Gamma) für gedimmte Lampen.
- **Gerätedatenbank (Powercalc):** Hersteller und Modell suchen, laden, fertig. Für Lampen liegen echte
  Messtabellen vor (Leistung je Helligkeit, Farbtemperatur und Farbe). Die Daten werden **erst auf Ihren Klick**
  von GitHub geholt und in der Instanz gespeichert — danach ist keine Verbindung mehr nötig. Unterstützt sind
  die Rechenarten fest, linear und Messtabelle (rund 780 von 818 Modellen, Stand 20.11.2026); Modelle mit
  Unterprofilen oder anderen Rechenarten (composite, multi_switch …) werden nicht angeboten.

Der Zähler läuft **ereignisgesteuert**: jede Änderung einer Quellvariable (Schalter, Helligkeit, Farbtemperatur,
Farbe) rechnet sofort neu, und die bis dahin geltende Leistung zählt bis zu diesem Zeitpunkt in den Energiestand.
Ein Takt (Vorgabe 60 s) hält ihn am Laufen, solange sich nichts ändert. War Symcon länger als fünf Takte
(mindestens fünf Minuten) nicht aktiv, wird die Lücke **nicht** überbrückt — der Zähler bleibt stehen, statt zu raten.

Eine Schätzung ist nie so genau wie ein Zähler: die Datenbank enthält typische Werte, an Musterexemplaren
gemessen. Über viele Lampen summiert ist sie meist sehr gut, bei einer einzelnen Lampe ein guter Anhaltspunkt.
Die Archivierung der beiden Ausgaben schaltet das Modul **nicht** selbst ein — ein Hinweis mit Knopf erscheint
oben im Formular (der Energiestand bekommt dabei den Aggregationstyp „Zähler“).

> **Status:** neu in 0.41.0. Geprüft im Prüfstand (nachgebautes Symcon, die Datenbank-Anbindung gegen einen
> lokalen Testserver und einmal gegen das echte GitHub-Verzeichnis, die Messtabellen-Rechnung gegen die
> Python-Vorlage von Powercalc). An einer laufenden Symcon-Anlage noch nicht erprobt — Rückmeldungen willkommen.

**Quelle und Lizenz der Gerätedatenbank:** Die Rechenverfahren und die Datenbank stammen aus
[Powercalc für Home Assistant](https://github.com/bramstroker/homeassistant-powercalc) von Bram Gerritsen
und Mitwirkenden (MIT-Lizenz, Copyright (c) 2021 Bram Gerritsen). MeterHubEstimate ist eine eigene
PHP-Umsetzung und liefert keine Daten der Datenbank mit; die Testdaten unter `.tools/fixtures/powercalc/`
stammen daraus und tragen die Lizenzdatei.

## Verwandtes Projekt: InverterHub

MeterHub hat ein eng verwandtes Schwester-Repository:

- **MeterHub** (dieses Repo): Energiezähler per Modbus TCP
- **[InverterHub](https://github.com/DG65/NRGInverterHub)**: Wechselrichter per Modbus TCP —
  gleiches Treibergerüst, gleiche Bedienlogik

Beide Module sind **eigenständig lauffähig**; die Kopplung ist **beidseitig optional**. Fehlt
das jeweils andere Modul, entfallen lediglich die Zusatzfunktionen — es bricht nichts.

| Berührungspunkt | Was passiert |
|---|---|
| **Kombinierte Gerätesuche** | Ist MeterHub installiert, bietet die Netzwerksuche des `InverterHubDiscovery` gefundene **Energiezähler** gleich als MeterHub-Instanz zum Anlegen an — eine Suche findet Wechselrichter *und* Zähler. Umgekehrt sucht `MeterHubDiscovery` weiterhin eigenständig nur nach Zählern. |
| **Verbraucher-Kreise der Stromflusskachel** | Die `InverterHubTile` übernimmt die **Funktionszuordnung** dieses Moduls automatisch als Verbraucher-Kreise (Art, Bezeichnung, Leistungsvariable). Zusätzlich speist ein Zähler mit Funktion **„Netzanschluss"** die Netz-Leistung und einer mit **„Hausverbrauch"** die gemessene Hauslast — die Kachel läuft dadurch auch ganz ohne InverterHub-Instanz. |

Grundlage dafür ist die Abfragefunktion `MHUB_GetFunctions($id)` (siehe
[Funktionszuordnung](#funktionszuordnung-welcher-verbraucher-hängt-hier)), die Modus,
Zuordnungen und Variablen-IDs als JSON liefert.

## Installation

Über die Symcon-Modulverwaltung „Hinzufügen" mit der URL dieses Repositories:

```
https://github.com/DG65/NRGMeterHub
```

MeterHub ist seit Version 0.32.5 im stabilen Kanal. In der Modulverwaltung den Standardzweig
verwenden; Vorabstände erscheinen zuerst auf dem Zweig `beta`.

## Mitwirken / Fehler melden

Rückmeldungen zu falschen Registerwerten, fehlenden Datenpunkten oder neuen unterstützten
Zählern gerne als Issue auf GitHub. Besonders hilfreich: Zählertyp, betroffenes
Register/Ident und beobachteter vs. erwarteter Wert.

## Lizenz

PolyForm Noncommercial 1.0.0 — private/nicht-kommerzielle Nutzung ist frei, gewerbliche
Nutzung erfordert eine gesonderte Lizenz vom Rechteinhaber (DG65). Vollständiger Text:
[LICENSE](LICENSE). Spenden sind willkommen: [paypal.me/DietmarGureth](https://paypal.me/DietmarGureth).
