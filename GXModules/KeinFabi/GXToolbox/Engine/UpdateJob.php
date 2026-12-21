<?php
/* --------------------------------------------------------------
   GX-Toolbox by KeinFabi – UpdateJob.php
   Gambio-Update einspielen: erneut prüfen -> Sicherheitskopie -> Shop offline
   -> Dateien aus dem Paket kopieren -> Gambios Updater (Datenbank) per
   Kommandozeile -> Shop wieder wie vorher. Ohne Kommandozeile: Link zum
   Gambio-Updater im Browser, der Shop bleibt bis dahin offline.
   -------------------------------------------------------------- */
declare(strict_types=1);

namespace GXModules\KeinFabi\GXToolbox\Engine;

final class UpdateJob
{
    private Job $job;
    private ?BackupJob $sb = null;

    public function __construct(Job $job)
    {
        $this->job = $job;
    }

    public static function title(array $p): string
    {
        return 'Gambio-Update auf v' . $p['to'] . (($p['target'] ?? '') === 'testshop' ? ' im Testshop' : '');
    }

    public static function steps(array $p): array
    {
        $s = ['check'];
        if (!empty($p['backup'])) {
            foreach (BackupJob::steps(['type' => 'voll']) as $b) {
                $s[] = 'sb' . ucfirst($b);
            }
        }
        return array_merge($s, ['offline', 'extract', 'updater', 'wait', 'finish']);
    }

    private function p(): array
    {
        return $this->job->s['params'];
    }

    private function shop(): Shop
    {
        return new Shop($this->p()['shopRoot']);
    }

    /** Schritte der Sicherheitskopie an einen BackupJob weiterreichen */
    public function __call(string $name, array $args)
    {
        if (strncmp($name, 'stepSb', 6) === 0) {
            if (!$this->sb) {
                $this->sb = new BackupJob($this->job, 'sb_',
                                          ['shopRoot' => $this->p()['shopRoot'], 'type' => 'voll', 'trigger' => 'vor-update'], [3, 40]);
            }
            $r = $this->sb->{'step' . substr($name, 6)}(...$args);
            if ($r && $name === 'stepSbVerify') {
                $this->job->log('Sicherheitskopie vor dem Update: ' . basename($this->sb->dir()));
                $this->job->s['result']['safety'] = basename($this->sb->dir());
                unset($this->job->s['result']['backup'], $this->job->s['result']['size']);
            }
            return $r;
        }
        throw new \BadMethodCallException($name);
    }

    private function meta(): array
    {
        $meta = Update::meta($this->job->storage);
        if (!$meta || ($meta['sha256'] ?? '') !== $this->p()['sha256']) {
            throw new ToolboxException('Das Update-Paket wurde inzwischen ausgetauscht – bitte neu prüfen und erneut starten.');
        }
        return $meta;
    }

    // ------------------------------------------------------------------
    public function stepCheck(float $deadline): bool
    {
        $this->job->phase('Prüfe Voraussetzungen …', 1);
        $shop = $this->shop();
        $r    = Update::analyze($this->job->storage, $shop, $this->meta());
        if ($r['errors']) {
            throw new ToolboxException(implode(' ', $r['errors']) . ' Am Shop wurde nichts verändert.');
        }
        $this->job->d('cli', $r['cli']);
        $this->job->d('from', $r['shopVersion']);
        $this->job->d('isTestshop', !empty($r['isTestshop']));
        // Nach einem abgebrochenen Versuch steht der Shop noch auf offline: dann gilt der Zustand von davor
        $mark = Update::dir($this->job->storage) . '/offline-before.txt';
        if (is_file($mark)) {
            $this->job->d('offlineBefore', trim((string)file_get_contents($mark)));
            $this->job->log('Erneuter Versuch nach einem abgebrochenen Update: Der Shop wird danach wieder '
                            . ($this->job->d('offlineBefore') === 'checked' ? 'offline' : 'online') . ' geschaltet (wie vor dem ersten Versuch).');
        } else {
            $this->job->d('offlineBefore', (string)$shop->connect()->conf('gm_configuration/GM_SHOP_OFFLINE'));
        }
        $this->job->log("Voraussetzungen erfüllt: v{$r['shopVersion']} → v{$this->p()['to']}.");
        foreach ($r['warnings'] as $w) {
            $this->job->log('WARNUNG: ' . $w);
        }
        return true;
    }

    public function stepOffline(float $deadline): bool
    {
        $mark = Update::dir($this->job->storage) . '/offline-before.txt';
        if (!is_file($mark)) {
            @file_put_contents($mark, (string)$this->job->d('offlineBefore', ''));
        }
        $this->shop()->connect()->setConf('gm_configuration/GM_SHOP_OFFLINE', 'checked');
        $this->job->d('wentOffline', true);
        $this->job->log('Shop ist während des Updates offline (Admins kommen weiter rein).');
        return true;
    }

    public function stepExtract(float $deadline): bool
    {
        $root = $this->shop()->root;
        $meta = $this->meta();
        $z    = new \ZipArchive();
        if ($z->open(Update::zip($this->job->storage)) !== true) {
            throw new ToolboxException('Update-Paket kann nicht geöffnet werden.');
        }
        try {
            $list  = Update::entries($z, $meta, $root);
            $total = max(1, count($list));
            $st    = &$this->job->d('x', ['i' => 0, 'n' => 0]);
            while ($st['i'] < count($list) && microtime(true) < $deadline) {
                [$idx, $rel] = $list[$st['i']];
                $dst = $root . '/' . rtrim($rel, '/');
                if (substr($rel, -1) === '/') {
                    Util::mkdirp($dst, 0755);
                } else {
                    Util::mkdirp(dirname($dst), 0755);
                    $perm = is_file($dst) ? (fileperms($dst) & 0777) : 0644;
                    $tmp  = $dst . '.gxtb-neu';
                    $in   = $z->getStream($z->getNameIndex($idx));
                    $out  = @fopen($tmp, 'wb');
                    if (!$in || !$out) {
                        throw new ToolboxException("Datei kann nicht geschrieben werden: $rel (Rechte prüfen).");
                    }
                    $ok = stream_copy_to_stream($in, $out) !== false;
                    fclose($in);
                    $ok = fclose($out) && $ok;
                    if (!$ok || !@rename($tmp, $dst)) {
                        @unlink($tmp);
                        throw new ToolboxException("Datei kann nicht geschrieben werden: $rel (Speicherplatz/Rechte prüfen).");
                    }
                    @chmod($dst, $perm);
                    if (function_exists('opcache_invalidate') && substr($dst, -4) === '.php') {
                        @opcache_invalidate($dst, true);
                    }
                    $st['n']++;
                }
                $st['i']++;
                $this->job->phase('Spiele Dateien ein: ' . $st['n'] . ' von ' . $meta['files'], 42 + 40 * $st['i'] / $total);
            }
            if ($st['i'] >= count($list)) {
                $this->job->log($st['n'] . ' Dateien eingespielt (configure-Dateien, .htaccess und robots.txt unverändert).');
                return true;
            }
            return false;
        } finally {
            $z->close();
        }
    }

    public function stepUpdater(float $deadline): bool
    {
        $root = $this->shop()->root;
        $cli  = (string)$this->job->d('cli', '');
        if ($cli === '' || !is_file("$root/gambio_updater/update.cli.php")) {
            $this->job->d('manual', true);
            $this->job->log('Datenbank-Update bitte im Browser ausführen (siehe unten).');
            return true;
        }
        $tok = bin2hex(random_bytes(16));
        if (@file_put_contents("$root/gambio_updater/sectoken-$tok", '') === false) {
            throw new ToolboxException('Kann den Gambio-Updater nicht freischalten (gambio_updater nicht beschreibbar).');
        }
        $dir = Update::dir($this->job->storage);
        $log = $dir . '/updater-' . $this->job->s['id'] . '.log';
        // Gambios update.cli.php erwartet Werte, die es nur bei Browser-Aufrufen gibt:
        // HTTP_USER_AGENT (sonst TypeError in SecurityCheckCache, v26.11.2) und DOCUMENT_ROOT
        // (sonst falsches DIR_WS_CATALOG). Eine Vorlade-Datei setzt sie wie ein Browser-Aufruf.
        $webPath = rtrim((string)parse_url($this->shop()->url, PHP_URL_PATH), '/');
        $docRoot = ($webPath !== '' && substr($root, -strlen($webPath)) === $webPath)
            ? substr($root, 0, -strlen($webPath)) : $root;
        $pre = $dir . '/updater-prepend.php';
        $code = "<?php\n// GX-Toolbox: Umgebung für Gambios Kommandozeilen-Updater\n"
              . "if (empty(\$_SERVER['HTTP_USER_AGENT'])) { \$_SERVER['HTTP_USER_AGENT'] = 'GX-Toolbox-Updater'; }\n"
              . "if (empty(\$_SERVER['DOCUMENT_ROOT'])) { \$_SERVER['DOCUMENT_ROOT'] = " . var_export($docRoot . '/', true) . "; }\n";
        if (@file_put_contents($pre, $code) === false) {
            throw new ToolboxException('Kann die Hilfsdatei für den Gambio-Updater nicht schreiben.');
        }
        $this->job->d('pre', $pre);
        $cmd = 'cd ' . escapeshellarg("$root/gambio_updater") . ' && nohup ' . escapeshellarg($cli)
               . ' -d ' . escapeshellarg('auto_prepend_file=' . $pre) . ' update.cli.php '
               . escapeshellarg($tok) . ' 1 > ' . escapeshellarg($log) . ' 2>&1 & echo $!';
        $pid = (int)trim((string)@exec($cmd));
        $this->job->d('tok', $tok);
        $this->job->d('ulog', $log);
        $this->job->d('pid', $pid);
        $this->job->d('uStart', time());
        $this->job->d('uPos', 0);
        $this->job->log('Gambio-Updater gestartet (Datenbank-Anpassungen, alte Dateien entfernen, Cache) …');
        return true;
    }

    private function alive(int $pid): bool
    {
        if ($pid <= 0) {
            return false;
        }
        if (function_exists('posix_kill')) {
            return @posix_kill($pid, 0);
        }
        $rc = 1;
        $o  = [];
        @exec('kill -0 ' . $pid . ' 2>/dev/null', $o, $rc);
        return $rc === 0;
    }

    public function stepWait(float $deadline): bool
    {
        if ($this->job->d('manual')) {
            return true;
        }
        $log = (string)$this->job->d('ulog');
        $pid = (int)$this->job->d('pid');
        do {
            clearstatcache(true, $log);
            $txt = (string)@file_get_contents($log);
            // neue Zeilen ins Protokoll übernehmen (ohne Zeitstempel, gekürzt)
            $pos = &$this->job->d('uPos', 0);
            if (strlen($txt) > $pos) {
                foreach (preg_split('/\R/', substr($txt, $pos)) as $l) {
                    $l = trim(preg_replace('/^\[[\d\- :]+\]\s*/', '', $l));
                    if ($l !== '' && !preg_match('/^(\.\.\.|Mapping|Gathering|Proceeding|touch )/', $l)) {
                        $this->job->log('Updater: ' . mb_substr($l, 0, 300));
                    }
                }
                $pos = strlen($txt);
            }
            if (strpos($txt, 'Update process completed.') !== false) {
                $this->job->log('Gambio-Updater fertig.');
                return true;
            }
            if (strpos($txt, 'Permission denied.') !== false) {
                throw new ToolboxException('Der Gambio-Updater hat die Freischaltung abgelehnt.');
            }
            if (!$this->alive($pid)) {
                usleep(500000);
                clearstatcache(true, $log);
                if (strpos((string)@file_get_contents($log), 'Update process completed.') !== false) {
                    continue;
                }
                $tail = implode(' | ', array_slice(array_filter(array_map('trim', preg_split('/\R/', $txt))), -6));
                throw new ToolboxException('Das Datenbank-Update ist nicht vollständig durchgelaufen. Letzte Meldungen: ' . ($tail ?: '(keine)'));
            }
            if (time() - (int)$this->job->d('uStart') > 3600) {
                throw new ToolboxException('Der Gambio-Updater läuft seit über einer Stunde – bitte das Protokoll prüfen.');
            }
            $this->job->phase('Gambio-Updater läuft (Datenbank) …', 88);
            usleep(800000);
        } while (microtime(true) < $deadline);
        return false;
    }

    public function stepFinish(float $deadline): bool
    {
        $shop = $this->shop();
        $root = $shop->root;
        if ($tok = $this->job->d('tok')) {
            @unlink("$root/gambio_updater/sectoken-$tok");
        }
        $res = &$this->job->s['result'];
        $res['url']     = $shop->url;
        $res['admin']   = $shop->url . '/admin/';
        $res['version'] = ltrim((new Shop($root))->version(), 'vV');
        if ($this->job->d('manual')) {
            $res['manual']     = true;
            $res['updaterUrl'] = $shop->url . '/gambio_updater/';
            $this->job->log('Dateien sind eingespielt. JETZT: ' . $res['updaterUrl'] . ' öffnen, mit dem Admin-Zugang anmelden und '
                            . 'das Update ausführen. Danach in der GX-Toolbox „Shop wieder online schalten“.');
            $this->job->log('Der Shop bleibt bis dahin offline.');
        } else {
            // Gambios Updater setzt die configure-Dateien auf 0777 – Gambio empfiehlt 0444 (nur lesbar)
            $fixed = 0;
            foreach (['includes/configure.php', 'includes/configure.org.php', 'admin/includes/configure.php',
                      'admin/includes/configure.org.php'] as $c) {
                if (is_file("$root/$c") && (fileperms("$root/$c") & 0222) && @chmod("$root/$c", 0444)) {
                    $fixed++;
                }
            }
            if ($fixed) {
                $this->job->log("Schreibschutz der configure-Dateien wiederhergestellt ($fixed Dateien auf 444).");
            }
            // .htaccess auf die neue Vorlage bringen (eigene Regeln/Testshop-Schutz bleiben, Sicherung + Selbsttest)
            try {
                $hp = Htaccess::plan($root);
                if ($hp['template'] && $hp['outdated']) {
                    if ($hp['extra']) {
                        $this->job->log('.htaccess ist veraltet und enthält Zeilen, die in Gambios Vorlage fehlen – '
                                        . 'bitte im Reiter „Gambio-Update“ unter „.htaccess“ prüfen und aktualisieren.');
                    } else {
                        $hr = Htaccess::apply($root, $shop->url, false);
                        $this->job->log(".htaccess auf Version {$hr['version']} aktualisiert (Sicherung: {$hr['backup']}"
                                        . ($hr['ownRules'] ? ", {$hr['ownRules']} eigene Regel(n) übernommen" : '')
                                        . ($hr['testshopBlock'] ? ', Testshop-Schutz übernommen' : '') . ').');
                    }
                }
            } catch (\Throwable $e) {
                $this->job->log('WARNUNG .htaccess: ' . $e->getMessage());
            }
            $before = (string)$this->job->d('offlineBefore', '');
            $shop->connect()->setConf('gm_configuration/GM_SHOP_OFFLINE', $before);
            $this->job->d('wentOffline', false);
            @unlink(Update::dir($this->job->storage) . '/offline-before.txt');
            [$code] = Util::http($shop->url . '/', 20);
            $code   = $code === 401 ? '401 – Passwortschutz aktiv, passt' : $code;
            $this->job->log("Update auf v{$res['version']} fertig. Shop ist wieder "
                            . ($before === 'checked' ? 'offline (wie vorher)' : 'online') . " (Startseite: HTTP $code).");
            $res['testshop'] = (bool)$this->job->d('isTestshop');
            $this->job->log('Der Cache wird jetzt über Gambios „Cache leeren“ neu aufgebaut (macht diese Seite automatisch).');
        }
        @unlink((string)$this->job->d('ulog'));
        @unlink((string)$this->job->d('pre'));
        foreach (glob(Update::dir($this->job->storage) . '/updater-*.log') ?: [] as $f) {
            @unlink($f);                     // Protokolle früherer, abgebrochener Versuche
        }
        Update::discard($this->job->storage);
        return true;
    }

    // ------------------------------------------------------------------
    public function onDone(): void
    {
        if (($this->p()['target'] ?? '') !== 'testshop') {
            return;
        }
        // Testshop: Gambio-Cache dort leeren (die Merker für Gambios Nacharbeiten bleiben stehen)
        $cache = $this->p()['shopRoot'] . '/cache';
        foreach (glob("$cache/*") ?: [] as $f) {
            $b = basename($f);
            if (is_file($f) && !in_array($b, ['.htaccess', 'index.html'], true) && strpos($b, 'execute_post_update') !== 0
                && substr($b, -5) !== '.flag') {
                @unlink($f);
            }
        }
        Util::writeJson($this->job->storage->dataDir . '/staging.json',
                        ['to' => $this->p()['to'], 'sha256' => $this->p()['sha256'], 'when' => time(), 'date' => date('d.m.Y H:i')]);
        $this->job->log('Im Testshop eingespielt. Bitte dort durchklicken (Startseite, Artikel, Warenkorb, Admin) – danach im Live-Shop einspielen.');
    }

    public function onError(string $msg): void
    {
        if ($this->sb && empty($this->job->s['result']['safety'])) {
            $this->sb->onError($msg);
        }
        if ($tok = $this->job->d('tok')) {
            @unlink($this->p()['shopRoot'] . "/gambio_updater/sectoken-$tok");
        }
        if ($pre = $this->job->d('pre')) {
            @unlink((string)$pre);
        }
        if ($this->job->d('wentOffline')) {
            $safety = $this->job->s['result']['safety'] ?? '';
            $this->job->log('Der Shop bleibt OFFLINE, weil das Update nicht fertig wurde. '
                            . ($safety !== '' ? "Zurück zum alten Stand: Reiter Backups → „{$safety}“ → Wiederherstellen (alles)."
                                             : 'Bitte das Problem beheben und das Update erneut starten.'));
        }
    }

    public function onCancel(): void
    {
        $this->onError('abgebrochen');
    }
}
