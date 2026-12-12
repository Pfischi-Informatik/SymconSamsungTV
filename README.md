# Samsung Tizen TV - IP-Symcon Modul

Steuert einen Samsung Smart-TV (Tizen, ab ca. 2016) ueber den
Fernsteuerdienst `samsung.remote.control` per WebSocket (Port 8002, TLS,
token-basiert) - dieselbe Schnittstelle wie die SmartThings-/Remote-App.
Protokoll aus der gepflegten Open-Source-Bibliothek
[samsungtvws](https://github.com/xchwarze/samsung-tv-ws-api) uebernommen.

Getestet mit **Samsung S95B 55" (QE55S95BATXZU, Tizen, Modelljahr 2022)**:
Kopplung, Ein (Wake-on-LAN), Aus (KEY_POWER), Lautstaerke, Stumm,
App-Start (YouTube) und beliebige Tasten laufen gegen das echte Geraet.

Benoetigt **IP-Symcon >= 7.1** und die PHP-Erweiterungen `curl` und `sockets`
(fuer Wake-on-LAN).

## Installation

1. Ordner `SymconSamsungTV` nach `<Symcon>/modules/` kopieren
   (Docker: ins `modules`-Volume, i.d.R. `/var/lib/symcon/modules/`) oder
   in der Modulverwaltung per Git-URL hinzufuegen.
2. Symcon-Dienst neu starten, damit `library.json`/`module.json` gelesen werden.
3. Instanz anlegen: **Samsung Tizen TV** (Hersteller: Samsung).
4. TV-IP und LAN-MAC eintragen, **uebernehmen**, dann **Mit TV koppeln**
   druecken und die Anfrage am TV innerhalb von ~30 Sekunden mit
   **Zulassen** bestaetigen. Das Token wird gespeichert, danach keine
   Nachfrage mehr.

Am TV:

- **Allgemein -> Netzwerk -> Experteneinstellungen -> Einschalten per
  Mobilgeraet / Wake-on-LAN** aktivieren, sonst funktioniert Einschalten nicht.
- **Gerät-Verbindungsmanager -> Zugriffsbenachrichtigung** auf
  *Nur beim ersten Mal*, damit die Kopplungs-Anfrage erscheint.
- Im Router eine feste DHCP-Adresse fuer den TV vergeben.

Hinweis: Direkt nach dem Ausschalten ignoriert der TV Wake-on-LAN kurz;
Einschalten klappt dann nach einigen Sekunden, der TV ist nach ~15-45 s da.

## Variablen

| Variable      | Bedeutung                                                     |
|---------------|--------------------------------------------------------------|
| Ein/Aus       | Ein per Wake-on-LAN, Aus per Befehl (KEY_POWER)              |
| Sperre        | TV wird bei jeder Abfrage ausgeschaltet, solange aktiv; Einschalten aus Symcon wird abgelehnt |
| Lautstaerke   | Schrittweise *Leiser* / *Lauter* (relativ)                   |
| Stumm         | Ton aus/an (Umschalttaste, ohne Rueckmeldung)                |
| App / Quelle  | Startet App bzw. Eingang (Profil je Instanz)                 |

Die Lautstaerke ist **relativ** (Leiser/Lauter): die absolute Lautstaerke
ueber die Tizen-REST-API ist auf neueren Modellen deaktiviert. Wer absolute
Werte mit Rueckmeldung will, kann sie ueber UPnP/RenderingControl (Port 9197)
nachruesten.

Die **App/Quelle**-Liste ist voreingestellt (Live TV, HDMI-Quelle, Netflix,
YouTube, Prime Video, Disney+, Apple TV, Spotify) und laesst sich per
`SAMTV_SetSources` anpassen.

Die Sperre greift bei jeder Abfrage (Intervall, Standard 15 s).

## Funktionen fuer eigene Skripte

```php
SAMTV_Poll($id);                         // sofortige Abfrage (Power)
SAMTV_SetPower($id, true);               // ein (WoL) / aus (KEY_POWER)
SAMTV_SetLock($id, true);                // sperren / entsperren
SAMTV_VolumeUp($id);
SAMTV_VolumeDown($id);
SAMTV_SetMute($id, true);                // Stumm umschalten
SAMTV_SendKey($id, 'KEY_HOME');          // beliebige Taste
SAMTV_SelectHDMI($id, 1);                // HDMI1/2/3 direkt (ueber Quellen-Menue)
SAMTV_LaunchApp($id, 'org.tizen.netflix-app'); // App per Samsung-App-ID
SAMTV_GetSources($id);                   // JSON-Liste der App/Quelle-Eintraege
SAMTV_ResetSources($id);                 // Liste auf Standard zuruecksetzen (nach Update)
SAMTV_SetSources($id, '[{"title":"Netflix","appId":"org.tizen.netflix-app"},{"title":"HDMI2","hdmi":2},{"title":"Live TV","key":"KEY_TV"}]');
```

Haeufige Tasten: `KEY_POWER`, `KEY_VOLUP`, `KEY_VOLDOWN`, `KEY_MUTE`,
`KEY_HOME`, `KEY_MENU`, `KEY_SOURCE`, `KEY_HDMI`, `KEY_TV`, `KEY_CHUP`,
`KEY_CHDOWN`, `KEY_UP/DOWN/LEFT/RIGHT`, `KEY_ENTER`, `KEY_RETURN`,
`KEY_PLAY`, `KEY_PAUSE`, `KEY_EXIT`.

Haeufige App-IDs: Netflix `11101200001`, YouTube `111299001912`,
Prime Video `3201910019365`, Disney+ `3201901017640`,
Apple TV `3201807016597`, Spotify `3201606009684`.

Beispiel Zeitsperre:

```php
SAMTV_SetLock(12345, date('G') >= 21 || date('G') < 7);
```

## Test ohne Symcon

```sh
# Token holen (am TV "Zulassen" druecken):
php test/live.php <TV-IP> "" <MAC> pair

# Abfrage + Lautstaerke-Blip:
php -d zend.assertions=1 -d assert.exception=1 test/live.php <TV-IP> <Token> <MAC>

# zusaetzlich YouTube starten:
php ... test/live.php <TV-IP> <Token> <MAC> apps

# zusaetzlich aus/ein (TV geht dabei aus!):
php ... test/live.php <TV-IP> <Token> <MAC> power
```
