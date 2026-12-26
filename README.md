# Samsung Tizen für IP-Symcon

[English version](README.en.md)

Steuert Samsung-Fernseher mit Tizen: **Ein/Aus und Eingang, schaltbar und mit Rückmeldung**, dazu Lautstärke und Stumm.

Dieses Repository ist ein Fork von [Acer90/SamsungTizen](https://github.com/Acer90/SamsungTizen) (Swen Babenschneider). Das Modul wurde in Version 2.x weitgehend neu geschrieben, die Arbeitsweise folgt dem Homebridge-Plugin [homebridge-samsung-tizen](https://github.com/tavicu/homebridge-samsung-tizen).

| Funktion | Weg | Rückmeldung |
|---|---|---|
| Ein/Aus | lokal | sofort über SSDP, sonst alle 10 s |
| Lautstärke, Stumm | lokal (UPnP) | alle 30 s |
| Eingang (HDMI 1–4, TV) | SmartThings-Cloud | beim Schalten über Symcon sofort, sonst alle 30 s |

## Bitte zuerst lesen

- **Ersatz, kein Zusatz.** Das Modul verwendet dieselben Kennungen (GUID) wie „Samsung Tizen“ aus dem Module Store und kann nicht gleichzeitig mit ihm installiert sein.
- **Eingang nur mit SmartThings-Token.** Tokens, die seit dem 30.12.2024 erstellt werden, gelten nur 24 Stunden. Dauerhaft funktioniert der Eingang daher nur mit einem älteren Token, und auch das nur, solange Samsung diese weiter zulässt (Quellen: [SmartThings-Dokumentation](https://developer.smartthings.com/docs/getting-started/authorization-and-permissions), [Ankündigung zu alten Tokens](https://community.smartthings.com/t/update-on-long-lived-personal-access-tokens-pats-expiration-delayed-new-features-coming/314618)). **Einen alten Token daher nicht löschen**, er lässt sich nicht ersetzen. Ein/Aus, Lautstärke und Stumm brauchen kein SmartThings.
- **Getestet** bisher nur mit zwei Fernsehern unter Symcon 9.1 (Docker).
- **Entfallen** gegenüber dem Original: Apps starten und auflisten, Webseite öffnen, Kanalwahl.

## Voraussetzungen

- IP-Symcon ab Version 8.0
- Samsung-Fernseher mit Tizen (ab 2016), im selben Netz wie Symcon
- feste IP-Adresse für den Fernseher
- Symcon im Docker-Container: Host-Netzwerk, damit SSDP und Wake-on-LAN ankommen

## Installation

1. **Backup von Symcon erstellen.**
2. Ist „Samsung Tizen“ aus dem Module Store installiert, dieses zuerst entfernen.
3. In der Kern-Instanz „Modules“ (Module Control) diese Adresse hinzufügen:
   `https://github.com/roe1974/Symcon-SamsungTizen`
4. Fragt Symcon, ob das Modul durch das aus dem Module Store ersetzt werden soll: **immer „Nein“.** „Ja“ entfernt dieses Modul und installiert das Original. Abschalten lässt sich die Frage in „Modules“ unter „Erweiterte Einstellungen“ → Haken „Prüfe Transfer zum Store“ entfernen.
5. Eine Instanz „SamsungTizen“ anlegen. Den nötigen Multicast Socket legt das Modul selbst an.

Neue Versionen gibt es in „Modules“ über „Auf Aktualisierungen prüfen“.

## Einrichten

Diese Angaben werden gebraucht:

| Angabe | Wofür | Woher |
|---|---|---|
| **IP-Adresse** | immer | am Fernseher im Netzwerkstatus oder im Router. Im Router fest vergeben |
| **MAC-Adresse** | zum Einschalten | am Fernseher im Netzwerkstatus oder im Router, Format `AA:BB:CC:DD:EE:FF`. LAN und WLAN haben verschiedene Adressen: die der verwendeten Verbindung nehmen |
| **Geräte-ID** (`deviceId`) | nur für den Eingang | [my.smartthings.com/advanced](https://my.smartthings.com/advanced) → Devices → Fernseher. Er muss vorher in der SmartThings-App angemeldet sein |
| **SmartThings-Token** | nur für den Eingang | [account.smartthings.com/tokens](https://account.smartthings.com/tokens), mit Leserechten und Ausführungsrechten für Geräte. Neue Tokens gelten nur 24 Stunden, siehe oben |

Ohne Geräte-ID und Token funktionieren Ein/Aus, Lautstärke und Stumm trotzdem. Die beiden Felder dann leer lassen.

Wer homebridge-samsung-tizen verwendet, findet alle vier Werte in der `config.json`: `ip`, `mac`, `deviceId` und `apiKey`.

1. IP- und MAC-Adresse eintragen, für den Eingang auch Geräte-ID und Token.
2. Bei Bedarf Namen für die Eingänge vergeben, z. B. „Apple TV“. Sie erscheinen in der Variable „Input“.
3. Läuft der Ton über eine Soundbar oder einen Verstärker, **„Ton über Soundbar oder Verstärker“** anhaken (siehe unten).
4. „Aktiv“ einschalten und übernehmen.
5. „Ausschalten“ oder „Einschalten“ in der Instanz testen. Beim ersten Tastenbefehl fragt der Fernseher um Erlaubnis, das mit der Fernbedienung bestätigen.

**Den SmartThings-Token nie veröffentlichen**, auch nicht in Screenshots oder Fehlerberichten.

### Soundbar oder Verstärker

Kommt der Ton nicht aus dem Fernseher, z. B. bei einer Soundbar an HDMI ARC/eARC, regelt die Fernbedienung deren Lautstärke. Der Fernseher meldet dann nur seinen eigenen Wert, der nicht stimmt. Mit dem Haken entfallen deshalb „Volume“ und „Mute“, und das Modul fragt sie nicht mehr ab.

**Achtung:** Vorhandene Variablen „Volume“ und „Mute“ werden dabei gelöscht. Nimmt man den Haken wieder weg, werden sie mit neuen IDs angelegt.

## Variablen

| Name | Typ | |
|---|---|---|
| Power | Boolean | zeigt ein/aus und schaltet |
| Input | Integer | 0 = aus, unbekannt oder TV-App · 8–11 = HDMI 1–4 · 14 = TV |
| Volume | Integer | 0–100, nicht bei Soundbar |
| Mute | Boolean | aus, wenn der Fernseher aus ist, nicht bei Soundbar |

Geschaltet wird mit `RequestAction($VariablenID, $Wert)`.

## PHP-Befehle

```php
SamsungTizen_SetPower($id, true);              // ein/aus, schaltet nur, wenn nötig
SamsungTizen_TogglePower($id);
SamsungTizen_SetInput($id, 'HDMI2');           // HDMI1 … HDMI4, digitalTv
SamsungTizen_SendKeys($id, 'KEY_HOME;KEY_UP'); // Tasten, mit Strichpunkt getrennt
SamsungTizen_WakeUp($id);                      // nur Wake-on-LAN
SamsungTizen_UpdateStatus($id);                // Eingang und Lautstärke jetzt abfragen
SamsungTizen_CheckPower($id);                  // Ein/Aus jetzt prüfen
SamsungTizen_ResetKey($id);                    // Verbindungs-Token löschen
```

## Umstieg vom Original

- Modul-GUID, Präfix und Idents sind unverändert.
- „Status“, „Input“, „Volume“ und „Mute“ werden mit ihren IDs weiterverwendet. „Status“ behält dabei seinen Namen, bei neuen Instanzen heißt die Variable **„Power“**. Sie kann jederzeit umbenannt werden.
- **„Starten“ wird automatisch gelöscht**, geschaltet wird jetzt über „Power“ bzw. „Status“. Skripte und Visualisierungen vorher anpassen.
- „Token“, „Apps“, „RunningApp“ und „Channel“ werden nicht mehr gebraucht und lassen sich mit einem Knopf in der Instanz löschen.
- Der alte WebSocket Client wird nicht mehr verwendet. Hängt nichts anderes daran, kann er gelöscht werden.

## Fehlersuche

Das Modul schreibt nichts ins Meldungslog. Einzelheiten stehen im Debug-Fenster der Instanz.

- **Fernseher geht nicht an:** MAC-Adresse prüfen und am Fernseher das Einschalten über das Netzwerk erlauben.
- **Rückmeldung kommt erst nach 10 s:** SSDP kommt nicht an. Docker-Netzwerk und Multicast im Netz prüfen.
- **Eingang bleibt auf „–“:** Token abgelaufen oder Geräte-ID falsch, siehe Status der Instanz.

## Änderungen

**2.2.1** (Dezember 2026, roe1974)
- Neue Adresse des Repositorys, sonst unverändert

**2.2** (Dezember 2026, roe1974)
- Neue Einstellung „Ton über Soundbar oder Verstärker“: ohne „Volume“ und „Mute“
- „Mute“ geht beim Ausschalten des Fernsehers auf aus

**2.1.1** (Dezember 2026, roe1974)
- Die Variable „Status“ heißt bei neuen Instanzen „Power“, bestehende behalten Name und ID

**2.1** (Dezember 2026, roe1974)
- „Status“ schaltet und zeigt an, „Starten“ entfällt
- Zustand wird direkt vor KEY_POWER geprüft (wichtig, wenn ein Gerät den Fernseher über HDMI-CEC mitschaltet)

**2.0** (Dezember 2026, roe1974)
- Neu geschrieben: Ein/Aus lokal mit SSDP-Rückmeldung, Eingang über SmartThings, Lautstärke und Stumm über UPnP

Die Versionen davor stammen von Swen Babenschneider.

## Lizenz

[GNU General Public License v3.0](LICENSE), wie das Original. Dieses Projekt steht in keiner Verbindung zu Samsung oder Symcon.
