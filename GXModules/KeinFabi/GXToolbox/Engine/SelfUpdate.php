<?php
/* --------------------------------------------------------------
   GX-Toolbox by KeinFabi – SelfUpdate.php
   Das Modul aktualisiert sich selbst:
   - vom Update-Server (latest.json + ZIP); jedes Paket ist mit Ed25519 signiert und wird nur
     installiert, wenn Prüfsumme UND Signatur stimmen (ein gehackter Update-Server kann also nichts einschleusen)
   - oder per hochgeladener ZIP (der Admin entscheidet selbst)
   Vorher wird die installierte Version als ZIP gesichert; geht beim Kopieren etwas schief, wird sie
   sofort zurückgespielt. Backups, Einstellungen (data-…) und datadir.php werden nie angefasst.
   -------------------------------------------------------------- */
declare(strict_types=1);

namespace GXModules\KeinFabi\GXToolbox\Engine;

final class SelfUpdate
{
    public const FEED   = 'https://updates.keinfabi.de/gxtoolbox/latest.json';
    public const PUBKEY = 'G5mmoz4oMZZdVNgXPcbBm2VijMiX8M3S7An+wlX0dHY=';
    private const PREFIX = 'GXModules/KeinFabi/GXToolbox/';
    private const KEEP_BACKUPS = 3;

    private const AUTO_EVERY = 6 * 3600;  // vollständig nachsehen spätestens alle 6 Stunden
    private const QUICK_EVERY = 900;      // dazwischen alle 15 Minuten kurz fragen, ob es etwas Neues gibt

    /** installierte Version direkt aus der Datei (funktioniert auch ohne Gambio, z.B. im Zeitplaner) */
    public static function installedVersion(Storage $st): string
    {
        $f = $st->moduleDir . '/Admin/App/Actions/ShowPage.php';
        return is_file($f) && preg_match("/VERSION\s*=\s*'(\d+\.\d+\.\d+)'/", (string)file_get_contents($f), $m) ? $m[1] : '0.0.0';
    }

    /** Verlauf: wann wurde was installiert (neueste zuerst, max. 30) */
    public static function history(Storage $st): array
    {
        return array_values((array)Util::json(self::dir($st) . '/history.json', []));
    }

    public static function log(Storage $st, string $how, bool $ok, string $text, string $from = '', string $to = ''): void
    {
        $h = self::history($st);
        array_unshift($h, ['time' => time(), 'date' => date('d.m.Y H:i'), 'how' => $how, 'ok' => $ok,
                           'from' => $from, 'to' => $to, 'text' => $text]);
        try {
            Util::writeJson(self::dir($st) . '/history.json', array_slice($h, 0, 30));
        } catch (\Throwable $e) {
        }
    }

    /**
     * Automatische Aktualisierung (aus dem Zeitplaner oder beim Öffnen der Toolbox):
     * höchstens alle 6 Stunden nachsehen, neue signierte Version installieren.
     * Gibt eine Meldung zurück, wenn etwas installiert wurde (sonst null).
     */
    public static function autoTick(Storage $st, bool $force = false): ?string
    {
        if (empty($st->settings()['selfUpdate']['auto'])) {
            return null;
        }
        self::configure($st);
        $sf    = self::dir($st) . '/auto.json';
        $state = (array)Util::json($sf, []);
        if (!$force && time() - (int)($state['lastCheck'] ?? 0) < self::AUTO_EVERY) {
            // dazwischen alle 15 Minuten nur kurz fragen, ob sich der Feed geändert hat (Antwort 304 = nein, ein paar hundert Bytes)
            if (time() - (int)($state['lastQuick'] ?? 0) < self::QUICK_EVERY) {
                return null;
            }
            $state['lastQuick'] = time();
            $changed = false;
            foreach (self::$opt['channel'] === 'beta' ? ['latest.json', 'beta.json'] : ['latest.json'] as $f) {
                try {
                    [$code, $etag] = self::quick(dirname(self::FEED) . '/' . $f . '?q=1', (string)($state['etag'][$f] ?? ''));
                } catch (\Throwable $e) {
                    continue;
                }
                if ($code === 200 && $etag !== ($state['etag'][$f] ?? '')) {
                    $state['etag'][$f] = $etag;
                    $changed = true;
                }
            }
            Util::writeJson($sf, $state);
            if (!$changed) {
                return null;
            }
        }
        $state['lastCheck'] = time();
        $state['lastQuick'] = time();
        foreach (self::$opt['channel'] === 'beta' ? ['latest.json', 'beta.json'] : ['latest.json'] as $f) {
            try {
                $state['etag'][$f] = self::quick(dirname(self::FEED) . '/' . $f . '?q=1', '')[1];   // Stand merken
            } catch (\Throwable $e) {
            }
        }
        Util::writeJson($sf, $state);
        $cur = self::installedVersion($st);
        try {
            $c = self::check($cur);
            if (!$c['newer'] || ($state['skip'] ?? '') === $c['latest']) {
                return null;           // aktuell – oder diese Version wurde per Rollback bewusst verlassen
            }
            $r = self::updateFromServer($st, $cur);
            self::log($st, 'automatisch', true, "Automatisch aktualisiert (Sicherung: {$r['backup']})", $r['from'], $r['to']);
            return "GX-Toolbox automatisch von {$r['from']} auf {$r['to']} aktualisiert";
        } catch (\Throwable $e) {
            // gleichen Fehler nicht alle 6 Stunden erneut eintragen
            if (($state['lastError'] ?? '') !== $e->getMessage()) {
                self::log($st, 'automatisch', false, $e->getMessage(), $cur);
                $state['lastError'] = $e->getMessage();
                Util::writeJson($sf, $state);
            }
            return null;
        }
    }

    /** nach einem Rollback: diese Version nicht automatisch wieder installieren ('' = Sperre aufheben) */
    public static function skip(Storage $st, string $version): void
    {
        $sf    = self::dir($st) . '/auto.json';
        $state = (array)Util::json($sf, []);
        $state['skip'] = $version;
        Util::writeJson($sf, $state);
    }

    public static function skipped(Storage $st): string
    {
        return (string)(Util::json(self::dir($st) . '/auto.json', [])['skip'] ?? '');
    }

    public static function lastAutoCheck(Storage $st): int
    {
        return (int)(Util::json(self::dir($st) . '/auto.json', [])['lastCheck'] ?? 0);
    }

    public static function dir(Storage $st): string
    {
        $d = $st->dataDir . '/selfupdate';
        Util::protectDir($d);
        return $d;
    }

    /** bedingte Abfrage: [HTTP-Code, ETag] – 304 heißt „unverändert“ */
    private static function quick(string $url, string $etag): array
    {
        $ctx = stream_context_create(['http' => ['method' => 'HEAD', 'timeout' => 10, 'ignore_errors' => true, 'follow_location' => 0,
                                                 'header' => "User-Agent: GX-Toolbox-SelfUpdate\r\n" . ($etag !== '' ? "If-None-Match: $etag\r\n" : '')]]);
        @file_get_contents($url, false, $ctx);
        $code = 0;
        $tag  = '';
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) {
                $code = (int)$m[1];
            } elseif (stripos($h, 'ETag:') === 0) {
                $tag = trim(substr($h, 5));
            }
        }
        if ($code === 0) {
            throw new ToolboxException('Update-Server nicht erreichbar.');
        }
        return [$code, $tag];
    }

    private static function get(string $url, int $timeout): array
    {
        $ctx  = stream_context_create(['http' => ['timeout' => $timeout, 'ignore_errors' => true, 'follow_location' => 1,
                                                  'header' => "User-Agent: GX-Toolbox-SelfUpdate\r\n"]]);
        $body = @file_get_contents($url, false, $ctx);
        $code = 0;
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) {
                $code = (int)$m[1];
            }
        }
        if ($body === false || $code === 0) {
            $e = error_get_last()['message'] ?? '';
            throw new ToolboxException('Update-Server nicht erreichbar' . ($e !== '' ? ': ' . preg_replace('/^.*?: /', '', $e) : '') . '.');
        }
        return [$code, (string)$body];
    }

    /** Kanal (stable/beta) und anonyme Versionsangaben – werden aus den Einstellungen übernommen */
    private static array $opt = ['channel' => 'stable', 'stats' => true, 'v' => '', 'gx' => ''];

    public static function configure(Storage $st): void
    {
        $s = (array)($st->settings()['selfUpdate'] ?? []);
        $gx = '';
        try {
            $gx = preg_match('/(\d+\.\d+)/', (new Shop($st->shopRoot))->version(), $m) ? $m[1] : '';
        } catch (\Throwable $e) {
        }
        self::$opt = ['channel' => ($s['channel'] ?? 'stable') === 'beta' ? 'beta' : 'stable', 'stats' => ($s['stats'] ?? true) !== false,
                      'v' => self::installedVersion($st), 'gx' => $gx];
    }

    public static function channel(): string
    {
        return self::$opt['channel'];
    }

    /**
     * Was liegt auf dem Update-Server? Im Beta-Kanal gilt die neuere Version aus beta.json und latest.json.
     * Anonyme Angaben (nur wenn erlaubt): Modul-Version, Kanal, Gambio- und PHP-Hauptversion – keine Shop-Adresse, keine Kennung.
     */
    public static function feed(): array
    {
        $q = self::$opt['stats'] ? '?' . http_build_query(['v' => self::$opt['v'], 'ch' => self::$opt['channel'], 'gx' => self::$opt['gx'],
                                                           'php' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION]) : '';
        $f = self::feedFile(self::FEED . $q);
        if (self::$opt['channel'] === 'beta') {
            try {
                $b = self::feedFile(dirname(self::FEED) . '/beta.json' . $q);
                if (version_compare($b['version'], $f['version'], '>')) {
                    $f = $b + ['beta' => true];
                }
            } catch (ToolboxException $e) {
            }
        }
        return $f;
    }

    private static function feedFile(string $url): array
    {
        [$code, $body] = self::get($url, 15);
        $j = json_decode($body, true);
        if ($code !== 200 || !is_array($j) || !preg_match('/^\d+\.\d+\.\d+$/', (string)($j['version'] ?? ''))
            || !preg_match('/^gx-toolbox-modul-\d+\.\d+\.\d+\.zip$/', (string)($j['file'] ?? ''))
            || !preg_match('/^[0-9a-f]{64}$/', (string)($j['sha256'] ?? '')) || empty($j['sig'])) {
            throw new ToolboxException("Update-Server lieferte keine gültigen Angaben (HTTP $code).");
        }
        return $j;
    }

    public static function check(string $current): array
    {
        $f = self::feed();
        return ['current' => $current, 'latest' => $f['version'], 'newer' => version_compare($f['version'], $current, '>'),
                'date' => (string)($f['date'] ?? ''), 'notes' => array_values(array_map('strval', (array)($f['notes'] ?? []))),
                'minPhp' => (string)($f['minPhp'] ?? ''), 'size' => Util::hsize((float)($f['size'] ?? 0)), 'beta' => !empty($f['beta']),
                'donate' => preg_match('#^https://[^\s"<>]+$#', (string)($f['donate'] ?? '')) ? (string)$f['donate'] : ''];
    }

    public static function verify(string $data, string $sha256, string $sigB64): void
    {
        if (!hash_equals($sha256, hash('sha256', $data))) {
            throw new ToolboxException('Prüfsumme des Pakets stimmt nicht – Download beschädigt. Es wurde nichts verändert.');
        }
        if (!function_exists('sodium_crypto_sign_verify_detached')) {
            throw new ToolboxException('PHP-Erweiterung „sodium“ fehlt – die Signatur kann nicht geprüft werden.');
        }
        $sig = base64_decode($sigB64, true);
        if ($sig === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES
            || !sodium_crypto_sign_verify_detached($sig, $data, base64_decode(self::PUBKEY))) {
            throw new ToolboxException('Signatur des Pakets ist ungültig – es wird NICHT installiert.');
        }
    }

    /** Neue Version vom Server holen, prüfen und installieren */
    public static function updateFromServer(Storage $st, string $current): array
    {
        self::configure($st);
        $f = self::feed();
        if (!version_compare($f['version'], $current, '>')) {
            throw new ToolboxException("Version $current ist bereits aktuell.");
        }
        if (!empty($f['minPhp']) && version_compare(PHP_VERSION, (string)$f['minPhp'], '<')) {
            throw new ToolboxException("Version {$f['version']} braucht mindestens PHP {$f['minPhp']} (hier: " . PHP_VERSION . ').');
        }
        [$code, $zip] = self::get(dirname(self::FEED) . '/' . $f['file'], 60);
        if ($code !== 200) {
            throw new ToolboxException("Download fehlgeschlagen (HTTP $code).");
        }
        self::verify($zip, $f['sha256'], (string)$f['sig']);
        $p = self::dir($st) . '/download.zip';
        file_put_contents($p, $zip);
        try {
            $r = self::install($st, $p, $current, $f['version']);
        } finally {
            @unlink($p);
        }
        return $r + ['signed' => true];
    }

    /** Version aus einer Modul-ZIP lesen und Inhalt prüfen */
    private static function inspect(\ZipArchive $z): array
    {
        $files = [];
        $ver   = '';
        for ($i = 0; $i < $z->numFiles; $i++) {
            $n = (string)$z->getNameIndex($i);
            if (strpos($n, self::PREFIX) !== 0 || substr($n, -1) === '/') {
                continue;                                   // ANLEITUNG.md o.ä. und Ordner-Einträge
            }
            $rel = substr($n, strlen(self::PREFIX));
            if ($rel === '' || strpos($n, '\\') !== false || preg_match('#(^|/)\.\.?(/|$)#', $rel) || self::isOwnData($rel)) {
                continue;
            }
            $files[$n] = $rel;
            if ($rel === 'Admin/App/Actions/ShowPage.php'
                && preg_match("/VERSION\s*=\s*'(\d+\.\d+\.\d+)'/", (string)$z->getFromIndex($i), $m)) {
                $ver = $m[1];
            }
        }
        if ($ver === '' || !isset($files[self::PREFIX . 'Engine/bootstrap.php'])) {
            throw new ToolboxException('Das ist keine ZIP der GX-Toolbox (erwartet: Ordner GXModules/KeinFabi/GXToolbox/ darin).');
        }
        return [$ver, $files];
    }

    /** Daten der Toolbox (Backups, Einstellungen) liegen evtl. im Modulordner: nie anfassen */
    private static function isOwnData(string $rel): bool
    {
        return $rel === 'datadir.php' || strncmp($rel, 'data-', 5) === 0;
    }

    private static function moduleFiles(Storage $st): array
    {
        $out  = [];
        $base = $st->moduleDir;
        $it   = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $rel = substr($f->getPathname(), strlen($base) + 1);
            if (self::isOwnData($rel) || strncmp($f->getPathname(), $st->dataDir . '/', strlen($st->dataDir) + 1) === 0) {
                continue;
            }
            $out[] = $rel;
        }
        sort($out);
        return $out;
    }

    /** ZIP installieren (vom Server, hochgeladen oder Sicherung) */
    public static function install(Storage $st, string $zipPath, string $current, ?string $expect = null): array
    {
        if (!class_exists('ZipArchive')) {
            throw new ToolboxException('PHP-Erweiterung „zip“ fehlt.');
        }
        $z = new \ZipArchive();
        if ($z->open($zipPath) !== true) {
            throw new ToolboxException('Die ZIP-Datei lässt sich nicht öffnen.');
        }
        try {
            [$ver, $files] = self::inspect($z);
            if ($expect !== null && $ver !== $expect) {
                throw new ToolboxException("Paket enthält Version $ver statt $expect – abgebrochen.");
            }
            // Schreibrechte vorab prüfen (häufig: per FTP/root hochgeladen -> gehört nicht dem Webserver)
            $base = $st->moduleDir;
            $bad  = [];
            foreach (array_merge([''], self::moduleFiles($st)) as $rel) {
                $p = $rel === '' ? $base : "$base/$rel";
                if (!is_writable($p) || ($rel !== '' && !is_writable(dirname($p)))) {
                    $bad[] = $rel === '' ? '(Modulordner)' : $rel;
                }
            }
            if ($bad) {
                throw new ToolboxException('Der Webserver darf diese Dateien nicht ändern: ' . implode(', ', array_slice($bad, 0, 5))
                                           . (count($bad) > 5 ? ' …' : '') . '. Einmalig im Shop-Verzeichnis ausführen: '
                                           . 'chown -R www-data:www-data GXModules/KeinFabi (Benutzer ggf. anpassen). Es wurde nichts verändert.');
            }
            $dir    = self::dir($st);
            $backup = self::backup($st, $current);
            // erst komplett entpacken, dann umkopieren
            $stage = "$dir/stage";
            self::rmrf($stage);
            Util::mkdirp($stage, 0700);
            if (!$z->extractTo($stage, array_keys($files))) {
                throw new ToolboxException('Entpacken fehlgeschlagen (Speicherplatz?). Es wurde nichts verändert.');
            }
        } finally {
            $z->close();
        }
        $old = self::moduleFiles($st);
        try {
            foreach ($files as $n => $rel) {
                $dst = "$base/$rel";
                Util::mkdirp(dirname($dst), 0755);
                $tmp = $dst . '.gxtb-new';
                if (!@copy("$stage/$n", $tmp) || !@rename($tmp, $dst)) {
                    @unlink($tmp);
                    throw new ToolboxException("Kann $rel nicht schreiben.");
                }
                @chmod($dst, 0644);
            }
            // Dateien, die es in der neuen Version nicht mehr gibt
            $keep = array_flip(array_values($files));
            foreach ($old as $rel) {
                if (!isset($keep[$rel]) && $rel !== '.htaccess' && $rel !== 'index.html') {
                    @unlink("$base/$rel");
                }
            }
        } catch (\Throwable $e) {
            try {
                self::restoreRaw($st, $backup);
            } catch (\Throwable $e2) {
            }
            self::rmrf($stage);
            throw new ToolboxException('Update abgebrochen: ' . $e->getMessage() . ' Die vorherige Version wurde wiederhergestellt.');
        }
        self::rmrf($stage);
        self::afterInstall($st);
        return ['from' => $current, 'to' => $ver, 'backup' => basename($backup)];
    }

    private static function afterInstall(Storage $st): void
    {
        if (function_exists('opcache_reset')) {
            @opcache_reset();           // sonst führt PHP evtl. noch den alten Code aus
        }
        Util::clearModuleCaches($st->shopRoot);
    }

    /** installierte Version als ZIP sichern (gleicher Aufbau wie das Release) */
    private static function backup(Storage $st, string $version): string
    {
        $dir = self::dir($st);
        $p   = "$dir/backup-$version-" . date('Ymd-His') . '.zip';
        $z   = new \ZipArchive();
        if ($z->open($p, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new ToolboxException('Kann die jetzige Version nicht sichern. Es wurde nichts verändert.');
        }
        foreach (self::moduleFiles($st) as $rel) {
            $z->addFile($st->moduleDir . '/' . $rel, self::PREFIX . $rel);
        }
        if (!$z->close()) {
            throw new ToolboxException('Kann die jetzige Version nicht sichern (Speicherplatz?). Es wurde nichts verändert.');
        }
        $all = glob("$dir/backup-*.zip") ?: [];
        usort($all, static fn($a, $b) => filemtime($b) <=> filemtime($a));
        foreach (array_slice($all, self::KEEP_BACKUPS) as $f) {
            @unlink($f);
        }
        return $p;
    }

    private static function restoreRaw(Storage $st, string $zip): void
    {
        $z = new \ZipArchive();
        if ($z->open($zip) === true) {
            $z->extractTo($st->shopRoot);
            $z->close();
        }
    }

    /** gesicherte Versionen (neueste zuerst) */
    public static function backups(Storage $st): array
    {
        $out = [];
        foreach (glob(self::dir($st) . '/backup-*.zip') ?: [] as $f) {
            if (preg_match('/^backup-(\d+\.\d+\.\d+)-(\d{8})-(\d{6})\.zip$/', basename($f), $m)) {
                $out[] = ['file' => basename($f), 'version' => $m[1], 'mtime' => filemtime($f),
                          'date' => date('d.m.Y H:i', (int)filemtime($f))];
            }
        }
        usort($out, static fn($a, $b) => $b['mtime'] <=> $a['mtime']);
        return $out;
    }

    public static function rollback(Storage $st, string $file, string $current): array
    {
        if (!preg_match('/^backup-\d+\.\d+\.\d+-\d{8}-\d{6}\.zip$/', $file) || !is_file(self::dir($st) . "/$file")) {
            throw new ToolboxException('Sicherung nicht gefunden.');
        }
        // erst umbenennen, damit die Aufräum-Regel (3 Sicherungen) sie nicht löscht
        $src = self::dir($st) . "/restore.zip";
        copy(self::dir($st) . "/$file", $src);
        try {
            return self::install($st, $src, $current);
        } finally {
            @unlink($src);
        }
    }

    private static function rmrf(string $d): void
    {
        if (!is_dir($d)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($d, \FilesystemIterator::SKIP_DOTS),
                                            \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($d);
    }
}
