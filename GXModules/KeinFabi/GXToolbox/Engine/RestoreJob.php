<?php
/* --------------------------------------------------------------
   GX-Toolbox by KeinFabi – RestoreJob.php
   Wiederherstellung: Backup prüfen -> Sicherheitskopie des jetzigen Stands
   -> Shop offline -> Datenbank zurückspielen -> Dateien zurückspielen
   -> Cache leeren -> Offline-Zustand wie vorher.
   configure-Dateien, cache, Unter-Shops und dieses Modul bleiben unangetastet.
   -------------------------------------------------------------- */
declare(strict_types=1);

namespace GXModules\KeinFabi\GXToolbox\Engine;

final class RestoreJob
{
    private const CONFIGS = ['includes/configure.php', 'includes/configure.org.php',
                             'admin/includes/configure.php', 'admin/includes/configure.org.php'];

    private Job $job;
    private ?BackupJob $sb = null;

    public function __construct(Job $job)
    {
        $this->job = $job;
    }

    public static function title(array $p): string
    {
        $what = ['alles' => 'alles', 'db' => 'nur Datenbank', 'dateien' => 'nur Dateien'][$p['what']] ?? $p['what'];
        return 'Wiederherstellung von ' . $p['backup'] . " ($what)";
    }

    public static function steps(array $p): array
    {
        $s = ['check'];
        if (!empty($p['safety'])) {
            foreach (BackupJob::steps(['type' => 'voll']) as $b) {
                $s[] = 'sb' . ucfirst($b);
            }
        }
        $s[] = 'offline';
        if ($p['what'] !== 'dateien') {
            $s[] = 'gunzip';
            $s[] = 'dropTables';
            $s[] = 'import';
        }
        if ($p['what'] !== 'db') {
            $s[] = 'extract';
            $s[] = 'listStage';
            $s[] = 'listShop';
            $s[] = 'removeExtra';
            $s[] = 'moveIn';
        }
        $s[] = 'finish';
        return $s;
    }

    private function p(): array
    {
        return $this->job->s['params'];
    }

    private function shop(): Shop
    {
        return new Shop($this->p()['shopRoot']);
    }

    private function bdir(): string
    {
        return Backups::path($this->job->storage->backupDir($this->shop()), $this->p()['backup']);
    }

    /** Schritte der Sicherheitskopie an einen BackupJob weiterreichen */
    public function __call(string $name, array $args)
    {
        if (strncmp($name, 'stepSb', 6) === 0) {
            if (!$this->sb) {
                $this->sb = new BackupJob($this->job, 'sb_',
                                          ['shopRoot' => $this->p()['shopRoot'], 'type' => 'voll', 'trigger' => 'vor-wiederherstellung'],
                                          [3, 35]);
            }
            $r = $this->sb->{'step' . substr($name, 6)}(...$args);
            if ($r && $name === 'stepSbVerify') {
                $this->job->log('Sicherheitskopie des bisherigen Stands: ' . basename($this->sb->dir()));
                $this->job->s['result']['safety'] = basename($this->sb->dir());
                unset($this->job->s['result']['backup'], $this->job->s['result']['size']);
            }
            return $r;
        }
        throw new \BadMethodCallException($name);
    }

    // ------------------------------------------------------------------
    public function stepCheck(float $deadline): bool
    {
        $dir  = $this->bdir();
        $st   = &$this->job->d('verify', []);
        $this->job->phase('Prüfe Backup ...', 1);
        if (!Backups::verify($dir, $st, $deadline)) {
            return false;
        }
        if (!$st['ok']) {
            throw new ToolboxException('Das Backup ist nicht in Ordnung: ' . $st['msg'] . '. Wiederherstellung abgebrochen, nichts verändert.');
        }
        $what = $this->p()['what'];
        if ($what !== 'dateien' && !is_file("$dir/datenbank.sql.gz")) {
            throw new ToolboxException('Dieses Backup enthält keine Datenbank.');
        }
        if ($what !== 'db' && !is_file("$dir/dateien.tar.gz")) {
            throw new ToolboxException('Dieses Backup enthält keine Dateien.');
        }
        $shop = $this->shop();
        $need = ($what !== 'dateien' ? filesize("$dir/datenbank.sql.gz") * 8 : 0)
                + ($what !== 'db' ? filesize("$dir/dateien.tar.gz") * 2 : 0) + 200 * 1048576;
        $free = Util::freeSpace($this->job->storage->dataDir);
        if ($free !== null && $free < $need) {
            throw new ToolboxException('Zu wenig Speicherplatz für die Wiederherstellung: frei ' . Util::hsize($free)
                                       . ', benötigt ca. ' . Util::hsize((float)$need) . '.');
        }
        $this->job->d('offlineBefore', (string)$shop->connect()->conf('gm_configuration/GM_SHOP_OFFLINE'));
        $this->job->log('Backup geprüft: in Ordnung.');
        return true;
    }

    public function stepOffline(float $deadline): bool
    {
        $this->shop()->connect()->setConf('gm_configuration/GM_SHOP_OFFLINE', 'checked');
        $this->job->d('wentOffline', true);
        $this->job->log('Shop ist während der Wiederherstellung offline.');
        return true;
    }

    public function stepGunzip(float $deadline): bool
    {
        $st = &$this->job->d('gunzip', []);
        $this->job->phase('Entpacke Datenbank-Sicherung ...', 38);
        return SqlDump::gunzip($this->bdir() . '/datenbank.sql.gz', $this->job->tmpDir() . '/restore.sql', $st, $deadline);
    }

    public function stepDropTables(float $deadline): bool
    {
        $this->shop()->connect()->dropAll();
        $this->job->log('Alte Tabellen entfernt, spiele Datenbank ein ...');
        return true;
    }

    public function stepImport(float $deadline): bool
    {
        $db   = $this->shop()->connect();
        $st   = &$this->job->d('import', []);
        $done = SqlDump::import($db, $this->job->tmpDir() . '/restore.sql', $st, $deadline);
        $this->job->phase('Datenbank: ' . Util::hsize((float)$st['pos']) . ' von ' . Util::hsize((float)$st['size']),
                          40 + 30 * ($st['size'] ? $st['pos'] / $st['size'] : 1));
        if ($done) {
            $db->setConf('gm_configuration/GM_SHOP_OFFLINE', 'checked');   // bleibt offline bis zum Ende
            @unlink($this->job->tmpDir() . '/restore.sql');
            $this->job->log('Datenbank zurückgespielt (' . $st['n'] . ' Anweisungen).');
        }
        return $done;
    }

    private function keep(Shop $shop): array
    {
        return array_merge(self::CONFIGS, ['cache'], $this->job->storage->protectedPaths($shop));
    }

    public function stepExtract(float $deadline): bool
    {
        $shop  = $this->shop();
        $keep  = $this->keep($shop);
        $stage = $this->job->tmpDir() . '/stage';
        Util::mkdirp($stage, 0755);
        $st   = &$this->job->d('extract', []);
        $size = max(1, filesize($this->bdir() . '/dateien.tar.gz') * 2);
        $done = Tar::extract($this->bdir() . '/dateien.tar.gz', $stage, $st, $deadline,
            static fn(string $t, string $rel): bool => $rel === 'cache' || !Util::inPrefixes($rel, $keep));
        $this->job->phase('Entpacke Dateien: ' . $st['n'] . ' Einträge', 70 + 12 * min(1, $st['bytes'] / $size));
        if ($done) {
            $this->job->log('Dateien entpackt (' . $st['n'] . ' Einträge).');
        }
        return $done;
    }

    public function stepListStage(float $deadline): bool
    {
        $st = &$this->job->d('wStage', []);
        return Walker::walk($this->job->tmpDir() . '/stage', $this->job->tmpDir() . '/stage.lst', $st, [], [], $deadline);
    }

    public function stepListShop(float $deadline): bool
    {
        $shop = $this->shop();
        $st   = &$this->job->d('wShop', []);
        return Walker::walk($shop->root, $this->job->tmpDir() . '/shop.lst', $st, $this->keep($shop), [], $deadline);
    }

    /** Dateien löschen, die es im Backup nicht gab (z.B. später hochgeladene Schadsoftware) */
    public function stepRemoveExtra(float $deadline): bool
    {
        $root = $this->shop()->root;
        $set  = [];
        foreach (file($this->job->tmpDir() . '/stage.lst', FILE_IGNORE_NEW_LINES) ?: [] as $l) {
            $set[substr($l, 2)] = $l[0];
        }
        $dirs = [];
        $n    = 0;
        foreach (file($this->job->tmpDir() . '/shop.lst', FILE_IGNORE_NEW_LINES) ?: [] as $l) {
            $t   = $l[0];
            $rel = substr($l, 2);
            if (isset($set[$rel]) && $set[$rel] === $t) {
                continue;
            }
            if ($t === 'd') {
                $dirs[] = $rel;
            } else {
                @unlink("$root/$rel");
                $n++;
            }
        }
        rsort($dirs);    // tiefste zuerst
        foreach ($dirs as $d) {
            $st = [];
            Walker::delete("$root/$d", $st, [], microtime(true) + 60, true);
            $n++;
        }
        $this->job->log("$n Dateien/Ordner entfernt, die im Backup nicht vorkamen.");
        return true;
    }

    public function stepMoveIn(float $deadline): bool
    {
        $root  = $this->shop()->root;
        $stage = $this->job->tmpDir() . '/stage';
        $st    = &$this->job->d('move', ['pos' => 0, 'n' => 0]);
        $fh    = fopen($this->job->tmpDir() . '/stage.lst', 'rb');
        fseek($fh, $st['pos']);
        $total = max(1, (int)$this->job->d('wStage')['count']);
        try {
            while (microtime(true) < $deadline) {
                $l = fgets($fh);
                if ($l === false) {
                    $this->job->log($st['n'] . ' Dateien zurückgespielt.');
                    return true;
                }
                $st['pos'] = ftell($fh);
                $t   = $l[0];
                $rel = substr(rtrim($l, "\n"), 2);
                $src = "$stage/$rel";
                $dst = "$root/$rel";
                if ($t === 'd') {
                    if (is_link($dst) || is_file($dst)) {
                        @unlink($dst);
                    }
                    Util::mkdirp($dst, 0755);
                    @chmod($dst, fileperms($src) & 07777);
                    continue;
                }
                if (is_dir($dst) && !is_link($dst)) {
                    $x = [];
                    Walker::delete($dst, $x, [], microtime(true) + 60, true);
                }
                if ($t === 'l') {
                    @unlink($dst);
                    @symlink((string)readlink($src), $dst);
                } elseif (!@rename($src, $dst)) {
                    if (!@copy($src, $dst)) {
                        throw new ToolboxException("Datei kann nicht geschrieben werden: $rel (Rechte prüfen).");
                    }
                    @touch($dst, (int)filemtime($src));
                    @chmod($dst, fileperms($src) & 07777);
                }
                $st['n']++;
                $this->job->phase('Spiele Dateien zurück: ' . $st['n'], 85 + 12 * min(1, $st['n'] / $total));
            }
            return false;
        } finally {
            fclose($fh);
        }
    }

    public function stepFinish(float $deadline): bool
    {
        $shop = $this->shop();
        Util::clearCache($shop->root);
        $before = (string)$this->job->d('offlineBefore', '');
        $shop->connect()->setConf('gm_configuration/GM_SHOP_OFFLINE', $before);
        $this->job->d('wentOffline', false);
        $this->job->log('Cache geleert. Shop ist wieder ' . ($before === 'checked' ? 'offline (wie vorher)' : 'online') . '.');
        $this->job->s['result']['restored'] = $this->p()['backup'];
        return true;
    }

    // ------------------------------------------------------------------
    public function onDone(): void
    {
    }

    public function onError(string $msg): void
    {
        if ($this->sb && empty($this->job->s['result']['safety'])) {
            $this->sb->onError($msg);
        }
        if ($this->job->d('wentOffline')) {
            $this->job->log('Der Shop bleibt OFFLINE, weil die Wiederherstellung nicht fertig wurde. '
                            . 'Bitte erneut versuchen oder die Sicherheitskopie zurückspielen.');
        }
    }

    public function onCancel(): void
    {
        $this->onError('abgebrochen');
    }
}
