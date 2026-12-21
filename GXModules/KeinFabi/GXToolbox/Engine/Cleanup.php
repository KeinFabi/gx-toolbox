<?php
/* --------------------------------------------------------------
   GX-Toolbox by KeinFabi – Cleanup.php
   Aufräumen: nur Dinge, die gefahrlos weg können. Erst anzeigen (Größe/Anzahl), dann auf Knopfdruck löschen.
   Den Gambio-Cache leert die Oberfläche über Gambios eigene Cache-Funktionen.
   -------------------------------------------------------------- */
declare(strict_types=1);

namespace GXModules\KeinFabi\GXToolbox\Engine;

final class Cleanup
{
    private const LOG_DAYS = 30;

    public static function dirSize(string $dir, float $deadline): int
    {
        if (!is_dir($dir)) {
            return 0;
        }
        $n = 0;
        try {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->isFile()) {
                    $n += $f->getSize();
                }
                if (microtime(true) > $deadline) {
                    break;
                }
            }
        } catch (\Throwable $e) {
        }
        return $n;
    }

    private static function rmrf(string $p): void
    {
        if (is_file($p) || is_link($p)) {
            @unlink($p);
            return;
        }
        if (!is_dir($p)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($p, \FilesystemIterator::SKIP_DOTS),
                                            \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($p);
    }

    private static function oldLogs(string $root): array
    {
        $out = [];
        $lim = time() - self::LOG_DAYS * 86400;
        foreach (['logs'] as $d) {
            if (!is_dir("$root/$d")) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/$d", \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->isFile() && $f->getMTime() < $lim && !in_array($f->getFilename(), ['.htaccess', 'index.html', 'index.php'], true)) {
                    $out[] = $f->getPathname();
                }
            }
        }
        return $out;
    }

    private static function htBackups(string $root): array
    {
        $lim = time() - 30 * 86400;
        return array_values(array_filter(glob("$root/.htaccess.gxtb-*") ?: [], static fn($f) => filemtime($f) < $lim));
    }

    private static function tmpLeftovers(Storage $st): array
    {
        $run = Job::running($st);
        $out = [];
        foreach (glob($st->dataDir . '/tmp/*', GLOB_ONLYDIR) ?: [] as $d) {
            if (!$run || basename($d) !== $run['id']) {
                $out[] = $d;
            }
        }
        return $out;
    }

    private static function sizeOf(array $paths, float $deadline): int
    {
        $n = 0;
        foreach ($paths as $p) {
            $n += is_dir($p) ? self::dirSize($p, $deadline) : (int)@filesize($p);
        }
        return $n;
    }

    public static function scan(Storage $st, Shop $shop): array
    {
        $root = $shop->root;
        $dl   = microtime(true) + 15;
        $db   = $shop->connect();
        $items = [];

        $items[] = ['id' => 'cache', 'label' => 'Gambio-Cache', 'size' => self::dirSize("$root/cache", $dl), 'count' => null, 'js' => true,
                    'desc' => 'Zwischengespeicherte Seiten, Texte und Bilder-Varianten. Gambio baut alles beim nächsten Aufruf neu auf (die ersten Seitenaufrufe sind dann kurz langsamer).'];
        $logs = self::oldLogs($root);
        $items[] = ['id' => 'logs', 'label' => 'Alte Protokolle (älter als ' . self::LOG_DAYS . ' Tage)', 'size' => self::sizeOf($logs, $dl), 'count' => count($logs),
                    'desc' => 'Fehler- und Ablaufprotokolle im Ordner logs/. Die letzten ' . self::LOG_DAYS . ' Tage bleiben erhalten.'];
        $sess = 0;
        $who  = 0;
        try {
            $sess = (int)$db->one('SELECT COUNT(*) FROM sessions WHERE expiry < UNIX_TIMESTAMP()');
        } catch (\Throwable $e) {
        }
        try {
            $who = (int)$db->one('SELECT COUNT(*) FROM whos_online WHERE time_last_click < UNIX_TIMESTAMP() - 86400');
        } catch (\Throwable $e) {
        }
        $items[] = ['id' => 'sessions', 'label' => 'Abgelaufene Sitzungen', 'size' => null, 'count' => $sess + $who,
                    'desc' => 'Abgelaufene Besucher-Sitzungen und alte „Wer ist online“-Einträge in der Datenbank. Angemeldete Kunden bleiben angemeldet.'];
        $tmp = self::tmpLeftovers($st);
        $items[] = ['id' => 'toolbox', 'label' => 'Reste der Toolbox', 'size' => self::sizeOf($tmp, $dl), 'count' => count($tmp),
                    'desc' => 'Zwischendateien abgebrochener Aufträge.'];
        $pkg = is_dir(Update::dir($st)) ? self::dirSize(Update::dir($st), $dl) : 0;
        if ($pkg > 0 && !Job::running($st)) {
            $items[] = ['id' => 'update', 'label' => 'Gambio-Update-Paket', 'size' => $pkg, 'count' => null,
                        'desc' => 'Das heruntergeladene/hochgeladene Update-Paket. Nach dem Update wird es nicht mehr gebraucht.'];
        }
        $ht = self::htBackups($root);
        if ($ht) {
            $items[] = ['id' => 'htaccess', 'label' => 'Alte .htaccess-Sicherungen (älter als 30 Tage)', 'size' => self::sizeOf($ht, $dl), 'count' => count($ht),
                        'desc' => 'Sicherungen, die die Toolbox beim Aktualisieren der .htaccess angelegt hat.'];
        }
        $inst = array_values(array_filter(["$root/gambio_installer", "$root/gxtoolbox-installer.php"], 'file_exists'));
        if ($inst) {
            $items[] = ['id' => 'installer', 'label' => 'Installations-Reste', 'size' => self::sizeOf($inst, $dl), 'count' => count($inst),
                        'desc' => implode(', ', array_map('basename', $inst)) . ' – wird nach der Einrichtung nicht mehr gebraucht und ist ein Sicherheitsrisiko.'];
        }
        foreach ($items as &$i) {
            $i['sizeText'] = $i['size'] === null ? '' : Util::hsize((float)$i['size']);
        }
        return $items;
    }

    public static function run(Storage $st, Shop $shop, string $id): string
    {
        $root = $shop->root;
        switch ($id) {
            case 'logs':
                $f = self::oldLogs($root);
                foreach ($f as $p) {
                    @unlink($p);
                }
                return count($f) . ' alte Protokolle gelöscht.';
            case 'sessions':
                $db = $shop->connect();
                $n = 0;
                try {
                    $db->q('DELETE FROM sessions WHERE expiry < UNIX_TIMESTAMP()');
                    $n += $db->m()->affected_rows;
                } catch (\Throwable $e) {
                }
                try {
                    $db->q('DELETE FROM whos_online WHERE time_last_click < UNIX_TIMESTAMP() - 86400');
                    $n += $db->m()->affected_rows;
                } catch (\Throwable $e) {
                }
                return "$n Einträge entfernt.";
            case 'toolbox':
                $d = self::tmpLeftovers($st);
                foreach ($d as $p) {
                    self::rmrf($p);
                }
                Job::gc($st);
                return count($d) . ' Reste entfernt.';
            case 'update':
                if (Job::running($st)) {
                    throw new ToolboxException('Es läuft gerade ein Auftrag.');
                }
                Update::discard($st);
                return 'Update-Paket gelöscht.';
            case 'htaccess':
                $f = self::htBackups($root);
                foreach ($f as $p) {
                    @unlink($p);
                }
                return count($f) . ' alte Sicherungen gelöscht.';
            case 'installer':
                $n = 0;
                foreach (["$root/gambio_installer", "$root/gxtoolbox-installer.php"] as $p) {
                    if (file_exists($p)) {
                        self::rmrf($p);
                        $n += file_exists($p) ? 0 : 1;
                    }
                }
                return $n ? 'Installations-Reste gelöscht.' : 'Konnte nichts löschen (Rechte?) – bitte per FTP entfernen.';
        }
        throw new ToolboxException('Unbekannter Punkt.');
    }
}
