<?php
/* --------------------------------------------------------------
   GX-Toolbox by KeinFabi – TestshopJob.php
   Testshop aus dem Live-Shop erstellen (nach developers.gambio.de "Testshop einrichten"):
   alten Testshop leeren -> Dateien + Datenbank kopieren -> entschärfen
   (Hub/Shop-Key, Zahlungsarten, Cronjobs, E-Mails) -> configure anpassen
   -> .htaccess/robots/Verzeichnisschutz -> Cache -> Schnelltest.
   Der Live-Shop wird nur gelesen (Ausnahme: optional eine Zeile in seiner robots.txt).
   -------------------------------------------------------------- */
declare(strict_types=1);

namespace GXModules\KeinFabi\GXToolbox\Engine;

final class TestshopJob
{
    private const CONFIGS   = ['includes/configure.php', 'includes/configure.org.php',
                               'admin/includes/configure.php', 'admin/includes/configure.org.php'];
    /** Dateien, die ein "leerer" Webordner vom Hoster schon enthalten darf */
    private const HOSTER_FILES = '/^(\.htaccess|\.htpasswd.*|\.htuser.*|\.well-known|cgi-bin|index\.html?|robots\.txt|favicon\.ico|\.user\.ini|gxtb-probe-[0-9a-f]+\.txt)$/';
    private const KEEP_ON_WIPE = ['.htpasswd', '.htuser', '.well-known', 'cgi-bin', '.user.ini'];
    private const BIG       = 33554432;

    private Job $job;

    public function __construct(Job $job)
    {
        $this->job = $job;
    }

    public static function title(array $p): string
    {
        return 'Testshop erstellen: ' . $p['targetUrl'];
    }

    public static function steps(array $p): array
    {
        return ['check', 'wipeFiles', 'wipeDb', 'filelist', 'copyFiles', 'copyDb', 'defuse', 'configure', 'htaccess', 'finish', 'quicktest'];
    }

    private function p(): array
    {
        return $this->job->s['params'];
    }

    private function live(): Shop
    {
        return new Shop($this->p()['shopRoot']);
    }

    private function target(): Db
    {
        $d = $this->p()['db'];
        return new Db($d['host'], $d['user'], $d['pass'], $d['name']);
    }

    // ==================================================================
    //  Vorab-Prüfung (auch für die Oberfläche)
    // ==================================================================

    /** Eingaben normalisieren: mode 'sub' (Unterordner) oder 'domain' (eigene Domain) */
    public static function normalize(Shop $live, array $in): array
    {
        $mode = ($in['mode'] ?? 'sub') === 'domain' ? 'domain' : 'sub';
        $p    = [
            'shopRoot'   => $live->root,
            'mode'       => $mode,
            'db'         => ['host' => trim((string)($in['dbHost'] ?? 'localhost')) ?: 'localhost',
                             'user' => trim((string)($in['dbUser'] ?? '')),
                             'pass' => (string)($in['dbPass'] ?? ''),
                             'name' => trim((string)($in['dbName'] ?? ''))],
            'mailBlock'  => !empty($in['mailBlock']),
            'offline'    => !empty($in['offline']),
            'liveRobots' => !empty($in['liveRobots']),
            'authUser'   => trim((string)($in['authUser'] ?? '')),
            'authPass'   => (string)($in['authPass'] ?? ''),
            'confirm'    => trim((string)($in['confirm'] ?? '')),
        ];
        $scheme = (string)parse_url($live->url, PHP_URL_SCHEME) ?: 'https';
        if ($mode === 'sub') {
            $sub = trim((string)($in['sub'] ?? 'testshop'), "/ \t");
            $p['sub']       = $sub;
            $p['targetDir'] = $live->root . '/' . $sub;
            $p['targetUrl'] = $live->url . '/' . $sub;
        } else {
            $host = strtolower(trim((string)($in['host'] ?? '')));
            $host = preg_replace('#^https?://#', '', $host);
            $host = rtrim($host, '/');
            $p['host']      = $host;
            $p['targetDir'] = rtrim(trim((string)($in['dir'] ?? '')), '/');
            $p['targetUrl'] = (!empty($in['https']) || $scheme === 'https' ? 'https' : 'http') . '://' . $host
                              . rtrim((string)parse_url($live->url, PHP_URL_PATH), '/');
        }
        return $p;
    }

    private static function bare(string $host): string
    {
        return preg_replace('/^www\./i', '', preg_replace('/:\d+$/', '', strtolower($host)));
    }

    private static function dirIsEmptyish(string $dir): bool
    {
        foreach (@scandir($dir) ?: [] as $e) {
            if ($e !== '.' && $e !== '..' && !preg_match(self::HOSTER_FILES, $e)) {
                return false;
            }
        }
        return true;
    }

    /** ein kompletter Gambio-Shop (nicht nur dessen admin-Ordner o.ä.) */
    private static function isShopDir(string $dir): bool
    {
        return is_file("$dir/includes/configure.php") && is_file("$dir/admin/includes/configure.php")
               && (is_dir("$dir/GambioCore") || is_file("$dir/release_info.php"));
    }

    private static function isTestshopDir(string $dir): bool
    {
        $r = @file_get_contents("$dir/robots.txt");
        return $r !== false && trim(str_replace("\r", '', $r)) === "User-agent: *\nDisallow: /";
    }

    private static function hasAuth(string $dir): bool
    {
        $h = @file_get_contents("$dir/.htaccess");
        return $h !== false && preg_match('/^\s*AuthType\s+Basic/mi', $h) && preg_match('/^\s*Require\s+valid-user/mi', $h);
    }

    /**
     * Prüft alles, bevor etwas verändert wird.
     * @return array ['errors'=>[], 'warnings'=>[], 'lookalike'=>[], 'info'=>[]]
     */
    public static function preflight(Storage $storage, array $p, bool $quick = false): array
    {
        $r    = ['errors' => [], 'warnings' => [], 'lookalike' => [], 'info' => []];
        $live = new Shop($p['shopRoot']);
        $dir  = $p['targetDir'];

        // ---- Ordner ----
        if ($p['mode'] === 'sub') {
            if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{1,40}$/', $p['sub'])) {
                $r['errors'][] = 'Ordnername nur mit Buchstaben, Zahlen, - und _ (2–40 Zeichen).';
                return $r;
            }
            if (file_exists($dir) && (is_link($dir) || !self::isShopDir($dir))) {
                $r['errors'][] = "Den Ordner /{$p['sub']} gibt es im Live-Shop schon und er ist kein eigener Shop (z.B. ein Programm-Ordner). Bitte einen anderen Namen wählen.";
                return $r;
            }
        } else {
            if (!preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+(:\d+)?$/', $p['host'])) {
                $r['errors'][] = 'Bitte eine gültige Domain angeben, z.B. test.meinshop.de';
            } elseif (self::bare($p['host']) === self::bare($live->host)) {
                $r['errors'][] = 'Das ist die Domain des LIVE-Shops – der Testshop braucht eine eigene (Sub-)Domain.';
            }
            if ($dir === '' || $dir[0] !== '/') {
                $r['errors'][] = 'Bitte den vollständigen Serverpfad des Testshop-Ordners angeben (beginnt mit /).';
                return $r;
            }
            $real = realpath($dir) ?: $dir;
            if ($real === $live->root || strncmp($live->root . '/', $real . '/', strlen($real) + 1) === 0) {
                $r['errors'][] = 'Dieser Ordner ist der Live-Shop oder enthält ihn – das geht nicht.';
                return $r;
            }
            if (strncmp($real, $live->root . '/', strlen($live->root) + 1) === 0) {
                $r['errors'][] = 'Der Ordner liegt im Live-Shop. Dafür bitte die Variante „Unterordner“ nehmen.';
                return $r;
            }
            if (!is_dir($dir)) {
                $r['errors'][] = 'Den Ordner gibt es nicht. Bitte erst beim Hoster die Domain anlegen und auf diesen Ordner zeigen lassen.';
            } elseif (!self::isShopDir($dir) && !self::dirIsEmptyish($dir)) {
                $r['errors'][] = 'Der Ordner ist nicht leer und enthält keinen Gambio-Shop. Zur Sicherheit wird dort nichts gelöscht.';
            }
        }
        $parent = is_dir($dir) ? $dir : dirname($dir);
        if (!is_writable($parent)) {
            $r['errors'][] = "Keine Schreibrechte für $parent.";
        }

        // ---- Datenbank ----
        $tdb = null;
        if ($p['db']['name'] === '' || $p['db']['user'] === '') {
            $r['errors'][] = 'Bitte Datenbank-Name und -Benutzer für den Testshop angeben (beim Hoster anlegen).';
        } else {
            try {
                $tdb = new Db($p['db']['host'], $p['db']['user'], $p['db']['pass'], $p['db']['name']);
                $ldb = $live->connect();
                if ($tdb->identity() === $ldb->identity() || $p['db']['name'] === $live->db['name'] && $p['db']['host'] === $live->db['host']) {
                    $r['errors'][] = 'Das ist die Datenbank des LIVE-Shops! Der Testshop braucht eine eigene, leere Datenbank.';
                    $tdb = null;
                }
            } catch (\Throwable $e) {
                $r['errors'][] = $e->getMessage();
            }
        }
        if ($r['errors']) {
            return $r;
        }

        // ---- Sieht das Ziel wie ein echter Shop aus? ----
        $t = $tdb->tables();
        $n = count($t['BASE TABLE']) + count($t['VIEW']);
        if ($n && !in_array('gx_configurations', $t['BASE TABLE'], true)) {
            $r['warnings'][] = "Die Ziel-Datenbank enthält $n Tabellen, aber keinen Gambio-Shop. Sie werden gelöscht!";
        }
        if (in_array('gx_configurations', $t['BASE TABLE'], true)) {
            if ((string)$tdb->conf('configuration/GAMBIO_SHOP_KEY') !== '') {
                $r['lookalike'][] = 'In der Ziel-Datenbank ist ein Gambio-Shop-Key eingetragen (Testshops haben keinen).';
            }
            try {
                $orders = (int)$tdb->one('SELECT COUNT(*) FROM orders WHERE date_purchased > NOW() - INTERVAL 14 DAY');
                if ($orders > 0 && (string)$tdb->conf('gm_configuration/GM_SHOP_OFFLINE') !== 'checked') {
                    $r['lookalike'][] = "Der Shop in der Ziel-Datenbank ist online und hatte in den letzten 14 Tagen $orders Bestellung(en).";
                }
            } catch (\Throwable $e) {
            }
        }
        if (self::isShopDir($dir) && !self::isTestshopDir($dir) && !self::hasAuth($dir)) {
            $r['lookalike'][] = 'Der Ziel-Ordner enthält einen Shop ohne Testshop-Sperre (robots.txt) und ohne Verzeichnisschutz.';
        }
        if ($r['lookalike'] && !in_array(mb_strtoupper($p['confirm']), ['ÜBERSCHREIBEN', 'UEBERSCHREIBEN'], true)) {
            $r['needConfirm'] = true;
        }

        // ---- Domain prüfen (nur eigene Domain) ----
        if ($p['mode'] === 'domain' && !$quick) {
            $h  = preg_replace('/:\d+$/', '', $p['host']);
            $ip = gethostbyname($h);
            if ($ip === $h) {
                $r['warnings'][] = "Die Domain {$p['host']} ist (noch) nicht im DNS eingetragen. Der Testshop wird trotzdem angelegt, ist aber erst erreichbar, wenn die Domain auf diesen Server zeigt.";
            } else {
                [$res, $text] = self::probeDomain($dir, $p['targetUrl'], $p['authUser'], $p['authPass']);
                $liveIp = gethostbyname(preg_replace('/:\d+$/', '', $live->host));
                $other  = $liveIp !== $ip ? " Hinweis: Die Domain zeigt auf $ip, der Live-Shop auf $liveIp – evtl. ein anderer Server." : '';
                if ($res === 'ok') {
                    $r['info'][] = "Domain geprüft: {$p['host']} zeigt auf genau diesen Ordner. ✔";
                } elseif ($res === 'bad') {
                    $r['warnings'][] = "Die Domain {$p['host']} zeigt NICHT auf diesen Ordner ($text). Bitte beim Hoster prüfen, welchen Ordner die Domain verwendet.$other";
                } else {
                    $r['warnings'][] = "Ob die Domain {$p['host']} auf diesen Ordner zeigt, ließ sich nicht prüfen ($text).$other";
                }
            }
        }

        // ---- Platz ----
        if (!$quick) {
            [$filesNeed, $complete] = self::estimate($live->root, array_merge($live->subShops(), [$p['mode'] === 'sub' ? $p['sub'] : '']));
            $old  = is_dir($dir) ? self::estimate($dir, [])[0] : 0;
            $dbB  = $live->connect()->size();
            $need = max(0, $filesNeed - $old) + 1073741824;
            if (in_array(strtolower(preg_replace('/:.*/', '', $p['db']['host'])), ['localhost', '127.0.0.1', '::1'], true)) {
                $need += max(0, (int)($dbB * 1.2) - $tdb->size());
            }
            $free = Util::freeSpace($parent);
            $r['info'][] = 'Kopie: ca. ' . Util::hsize((float)$filesNeed) . ' Dateien' . ($complete ? '' : ' (Schätzung)')
                           . ' + ' . Util::hsize((float)$dbB) . ' Datenbank, frei: ' . ($free === null ? 'unbekannt' : Util::hsize($free)) . '.';
            if ($free !== null && $free < $need) {
                $r['errors'][] = 'Zu wenig Speicherplatz: benötigt ca. ' . Util::hsize((float)$need) . ' (inkl. 1 GB Reserve), frei ' . Util::hsize($free)
                                 . '. Ein voller Speicher würde auch den LIVE-Shop lahmlegen.';
            }
        }
        return $r;
    }

    /**
     * Legt eine Probedatei in den Ordner und ruft sie über die Domain ab.
     * @return array ['ok'|'bad'|'unknown', Erklärung]
     */
    private static function probeDomain(string $dir, string $url, string $user = '', string $pass = ''): array
    {
        if (!is_dir($dir) || !is_writable($dir)) {
            return ['unknown', 'Ordner nicht beschreibbar'];
        }
        $name  = 'gxtb-probe-' . bin2hex(random_bytes(6)) . '.txt';
        $token = bin2hex(random_bytes(12));
        if (!@file_put_contents("$dir/$name", $token)) {
            return ['unknown', 'Probedatei nicht anlegbar'];
        }
        $res = ['bad', 'keine Antwort'];
        try {
            foreach (array_unique([$url, preg_replace('#^https://#', 'http://', $url)]) as $u) {
                [$code, $body] = Util::http($u . '/' . $name, 8, $user, $pass);
                if ($code === 200 && trim($body) === $token) {
                    return ['ok', ''];
                }
                if ($code === 401) {      // Verzeichnisschutz: jede Adresse antwortet 401 – so nicht prüfbar
                    $res = ['unknown', 'die Domain hat einen Verzeichnisschutz'];
                } elseif ($code && $res[0] === 'bad') {
                    $res = ['bad', "Antwort HTTP $code statt der Probedatei"];
                }
            }
            return $res;
        } finally {
            @unlink("$dir/$name");
        }
    }

    /** Größe eines Ordners (ohne cache) – nach max. 8 s abgebrochen -> Schätzung */
    private static function estimate(string $root, array $exclude): array
    {
        $exclude = array_filter(array_merge($exclude, ['cache']));
        $sum     = 0;
        $t       = microtime(true);
        $it      = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            static fn($f) => !$f->isLink() && !Util::inPrefixes(substr($f->getPathname(), strlen($root) + 1), $exclude)));
        foreach ($it as $f) {
            $sum += $f->getSize();
            if (microtime(true) - $t > 8) {
                return [(int)($sum * 1.5), false];
            }
        }
        return [$sum, true];
    }

    // ==================================================================
    //  Schritte
    // ==================================================================
    public function stepCheck(float $deadline): bool
    {
        $r = self::preflight($this->job->storage, $this->p(), true);
        if ($r['errors']) {
            throw new ToolboxException(implode(' ', $r['errors']));
        }
        if (!empty($r['needConfirm'])) {
            throw new ToolboxException('Das Ziel sieht nach einem echten Shop aus – Bestätigung mit „ÜBERSCHREIBEN“ fehlt.');
        }
        $dir = $this->p()['targetDir'];
        // vorhandenen Verzeichnisschutz merken (wird nach dem Leeren wieder eingesetzt)
        $auth = '';
        if (is_file("$dir/.htaccess")) {
            $ht = (string)file_get_contents("$dir/.htaccess");
            if (preg_match('/# --- Verzeichnisschutz Testshop ---\n(.*?)\n<IfModule/s', $ht, $m)) {
                $auth = $m[1];
            } elseif (preg_match_all('/^\s*(Auth(?:Type|Name|UserFile|GroupFile)\b.*|Require\s+valid-user.*)$/mi', $ht, $m)) {
                $auth = implode("\n", array_map('trim', $m[1]));
            }
        }
        $this->job->d('oldAuth', $auth);
        $this->job->log('Prüfungen bestanden. Ziel: ' . $dir);
        $this->job->phase('Prüfungen bestanden', 2);
        return true;
    }

    public function stepWipeFiles(float $deadline): bool
    {
        $dir = $this->p()['targetDir'];
        Util::mkdirp($dir, 0755);
        $st   = &$this->job->d('wipe', []);
        $first = empty($st['started']);
        $done = Walker::delete($dir, $st, self::KEEP_ON_WIPE, $deadline);
        $this->job->phase('Leere alten Testshop: ' . $st['count'] . ' Dateien', 5);
        if ($done && ($st['count'] || !$first)) {
            $this->job->log('Alter Testshop geleert (' . $st['count'] . ' Dateien).');
        }
        return $done;
    }

    public function stepWipeDb(float $deadline): bool
    {
        $db = $this->target();
        $n  = count($db->tables()['BASE TABLE']);
        $db->dropAll();
        if ($n) {
            $this->job->log("Alte Testshop-Datenbank geleert ($n Tabellen).");
        }
        return true;
    }

    private function excludes(Shop $live): array
    {
        $ex = $live->subShops();
        if ($this->p()['mode'] === 'sub') {
            $ex[] = $this->p()['sub'];
        }
        foreach ([$this->job->storage->dataDir, $this->job->storage->settings()['backupDir']] as $d) {
            if ($d && strncmp($d, $live->root . '/', strlen($live->root) + 1) === 0) {
                $ex[] = substr($d, strlen($live->root) + 1);
            }
        }
        $ex[] = Storage::MODULE_REL . '/datadir.php';   // der Testshop bekommt eigene Toolbox-Daten
        return array_values(array_unique($ex));
    }

    public function stepFilelist(float $deadline): bool
    {
        $live = $this->live();
        $st   = &$this->job->d('walk', []);
        $done = Walker::walk($live->root, $this->job->tmpDir() . '/files.lst', $st, $this->excludes($live), ['cache'], $deadline);
        $this->job->phase('Sammle Dateien: ' . $st['count'], 8);
        if ($done) {
            $this->job->log('Zu kopieren: ' . $st['count'] . ' Einträge, ' . Util::hsize((float)$st['bytes']) . '.');
        }
        return $done;
    }

    public function stepCopyFiles(float $deadline): bool
    {
        $src   = $this->live()->root;
        $dst   = $this->p()['targetDir'];
        $st    = &$this->job->d('copy', ['pos' => 0, 'cur' => null, 'n' => 0, 'bytes' => 0]);
        $total = max(1, (int)$this->job->d('walk')['bytes']);
        $fh    = fopen($this->job->tmpDir() . '/files.lst', 'rb');
        fseek($fh, $st['pos']);
        try {
            while (microtime(true) < $deadline) {
                if ($st['cur']) {      // große Datei in Stücken
                    $c   = &$st['cur'];
                    $in  = fopen("$src/{$c['rel']}", 'rb');
                    $out = fopen("$dst/{$c['rel']}", $c['done'] ? 'ab' : 'wb');
                    fseek($in, $c['done']);
                    while (!feof($in) && microtime(true) < $deadline) {
                        $buf = (string)fread($in, 4194304);
                        fwrite($out, $buf);
                        $c['done']   += strlen($buf);
                        $st['bytes'] += strlen($buf);
                    }
                    $eof = feof($in);
                    fclose($in);
                    fclose($out);
                    if (!$eof) {
                        break;
                    }
                    @touch("$dst/{$c['rel']}", (int)filemtime("$src/{$c['rel']}"));
                    @chmod("$dst/{$c['rel']}", fileperms("$src/{$c['rel']}") & 07777);
                    unset($c);
                    $st['cur'] = null;
                    continue;
                }
                $l = fgets($fh);
                if ($l === false) {
                    $this->job->log('Dateien kopiert (' . $st['n'] . ').');
                    return true;
                }
                $st['pos'] = ftell($fh);
                $t   = $l[0];
                $rel = substr(rtrim($l, "\n"), 2);
                $a   = "$src/$rel";
                $b   = "$dst/$rel";
                $st['n']++;
                if ($t === 'd') {
                    Util::mkdirp($b, 0755);
                    @chmod($b, fileperms($a) & 07777);
                } elseif ($t === 'l') {
                    @unlink($b);
                    @symlink((string)readlink($a), $b);
                } else {
                    $size = (int)@filesize($a);
                    if ($size > self::BIG) {
                        $st['cur'] = ['rel' => $rel, 'done' => 0];
                        continue;
                    }
                    if (!@copy($a, $b)) {
                        if (!is_readable($a)) {
                            $this->job->log("Übersprungen (nicht lesbar): $rel");
                            continue;
                        }
                        throw new ToolboxException("Kopieren fehlgeschlagen: $rel");
                    }
                    @touch($b, (int)filemtime($a));
                    @chmod($b, fileperms($a) & 07777);
                    $st['bytes'] += $size;
                }
                $this->job->phase('Kopiere Dateien: ' . Util::hsize((float)$st['bytes']) . ' von ' . Util::hsize((float)$total),
                                  10 + 50 * min(1, $st['bytes'] / $total));
            }
            return false;
        } finally {
            fclose($fh);
        }
    }

    public function stepCopyDb(float $deadline): bool
    {
        $st   = &$this->job->d('dbcopy', []);
        $done = SqlDump::copy($this->live()->connect(), $this->target(), $st, $deadline,
            function (int $i, int $n, string $t) {
                $this->job->phase("Kopiere Datenbank: Tabelle $i von $n", 60 + 25 * ($n ? $i / $n : 1));
            });
        if ($done) {
            $this->job->log('Datenbank kopiert (' . count($st['tables']) . ' Tabellen).');
        }
        return $done;
    }

    public function stepDefuse(float $deadline): bool
    {
        $db  = $this->target();
        $p   = $this->p();
        $hub = "(`key` IN ('configuration/GAMBIO_SHOP_KEY','gm_configuration/GAMBIO_HUB_CLIENT_KEY',
                 'gm_configuration/GAMBIO_HUB_PAYPAL_HUB_ACCESS_TOKEN','gm_configuration/GAMBIO_HUB_MECO_MEDIA_SHOP_ID',
                 'gm_configuration/GAMBIO_STORE_TOKEN')
                 OR `key` LIKE 'gm\\_configuration/GAMBIO\\_HUB\\_REMOTE\\_CONFIG\\_%'
                 OR (`key` LIKE '%HUB%' AND `key` REGEXP 'KEY|TOKEN|SECRET|SHOP_ID|CLIENT_ID|PASSWORD'))
                 AND `value` <> ''";
        $keys = array_map(static fn($k) => substr(strrchr($k, '/'), 1), $db->col("SELECT `key` FROM gx_configurations WHERE $hub"));
        $db->q("UPDATE gx_configurations SET `value`='' WHERE $hub");
        $db->q("UPDATE gx_configurations SET `value`='False' WHERE `key`='configuration/MODULE_PAYMENT_GAMBIO_HUB_STATUS'");
        $this->job->log('Shop-Key, Gambio Hub und Gambio Store getrennt. Geleert: ' . ($keys ? implode(', ', $keys) : '(war schon leer)'));

        // Google Services (Merchant Center, Ads, Analytics): OAuth-Token + Ads-Kundennummern nur lokal leeren.
        // Im Testshop NICHT "trennen" klicken – das widerruft das Token bei Google, auch für den Live-Shop.
        if ($db->col("SHOW TABLES LIKE 'google_configurations'")) {
            $conn = (int)$db->one("SELECT COUNT(*) FROM google_configurations WHERE scope='auth' AND `option`='refresh-token'
                                   AND `value` NOT IN ('','{\"value\": \"\"}','{\"value\":\"\"}')");
            $db->q("UPDATE google_configurations SET `value`='{\"value\": \"\"}'
                    WHERE scope='auth' OR (scope='adwords' AND `option` IN ('conversion-id','conversion-name','conversion-action-id'))
                       OR (scope='analytics' AND `option`='ua-tracking-code')");
            $db->q("UPDATE google_configurations SET `value`='{\"value\": false}'
                    WHERE (scope='general' AND `option`='connection-status') OR (scope='adwords' AND `option`='conversion-tracking-enabled')
                       OR (scope='analytics' AND `option`='enabled')");
            if ($db->col("SHOW TABLES LIKE 'google_adwords_client_customers'")) {
                $db->q('TRUNCATE TABLE google_adwords_client_customers');
            }
            $this->job->log($conn ? 'Google Merchant Center / Google Ads / Analytics getrennt (nur im Testshop).'
                                  : 'Google Services: war nicht verbunden, Tracking/Conversion trotzdem aus.');
        }

        $db->q("UPDATE gx_configurations SET `value`='false' WHERE `key`='configuration/SEND_EMAILS'");
        if ($p['mailBlock']) {
            $db->q("UPDATE gx_configurations SET `value`='sendmail' WHERE `key`='configuration/EMAIL_TRANSPORT'");
            $db->q("UPDATE gx_configurations SET `value`='/bin/true' WHERE `key`='configuration/SENDMAIL_PATH'");
            $this->job->log('E-Mails: alle blockiert (auch manuelle).');
        } else {
            $this->job->log('E-Mails: automatische Mails aus (manuelle gehen weiterhin raus!).');
        }
        foreach (['sessions', 'whos_online'] as $t) {
            try {
                $db->q("TRUNCATE TABLE `$t`");
            } catch (\Throwable $e) {
            }
        }
        $pay = $db->col("SELECT REPLACE(REPLACE(`key`,'configuration/MODULE_PAYMENT_',''),'_STATUS','') FROM gx_configurations
                         WHERE `key` LIKE 'configuration/MODULE\\_PAYMENT\\_%\\_STATUS' AND LOWER(`value`) IN ('true','1')");
        $db->q("UPDATE gx_configurations SET `value`='False' WHERE `key` LIKE 'configuration/MODULE\\_PAYMENT\\_%\\_STATUS' AND LOWER(`value`) IN ('true','1')");
        $this->job->log('Zahlungsarten deaktiviert: ' . ($pay ? implode(', ', $pay) : '(keine aktiv)'));
        // Gambios Dauerhinweis „Dein PayPal-Modul ist veraltet“ im Testshop ausblenden (Modul bleibt installiert)
        $db->putConf('modules/KeinFabiGXToolbox/hidePaypal3Notice', '1');

        $cron = $db->col("SELECT SUBSTRING_INDEX(SUBSTRING_INDEX(`key`,'/',2),'/',-1) FROM gx_configurations
                          WHERE `key` LIKE 'cronjobs/%/active' AND LOWER(`value`) IN ('true','1')");
        $db->q("UPDATE gx_configurations SET `value`='false' WHERE `key` LIKE 'cronjobs/%/active' AND LOWER(`value`) IN ('true','1')");
        $this->job->log('Zeitgesteuerte Aufgaben deaktiviert: ' . ($cron ? implode(', ', $cron) : '(keine aktiv)'));

        if ($p['offline']) {
            $db->setConf('gm_configuration/GM_SHOP_OFFLINE', 'checked');
            $this->job->log('Testshop steht auf offline (Admins kommen trotzdem rein).');
        }
        $this->job->phase('Testshop entschärft', 88);
        return true;
    }

    private static function pq(string $v): string
    {
        return "'" . str_replace(["\\", "'"], ["\\\\", "\\'"], $v) . "'";
    }

    public function stepConfigure(float $deadline): bool
    {
        $p    = $this->p();
        $live = $this->live();
        $dir  = $p['targetDir'];
        $db   = $p['db'];
        $q    = '(["\'])(?:\\\\.|(?!\%d).)*\%d';
        $S    = '\s*,(?:[ \t]*\/\/[^\n]*)?\s*';
        $oldPaths = [$live->root];
        $cfgLive  = (string)@file_get_contents($live->root . '/includes/configure.php');
        if (preg_match('/^\s*define\(\s*["\']DIR_FS_CATALOG["\']\s*,\s*["\']([^"\']+?)\/?["\']/m', $cfgLive, $m) && strlen($m[1]) > 1) {
            $oldPaths[] = rtrim($m[1], '/');
        }
        $newPath = realpath($dir) ?: $dir;
        $oh = strtolower($live->host);
        $ob = self::bare($live->host);
        $nh = $p['mode'] === 'domain' ? strtolower($p['host']) : $oh;
        $nb = self::bare($nh);

        foreach (self::CONFIGS as $c) {
            $f = "$dir/$c";
            if (!is_file($f)) {
                continue;
            }
            @chmod($f, 0644);
            $s = (string)file_get_contents($f);
            $n = 0;
            $s = preg_replace_callback(
                '/^(\s*define_database\(\s*)' . sprintf($q, 2, 2) . '(' . $S . ')' . sprintf($q, 4, 4) . '(' . $S . ')'
                . sprintf($q, 6, 6) . '(' . $S . ')' . sprintf($q, 8, 8) . '/ms',
                static function ($m) use ($db) {
                    return $m[1] . self::pq($db['host']) . $m[3] . self::pq($db['user']) . $m[5] . self::pq($db['pass']) . $m[7] . self::pq($db['name']);
                }, $s, -1, $n);
            foreach (['DB_SERVER' => 'host', 'DB_SERVER_USERNAME' => 'user', 'DB_SERVER_PASSWORD' => 'pass', 'DB_DATABASE' => 'name'] as $k => $e) {
                $s = preg_replace_callback('/^(\s*(?:\/\/\s*)?define\(\s*["\']' . $k . '["\']\s*,\s*)' . sprintf($q, 2, 2) . '/m',
                    static fn($m) => $m[1] . self::pq($db[$e]), $s, -1, $c2);
                $n += $c2;
            }
            if (!$n) {
                $this->job->log("WARNUNG: kein DB-Zugang in $c gefunden – bitte prüfen!");
            }
            if ($p['mode'] === 'domain') {
                // ein Durchgang mit Wortgrenzen: test.shop.de enthält shop.de und darf nicht doppelt ersetzt werden
                $s = preg_replace_callback('/(?<![\w.-])((?:[\w-]+\.)*' . preg_quote($ob, '/') . ')(?![\w-])/i',
                    static function ($m) use ($oh, $ob, $nh, $nb) {
                        $t = strtolower($m[1]);
                        return $t === $oh ? $nh : ($t === $ob ? $nb : ($t === "www.$ob" ? "www.$nb" : $m[1]));
                    }, $s);
                $paths = array_unique(array_filter($oldPaths, static fn($x) => strlen($x) > 1));
                usort($paths, static fn($a, $b) => strlen($b) - strlen($a));
                if ($paths) {
                    $alt = implode('|', array_map(static fn($x) => preg_quote($x, '/'), $paths));
                    $s   = preg_replace('/(?<![\w.-])(?:' . $alt . ')(?=[\/\'"\s;]|$)/m', str_replace(['\\', '$'], ['\\\\', '\$'], $newPath), $s);
                }
            } else {
                $sub = preg_quote($p['sub'], '/');
                foreach (array_unique($oldPaths) as $old) {
                    if (strlen($old) > 1) {
                        $s = preg_replace('/^(\s*define\(\s*["\']DIR_FS_(?:CATALOG|ADMIN|DOCUMENT_ROOT|INC|DOWNLOAD\w*|UPLOAD\w*)["\']\s*,\s*["\'])'
                                          . preg_quote($old, '/') . '\/(?!' . $sub . '\/)/m',
                                          '${1}' . str_replace(['\\', '$'], ['\\\\', '\$'], $newPath) . '/', $s);
                    }
                }
                $s = preg_replace('/^(\s*define\(\s*["\']DIR_WS_(?:CATALOG|ADMIN)["\']\s*,\s*["\'])\/(?!' . $sub . '\/)/m',
                                  '${1}/' . $p['sub'] . '/', $s);
            }
            file_put_contents($f, $s);
            if ($p['mode'] === 'domain') {
                foreach (explode("\n", $s) as $line) {
                    if (!preg_match('/^\s*\/\//', $line) && preg_match('/(?<![\w.-])(?:www\.)?' . preg_quote($ob, '/') . '(?![\w-])/i', $line)) {
                        $this->job->log("WARNUNG: $c enthält noch die Live-Domain $ob – bitte prüfen.");
                        break;
                    }
                }
            }
        }
        $this->job->log('configure-Dateien angepasst (Datenbank' . ($p['mode'] === 'domain' ? ', Domain, Pfade' : ', Pfade') . ').');
        return true;
    }

    public function stepHtaccess(float $deadline): bool
    {
        $p    = $this->p();
        $dir  = $p['targetDir'];
        $live = $this->live();
        $ht   = "$dir/.htaccess";
        $body = is_file($ht) ? (string)file_get_contents($ht) : '';
        // alten Testshop-Block entfernen (kam evtl. aus dem Live-Shop mit)
        $body = preg_replace('/# --- Testshop: nicht indexieren ---.*?# --- Ende Testshop ---\n\n?/s', '', $body);

        if ($p['mode'] === 'domain' && $body !== '') {   // Weiterleitungen zum Live-Shop auskommentieren
            $d   = implode('\\\\?\\.', array_map(static fn($x) => preg_quote($x, '/'), explode('.', self::bare($live->host))));
            $re  = '/' . $d . '/i';
            $out = [];
            $blk = [];
            $n   = 0;
            $flush = static function () use (&$blk, &$out, &$n, $re) {
                $hit = false;
                foreach ($blk as $x) {
                    $hit = $hit || preg_match($re, $x);
                }
                foreach ($blk as $x) {
                    if ($hit) {
                        $x = "# [testshop] $x";
                        $n++;
                    }
                    $out[] = $x;
                }
                $blk = [];
            };
            foreach (explode("\n", $body) as $x) {
                if (preg_match('/^\s*#/', $x)) {
                    if ($blk) {
                        $blk[] = $x;
                    } else {
                        $out[] = $x;
                    }
                    continue;
                }
                if (preg_match('/^\s*RewriteCond\b/i', $x)) {
                    $blk[] = $x;
                    continue;
                }
                if (preg_match('/^\s*RewriteRule\b/i', $x)) {
                    $blk[] = $x;
                    $flush();
                    continue;
                }
                $flush();
                if (preg_match($re, $x)) {
                    $x = "# [testshop] $x";
                    $n++;
                }
                $out[] = $x;
            }
            $flush();
            $body = implode("\n", $out);
            if ($n) {
                $this->job->log(".htaccess: $n Zeile(n) mit Weiterleitung auf den Live-Shop auskommentiert.");
            }
        }

        $auth = '';
        if ($p['authUser'] !== '' && $p['authPass'] !== '') {
            $pw = "$dir/.htpasswd";
            file_put_contents($pw, $p['authUser'] . ':' . password_hash($p['authPass'], PASSWORD_BCRYPT) . "\n");
            @chmod($pw, 0644);
            $auth = "AuthType Basic\nAuthName \"Testshop\"\nAuthUserFile " . (realpath($pw) ?: $pw) . "\nRequire valid-user";
            $this->job->log("Verzeichnisschutz eingerichtet (Benutzer „{$p['authUser']}“).");
        } elseif ($this->job->d('oldAuth')) {
            $auth = (string)$this->job->d('oldAuth');
            $this->job->log('Vorhandener Verzeichnisschutz übernommen.');
        } else {
            $this->job->log('WARNUNG: Kein Verzeichnisschutz – der Testshop ist öffentlich erreichbar (nur für Suchmaschinen gesperrt).');
        }
        $block = "# --- Testshop: nicht indexieren ---\n<IfModule mod_headers.c>\n  Header set X-Robots-Tag \"noindex, nofollow\"\n</IfModule>\n";
        if ($auth !== '') {
            $block .= "# --- Verzeichnisschutz Testshop ---\n$auth\n<IfModule mod_authz_core.c>\n  <Files \".ht*\">\n    Require all denied\n  </Files>\n</IfModule>\n";
        }
        $block .= "# --- Ende Testshop ---\n\n";
        file_put_contents($ht, $block . $body);

        file_put_contents("$dir/robots.txt", "User-agent: *\nDisallow: /\n");
        $this->job->log('robots.txt im Testshop: alles gesperrt, zusätzlich X-Robots-Tag: noindex.');

        if ($p['mode'] === 'sub' && $p['liveRobots']) {
            $lr   = $live->root . '/robots.txt';
            $cur  = is_file($lr) ? (string)file_get_contents($lr) : '';
            $line = 'Disallow: /' . $p['sub'] . '/';
            if (preg_match('/^Disallow:\s*\/' . preg_quote($p['sub'], '/') . '\/?\s*$/m', $cur)) {
                $this->job->log("Live-robots.txt enthält „{$line}“ bereits.");
            } elseif (preg_match('/^User-agent:\s*\*\s*$/mi', $cur)) {
                file_put_contents($lr, preg_replace('/^(User-agent:\s*\*\s*)$/mi', "\$1\n$line", $cur, 1));
                $this->job->log("Live-robots.txt: „{$line}“ ergänzt.");
            } else {
                file_put_contents($lr, rtrim($cur) . "\n\nUser-agent: *\n$line\n");
                $this->job->log("Live-robots.txt: „{$line}“ angehängt.");
            }
        }
        return true;
    }

    public function stepFinish(float $deadline): bool
    {
        $dir = $this->p()['targetDir'];
        Util::clearCache($dir);
        foreach (self::CONFIGS as $c) {
            if (is_file("$dir/$c")) {
                @chmod("$dir/$c", 0444);
            }
        }
        $this->job->log('Cache geleert, configure-Dateien schreibgeschützt.');
        $this->job->log('Danach im Testshop-Admin: Toolbox → Cache leeren → alle Einträge ausführen (baut Theme/CSS neu, sonst fehlt z.B. style.css).');
        return true;
    }

    public function stepQuicktest(float $deadline): bool
    {
        $p   = $this->p();
        $url = $p['targetUrl'] . '/';
        $ctx = ['timeout' => 15, 'ignore_errors' => true, 'follow_location' => 0, 'header' => "User-Agent: GX-Toolbox\r\n"];
        if ($p['authUser'] !== '') {
            $ctx['header'] .= 'Authorization: Basic ' . base64_encode($p['authUser'] . ':' . $p['authPass']) . "\r\n";
        }
        @file_get_contents($url, false, stream_context_create(['http' => $ctx, 'ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]));
        $code = 0;
        $loc  = '';
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) {
                $code = (int)$m[1];
            } elseif (stripos($h, 'Location:') === 0) {
                $loc = trim(substr($h, 9));
            }
        }
        $live = $this->live();
        if ($code === 0) {
            $this->job->log("Schnelltest: $url nicht erreichbar (Domain/DNS noch nicht eingerichtet?).");
        } elseif ($loc !== '' && stripos((string)parse_url($loc, PHP_URL_HOST), self::bare($live->host)) !== false
                  && strcasecmp((string)parse_url($loc, PHP_URL_HOST), (string)preg_replace('/:\d+$/', '', $p['host'] ?? '')) !== 0
                  && $p['mode'] === 'domain') {
            $this->job->log("WARNUNG: Der Testshop leitet auf den Live-Shop weiter ($loc)! .htaccess prüfen.");
        } else {
            $this->job->log("Schnelltest: $url antwortet mit HTTP $code" . ($loc ? " → $loc" : '')
                            . ($code === 503 ? ' (offline – wie gewünscht, Admins kommen rein)' : '') . '.');
        }
        $this->job->s['result']['url']   = $p['targetUrl'];
        $this->job->s['result']['admin'] = $p['targetUrl'] . '/admin/';
        return true;
    }

    /** Einstellungen merken – für „Testshop auffrischen“ und „Update erst im Testshop“ */
    public function onDone(): void
    {
        $p = $this->p();
        unset($p['confirm']);
        Util::writeJson($this->job->storage->dataDir . '/testshop.json', ['params' => $p, 'created' => time()]);
    }

    public function onError(string $msg): void
    {
    }

    public function onCancel(): void
    {
    }
}
