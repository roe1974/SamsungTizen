<?php

/*
 * SamsungTizen 2.2.1 – Samsung-Fernseher: Ein/Aus und Eingang mit Rückmeldung
 *
 * Umbau des Moduls „Samsung Tizen“ von Swen Babenschneider (Acer90/SamsungTizen, GPL-3.0).
 * Geändert von roe1974, Dezember 2026: https://github.com/roe1974/Symcon-SamsungTizen (Lizenz unverändert GPL-3.0).
 * Arbeitsweise nach dem Vorbild von homebridge-samsung-tizen 6.3 (Octavian Ruda, MIT):
 *   Ein/Aus lesen     lokal: SSDP-Meldungen des Fernsehers (kommen sofort) + regelmäßige Abfrage http://<TV>:8001/api/v2/
 *   Einschalten       lokal: Wake-on-LAN, im Standby KEY_POWER
 *   Ausschalten       lokal: KEY_POWER – nur, wenn der Fernseher wirklich läuft
 *   Eingang           SmartThings-Cloud (persönlicher Zugangsschlüssel): lesen und gezielt setzen
 *   Lautstärke/Stumm  lokal: UPnP (Port 9197)
 *
 * GUID, Präfix und Idents sind unverändert – bestehende Instanzen und Variablen-IDs bleiben erhalten.
 * Schreibt nichts ins Symcon-Meldungslog, nur in die Debug-Ausgabe der Instanz.
 */
class SamsungTizen extends IPSModule
{
    private const GUID_MULTICAST = '{BAB408E0-0A0F-48C3-B14E-9FB2FA81F66A}';
    private const ST_BASIS = 'https://api.smartthings.com/v1/devices/';
    private const WS_NAME = 'IPSymconTizen';      // wie im alten Modul – sonst fragt der Fernseher neu um Erlaubnis

    // Werte der Variable „Input“ => Bezeichnung bei SmartThings (Zahlen wie im alten Modul)
    private const EINGAENGE = [8 => 'HDMI1', 9 => 'HDMI2', 10 => 'HDMI3', 11 => 'HDMI4', 14 => 'digitalTv'];
    private const ALTE_VARIABLEN = ['VariableToken', 'VariableApps', 'VariableAppRunning', 'VariableChannel'];

    private const SPERRE_EIN = 25;                // s: so lange darf das Hochfahren dauern
    private const SPERRE_AUS = 8;                 // s: so lange darf das Ausschalten dauern
    private const NACHLAUF = 20;                  // s: ältere Modelle antworten nach dem Ausschalten noch rund 17 s

    public function Create()
    {
        parent::Create();

        $this->RegisterPropertyBoolean('Active', false);
        $this->RegisterPropertyString('IPAddress', '');
        $this->RegisterPropertyString('MACAddress', '');
        $this->RegisterPropertyString('BroadcastAddress', '');
        $this->RegisterPropertyBoolean('UseSSL', true);
        $this->RegisterPropertyInteger('Interval', 10);
        $this->RegisterPropertyInteger('Sleep', 400);
        $this->RegisterPropertyBoolean('Soundbar', false);

        $this->RegisterPropertyString('STToken', '');
        $this->RegisterPropertyString('STDeviceID', '');
        $this->RegisterPropertyInteger('STInterval', 30);
        $this->RegisterPropertyString('NameHDMI1', 'HDMI1');
        $this->RegisterPropertyString('NameHDMI2', 'HDMI2');
        $this->RegisterPropertyString('NameHDMI3', 'HDMI3');
        $this->RegisterPropertyString('NameHDMI4', 'HDMI4');

        $this->RegisterAttributeString('Token', '');

        $this->RegisterTimer('PowerTimer', 0, 'SamsungTizen_CheckPower($_IPS[\'TARGET\']);');
        $this->RegisterTimer('InputTimer', 0, 'SamsungTizen_UpdateStatus($_IPS[\'TARGET\']);');
    }

    public function Destroy()
    {
        parent::Destroy();
        if (!IPS_InstanceExists($this->InstanceID) && IPS_VariableProfileExists($this->Profil())) {
            IPS_DeleteVariableProfile($this->Profil());
        }
    }

    public function ApplyChanges()
    {
        $this->RegisterMessage(0, IPS_KERNELSTARTED);
        parent::ApplyChanges();

        $this->ProfilAnlegen();
        $this->RegisterVariableBoolean('VariableOnline', 'Power', '~Switch', 0);
        $this->RegisterVariableInteger('VariableInput', 'Input', $this->Profil(), 0);
        $this->EnableAction('VariableOnline');
        $this->EnableAction('VariableInput');

        // Ton über Soundbar oder Verstärker: der Fernseher kennt deren Lautstärke nicht, seine Werte wären falsch
        if ($this->ReadPropertyBoolean('Soundbar')) {
            foreach (['VariableVolume', 'VariableMute'] as $ident) {
                if ($this->VarID($ident) > 0) {
                    $this->UnregisterVariable($ident);
                }
            }
        } else {
            $this->RegisterVariableInteger('VariableVolume', 'Volume', '', 0);
            $this->RegisterVariableBoolean('VariableMute', 'Mute', '~Switch', 0);
            $this->EnableAction('VariableVolume');
            $this->EnableAction('VariableMute');
        }

        // „Starten“ gibt es seit 2.1 nicht mehr: geschaltet und angezeigt wird über „Power“ (VariableOnline)
        if ($this->VarID('VariableRun') > 0) {
            $this->UnregisterVariable('VariableRun');
        }

        // Token des alten Moduls übernehmen (dann ist keine neue Freigabe am Fernseher nötig)
        if ($this->ReadAttributeString('Token') === '' && ($id = $this->VarID('VariableToken')) > 0) {
            $this->WriteAttributeString('Token', trim((string) GetValue($id)));
        }

        $ip = $this->ReadPropertyString('IPAddress');
        $this->SetSummary($ip);
        // Von den vielen SSDP-Meldungen im Netz nur die dieses Fernsehers durchlassen
        $this->SetReceiveDataFilter('.*"ClientIP":"' . preg_quote($ip) . '".*');

        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;                                                  // weiter in MessageSink nach dem Start
        }

        foreach (['Bye', 'Alive', 'Nachlauf', 'Sperre', 'SperreWert', 'Fehler', 'StPause', 'StBefehl'] as $b) {
            $this->Merke($b, 0);
        }

        if (!$this->ReadPropertyBoolean('Active') || $ip === '') {
            $this->SetTimerInterval('PowerTimer', 0);
            $this->SetTimerInterval('InputTimer', 0);
            $this->SetStatus(IS_INACTIVE);
            return;
        }

        $this->MulticastEinrichten();
        $this->SetStatus(IS_ACTIVE);
        $this->SetTimerInterval('PowerTimer', 500);
        $this->SetTimerInterval('InputTimer', $this->GetValue('VariableOnline') ? 3000 : 0);
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message === IPS_KERNELSTARTED) {
            $this->ApplyChanges();
        }
    }

    // Feste Einstellungen des Multicast Socket (SSDP)
    public function GetConfigurationForParent()
    {
        return json_encode([
            'Open'               => $this->ReadPropertyBoolean('Active'),
            'Host'               => '239.255.255.250',
            'Port'               => 1900,
            'BindIP'             => $this->LokaleIP(),
            'BindPort'           => 1900,
            'MulticastIP'        => '239.255.255.250',
            'EnableBroadcast'    => false,
            'EnableReuseAddress' => true,
            'EnableLoopback'     => false,
        ]);
    }

    // ------------------------------------------------------------------ Ein/Aus lesen

    // SSDP: „byebye“ = schaltet gerade aus, „alive“ = ist gerade angegangen. Hier nur vormerken, geprüft wird im Timer.
    public function ReceiveData($JSONString)
    {
        $d = json_decode($JSONString, true);
        if (!is_array($d) || ($d['ClientIP'] ?? '') !== $this->ReadPropertyString('IPAddress') || !$this->ReadPropertyBoolean('Active')) {
            return '';
        }
        $txt = (string) ($d['Buffer'] ?? '');
        if (strncasecmp($txt, 'NOTIFY', 6) !== 0 || !preg_match('/^NT:\s*upnp:rootdevice\s*$/mi', $txt)) {
            return '';
        }
        if (preg_match('/^NTS:\s*ssdp:byebye/mi', $txt)) {
            $this->SendDebug('SSDP', 'byebye', 0);
            $this->Merke('Alive', 0);
            $this->Merke('Bye', time() + 6);
            $this->Merke('Nachlauf', time() + self::NACHLAUF);
            $this->SetTimerInterval('PowerTimer', 300);
        } elseif (preg_match('/^NTS:\s*ssdp:alive/mi', $txt)) {
            $offen = $this->Merker('Bye') > 0;
            $this->Merke('Bye', 0);
            $this->Merke('Nachlauf', 0);
            if ($offen || !$this->GetValue('VariableOnline')) {
                $this->SendDebug('SSDP', 'alive', 0);
                $this->Merke('Alive', time() + 6);
                $this->SetTimerInterval('PowerTimer', 300);
            }
        }
        return '';
    }

    // Zustand prüfen und die nächste Prüfung planen (Timer; kann auch von Hand aufgerufen werden)
    public function CheckPower()
    {
        if (!$this->ReadPropertyBoolean('Active') || IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }
        $sem = 'SamsungTizen_Power_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($sem, 100)) {
            $this->SetTimerInterval('PowerTimer', 1000);
            return;
        }
        $bye = $this->Merker('Bye');
        $alive = $this->Merker('Alive');
        $weiter = 0;
        try {
            $weiter = $this->PowerAuswerten($this->Abfragen());
        } finally {
            // Kam während der Abfrage eine neue Meldung vom Fernseher, gleich noch einmal prüfen
            if ($this->Merker('Bye') > $bye || $this->Merker('Alive') > $alive) {
                $weiter = 300;
            }
            $this->SetTimerInterval('PowerTimer', $weiter > 0 ? $weiter : max(5, $this->ReadPropertyInteger('Interval')) * 1000);
            IPS_SemaphoreLeave($sem);
        }
    }

    // Rückgabe: ms bis zur nächsten Prüfung, 0 = normales Intervall
    private function PowerAuswerten(array $p): int
    {
        $jetzt = time();
        $an = $this->IstAn($p);
        $war = $this->GetValue('VariableOnline');

        // Nach einem Schaltbefehl gilt der gewünschte Zustand, bis der Fernseher ihn bestätigt oder die Zeit um ist
        if ($this->Merker('Sperre') > $jetzt) {
            if ($an === ($this->Merker('SperreWert') === 1)) {
                $this->Merke('Sperre', 0);
                $this->Merke('Fehler', 0);
                $this->SendDebug('Ein/Aus', 'bestätigt: ' . ($an ? 'ein' : 'aus'), 0);
            }
            return 1000;
        }

        if ($an) {
            $this->Merke('Fehler', 0);
            if ($war && $this->Merker('Bye') > $jetzt) {
                return 700;                                          // hat sich abgemeldet, meldet aber noch „on“: gleich wieder schauen
            }
            $this->Merke('Bye', 0);
            $this->Merke('Alive', 0);
            $this->SetzeStatus(true);
            return 0;
        }

        // Nicht erreichbar ohne Abmeldung (z. B. kurzer WLAN-Aussetzer): erst nach drei Fehlversuchen „aus“
        if ($war && !$p['da'] && $this->Merker('Bye') === 0) {
            $n = $this->Merker('Fehler') + 1;
            $this->Merke('Fehler', $n);
            if ($n < 3) {
                return 1500;
            }
        }
        $this->Merke('Fehler', 0);
        $this->Merke('Bye', 0);
        $this->SetzeStatus(false);
        return $this->Merker('Alive') > $jetzt ? 1000 : 0;           // hat sich gerade gemeldet, fährt vielleicht noch hoch
    }

    // Lokale Abfrage. da = antwortet, zustand = 'on' / 'standby' oder null, wenn das Modell PowerState nicht kennt
    private function Abfragen(): array
    {
        $ip = $this->ReadPropertyString('IPAddress');
        $r = $this->Http('GET', $this->TvUrl($ip), [], null, 1500, 1000);
        $j = json_decode($r['text'], true);
        $z = $j['device']['PowerState'] ?? null;
        $p = ['da' => $r['code'] > 0, 'zustand' => is_string($z) ? strtolower($z) : null];
        $this->SendDebug('Abfrage', json_encode($p), 0);
        return $p;
    }

    private function IstAn(array $p): bool
    {
        if (!$p['da']) {
            return false;
        }
        if ($p['zustand'] !== null) {
            return $p['zustand'] === 'on';
        }
        return $this->Merker('Nachlauf') <= time();                  // ohne PowerState: Nachlauf nach dem Ausschalten abwarten
    }

    private function SetzeStatus(bool $an): void
    {
        $neu = $this->GetValue('VariableOnline') !== $an;
        $this->SetzeWert('VariableOnline', $an);
        if ($neu) {
            $this->SendDebug('Ein/Aus', $an ? 'ein' : 'aus', 0);
            $this->SetTimerInterval('InputTimer', $an ? 3000 : 0);
        }
        if (!$an) {
            $this->SetzeWert('VariableInput', 0);
            if ($this->VarID('VariableMute') > 0) {
                $this->SetzeWert('VariableMute', false);             // nach dem Einschalten ist der Ton immer an
            }
        }
    }

    // ------------------------------------------------------------------ Schalten

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case 'VariableOnline':
                $this->SetPower((bool) $Value);
                break;
            case 'VariableInput':
                if (isset(self::EINGAENGE[(int) $Value])) {
                    $this->SetInput(self::EINGAENGE[(int) $Value]);
                }
                break;
            case 'VariableVolume':
                $v = max(0, min(100, (int) $Value));
                if ($this->Upnp('SetVolume', 'DesiredVolume', $v) !== null) {
                    $this->SetzeWert('VariableVolume', $v);
                }
                break;
            case 'VariableMute':
                if ($this->Upnp('SetMute', 'DesiredMute', $Value ? 1 : 0) !== null) {
                    $this->SetzeWert('VariableMute', (bool) $Value);
                }
                break;
        }
    }

    // Ein- oder ausschalten. Ist der Zustand schon richtig, passiert nichts (KEY_POWER ist ein Umschalter!).
    public function SetPower(bool $Ein)
    {
        $sem = 'SamsungTizen_Power_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($sem, 6000)) {
            return false;
        }
        try {
            if ($this->Merker('Sperre') > time()) {
                $this->SendDebug('SetPower', 'schaltet gerade – ignoriert', 0);
                return $Ein === ($this->Merker('SperreWert') === 1);
            }
            $p = $this->Abfragen();
            if ($this->IstAn($p) === $Ein) {
                $this->SetzeStatus($Ein);
                return true;
            }
            $dauer = $Ein ? self::SPERRE_EIN : ($p['zustand'] === null ? self::NACHLAUF : self::SPERRE_AUS);
            $this->Merke('SperreWert', $Ein ? 1 : 0);
            $this->Merke('Sperre', time() + $dauer);
            if (!$Ein) {
                $this->Merke('Nachlauf', time() + self::NACHLAUF);
            }
            $this->Merke('Bye', 0);
            $this->SetzeStatus($Ein);                                // sofort anzeigen, bestätigt wird im Timer

            $ok = ($Ein && !$p['da']) ? $this->WakeUp() : $this->Tasten(['KEY_POWER'], $Ein);
            if (!$ok) {
                $this->SendDebug('SetPower', 'Befehl nicht angekommen', 0);
                $this->Merke('Sperre', 0);
                $this->Merke('Nachlauf', 0);
                $this->SetzeStatus(!$Ein);
            }
            return $ok;
        } finally {
            $this->SetTimerInterval('PowerTimer', 1000);
            IPS_SemaphoreLeave($sem);
        }
    }

    public function TogglePower()
    {
        return $this->SetPower(!$this->GetValue('VariableOnline'));
    }

    // Weckpaket (Wake-on-LAN) – an die Broadcast-Adresse und direkt an den Fernseher, je dreimal
    public function WakeUp()
    {
        $mac = @hex2bin(preg_replace('/[^0-9a-f]/i', '', $this->ReadPropertyString('MACAddress')));
        if ($mac === false || strlen($mac) !== 6) {
            $this->SendDebug('WakeUp', 'MAC-Adresse fehlt oder ist ungültig', 0);
            return false;
        }
        $paket = str_repeat("\xFF", 6) . str_repeat($mac, 16);
        $ip = $this->ReadPropertyString('IPAddress');
        $bc = trim($this->ReadPropertyString('BroadcastAddress'));
        if ($bc === '') {
            $bc = preg_replace('/\.\d+$/', '.255', $ip);             // Annahme: Netz /24
        }
        $ok = false;
        $s = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        if ($s === false) {
            return false;
        }
        @socket_set_option($s, SOL_SOCKET, SO_BROADCAST, 1);
        for ($i = 0; $i < 3; $i++) {
            foreach (array_unique([$bc, '255.255.255.255', $ip]) as $ziel) {
                if (@socket_sendto($s, $paket, strlen($paket), 0, $ziel, 9) === strlen($paket)) {
                    $ok = true;
                }
            }
            IPS_Sleep(100);
        }
        socket_close($s);
        $this->SendDebug('WakeUp', $ok ? 'gesendet' : 'fehlgeschlagen', 0);
        return $ok;
    }

    // Tasten senden, mehrere mit Strichpunkt getrennt (z. B. 'KEY_VOLUP;KEY_VOLUP')
    public function SendKeys(string $keys)
    {
        return $this->Tasten(array_values(array_filter(array_map('trim', explode(';', $keys)))));
    }

    // Verbindungs-Token löschen: beim nächsten Tastenbefehl fragt der Fernseher neu um Erlaubnis
    public function ResetKey()
    {
        $this->WriteAttributeString('Token', '');
        if ($this->VarID('VariableToken') > 0) {
            $this->SetValue('VariableToken', '');
        }
    }

    // ------------------------------------------------------------------ Eingang (SmartThings) und Lautstärke

    // Eingang gezielt wählen: 'HDMI1' … 'HDMI4', 'digitalTv'
    public function SetInput(string $Eingang)
    {
        $wert = $this->EingangWert($Eingang);
        if ($wert === 0 || !$this->StBereit()) {
            $this->SendDebug('SetInput', 'unbekannter Eingang oder SmartThings nicht bereit', 0);
            return false;
        }
        // Fernseher fährt gerade hoch: kurz auf ihn warten
        for ($i = 0; $i < 12 && $this->Merker('Sperre') > time() && $this->Merker('SperreWert') === 1; $i++) {
            IPS_Sleep(1000);
        }
        if (!$this->GetValue('VariableOnline')) {
            $this->SendDebug('SetInput', 'Fernseher ist aus', 0);
            return false;
        }
        $ok = $this->StBefehl('samsungvd.mediaInputSource', 'setInputSource', [$Eingang]);
        if ($ok) {
            $this->Merke('StBefehl', time() + 8);                    // ältere Rückmeldungen so lange ignorieren
            $this->SetzeWert('VariableInput', $wert);
            $this->SetTimerInterval('InputTimer', 9000);
        }
        return $ok;
    }

    // Eingang, Lautstärke und Stumm vom Fernseher holen (Timer, nur bei eingeschaltetem Fernseher)
    public function UpdateStatus()
    {
        if (!$this->ReadPropertyBoolean('Active') || !$this->GetValue('VariableOnline')) {
            $this->SetTimerInterval('InputTimer', 0);
            return 'Der Fernseher ist aus.';
        }
        $this->SetTimerInterval('InputTimer', max(20, $this->ReadPropertyInteger('STInterval')) * 1000);

        if (!$this->ReadPropertyBoolean('Soundbar')) {
            $v = $this->Upnp('GetVolume');
            if ($v !== null && preg_match('/<CurrentVolume>(\d+)</', $v, $m)) {
                $this->SetzeWert('VariableVolume', (int) $m[1]);
            }
            $v = $this->Upnp('GetMute');
            if ($v !== null && preg_match('/<CurrentMute>(\w+)</', $v, $m)) {
                $this->SetzeWert('VariableMute', in_array(strtolower($m[1]), ['1', 'true'], true));
            }
        }

        if (!$this->StBereit()) {
            return $this->ReadPropertyString('STToken') === '' || $this->ReadPropertyString('STDeviceID') === ''
                ? 'SmartThings: Zugangsschlüssel oder Geräte-ID fehlt.' : 'SmartThings pausiert gerade nach einem Fehler.';
        }
        // „refresh“ stößt den Fernseher an, seinen Stand zu melden – danach kurz warten und lesen
        if (!$this->StBefehl('refresh', 'refresh')) {
            return 'SmartThings antwortet nicht oder lehnt ab – Details im Debug der Instanz.';
        }
        IPS_Sleep(1500);
        $r = $this->StAnfrage('GET', '/status');
        if ($r === null) {
            return 'SmartThings antwortet nicht oder lehnt ab – Details im Debug der Instanz.';
        }
        if ($this->Merker('StBefehl') > time() || !$this->GetValue('VariableOnline')) {
            return 'Es wird gerade geschaltet.';
        }
        $main = $r['components']['main'] ?? [];
        $q = $main['samsungvd.mediaInputSource']['inputSource'] ?? $main['mediaInputSource']['inputSource'] ?? [];
        $quelle = (string) ($q['value'] ?? '');
        $kanal = (string) ($main['tvChannel']['tvChannelName']['value'] ?? '');
        $this->SendDebug('SmartThings', 'Eingang: ' . $quelle . ' (Stand ' . ($q['timestamp'] ?? '?') . '), Kanal/App: ' . $kanal, 0);
        // Enthält der Kanalname einen Punkt, läuft eine App des Fernsehers und kein Eingang
        $wert = strpos($kanal, '.') !== false ? 0 : $this->EingangWert($quelle);
        $this->SetzeWert('VariableInput', $wert);
        return 'OK – Eingang laut SmartThings: ' . ($quelle === '' ? 'unbekannt' : $quelle) . ($kanal === '' ? '' : ' (' . $kanal . ')');
    }

    // Knopf im Formular: nicht mehr benutzte Variablen des alten Moduls löschen
    public function RemoveOldVariables()
    {
        $n = 0;
        foreach (self::ALTE_VARIABLEN as $ident) {
            if ($this->VarID($ident) > 0) {
                $this->UnregisterVariable($ident);
                $n++;
            }
        }
        return $n;
    }

    private function EingangWert(string $quelle): int
    {
        if (strcasecmp($quelle, 'dtv') === 0) {
            $quelle = 'digitalTv';
        }
        foreach (self::EINGAENGE as $wert => $name) {
            if (strcasecmp($name, $quelle) === 0) {
                return $wert;
            }
        }
        return 0;
    }

    private function StBereit(): bool
    {
        return $this->ReadPropertyString('STToken') !== '' && $this->ReadPropertyString('STDeviceID') !== '' && $this->Merker('StPause') <= time();
    }

    private function StBefehl(string $faehigkeit, string $befehl, array $argumente = []): bool
    {
        $c = ['component' => 'main', 'capability' => $faehigkeit, 'command' => $befehl];
        if ($argumente) {
            $c['arguments'] = $argumente;
        }
        return $this->StAnfrage('POST', '/commands', ['commands' => [$c]]) !== null;
    }

    private function StAnfrage(string $methode, string $pfad, ?array $daten = null): ?array
    {
        $r = $this->Http($methode, $this->StUrl() . $pfad, [
            'Authorization: Bearer ' . trim($this->ReadPropertyString('STToken')),
            'Content-Type: application/json',
            'Accept: application/json',
        ], $daten === null ? null : json_encode($daten), 8000, 4000);

        if ($r['code'] >= 200 && $r['code'] < 300) {
            if ($this->GetStatus() >= IS_EBASE) {
                $this->SetStatus(IS_ACTIVE);
            }
            return json_decode($r['text'], true) ?: [];
        }
        $this->SendDebug('SmartThings', 'Fehler ' . $r['code'] . ': ' . substr($r['text'], 0, 400), 0);
        switch ($r['code']) {
            case 401:                                                // Schlüssel ungültig: Ruhe geben, bis neu übernommen wird
                $this->Merke('StPause', PHP_INT_MAX);
                $this->SetStatus(201);
                break;
            case 402:                                                // Samsung verlangt einen bezahlten API-Tarif
                $this->Merke('StPause', time() + 3600);
                $this->SetStatus(202);
                break;
            case 403:                                                // Gerät gehört nicht (mehr) zu diesem Konto
                $this->Merke('StPause', time() + 900);
                $this->SetStatus(203);
                break;
            case 429:                                                // zu viele Anfragen
                $this->Merke('StPause', time() + 60);
                break;
        }
        return null;
    }

    private function Upnp(string $aktion, string $feld = '', int $wert = 0): ?string
    {
        $dienst = 'urn:schemas-upnp-org:service:RenderingControl:1';
        $xml = '<?xml version="1.0" encoding="utf-8"?><s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" s:encodingStyle="http://schemas.xmlsoap.org/soap/encoding/">'
            . '<s:Body><u:' . $aktion . ' xmlns:u="' . $dienst . '"><InstanceID>0</InstanceID><Channel>Master</Channel>'
            . ($feld === '' ? '' : '<' . $feld . '>' . $wert . '</' . $feld . '>') . '</u:' . $aktion . '></s:Body></s:Envelope>';
        $r = $this->Http('POST', $this->UpnpUrl($this->ReadPropertyString('IPAddress')), [
            'Content-Type: text/xml; charset="utf-8"',
            'SOAPACTION: "' . $dienst . '#' . $aktion . '"',
        ], $xml, 2500, 1000);
        if ($r['code'] !== 200) {
            $this->SendDebug('UPnP', $aktion . ': Fehler ' . $r['code'], 0);
            return null;
        }
        return $r['text'];
    }

    // ------------------------------------------------------------------ Tasten über die lokale WebSocket-Verbindung

    // $ziel (nur bei KEY_POWER): gewünschter Zustand. Hat inzwischen das Apple TV den Fernseher über HDMI-CEC geschaltet,
    // wird nichts gesendet – die Taste ist ein Umschalter und würde ihn wieder zurückschalten.
    private function Tasten(array $tasten, ?bool $ziel = null): bool
    {
        if (!$tasten) {
            return false;
        }
        $sem = 'SamsungTizen_WS_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($sem, 5000)) {
            return false;
        }
        $s = null;
        try {
            $s = $this->WsVerbinden();
            if ($s === null) {
                return false;
            }
            if ($ziel !== null) {
                $p = $this->Abfragen();
                if ($p['zustand'] !== null && $this->IstAn($p) === $ziel) {
                    $this->SendDebug('Taste', 'nicht nötig – Fernseher ist schon ' . ($ziel ? 'ein' : 'aus'), 0);
                    return true;
                }
            }
            foreach ($tasten as $i => $taste) {
                if ($i > 0) {
                    IPS_Sleep(max(100, $this->ReadPropertyInteger('Sleep')));
                }
                $ok = $this->WsSenden($s, 1, json_encode(['method' => 'ms.remote.control', 'params' => [
                    'Cmd' => 'Click', 'DataOfCmd' => $taste, 'Option' => 'false', 'TypeOfRemote' => 'SendRemoteKey',
                ]]));
                $this->SendDebug('Taste', $taste . ($ok ? '' : ' – nicht gesendet'), 0);
                if (!$ok) {
                    return false;
                }
            }
            IPS_Sleep(400);                                          // erst verarbeiten lassen, dann trennen
            return true;
        } finally {
            if (is_resource($s)) {
                $this->WsSenden($s, 8, '');
                @fclose($s);
            }
            IPS_SemaphoreLeave($sem);
        }
    }

    // Verbindet und wartet auf „ms.channel.connect“. Ohne Token muss am Fernseher einmal „Zulassen“ gedrückt werden (30 s).
    private function WsVerbinden()
    {
        $ip = $this->ReadPropertyString('IPAddress');
        $ssl = $this->ReadPropertyBoolean('UseSSL');
        $token = $this->ReadAttributeString('Token');
        $ctx = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true, 'SNI_enabled' => false]]);
        $s = @stream_socket_client(($ssl ? 'ssl' : 'tcp') . '://' . $this->WsZiel($ip, $ssl), $nr, $txt, 2, STREAM_CLIENT_CONNECT, $ctx);
        if ($s === false) {
            $this->SendDebug('WebSocket', 'keine Verbindung: ' . $txt, 0);
            return null;
        }
        $pfad = '/api/v2/channels/samsung.remote.control?name=' . base64_encode(self::WS_NAME) . ($ssl && $token !== '' ? '&token=' . rawurlencode($token) : '');
        $ende = microtime(true) + ($ssl && $token === '' ? 30 : 5);
        fwrite($s, 'GET ' . $pfad . " HTTP/1.1\r\nHost: " . $this->WsZiel($ip, $ssl) . "\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
            . 'Sec-WebSocket-Key: ' . base64_encode(random_bytes(16)) . "\r\nSec-WebSocket-Version: 13\r\n\r\n");

        $puffer = '';
        while (($pos = strpos($puffer, "\r\n\r\n")) === false) {
            $teil = $this->WsLesen($s, $ende);
            if ($teil === null) {
                $this->SendDebug('WebSocket', 'keine Antwort beim Verbinden', 0);
                @fclose($s);
                return null;
            }
            $puffer .= $teil;
        }
        if (!preg_match('/^HTTP\/1\.1 101/', $puffer)) {
            $this->SendDebug('WebSocket', 'abgelehnt: ' . strtok($puffer, "\r\n"), 0);
            @fclose($s);
            return null;
        }
        $puffer = substr($puffer, $pos + 4);
        while (true) {
            while (($f = $this->WsFrame($puffer)) !== null) {
                if ($f['op'] === 9) {
                    $this->WsSenden($s, 10, $f['daten']);
                    continue;
                }
                $j = $f['op'] === 1 ? json_decode($f['daten'], true) : null;
                $ereignis = $j['event'] ?? '';
                if ($ereignis === 'ms.channel.connect') {
                    $neu = (string) ($j['data']['token'] ?? '');
                    if ($neu !== '' && $neu !== $token) {
                        $this->WriteAttributeString('Token', $neu);
                        $this->SendDebug('WebSocket', 'neuer Token gespeichert', 0);
                    }
                    IPS_Sleep(250);
                    return $s;
                }
                if ($f['op'] === 8 || in_array($ereignis, ['ms.channel.unauthorized', 'ms.channel.timeOut'], true)) {
                    $this->SendDebug('WebSocket', 'nicht zugelassen (' . $ereignis . ')', 0);
                    @fclose($s);
                    return null;
                }
            }
            $teil = $this->WsLesen($s, $ende);
            if ($teil === null) {
                $this->SendDebug('WebSocket', 'Fernseher hat die Verbindung nicht freigegeben', 0);
                @fclose($s);
                return null;
            }
            $puffer .= $teil;
        }
    }

    // Nächster Datenblock, null bei Zeitablauf oder getrennter Verbindung
    private function WsLesen($s, float $ende): ?string
    {
        stream_set_blocking($s, false);
        while (microtime(true) < $ende) {
            $d = @fread($s, 8192);
            if (is_string($d) && $d !== '') {
                stream_set_blocking($s, true);
                return $d;
            }
            if (feof($s)) {
                return null;
            }
            $r = [$s];
            $w = $e = null;
            @stream_select($r, $w, $e, 0, 200000);
        }
        return null;
    }

    // Nimmt einen vollständigen Rahmen aus dem Puffer, null wenn noch nicht alles da ist
    private function WsFrame(string &$puffer): ?array
    {
        if (strlen($puffer) < 2) {
            return null;
        }
        $len = ord($puffer[1]) & 0x7F;
        $kopf = 2;
        if ($len === 126) {
            if (strlen($puffer) < 4) {
                return null;
            }
            $len = unpack('n', substr($puffer, 2, 2))[1];
            $kopf = 4;
        } elseif ($len === 127) {
            if (strlen($puffer) < 10) {
                return null;
            }
            $len = unpack('J', substr($puffer, 2, 8))[1];
            $kopf = 10;
        }
        if (strlen($puffer) < $kopf + $len) {
            return null;
        }
        $f = ['op' => ord($puffer[0]) & 0x0F, 'daten' => substr($puffer, $kopf, $len)];
        $puffer = (string) substr($puffer, $kopf + $len);
        return $f;
    }

    private function WsSenden($s, int $op, string $daten): bool
    {
        $len = strlen($daten);
        $kopf = chr(0x80 | $op) . ($len < 126 ? chr(0x80 | $len) : chr(0x80 | 126) . pack('n', $len));
        $maske = random_bytes(4);
        $paket = $kopf . $maske . ($len > 0 ? $daten ^ str_pad('', $len, $maske) : '');
        return @fwrite($s, $paket) === strlen($paket);
    }

    // ------------------------------------------------------------------ Hilfen

    // Adressen als eigene Funktionen, damit sie sich im Test umlenken lassen
    protected function TvUrl(string $ip): string
    {
        return 'http://' . $ip . ':8001/api/v2/';
    }

    protected function UpnpUrl(string $ip): string
    {
        return 'http://' . $ip . ':9197/upnp/control/RenderingControl1';
    }

    protected function WsZiel(string $ip, bool $ssl): string
    {
        return $ip . ($ssl ? ':8002' : ':8001');
    }

    protected function StUrl(): string
    {
        return self::ST_BASIS . rawurlencode(trim($this->ReadPropertyString('STDeviceID')));
    }

    private function Http(string $methode, string $url, array $kopf, ?string $daten, int $ms, int $verbindenMs): array
    {
        $c = curl_init($url);
        curl_setopt_array($c, [
            CURLOPT_CUSTOMREQUEST     => $methode,
            CURLOPT_HTTPHEADER        => $kopf,
            CURLOPT_RETURNTRANSFER    => true,
            CURLOPT_TIMEOUT_MS        => $ms,
            CURLOPT_CONNECTTIMEOUT_MS => $verbindenMs,
            CURLOPT_NOSIGNAL          => true,
        ]);
        if ($daten !== null) {
            curl_setopt($c, CURLOPT_POSTFIELDS, $daten);
        }
        $text = curl_exec($c);
        $code = (int) curl_getinfo($c, CURLINFO_HTTP_CODE);
        return ['code' => $text === false ? 0 : $code, 'text' => $text === false ? curl_error($c) : $text];
    }

    // Eigenen Multicast Socket anlegen, verbinden und einstellen (ersetzt den WebSocket Client des alten Moduls).
    // Läuft losgelöst von diesem Aufruf, damit sich die Instanzen beim Start nicht gegenseitig blockieren.
    // Eingestellt wird ausschließlich eine Instanz, die wirklich ein Multicast Socket ist.
    private function MulticastEinrichten(): void
    {
        $skript = <<<'PHP'
if (!IPS_SemaphoreEnter('SamsungTizen_IO_' . $tv, 10000)) { return; }
try {
    $istMulticast = fn($id) => $id > 0 && IPS_InstanceExists($id) && IPS_GetInstance($id)['ModuleInfo']['ModuleID'] === $guid;
    $io = (int) IPS_GetInstance($tv)['ConnectionID'];
    if (!$istMulticast($io)) {
        $name = 'SamsungTizen SSDP ' . $tv;
        $neu = (int) @IPS_GetObjectIDByName($name, 0);
        if (!$istMulticast($neu)) {
            $neu = IPS_CreateInstance($guid);
            IPS_SetName($neu, $name);
        }
        if ($io > 0) { IPS_DisconnectInstance($tv); }
        IPS_ConnectInstance($tv, $neu);
        $io = $neu;
    }
    $ist = json_decode(IPS_GetConfiguration($io), true) ?: [];
    $soll = array_intersect_key(json_decode($soll, true), $ist);
    if (array_intersect_key($ist, $soll) != $soll) {
        IPS_SetConfiguration($io, json_encode($soll));
        IPS_ApplyChanges($io);
    }
} finally {
    IPS_SemaphoreLeave('SamsungTizen_IO_' . $tv);
}
PHP;
        IPS_RunScriptText('$tv = ' . $this->InstanceID . '; $guid = ' . var_export(self::GUID_MULTICAST, true)
            . '; $soll = ' . var_export($this->GetConfigurationForParent(), true) . ';' . PHP_EOL . $skript);
    }

    // Eigene Adresse in dem Netz, in dem der Fernseher hängt (ein UDP-„connect“ sendet nichts)
    private function LokaleIP(): string
    {
        $s = @stream_socket_client('udp://' . $this->ReadPropertyString('IPAddress') . ':9', $nr, $txt, 1);
        if ($s === false) {
            return '0.0.0.0';
        }
        $ip = preg_replace('/:\d+$/', '', (string) stream_socket_get_name($s, false));
        fclose($s);
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? $ip : '0.0.0.0';
    }

    private function Profil(): string
    {
        return 'SamsungTizen.Input.' . $this->InstanceID;
    }

    private function ProfilAnlegen(): void
    {
        $p = $this->Profil();
        if (!IPS_VariableProfileExists($p)) {
            IPS_CreateVariableProfile($p, VARIABLETYPE_INTEGER);
        }
        IPS_SetVariableProfileAssociation($p, 0, '–', '', -1);
        foreach (self::EINGAENGE as $wert => $name) {
            $text = $wert === 14 ? 'TV' : trim($this->ReadPropertyString('Name' . $name));
            IPS_SetVariableProfileAssociation($p, $wert, $text === '' ? $name : $text, '', -1);
        }
    }

    private function VarID(string $ident): int
    {
        return (int) @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
    }

    // Nur schreiben, wenn sich der Wert ändert
    private function SetzeWert(string $ident, $wert): void
    {
        if ($this->GetValue($ident) !== $wert) {
            $this->SetValue($ident, $wert);
        }
    }

    private function Merke(string $name, int $wert): void
    {
        $this->SetBuffer($name, (string) $wert);
    }

    private function Merker(string $name): int
    {
        return (int) $this->GetBuffer($name);
    }
}
