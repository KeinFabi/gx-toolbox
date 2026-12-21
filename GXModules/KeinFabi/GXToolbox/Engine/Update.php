<?php
/* --------------------------------------------------------------
   GX-Toolbox by KeinFabi – Update.php
   Gambio-Updatepakete: Download von gambio-support.de (fortsetzbar), Paket
   erkennen und prüfen (Version, PHP, Platz, Schreibrechte, Module, Themes).
   Eingespielt wird von UpdateJob; die Datenbank aktualisiert Gambios eigener
   Updater (gambio_updater/update.cli.php).
   -------------------------------------------------------------- */
declare(strict_types=1);

namespace GXModules\KeinFabi\GXToolbox\Engine;

final class Update
{
    public const UA = 'GX-Toolbox/1.1 (Gambio-Admin-Modul)';
    private const HOSTS = ['gambio-support.de', 'gambio.de', 'gambio.com'];
    /** werden nie aus einem Paket überschrieben */
    public const PROTECT = ['includes/configure.php', 'includes/configure.org.php', 'admin/includes/configure.php',
                            'admin/includes/configure.org.php', 'config/.env.php', '.htaccess', 'robots.txt', '.user.ini'];

    public static function dir(Storage $st): string
    {
        $d = $st->dataDir . '/updates';
        Util::mkdirp($d, 0700);
        return $d;
    }

    public static function zip(Storage $st): string
    {
        return self::dir($st) . '/package.zip';
    }

    public static function part(Storage $st): string
    {
        return self::dir($st) . '/package.zip.part';
    }

    public static function meta(Storage $st): array
    {
        return is_file(self::zip($st)) ? Util::json(self::dir($st) . '/package.json', []) : [];
    }

    public static function discard(Storage $st): void
    {
        foreach (glob(self::dir($st) . '/package*') ?: [] as $f) {
            @unlink($f);
        }
    }

    public static function checkUrl(string $url): string
    {
        $url = trim($url);
        $u   = parse_url($url);
        if (!$u || strtolower($u['scheme'] ?? '') !== 'https' || empty($u['host'])) {
            throw new ToolboxException('Bitte die vollständige Download-Adresse einfügen (beginnt mit https://www.gambio-support.de/…).');
        }
        $h = strtolower($u['host']);
        foreach (self::HOSTS as $a) {
            if ($h === $a || substr($h, -strlen($a) - 1) === '.' . $a) {
                return $url;
            }
        }
        throw new ToolboxException("Updates werden nur von gambio-support.de geladen – diese Adresse gehört zu „{$h}“.");
    }

    // ------------------------------------------------------------------
    /** Lädt in Häppchen bis zur Frist, setzt beim nächsten Aufruf fort. true = fertig */
    public static function download(string $url, string $part, array &$st, float $deadline): bool
    {
        clearstatcache(true, $part);
        $have = is_file($part) ? (int)filesize($part) : 0;
        if (!empty($st['total']) && $have >= $st['total']) {
            return true;
        }
        if (!filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
            throw new ToolboxException('Der Server darf keine Dateien aus dem Internet laden (allow_url_fopen aus). '
                                       . 'Bitte die ZIP im Browser herunterladen und unten hochladen.');
        }
        $hdr = 'User-Agent: ' . self::UA . "\r\nAccept: application/zip, application/octet-stream, */*\r\n"
               . ($have > 0 ? "Range: bytes=$have-\r\n" : '');
        $ctx = stream_context_create(['http' => ['timeout' => 30, 'follow_location' => 1, 'max_redirects' => 5,
                                                 'header' => $hdr, 'ignore_errors' => true]]);
        $in  = @fopen($url, 'rb', false, $ctx);
        if (!$in) {
            throw new ToolboxException('gambio-support.de ist vom Server aus nicht erreichbar. '
                                       . 'Bitte die ZIP im Browser herunterladen und unten hochladen.');
        }
        $code = 0;
        $h    = [];
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m)) {
                $code = (int)$m[1];
                $h    = [];       // nach einer Weiterleitung zählen nur die letzten Kopfzeilen
            } elseif (strpos($line, ':') !== false) {
                [$k, $v] = explode(':', $line, 2);
                $h[strtolower(trim($k))] = trim($v);
            }
        }
        $ctype = strtolower($h['content-type'] ?? '');
        if ($code === 416 && $have > 0) {
            fclose($in);
            return true;
        }
        if (!in_array($code, [200, 206], true) || strpos($ctype, 'html') !== false) {
            fclose($in);
            throw new ToolboxException($code === 403
                ? 'gambio-support.de lässt den Download von diesem Server nicht zu (HTTP 403 – der Schutz der Seite blockiert '
                  . 'Server-Zugriffe, das ist bei vielen Hostern so). Bitte die ZIP im Browser herunterladen und unten „Hochladen“ benutzen.'
                : 'gambio-support.de hat statt der ZIP-Datei eine Webseite geliefert (HTTP ' . $code . ', ' . ($ctype ?: 'unbekannt')
                  . '). Der Link ist evtl. abgelaufen. Bitte den Link neu kopieren – oder die ZIP im Browser herunterladen und unten hochladen.');
        }
        if ($code === 200 && $have > 0) {      // Server kann nicht fortsetzen -> von vorn
            $have = 0;
        }
        if ($code === 206 && preg_match('#bytes\s+\d+-\d+/(\d+)#i', $h['content-range'] ?? '', $m)) {
            $st['total'] = (int)$m[1];
        } elseif ($code === 200 && isset($h['content-length'])) {
            $st['total'] = (int)$h['content-length'];
        }
        if (preg_match('/filename\*?=(?:UTF-8\'\')?"?([^";]+)/i', $h['content-disposition'] ?? '', $m)) {
            $st['name'] = rawurldecode($m[1]);
        }
        if (($st['total'] ?? 0) > 3 * 1024 ** 3) {
            fclose($in);
            throw new ToolboxException('Die Datei ist unerwartet groß (' . Util::hsize((float)$st['total']) . ') – abgebrochen.');
        }
        $out = fopen($part, $have > 0 ? 'ab' : 'wb');
        stream_set_timeout($in, 30);
        while (!feof($in)) {
            $b = fread($in, 1048576);
            if ($b === false || $b === '') {
                $meta = stream_get_meta_data($in);
                if (!empty($meta['timed_out'])) {
                    break;
                }
                continue;
            }
            fwrite($out, $b);
            $have      += strlen($b);
            $st['got'] = $have;
            if (microtime(true) > $deadline) {
                break;
            }
        }
        $eof = feof($in);
        fclose($in);
        fclose($out);
        $st['got'] = $have;
        if (!empty($st['total'])) {
            return $have >= $st['total'];
        }
        return $eof;
    }

    // ------------------------------------------------------------------
    /** Erkennt ein Gambio-Updatepaket und liest Versionen + Anforderungen */
    public static function inspect(string $file): array
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new ToolboxException('Die PHP-Erweiterung „zip“ fehlt – bitte beim Hoster aktivieren lassen.');
        }
        $z = new \ZipArchive();
        if ($z->open($file) !== true) {
            throw new ToolboxException('Die Datei ist kein gültiges ZIP-Archiv (Download unvollständig oder falsche Datei).');
        }
        try {
            $prefix = null;
            for ($i = 0; $i < $z->numFiles; $i++) {
                $n = (string)$z->getNameIndex($i);
                if ($n[0] === '/' || preg_match('#(^|/)\.\.(/|$)#', $n) || strpos($n, "\0") !== false) {
                    throw new ToolboxException('Das Paket enthält unsichere Dateipfade – abgebrochen.');
                }
                if ($prefix === null && ($p = strpos($n, 'Shopsystem/Dateien/')) !== false) {
                    $prefix = substr($n, 0, $p + strlen('Shopsystem/Dateien/'));
                }
            }
            if ($prefix === null) {
                throw new ToolboxException('Das ist kein Gambio-Updatepaket (Ordner „Shopsystem/Dateien“ fehlt).');
            }
            $top = substr($prefix, 0, -strlen('Shopsystem/Dateien/'));
            if ($z->locateName($prefix . 'gambio_installer/index.php') !== false) {
                throw new ToolboxException('Das ist ein Vollpaket für eine Neuinstallation, kein Update. Bitte bei gambio-support.de '
                                           . 'das passende „Update von … auf …“ herunterladen.');
            }
            if ($z->locateName($prefix . 'gambio_updater/update.cli.php') === false) {
                throw new ToolboxException('Im Paket fehlt der Gambio-Updater – das ist kein vollständiges Updatepaket.');
            }
            $to = preg_match("/const VERSION = '([^']+)'/", (string)$z->getFromName($prefix . 'GambioCore/Application/Application.php'), $m)
                ? ltrim($m[1], 'vV') : '';
            $from = '';
            if (preg_match('/von\s+v?(\d+(?:\.\d+)+)\s+auf\s+v?(\d+(?:\.\d+)+)/i', $top, $m)) {
                $from = $m[1];
                $to   = $to ?: $m[2];
            }
            if ($to === '') {
                throw new ToolboxException('Die Zielversion des Pakets ist nicht erkennbar.');
            }
            $pc     = (string)$z->getFromName($prefix . 'vendor/composer/platform_check.php');
            $phpMin = '';
            if (preg_match('/PHP_VERSION_ID\s*>=\s*(\d+)/', $pc, $m)) {
                $v      = (int)$m[1];
                $phpMin = intdiv($v, 10000) . '.' . intdiv($v % 10000, 100) . '.' . ($v % 100);
            }
            preg_match_all("/extension_loaded\('([a-z0-9_]+)'\)/i", $pc, $mm);
            $files = 0;
            $bytes = 0;
            $rfm   = 0;
            for ($i = 0; $i < $z->numFiles; $i++) {
                $s = $z->statIndex($i);
                if (substr($s['name'], -1) === '/') {
                    continue;
                }
                if (strncmp($s['name'], $prefix, strlen($prefix)) === 0) {
                    $files++;
                    $bytes += $s['size'];
                } elseif (strncmp($s['name'], $top . 'ResponsiveFilemanager/', strlen($top . 'ResponsiveFilemanager/')) === 0) {
                    $rfm++;
                }
            }
            return ['name' => rtrim($top, '/') ?: basename($file), 'from' => $from, 'to' => $to, 'phpMin' => $phpMin,
                    'ext' => array_values(array_unique($mm[1])), 'prefix' => $prefix, 'top' => $top, 'files' => $files,
                    'bytes' => $bytes, 'rfmFiles' => $rfm, 'size' => (int)filesize($file), 'sha256' => hash_file('sha256', $file)];
        } finally {
            $z->close();
        }
    }

    /** [Index, Zielpfad relativ zum Shop] aller einzuspielenden Einträge (Ordner enden mit /) */
    public static function entries(\ZipArchive $z, array $meta, string $shopRoot): array
    {
        $pre  = $meta['prefix'];
        $rfmP = $meta['top'] . 'ResponsiveFilemanager/';
        $rfm  = is_dir($shopRoot . '/ResponsiveFilemanager');   // nur aktualisieren, wenn er installiert ist
        $out  = [];
        for ($i = 0; $i < $z->numFiles; $i++) {
            $n = (string)$z->getNameIndex($i);
            if (strncmp($n, $pre, strlen($pre)) === 0) {
                $rel = substr($n, strlen($pre));
            } elseif ($rfm && strncmp($n, $rfmP, strlen($rfmP)) === 0) {
                $rel = 'ResponsiveFilemanager/' . substr($n, strlen($rfmP));
            } else {
                continue;
            }
            if ($rel === '' || $rel === 'ResponsiveFilemanager/' || in_array($rel, self::PROTECT, true)) {
                continue;
            }
            $out[] = [$i, $rel];
        }
        return $out;
    }

    // ------------------------------------------------------------------
    /** PHP für die Kommandozeile in derselben Version wie der Shop – '' wenn nicht nutzbar */
    public static function phpCli(): string
    {
        $dis = array_map('trim', explode(',', (string)ini_get('disable_functions')));
        if (!function_exists('exec') || in_array('exec', $dis, true)) {
            return '';
        }
        $want = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
        $cand = [PHP_BINDIR . '/php' . $want, PHP_BINDIR . '/php', '/usr/bin/php' . $want, '/usr/local/bin/php' . $want,
                 "/opt/plesk/php/$want/bin/php", '/opt/alt/php' . str_replace('.', '', $want) . '/usr/bin/php',
                 '/usr/local/php' . str_replace('.', '', $want) . '/bin/php', '/usr/local/bin/php', '/usr/bin/php'];
        if (preg_match('#/php[\d.]*$#', PHP_BINARY)) {
            array_unshift($cand, PHP_BINARY);
        }
        foreach (array_unique($cand) as $b) {
            $out = [];
            $rc  = 1;
            @exec(escapeshellarg($b) . ' -r ' . escapeshellarg('echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION."|".PHP_SAPI;')
                  . ' 2>/dev/null', $out, $rc);
            if ($rc === 0 && trim(implode('', $out)) === "$want|cli") {
                return $b;
            }
        }
        return '';
    }

    // ------------------------------------------------------------------
    /** Kompatibilität + Voraussetzungen. errors = blockiert, warnings = bitte lesen */
    public static function analyze(Storage $st, Shop $shop, array $meta): array
    {
        $err  = [];
        $warn = [];
        $info = [];
        $root = $shop->root;
        $to   = $meta['to'];
        $from = $meta['from'];
        // Maßgeblich ist der Stand der Datenbank (INSTALLED_VERSION setzt Gambios Updater zum Schluss).
        // Die Dateien können nach einem unterbrochenen Update schon neuer sein.
        $fileVer = ltrim($shop->version(), 'vV');
        $dbVer   = '';
        if (preg_match('/(\d+(?:\.\d+)+)/', (string)$shop->connect()->conf('gm_configuration/INSTALLED_VERSION'), $m)) {
            $dbVer = $m[1];
        }
        $cur = $dbVer !== '' ? $dbVer : $fileVer;
        if ($dbVer !== '' && preg_match('/^\d+(\.\d+)+$/', $fileVer) && version_compare($fileVer, $dbVer, '>')) {
            $warn[] = "Unterbrochenes Update erkannt: Dateien sind schon auf v$fileVer, die Datenbank noch auf v$dbVer. "
                      . ($fileVer === $to ? 'Mit diesem Paket lässt es sich abschließen.' : 'Bitte das passende Paket für v' . $fileVer . ' einspielen.');
        }

        // Version
        if (!preg_match('/^\d+(\.\d+)+$/', $cur)) {
            $warn[] = "Die Gambio-Version des Shops ist nicht erkennbar ($cur).";
        } elseif (version_compare($cur, $to, '>=')) {
            $err[] = "Der Shop hat bereits v$cur – das Paket bringt v$to. Nichts zu tun (ältere Pakete würden den Shop beschädigen).";
        } elseif ($from !== '' && version_compare($cur, $from, '<')) {
            $err[] = "Das Paket ist für Shops ab v$from, Ihr Shop hat v$cur. Bitte zuerst das passende ältere Update einspielen "
                     . "(bei gambio-support.de: „Update von v… auf v{$from}“ oder höher).";
        } else {
            $info[] = "Passt: Ihr Shop v$cur → v$to" . ($from !== '' ? " (Paket gilt ab v$from)" : '') . '.';
        }

        // PHP + Erweiterungen
        if ($meta['phpMin'] !== '' && version_compare(PHP_VERSION, $meta['phpMin'], '<')) {
            $err[] = "Gambio v$to braucht PHP {$meta['phpMin']} oder neuer, der Shop läuft mit PHP " . PHP_VERSION
                     . '. Bitte zuerst beim Hoster die PHP-Version erhöhen (danach im Testshop prüfen).';
        } elseif ($meta['phpMin'] !== '') {
            $info[] = 'PHP ' . PHP_VERSION . " (benötigt: ab {$meta['phpMin']}) – passt.";
        }
        $missing = array_values(array_filter($meta['ext'], static fn($e) => !extension_loaded($e)));
        if ($missing) {
            $err[] = 'Fehlende PHP-Erweiterungen: ' . implode(', ', $missing) . ' – beim Hoster aktivieren lassen.';
        }

        // Platz: Paket entpackt + Sicherheitskopie + 1 GB Reserve
        $lastFull = 0;
        foreach (Backups::list($st->backupDir($shop)) as $b) {
            if ($b['type'] === 'voll' && $b['complete']) {
                $lastFull = max($lastFull, (int)$b['size']);
            }
        }
        if ($lastFull > 0) {
            $backupNeed = (int)($lastFull * 1.2);
        } else {
            // noch kein Komplett-Backup: Shop-Dateien zählen (gepackt bleibt bei Bildern kaum etwas übrig)
            $files      = Util::treeSize($root, ['cache', Storage::MODULE_REL], $st->dataDir, microtime(true) + 20);
            $backupNeed = (int)($files * 1.05) + $shop->connect()->size() * 2;
        }
        $need = (int)($meta['bytes'] * 1.1) + $backupNeed + 1024 ** 3;
        $free = Util::freeSpace($root);
        $bFree = Util::freeSpace($st->backupDir($shop));
        if ($bFree !== null && ($free === null || $bFree < $free)) {
            $free = $bFree;
        }
        if ($free !== null && $free < $need) {
            $err[] = 'Zu wenig Speicherplatz: frei ' . Util::hsize($free) . ', benötigt ca. ' . Util::hsize((float)$need)
                     . ' (Update + Sicherheitskopie + 1 GB Reserve).';
        }

        // Schreibrechte für jede Datei des Pakets
        $z = new \ZipArchive();
        if ($z->open(self::zip($st)) !== true) {
            throw new ToolboxException('Update-Paket kann nicht geöffnet werden.');
        }
        $entries = self::entries($z, $meta, $root);
        $z->close();
        $bad     = [];
        $dirOk   = [];
        $changed = [];
        foreach ($entries as [, $rel]) {
            $isDir = substr($rel, -1) === '/';
            $rel   = rtrim($rel, '/');
            $p     = "$root/$rel";
            if (file_exists($p)) {
                $ok = $isDir || is_writable($p);
                if (!$isDir) {
                    $d  = dirname($p);
                    $ok = $ok && ($dirOk[$d] ??= is_writable($d));
                }
            } else {
                $d = dirname($p);
                while (!file_exists($d) && strlen($d) > strlen($root)) {
                    $d = dirname($d);
                }
                $ok = $dirOk[$d] ??= is_writable($d);
            }
            if (!$ok) {
                $bad[] = $rel;
            }
            if (!$isDir && strncmp($rel, 'vendor/', 7) !== 0
                && ($c = preg_replace('/(\.inc)?\.php$/', '', basename($rel))) !== basename($rel)) {
                $changed[strtolower($c)] = $rel;
            }
        }
        if ($bad) {
            $err[] = count($bad) . ' Dateien/Ordner kann PHP nicht überschreiben (Dateirechte), z.B.: '
                     . implode(', ', array_slice($bad, 0, 8)) . (count($bad) > 8 ? ' …' : '')
                     . '. Bitte beim Hoster bzw. per FTP die Besitzer/Rechte korrigieren.';
        }

        // Fremd-Module, die Gambio-Klassen überladen, die das Update ändert
        $mods  = [];
        $clash = [];
        foreach (glob($root . '/GXModules/*/*', GLOB_ONLYDIR) ?: [] as $mod) {
            $vendor = basename(dirname($mod));
            if (in_array($vendor, ['Gambio', 'KeinFabi'], true)) {
                continue;
            }
            $name   = $vendor . '/' . basename($mod);
            $mods[] = $name;
            $ovl    = array_merge(glob($mod . '/Overloads/*', GLOB_ONLYDIR) ?: [], glob($mod . '/*/Overloads/*', GLOB_ONLYDIR) ?: [],
                                  glob($mod . '/*/*/Overloads/*', GLOB_ONLYDIR) ?: []);
            foreach ($ovl as $d) {
                if (isset($changed[strtolower(basename($d))])) {
                    $clash[] = "$name überlädt " . basename($d);
                }
            }
        }
        foreach (glob($root . '/user_classes/overloads/*', GLOB_ONLYDIR) ?: [] as $d) {
            if (isset($changed[strtolower(basename($d))])) {
                $clash[] = 'user_classes überlädt ' . basename($d);
            }
        }
        if ($clash) {
            $warn[] = 'Diese Erweiterungen verändern Gambio-Programmteile, die das Update erneuert – unbedingt im Testshop prüfen: '
                      . implode('; ', array_slice(array_unique($clash), 0, 15)) . (count($clash) > 15 ? ' …' : '') . '.';
        }
        if ($mods) {
            $info[] = 'Installierte Fremd-Module (' . count($mods) . '): ' . implode(', ', $mods)
                      . ' – nach dem Update kurz durchklicken bzw. beim Anbieter nach Kompatibilität mit v' . $to . ' fragen.';
        }

        // eigene Themes, die auf einem Gambio-Theme aufbauen
        $pkgThemes = [];
        foreach ($entries as [, $rel]) {
            if (preg_match('#^themes/([^/]+)/#', $rel, $m)) {
                $pkgThemes[$m[1]] = true;
            }
        }
        foreach (glob($root . '/themes/*/theme.json') ?: [] as $tj) {
            $t = basename(dirname($tj));
            if (isset($pkgThemes[$t]) || preg_match('/_preview$/', $t)) {
                continue;
            }
            $j = json_decode((string)file_get_contents($tj), true);
            $parent = is_array($j) ? (string)($j['extends'] ?? '') : '';
            if ($parent !== '' && isset($pkgThemes[$parent])) {
                $warn[] = "Eigenes Theme „{$t}“ baut auf „{$parent}“ auf, das mit dem Update erneuert wird – danach im Theme-Editor prüfen.";
            }
        }

        // Live oder Testshop?
        $isTest = is_file("$root/robots.txt")
                  && trim(str_replace("\r", '', (string)file_get_contents("$root/robots.txt"))) === "User-agent: *\nDisallow: /";
        if ($isTest) {
            $info[] = 'Das ist ein Testshop – ideal, um das Update gefahrlos auszuprobieren.';
        } else {
            $warn[] = 'Das ist der LIVE-Shop. Spielen Sie jedes Update zuerst im Testshop ein (dort ist die GX-Toolbox ebenfalls '
                      . 'installiert) und erst danach hier. Während des Updates ist der Shop offline.';
        }

        // Datenbank-Update automatisch möglich?
        $cli = self::phpCli();
        if ($cli === '') {
            $warn[] = 'Das Datenbank-Update kann hier nicht automatisch laufen (PHP auf der Kommandozeile ist beim Hoster gesperrt). '
                      . 'Nach dem Einspielen der Dateien öffnen Sie dann Gambios Updater im Browser – die Toolbox zeigt den Link.';
        }
        $info[] = $meta['files'] . ' Dateien (' . Util::hsize((float)$meta['bytes']) . ' entpackt)'
                  . (is_dir("$root/ResponsiveFilemanager") && $meta['rfmFiles'] ? ', inkl. ResponsiveFilemanager' : '') . '.';

        return ['errors' => $err, 'warnings' => $warn, 'info' => $info, 'needConfirm' => !$isTest, 'cli' => $cli,
                'shopVersion' => $cur, 'isTestshop' => $isTest];
    }
}
