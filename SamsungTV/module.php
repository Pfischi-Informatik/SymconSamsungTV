<?php

declare(strict_types=1);

/**
 * Samsung Tizen TV - IP-Symcon Modul
 * ----------------------------------
 * Steuert einen Samsung Smart-TV (Tizen, ab ~2016) ueber den
 * Fernsteuerdienst "samsung.remote.control" per WebSocket auf Port 8002
 * (TLS, token-basiert). Protokoll uebernommen aus der gepflegten
 * Open-Source-Bibliothek samsungtvws (https://github.com/xchwarze/samsung-tv-ws-api):
 *   - Tasten:   {"method":"ms.remote.control","params":{"Cmd":"Click",
 *               "DataOfCmd":"KEY_...","TypeOfRemote":"SendRemoteKey"}}
 *   - App-Start:{"method":"ms.channel.emit","params":{"event":"ed.apps.launch",
 *               "to":"host","data":{"appId":"...","action_type":"NATIVE_LAUNCH"}}}
 *   - Kopplung: Verbindung ohne Token -> am TV "Zulassen" -> Token kommt im
 *               Event ms.channel.connect (data.token).
 *
 * Einschalten geht nur per Wake-on-LAN (TV-Einstellung
 * "Allgemein -> Netzwerk -> Experteneinstellungen -> Einschalten per Mobilgeraet"
 * bzw. WoL muss aktiv sein). Ausschalten per KEY_POWER.
 *
 * Lautstaerke ist relativ (Lauter/Leiser/Stumm per Taste): die Tizen-REST-API
 * fuer absolute Lautstaerke ist auf neueren Modellen deaktiviert.
 *
 * Sperre: Solange "Sperre" aktiv ist, wird der TV bei jeder Abfrage
 * ausgeschaltet und Einschalten aus Symcon abgelehnt.
 */
class SamsungTizenTV extends IPSModule
{
    // Zustaende aus der REST-Statusabfrage, in denen der TV als "aus" gilt
    private const OFF_STATES = ['standby', 'off'];

    // Fernbedien-Name, erscheint am TV im Gerät-Verbindungsmanager
    private const CLIENT_NAME = 'Symcon';

    private $socket = null;

    // =====================================================================
    // Lebenszyklus
    // =====================================================================

    public function Create(): void
    {
        parent::Create();

        $this->RegisterPropertyString('Host', '');
        $this->RegisterPropertyString('MAC', '');
        $this->RegisterPropertyInteger('Interval', 15);
        $this->RegisterPropertyString('LockMessage', 'Der Fernseher ist gesperrt.');

        $this->RegisterAttributeString('Token', '');
        $this->RegisterAttributeString('Sources', '');

        $this->RegisterTimer('SAMTVPoll', 0, 'SAMTV_Poll($_IPS[\'TARGET\']);');
    }

    public function Destroy(): void
    {
        if (IPS_VariableProfileExists($this->sourceProfile())) {
            IPS_DeleteVariableProfile($this->sourceProfile());
        }
        parent::Destroy();
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        // Beim ersten Mal die Standard-App-Liste setzen
        if ($this->ReadAttributeString('Sources') === '') {
            $this->WriteAttributeString('Sources', json_encode($this->defaultSources()));
        }

        $this->buildVolumeProfile();
        $this->buildSourceProfile();

        $this->RegisterVariableBoolean('Power', $this->Translate('Ein/Aus'), '~Switch', 1);
        $this->EnableAction('Power');

        $this->RegisterVariableBoolean('Lock', $this->Translate('Sperre'), '~Switch', 2);
        $this->EnableAction('Lock');

        $this->RegisterVariableInteger('Volume', $this->Translate('Lautstaerke'), $this->volumeProfile(), 3);
        $this->EnableAction('Volume');

        $this->RegisterVariableBoolean('Mute', $this->Translate('Stumm'), '~Switch', 4);
        $this->EnableAction('Mute');

        $this->RegisterVariableInteger('Source', $this->Translate('App / Quelle'), $this->sourceProfile(), 5);
        $this->EnableAction('Source');

        $this->SetTimerInterval('SAMTVPoll', max(5, $this->ReadPropertyInteger('Interval')) * 1000);

        if ($this->ReadPropertyString('Host') === '') {
            $this->SetStatus(104);
            return;
        }
        if ($this->ReadAttributeString('Token') === '') {
            $this->SetStatus(201);
            return;
        }
        $this->SetStatus(102);
    }

    // =====================================================================
    // Aktionen aus der Visualisierung
    // =====================================================================

    public function RequestAction($Ident, $Value): void
    {
        switch ($Ident) {
            case 'Power':
                $this->SetPower((bool) $Value);
                break;

            case 'Lock':
                $this->SetLock((bool) $Value);
                break;

            case 'Volume':
                // Schrittprofil: -1 leiser, +1 lauter; danach neutral
                if ((int) $Value < 0) {
                    $this->VolumeDown();
                } elseif ((int) $Value > 0) {
                    $this->VolumeUp();
                }
                $this->SetValue('Volume', 0);
                break;

            case 'Mute':
                $this->SetMute((bool) $Value);
                break;

            case 'Source':
                $sources = json_decode($this->ReadAttributeString('Sources'), true) ?: [];
                if (!isset($sources[$Value])) {
                    break;
                }
                $s = $sources[$Value];
                if (!empty($s['appId'])) {
                    $ok = $this->LaunchApp($s['appId']);
                } elseif (isset($s['hdmi'])) {
                    $ok = $this->SelectHDMI((int) $s['hdmi']);
                } else {
                    $ok = $this->SendKey($s['key']);
                }
                if ($ok) {
                    $this->SetValue('Source', (int) $Value);
                }
                break;

            default:
                $this->LogMessage('Unbekannter Ident: ' . $Ident, KL_WARNING);
        }
    }

    // =====================================================================
    // Oeffentliche Funktionen
    // =====================================================================

    /**
     * Koppelt mit dem TV. Am TV erscheint eine Anfrage "Zulassen/Verweigern",
     * die innerhalb von ~30 Sekunden bestaetigt werden muss. Danach ist das
     * Token gespeichert und Kopplung nicht mehr noetig.
     */
    public function Pair(): bool
    {
        if ($this->ReadPropertyString('Host') === '') {
            echo $this->Translate('Bitte zuerst die TV IP-Adresse eintragen und uebernehmen.');
            return false;
        }
        // Verbindung ohne Token oeffnet am TV die Freigabe-Anfrage
        if (!$this->open(false, 35)) {
            echo $this->Translate('Kopplung fehlgeschlagen: am TV nicht bestaetigt oder TV aus.');
            return false;
        }
        $token = $this->ReadAttributeString('Token');
        $this->close();

        if ($token === '') {
            echo $this->Translate('Kein Token erhalten. Am TV auf "Zulassen" druecken.');
            return false;
        }
        $this->SetStatus(102);
        echo $this->Translate('Gekoppelt. Token erhalten.');
        return true;
    }

    public function Poll(): bool
    {
        $state = $this->restStatus();
        if ($state === null) {
            // nicht erreichbar = aus
            $this->SetValue('Power', false);
            return false;
        }
        $on = !in_array(strtolower($state), self::OFF_STATES, true);
        $this->SetValue('Power', $on);

        if ($on && $this->GetValue('Lock')) {
            $this->enforceLock();
        }
        return true;
    }

    public function SetPower(bool $State): bool
    {
        if (!$State) {
            $ok = $this->SendKey('KEY_POWER');
            if ($ok) {
                $this->SetValue('Power', false);
            }
            return $ok;
        }

        if ($this->GetValue('Lock')) {
            $this->LogMessage('Einschalten abgelehnt: TV ist gesperrt', KL_NOTIFY);
            return false;
        }
        return $this->wakeOnLan();
    }

    public function SetLock(bool $State): bool
    {
        $this->SetValue('Lock', $State);
        if ($State) {
            $this->enforceLock();
        }
        return true;
    }

    public function VolumeUp(): bool
    {
        return $this->SendKey('KEY_VOLUP');
    }

    public function VolumeDown(): bool
    {
        return $this->SendKey('KEY_VOLDOWN');
    }

    public function SetMute(bool $Mute): bool
    {
        // KEY_MUTE schaltet um; Wert optimistisch setzen (kein Readback)
        $ok = $this->SendKey('KEY_MUTE');
        if ($ok) {
            $this->SetValue('Mute', $Mute);
        }
        return $ok;
    }

    /**
     * Sendet eine beliebige Fernbedien-Taste, z.B. KEY_HDMI, KEY_HOME,
     * KEY_MENU, KEY_UP, KEY_ENTER, KEY_RETURN, KEY_CHUP ...
     */
    public function SendKey(string $Key): bool
    {
        if ($Key === '') {
            return false;
        }
        return $this->session(function () use ($Key) {
            $this->send([
                'method' => 'ms.remote.control',
                'params' => [
                    'Cmd'          => 'Click',
                    'DataOfCmd'    => $Key,
                    'Option'       => 'false',
                    'TypeOfRemote' => 'SendRemoteKey',
                ],
            ]);
            return true;
        });
    }

    /**
     * Waehlt direkt einen HDMI-Eingang (1..3). Das Quellen-Menue oeffnet immer
     * auf der aktuell aktiven Quelle, daher kein fester Startpunkt: erst ganz
     * nach links in die Seitenleiste ankern, dann definiert nach rechts.
     * Reihenfolge der Kacheln: [Seitenleiste] SmartThings, TV, HDMI1, HDMI2, HDMI3
     * -> von der Seitenleiste aus 1x rechts=SmartThings, 2x=TV, 3x=HDMI1 ...
     * Jede Taste als eigene WS-Verbindung (bewaehrt). Getestet am QE55S95BATXZU.
     * ponytail: feste Kachel-Reihenfolge angenommen; aendert Samsung sie oder
     * kommen Quellen dazu, Rechts-Zahl anpassen.
     */
    public function SelectHDMI(int $Number): bool
    {
        if ($Number < 1 || $Number > 3) {
            return false;
        }
        $rights = 2 + $Number; // HDMI1->3, HDMI2->4, HDMI3->5
        if (!$this->SendKey('KEY_SOURCE')) {
            return false;
        }
        usleep(1500000);                       // Menue oeffnen lassen
        for ($i = 0; $i < 6; $i++) {           // Anker: ganz nach links
            $this->SendKey('KEY_LEFT');
        }
        for ($i = 0; $i < $rights; $i++) {
            $this->SendKey('KEY_RIGHT');
        }
        return $this->SendKey('KEY_ENTER');
    }

    /**
     * Startet eine installierte App ueber ihre Samsung-App-ID per REST
     * (POST /api/v2/applications/<id>). Das ist auf Tizen 2022+ der einzige
     * zuverlaessige Weg - der WebSocket-Weg ed.apps.launch wird ignoriert.
     * IDs z.B. "org.tizen.netflix-app", "AprZAARz4r.Jellyfin".
     */
    public function LaunchApp(string $AppID): bool
    {
        if ($AppID === '') {
            return false;
        }
        $host = $this->ReadPropertyString('Host');
        if ($host === '') {
            return false;
        }
        $ch = curl_init("http://$host:8001/api/v2/applications/" . rawurlencode($AppID));
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 6,
            CURLOPT_CONNECTTIMEOUT => 3,
        ]);
        $r = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($r === false || $code < 200 || $code >= 300) {
            $this->SendDebug('LaunchApp', "$AppID -> HTTP $code", 0);
            return false;
        }
        return true;
    }

    public function GetSources(): string
    {
        return $this->ReadAttributeString('Sources');
    }

    /**
     * Setzt die App-/Quellen-Liste auf die Standardwerte zurueck (echte
     * Geraete-IDs). Noetig nach einem Update einer bestehenden Instanz, deren
     * alte Liste sonst erhalten bleibt.
     */
    public function ResetSources(): bool
    {
        $this->WriteAttributeString('Sources', json_encode($this->defaultSources()));
        $this->buildSourceProfile();
        echo $this->Translate('App-/Quellen-Liste auf Standard zurueckgesetzt.');
        return true;
    }

    /**
     * Setzt die App-/Quellen-Liste neu. Erwartet JSON:
     * [{"title":"Netflix","appId":"11101200001"},{"title":"Live TV","key":"KEY_TV"}]
     */
    public function SetSources(string $SourcesJson): bool
    {
        $list = json_decode($SourcesJson, true);
        if (!is_array($list)) {
            echo $this->Translate('Ungueltiges JSON.');
            return false;
        }
        $this->WriteAttributeString('Sources', json_encode(array_values($list)));
        $this->buildSourceProfile();
        return true;
    }

    // =====================================================================
    // Intern
    // =====================================================================

    private function enforceLock(): void
    {
        $message = $this->ReadPropertyString('LockMessage');
        $this->SendKey('KEY_POWER');
        $this->SetValue('Power', false);
        if ($message !== '') {
            $this->LogMessage($message, KL_NOTIFY);
        }
    }

    private function restStatus(): ?string
    {
        $host = $this->ReadPropertyString('Host');
        if ($host === '') {
            return null;
        }
        $ch = curl_init("http://$host:8001/api/v2/");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 3,
            CURLOPT_CONNECTTIMEOUT => 2,
        ]);
        $body = curl_exec($ch);
        if ($body === false || $body === '') {
            return null;
        }
        // Antwort enthaelt rohe Steuerzeichen -> PowerState direkt herausfiltern
        if (preg_match('/"PowerState"\s*:\s*"([^"]*)"/', $body, $m)) {
            return $m[1];
        }
        return 'on'; // erreichbar, aber ohne Feld -> als an werten
    }

    private function wakeOnLan(): bool
    {
        $mac = preg_replace('/[^0-9A-Fa-f]/', '', $this->ReadPropertyString('MAC'));
        if (strlen($mac) !== 12) {
            $this->LogMessage('Einschalten nicht moeglich: MAC-Adresse fehlt oder ungueltig', KL_WARNING);
            return false;
        }
        if (!function_exists('socket_create')) {
            $this->LogMessage('Einschalten nicht moeglich: PHP-Erweiterung sockets fehlt', KL_WARNING);
            return false;
        }
        $packet = str_repeat("\xFF", 6) . str_repeat(hex2bin($mac), 16);

        // Unicast an die TV-IP zuerst: funktioniert auch aus Docker/geroutet, wenn
        // der TV im Standby noch per ARP erreichbar ist (Broadcast verlaesst den
        // Container oft nicht). Danach Subnetz- und globaler Broadcast als Fallback.
        $host = $this->ReadPropertyString('Host');
        $targets = [];
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $targets[] = $host;
            $targets[] = preg_replace('/\.\d+$/', '.255', $host);
        }
        $targets[] = '255.255.255.255';

        $s = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        socket_set_option($s, SOL_SOCKET, SO_BROADCAST, 1);
        $sent = false;
        foreach ($targets as $t) {
            foreach ([9, 7] as $port) {
                $sent = @socket_sendto($s, $packet, strlen($packet), 0, $t, $port) !== false || $sent;
            }
        }
        socket_close($s);
        return $sent;
    }

    private function defaultSources(): array
    {
        // App-Start per REST POST, am QE55S95BATXZU getestet. Selbst installierte
        // Apps (Jellyfin/Plex/Moonlight) nehmen den Paketnamen; die vorinstallierten
        // Samsung-Apps (Netflix/Prime/YouTube) brauchen die numerische Store-ID -
        // ihr Paketname liefert 404. HDMI-Direktwahl ueber das Quellen-Menue
        // (SelectHDMI). Beschriftungen nach Belegung des Users.
        return [
            ['title' => 'Live TV',                 'key'   => 'KEY_TV'],
            ['title' => 'HDMI1 - Sunrise TV',      'hdmi'  => 1],
            ['title' => 'HDMI2 - Nintendo Switch', 'hdmi'  => 2],
            ['title' => 'HDMI3 - PS5',             'hdmi'  => 3],
            ['title' => 'Quelle (Menue)',          'key'   => 'KEY_SOURCE'],
            ['title' => 'Jellyfin',                'appId' => 'AprZAARz4r.Jellyfin'],
            ['title' => 'Plex',                    'appId' => 'kIciSQlYEM.plex'],
            ['title' => 'Moonlight',               'appId' => 'MoonLightS.MoonlightWasm'],
            ['title' => 'Netflix',                 'appId' => '3201907018807'],
            ['title' => 'YouTube',                 'appId' => '111299001912'],
            ['title' => 'Prime Video',             'appId' => '3201910019365'],
            ['title' => 'Disney+',                 'appId' => 'MCmYXNxgcu.DisneyPlus'],
        ];
    }

    private function volumeProfile(): string
    {
        return 'SAMTV.Volume';
    }

    private function buildVolumeProfile(): void
    {
        $p = $this->volumeProfile();
        if (!IPS_VariableProfileExists($p)) {
            IPS_CreateVariableProfile($p, VARIABLETYPE_INTEGER);
        }
        IPS_SetVariableProfileValues($p, -1, 1, 1);
        IPS_SetVariableProfileAssociation($p, -1, $this->Translate('Leiser'), '', -1);
        IPS_SetVariableProfileAssociation($p, 0, '—', '', -1);
        IPS_SetVariableProfileAssociation($p, 1, $this->Translate('Lauter'), '', -1);
    }

    private function sourceProfile(): string
    {
        return 'SAMTV.Source.' . $this->InstanceID;
    }

    private function buildSourceProfile(): void
    {
        $list = json_decode($this->ReadAttributeString('Sources'), true) ?: [];
        $profile = $this->sourceProfile();
        if (IPS_VariableProfileExists($profile)) {
            IPS_DeleteVariableProfile($profile);
        }
        IPS_CreateVariableProfile($profile, VARIABLETYPE_INTEGER);
        foreach ($list as $i => $s) {
            IPS_SetVariableProfileAssociation($profile, $i, $s['title'] ?? (string) $i, '', -1);
        }
    }

    /**
     * Oeffnet Verbindung (mit Token), fuehrt $fn aus und schliesst wieder.
     * Gibt null zurueck, wenn der TV nicht erreichbar/nicht autorisiert ist
     * oder $fn null liefert.
     */
    private function session(callable $fn)
    {
        if ($this->ReadAttributeString('Token') === '') {
            $this->SetStatus(201);
            return false;
        }
        if (!$this->open(true, 5)) {
            return false;
        }
        try {
            $result = $fn();
            // Dem TV Zeit geben, den Befehl zu verarbeiten, bevor die Verbindung
            // geschlossen wird. Sofortiges Schliessen verwirft Tasten/App-Starts
            // (ausser KEY_POWER). 0.4 s reichen zuverlaessig.
            usleep(400000);
            return $result;
        } finally {
            $this->close();
        }
    }

    // =====================================================================
    // WebSocket (RFC 6455, nur was der TV braucht)
    // =====================================================================

    /**
     * Baut die WebSocket-Verbindung auf und wartet auf das Event
     * ms.channel.connect. Bei $withToken wird das gespeicherte Token in der
     * URL mitgegeben (keine Nachfrage am TV), sonst oeffnet der TV die
     * Freigabe-Anfrage und liefert das Token im connect-Event.
     */
    private function open(bool $withToken, int $connectTimeout): bool
    {
        $host = $this->ReadPropertyString('Host');
        if ($host === '') {
            return false;
        }
        $name = base64_encode(self::CLIENT_NAME);
        $path = '/api/v2/channels/samsung.remote.control?name=' . rawurlencode($name);
        if ($withToken) {
            $path .= '&token=' . rawurlencode($this->ReadAttributeString('Token'));
        }

        // TV nutzt ein selbstsigniertes Zertifikat mit schwachen Parametern
        $ctx = stream_context_create(['ssl' => [
            'verify_peer'       => false,
            'verify_peer_name'  => false,
            'allow_self_signed' => true,
            'ciphers'           => 'DEFAULT@SECLEVEL=0',
        ]]);
        $socket = @stream_socket_client("ssl://$host:8002", $errno, $errstr, 5, STREAM_CLIENT_CONNECT, $ctx);
        if ($socket === false) {
            $this->SendDebug('Verbindung', "$host:8002 $errstr", 0);
            return false;
        }
        stream_set_timeout($socket, 2);

        $key = base64_encode(random_bytes(16));
        fwrite($socket, "GET $path HTTP/1.1\r\nHost: $host:8002\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
            . "Sec-WebSocket-Key: $key\r\nSec-WebSocket-Version: 13\r\n\r\n");

        $header = '';
        while (!str_contains($header, "\r\n\r\n")) {
            $line = fgets($socket);
            if ($line === false) {
                fclose($socket);
                return false;
            }
            $header .= $line;
        }
        if (!preg_match('#^HTTP/1\.1 101#', $header)) {
            $this->SendDebug('Handshake', $header, 0);
            fclose($socket);
            return false;
        }
        $this->socket = $socket;

        // Auf ms.channel.connect warten (Token kann hier kommen)
        $deadline = time() + $connectTimeout;
        while (time() <= $deadline) {
            $msg = $this->receive();
            if ($msg === null) {
                if (!is_resource($this->socket)) {
                    return false;
                }
                continue;
            }
            $event = $msg['event'] ?? '';
            if ($event === 'ms.channel.connect') {
                $token = $msg['data']['token'] ?? '';
                if ($token !== '' && $token !== $this->ReadAttributeString('Token')) {
                    $this->WriteAttributeString('Token', (string) $token);
                }
                return true;
            }
            if ($event === 'ms.channel.unauthorized') {
                $this->SendDebug('Auth', 'Token abgelehnt', 0);
                $this->close();
                return false;
            }
        }
        $this->close();
        return false;
    }

    private function close(): void
    {
        if (is_resource($this->socket)) {
            @fwrite($this->socket, $this->frame('', 0x8));
            fclose($this->socket);
        }
        $this->socket = null;
    }

    private function send(array $data): void
    {
        fwrite($this->socket, $this->frame(json_encode($data), 0x1));
    }

    /**
     * Client-Frames muessen maskiert sein.
     */
    private function frame(string $payload, int $opcode): string
    {
        $len = strlen($payload);
        $head = chr(0x80 | $opcode);
        if ($len < 126) {
            $head .= chr(0x80 | $len);
        } elseif ($len < 65536) {
            $head .= chr(0x80 | 126) . pack('n', $len);
        } else {
            $head .= chr(0x80 | 127) . pack('J', $len);
        }
        $mask = random_bytes(4);
        return $head . $mask . ($payload ^ str_pad('', $len, $mask));
    }

    /**
     * Liest eine vollstaendige Textnachricht. null bei Zeitablauf oder Ende.
     */
    private function receive(): ?array
    {
        $message = '';
        while (true) {
            $head = $this->read(2);
            if ($head === null) {
                return null;
            }
            $fin = (ord($head[0]) & 0x80) !== 0;
            $opcode = ord($head[0]) & 0x0F;
            $masked = (ord($head[1]) & 0x80) !== 0;
            $len = ord($head[1]) & 0x7F;
            if ($len === 126) {
                $len = unpack('n', $this->read(2) ?? "\0\0")[1];
            } elseif ($len === 127) {
                $len = unpack('J', $this->read(8) ?? str_repeat("\0", 8))[1];
            }
            $mask = $masked ? $this->read(4) : null;
            $data = $len > 0 ? $this->read($len) : '';
            if ($data === null) {
                return null;
            }
            if ($mask !== null) {
                $data ^= str_pad('', $len, $mask);
            }

            if ($opcode === 0x9) { // ping -> pong
                fwrite($this->socket, $this->frame($data, 0xA));
                continue;
            }
            if ($opcode === 0x8) { // close
                fclose($this->socket);
                $this->socket = null;
                return null;
            }
            if ($opcode === 0xA) { // pong
                continue;
            }
            $message .= $data;
            if ($fin) {
                $this->SendDebug('Empfangen', $message, 0);
                return json_decode($message, true);
            }
        }
    }

    private function read(int $length): ?string
    {
        $buffer = '';
        while (strlen($buffer) < $length) {
            if (!is_resource($this->socket)) {
                return null;
            }
            $chunk = fread($this->socket, $length - strlen($buffer));
            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($this->socket);
                if ($meta['timed_out'] || $meta['eof']) {
                    return null;
                }
                continue;
            }
            $buffer .= $chunk;
        }
        return $buffer;
    }
}
