<?php

declare(strict_types=1);

/**
 * Live-Test gegen einen echten Samsung-TV, ohne Symcon.
 * Stellt die benoetigten Symcon-Funktionen minimal nach.
 *
 *   php test/live.php <TV-IP> <token> [MAC] [extra]
 *
 * extra:
 *   (leer)   nur Abfrage + Lautstaerke-Blip (leiser/lauter), nichts Grobes
 *   apps     zusaetzlich YouTube starten
 *   power    zusaetzlich aus, per Wake-on-LAN wieder an (TV geht dabei aus!)
 *
 * Token holen (einmalig, am TV "Zulassen" druecken):
 *   php test/live.php <TV-IP> "" <MAC> pair
 */

const VARIABLETYPE_INTEGER = 1;
const KL_WARNING = 10;
const KL_NOTIFY = 11;
const KR_READY = 10103;

$profiles = [];
function IPS_VariableProfileExists($n) { global $profiles; return isset($profiles[$n]); }
function IPS_CreateVariableProfile($n, $t) { global $profiles; $profiles[$n] = []; }
function IPS_DeleteVariableProfile($n) { global $profiles; unset($profiles[$n]); }
function IPS_SetVariableProfileValues($n, $min, $max, $step) {}
function IPS_SetVariableProfileAssociation($n, $v, $name, $i, $c) { global $profiles; $profiles[$n][$v] = $name; }
function IPS_GetKernelRunlevel() { return KR_READY; }

class IPSModule
{
    public $InstanceID = 12345;
    private $props = [], $attrs = [], $values = [];
    public $status = 0;
    public function Create(): void {}
    public function Destroy(): void {}
    public function ApplyChanges(): void {}
    protected function RegisterPropertyString($n, $v) { $this->props[$n] = $v; }
    protected function RegisterPropertyInteger($n, $v) { $this->props[$n] = $v; }
    protected function RegisterPropertyBoolean($n, $v) { $this->props[$n] = $v; }
    public function SetProperty($n, $v) { $this->props[$n] = $v; }
    protected function ReadPropertyString($n) { return $this->props[$n]; }
    protected function ReadPropertyInteger($n) { return $this->props[$n]; }
    protected function ReadPropertyBoolean($n) { return $this->props[$n]; }
    protected function RegisterAttributeString($n, $v) { $this->attrs[$n] ??= $v; }
    public function ReadAttributeString($n) { return $this->attrs[$n] ?? ''; }
    public function WriteAttributeString($n, $v) { $this->attrs[$n] = $v; }
    protected function RegisterTimer($n, $i, $s) {}
    protected function SetTimerInterval($n, $i) {}
    protected function RegisterVariableBoolean($i, $n, $p, $pos) { $this->values[$i] ??= false; }
    protected function RegisterVariableInteger($i, $n, $p, $pos) { $this->values[$i] ??= 0; }
    protected function EnableAction($i) {}
    protected function SetValue($i, $v) { $this->values[$i] = $v; }
    public function GetValue($i) { return $this->values[$i]; }
    protected function SetStatus($s) { $this->status = $s; }
    protected function Translate($s) { return $s; }
    protected function LogMessage($m, $t) { fwrite(STDERR, "LOG: $m\n"); }
    protected function SendDebug($t, $m, $f) { if (getenv('DEBUG')) fwrite(STDERR, "DEBUG $t: " . substr($m, 0, 300) . "\n"); }
}

require __DIR__ . '/../SamsungTV/module.php';

[$_, $host, $token] = $argv + [null, null, null];
$mac = $argv[3] ?? '';
$extra = $argv[4] ?? '';

$tv = new SamsungTizenTV();
$tv->Create();
$tv->SetProperty('Host', $host);
$tv->SetProperty('MAC', $mac);
if ($token) {
    $tv->WriteAttributeString('Token', $token);
}
$tv->ApplyChanges();

if ($extra === 'pair') {
    echo "Am TV jetzt 'Zulassen' druecken ...\n";
    assert($tv->Pair(), 'Kopplung');
    echo "\nToken: ", $tv->ReadAttributeString('Token'), "\n";
    echo "OK\n";
    exit;
}

assert($tv->status === 102, 'Status 102 nach ApplyChanges (Token gesetzt?)');

if (!$tv->Poll() || !$tv->GetValue('Power')) {
    echo "TV aus, wecke per Wake-on-LAN...\n";
    assert($tv->SetPower(true), 'WOL gesendet');
    for ($i = 0; $i < 20 && !($tv->Poll() && $tv->GetValue('Power')); $i++) {
        sleep(3);
    }
    assert($tv->GetValue('Power') === true, 'TV nach WOL an');
    echo "TV nach ", $i * 3, " s erreichbar\n";
}

assert($tv->Poll(), 'Poll');
echo 'Power=', var_export($tv->GetValue('Power'), true), "\n";
assert($tv->GetValue('Power') === true, 'TV ist an');

// Lautstaerke-Blip: leiser, dann wieder lauter (sichtbar, reversibel)
assert($tv->VolumeDown(), 'Leiser');
sleep(1);
assert($tv->VolumeUp(), 'Lauter');
echo "Lautstaerke-Blip ok\n";

if ($extra === 'apps') {
    assert($tv->LaunchApp('111299001912'), 'YouTube starten');
    echo "YouTube gestartet\n";
}

if ($extra === 'power') {
    assert($tv->SetPower(false), 'Ausschalten');
    for ($i = 0; $i < 20 && ($tv->Poll() && $tv->GetValue('Power')); $i++) {
        sleep(3);
    }
    assert($tv->GetValue('Power') === false, 'TV aus');
    echo "Aus nach ", $i * 3, " s\n";
    sleep(10);
    assert($tv->SetPower(true), 'WOL gesendet');
    for ($i = 0; $i < 20 && !($tv->Poll() && $tv->GetValue('Power')); $i++) {
        sleep(3);
    }
    assert($tv->GetValue('Power') === true, 'TV nach WOL wieder an');
    echo "An nach ", $i * 3, " s\n";
}

echo "OK\n";
