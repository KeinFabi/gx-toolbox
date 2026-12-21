<?php
/* --------------------------------------------------------------
   GX-Toolbox by KeinFabi – Storage.php
   Wo die Toolbox ihre Daten ablegt (Einstellungen, Aufträge, Backups).
   Bevorzugt AUSSERHALB des Webverzeichnisses. Geht das nicht (Shared Hosting),
   dann in einem gesperrten Ordner mit Zufallsnamen im Modul.
   -------------------------------------------------------------- */
declare(strict_types=1);

namespace GXModules\KeinFabi\GXToolbox\Engine;

final class Storage
{
    public const MODULE_REL = 'GXModules/KeinFabi/GXToolbox';

    public string $shopRoot;
    public string $moduleDir;
    public string $dataDir;
    public bool   $insideWebroot;

    public function __construct(string $shopRoot, ?string $documentRoot = null)
    {
        $this->shopRoot  = rtrim((string)realpath($shopRoot), '/');
        $this->moduleDir = $this->shopRoot . '/' . self::MODULE_REL;
        $pointer         = $this->moduleDir . '/datadir.php';
        $dir             = is_file($pointer) ? (string)(include $pointer) : '';
        if ($dir === '' || !is_dir($dir)) {
            $dir = $this->chooseDataDir($documentRoot);
            file_put_contents($pointer, "<?php\nreturn " . var_export($dir, true) . ";\n");
        }
        $this->dataDir       = $dir;
        $this->insideWebroot = strncmp($dir, $this->shopRoot . '/', strlen($this->shopRoot) + 1) === 0;
        Util::protectDir($dir);
        foreach (['jobs', 'tmp'] as $d) {
            Util::protectDir("$dir/$d");
        }
        // Zeitzone: Gambio stellt sie selbst ein; runner.php läuft ohne Gambio und übernimmt sie von hier
        $tzFile = $dir . '/timezone.txt';
        if (defined('DIR_FS_CATALOG')) {     // läuft innerhalb von Gambio
            $tz = date_default_timezone_get();
            if (@file_get_contents($tzFile) !== $tz) {
                @file_put_contents($tzFile, $tz);
            }
        } elseif (is_file($tzFile) && in_array($tz = trim((string)file_get_contents($tzFile)), timezone_identifiers_list(), true)) {
            date_default_timezone_set($tz);
        }
    }

    private function chooseDataDir(?string $documentRoot): string
    {
        $docroot = $documentRoot ? (string)realpath($documentRoot) : '';
        // Oberhalb des Webverzeichnisses: nur wenn wir sicher wissen, wo es endet
        $base = '';
        if ($docroot !== '' && ($docroot === $this->shopRoot || strncmp($this->shopRoot, $docroot . '/', strlen($docroot) + 1) === 0)) {
            $base = dirname($docroot);
        }
        if ($base !== '' && is_dir($base) && is_writable($base)) {
            $d = $base . '/gx-toolbox-' . preg_replace('/[^A-Za-z0-9._-]/', '_', basename($this->shopRoot));
            if (@mkdir($d, 0700) || is_dir($d)) {
                return $d;
            }
        }
        // sonst im Modul, gesperrt, mit unratbarem Namen
        return $this->moduleDir . '/data-' . Util::randomToken(8);
    }

    // ---------- Einstellungen ----------
    public static function defaults(): array
    {
        return [
            'backupDir' => '',
            'cronKey'   => '',
            'selfUpdate' => ['auto' => false, 'channel' => 'stable', 'stats' => true],
            'remote'     => ['type' => '', 'url' => '', 'user' => '', 'pass' => '', 'path' => 'gx-toolbox-backups', 'tls' => true,
                             'bucket' => '', 'region' => '', 'endpoint' => '', 'encrypt' => true, 'passphrase' => '',
                             'keep' => 7, 'auto' => false],
            'auto'      => [
                'active'       => false,
                'time'         => '03:15',
                'dbEveryHours' => 4,
                'keepDbHours'  => 48,
                'keepDaily'    => 7,
                'keepWeekly'   => 4,
                'keepMonthly'  => 6,
            ],
        ];
    }

    public function settings(): array
    {
        $s = Util::json($this->dataDir . '/settings.json', []);
        return array_replace_recursive(self::defaults(), $s);
    }

    public function saveSettings(array $s): void
    {
        Util::writeJson($this->dataDir . '/settings.json', array_replace_recursive(self::defaults(), $s));
    }

    public function backupDir(Shop $shop): string
    {
        $base = $this->settings()['backupDir'] ?: $this->dataDir . '/backups';
        $dir  = rtrim($base, '/') . '/' . $shop->slug();
        Util::protectDir($dir);
        return $dir;
    }

    /** Pfade, die nie gesichert, überschrieben oder gelöscht werden (relativ zum Shop) */
    public function protectedPaths(Shop $shop): array
    {
        $p = [self::MODULE_REL];
        foreach ([$this->dataDir, $this->settings()['backupDir']] as $d) {
            if ($d && strncmp($d, $shop->root . '/', strlen($shop->root) + 1) === 0) {
                $p[] = substr($d, strlen($shop->root) + 1);
            }
        }
        foreach ($shop->subShops() as $s) {
            $p[] = $s;
        }
        return $p;
    }
}
