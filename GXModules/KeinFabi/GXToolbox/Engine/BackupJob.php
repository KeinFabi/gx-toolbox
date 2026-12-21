<?php
/* --------------------------------------------------------------
   GX-Toolbox by KeinFabi – BackupJob.php
   Backup: Platz prüfen -> Datenbank -> Dateiliste -> tar.gz -> Prüfsummen
   -> Prüfung -> (bei automatischen) Aufbewahrung anwenden.
   Wird auch von der Wiederherstellung für die Sicherheitskopie benutzt.
   -------------------------------------------------------------- */
declare(strict_types=1);

namespace GXModules\KeinFabi\GXToolbox\Engine;

class BackupJob
{
    protected Job    $job;
    protected string $p;        // Schlüssel-Präfix in den Job-Daten
    protected array  $params;
    /** Anteil am Gesamtfortschritt [start, ende] */
    protected array  $span;

    public function __construct(Job $job, string $prefix = '', ?array $params = null, array $span = [0, 100])
    {
        $this->job    = $job;
        $this->p      = $prefix;
        $this->params = $params ?? $job->s['params'];
        $this->span   = $span;
    }

    public static function title(array $params): string
    {
        $t = ['voll' => 'Komplett-Backup', 'db' => 'Datenbank-Backup', 'dateien' => 'Datei-Backup'];
        return ($t[$params['type']] ?? 'Backup') . (!empty($params['auto']) ? ' (automatisch)' : '');
    }

    public static function steps(array $params): array
    {
        $s = ['prepare'];
        if ($params['type'] !== 'dateien') {
            $s[] = 'db';
        }
        if ($params['type'] !== 'db') {
            $s[] = 'filelist';
            $s[] = 'tar';
        }
        $s[] = 'finish';
        $s[] = 'verify';
        if (!empty($params['auto'])) {
            $s[] = 'prune';
        }
        if (!empty($params['offsite'])) {
            $s[] = 'offsite';
        }
        return $s;
    }

    protected function &d(string $k, $default = null)
    {
        return $this->job->d($this->p . $k, $default);
    }

    protected function prog(float $frac): float
    {
        return $this->span[0] + ($this->span[1] - $this->span[0]) * max(0, min(1, $frac));
    }

    protected function shop(): Shop
    {
        return new Shop($this->params['shopRoot']);
    }

    public function dir(): string
    {
        return (string)$this->d('dir', '');
    }

    // ------------------------------------------------------------------
    public function stepPrepare(float $deadline): bool
    {
        $shop  = $this->shop();
        $db    = $shop->connect();
        $base  = $this->job->storage->backupDir($shop);
        $type  = $this->params['type'];
        $dbB   = $type === 'dateien' ? 0 : $db->size();
        $files = 0;
        if ($type !== 'db') {   // grobe Schätzung der Dateigröße (ohne cache)
            $files = $this->estimateFiles($shop->root);
        }
        $need = (int)($files + $dbB / 2 + 100 * 1048576);
        $free = Util::freeSpace($base);
        if ($free !== null && $free < $need) {
            throw new ToolboxException('Zu wenig Speicherplatz: frei ' . Util::hsize($free) . ', benötigt ca. ' . Util::hsize($need) . '.');
        }
        $name = date('Y-m-d_His') . '_' . $type . '_' . $this->params['trigger'];
        $dir  = "$base/$name";
        Util::mkdirp($dir, 0700);
        $this->d('dir', $dir);
        $this->d('t0', time());
        $this->d('version', $shop->version());
        $this->d('tables', (int)$db->one('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()'));
        $this->job->log("Backup-Ordner: $name");
        $this->job->phase('Sicherung vorbereitet', $this->prog(0.02));
        return true;
    }

    protected function estimateFiles(string $root): int
    {
        // schnelle Schätzung über die obersten Ebenen (genau wird es beim Packen)
        $sum = 0;
        $it  = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            static function ($f, $key, $it) use ($root) {
                $rel = substr($f->getPathname(), strlen($root) + 1);
                return !Util::inPrefixes($rel, ['cache', Storage::MODULE_REL . '/data']) && !$f->isLink();
            }));
        $start = microtime(true);
        foreach ($it as $f) {
            $sum += $f->getSize();
            if (microtime(true) - $start > 5) {   // sehr große Shops: Schätzung reicht
                break;
            }
        }
        return $sum;
    }

    public function stepDb(float $deadline): bool
    {
        $shop = $this->shop();
        $db   = $shop->connect();
        $st   = &$this->d('dump', []);
        $first = empty($st['init']);
        if ($first) {
            $this->job->log('Sichere Datenbank ' . $shop->db['name'] . ' ...');
        }
        $done = SqlDump::dump($db, $this->dir() . '/datenbank.sql.gz', $st, $deadline,
            function (int $i, int $n, string $t) {
                $this->job->phase("Datenbank: Tabelle $i von $n", $this->prog(0.05 + 0.35 * ($n ? $i / $n : 1)));
            });
        if ($done) {
            $this->job->log('Datenbank gesichert (' . count($st['tables']) . ' Tabellen, ' . Util::hsize((float)filesize($this->dir() . '/datenbank.sql.gz')) . ').');
        }
        return $done;
    }

    public function stepFilelist(float $deadline): bool
    {
        $shop = $this->shop();
        $st   = &$this->d('walk', []);
        if (empty($st['started'])) {
            $this->job->log('Sammle Dateien ...');
        }
        $exclude = [];
        foreach ([$this->job->storage->dataDir, $this->job->storage->settings()['backupDir']] as $d) {
            if ($d && strncmp($d, $shop->root . '/', strlen($shop->root) + 1) === 0) {
                $exclude[] = substr($d, strlen($shop->root) + 1);
            }
        }
        $exclude = array_merge($exclude, $shop->subShops());
        $this->d('excluded', $exclude);
        $done = Walker::walk($shop->root, $this->job->tmpDir() . '/' . $this->p . 'files.lst', $st, $exclude, ['cache'], $deadline);
        $this->job->phase('Dateien gesammelt: ' . $st['count'], $this->prog(0.42));
        if ($done) {
            $this->job->log($st['count'] . ' Einträge, ' . Util::hsize((float)$st['bytes']) . ' (ohne cache-Inhalte).');
        }
        return $done;
    }

    public function stepTar(float $deadline): bool
    {
        $shop  = $this->shop();
        $st    = &$this->d('tar', []);
        $total = max(1, (int)$this->d('walk')['bytes']);
        $done  = Tar::write($shop->root, $this->job->tmpDir() . '/' . $this->p . 'files.lst', $this->dir() . '/dateien.tar.gz', $st, $deadline);
        $this->job->phase('Packe Dateien: ' . Util::hsize((float)$st['bytes']) . ' von ' . Util::hsize((float)$total),
                          $this->prog(0.42 + 0.45 * min(1, $st['bytes'] / $total)));
        if ($done) {
            $this->job->log('Dateien gepackt (' . Util::hsize((float)filesize($this->dir() . '/dateien.tar.gz')) . ').');
        }
        return $done;
    }

    public function stepFinish(float $deadline): bool
    {
        $dir = $this->dir();
        $st  = &$this->d('sums', ['files' => [], 'i' => 0, 'off' => 0, 'ctx' => null, 'out' => []]);
        if (!$st['files']) {
            foreach (['datenbank.sql.gz', 'dateien.tar.gz'] as $f) {
                if (is_file("$dir/$f")) {
                    $st['files'][] = $f;
                }
            }
        }
        // Prüfsummen in Häppchen (Hash-Zustand ist serialisierbar)
        while ($st['i'] < count($st['files'])) {
            $f   = $st['files'][$st['i']];
            $ctx = $st['ctx'] ? unserialize(base64_decode($st['ctx']), ['allowed_classes' => [\HashContext::class]]) : hash_init('sha256');
            $fh  = fopen("$dir/$f", 'rb');
            fseek($fh, $st['off']);
            while (!feof($fh)) {
                $buf = fread($fh, 4194304);
                hash_update($ctx, $buf);
                $st['off'] += strlen($buf);
                if (microtime(true) >= $deadline && !feof($fh)) {
                    fclose($fh);
                    $st['ctx'] = base64_encode(serialize($ctx));   // Binärdaten JSON-sicher ablegen
                    $this->job->phase('Berechne Prüfsummen ...', $this->prog(0.9));
                    return false;
                }
            }
            fclose($fh);
            $st['out'][] = hash_final($ctx) . "  $f";
            $st['i']++;
            $st['off'] = 0;
            $st['ctx'] = null;
        }
        file_put_contents("$dir/SHA256SUMS", implode("\n", $st['out']) . "\n");
        $shop  = $this->shop();
        $excl  = (array)$this->d('excluded', []);
        $lines = [
            'Shop:            ' . $shop->url,
            'Verzeichnis:     ' . $shop->root,
            'Gambio-Version:  ' . $this->d('version'),
            'Datenbank:       ' . $shop->db['name'] . ' (' . $this->d('tables') . ' Tabellen)',
            'Inhalt:          ' . $this->params['type'],
            'Anlass:          ' . $this->params['trigger'],
            'Erstellt:        ' . date('Y-m-d H:i:s') . ' mit GX-Toolbox (Admin-Modul)',
            'Dauer:           ' . (time() - (int)$this->d('t0')) . ' s',
            'Nicht enthalten: cache-Inhalte' . ($excl ? ', ' . implode(', ', $excl) : ''),
        ];
        file_put_contents("$dir/info.txt", implode("\n", $lines) . "\n");
        file_put_contents("$dir/.komplett", '');
        $this->job->log('Prüfsummen geschrieben.');
        return true;
    }

    public function stepVerify(float $deadline): bool
    {
        $st   = &$this->d('verify', []);
        $done = Backups::verify($this->dir(), $st, $deadline);
        $this->job->phase('Prüfe Backup ...', $this->prog(0.96));
        if ($done) {
            if (!$st['ok']) {
                throw new ToolboxException('Das neue Backup ist fehlerhaft: ' . $st['msg']);
            }
            $size = 0;
            foreach (glob($this->dir() . '/*') ?: [] as $f) {
                $size += filesize($f);
            }
            $this->job->log('Backup geprüft: in Ordnung (' . Util::hsize((float)$size) . ').');
            $this->job->s['result']['backup'] = basename($this->dir());
            $this->job->s['result']['size']   = Util::hsize((float)$size);
        }
        return $done;
    }

    public function stepPrune(float $deadline): bool
    {
        $shop    = $this->shop();
        $base    = $this->job->storage->backupDir($shop);
        $removed = Backups::prune($base, $this->job->storage->settings()['auto'], basename($this->dir()));
        foreach ($removed as $r) {
            $this->job->log("Entfernt (Aufbewahrung): $r");
        }
        return true;
    }

    /** nach automatischen Backups: zusätzlich extern speichern (Fehler dort machen das Backup nicht ungültig) */
    public function stepOffsite(float $deadline): bool
    {
        $o = new OffsiteJob($this->job, $this->p . 'os_', ['mode' => 'put', 'name' => basename($this->dir()),
                                                            'shopRoot' => $this->params['shopRoot']]);
        try {
            if (!$this->d('os_uploaded', false)) {
                if (!$o->stepUpload($deadline)) {
                    $this->job->phase('Speichere extern …', $this->prog(0.98));
                    return false;
                }
                $this->d('os_uploaded', true);
            }
            $o->stepPrune($deadline);
        } catch (\Throwable $e) {
            $this->job->log('WARNUNG: Extern speichern fehlgeschlagen: ' . $e->getMessage());
            $this->d('os_error', $e->getMessage());
        }
        return true;
    }

    public function onDone(): void
    {
        if (!empty($this->params['auto'])) {
            $osErr = (string)$this->d('os_error', '');
            Backups::setStatus($this->job->storage->backupDir($this->shop()), $osErr !== '' ? 'WARNUNG' : 'OK',
                               $osErr !== '' ? 'Backup in Ordnung, aber extern speichern fehlgeschlagen: ' . $osErr : basename($this->dir()));
        }
    }

    public function onError(string $msg): void
    {
        $dir = $this->dir();
        if ($dir && is_dir($dir) && !is_file("$dir/.komplett")) {
            Backups::delete($dir);
        }
        if (!empty($this->params['auto'])) {
            Backups::setStatus($this->job->storage->backupDir($this->shop()), 'FEHLER', $msg);
        }
    }

    public function onCancel(): void
    {
        $this->onError('abgebrochen');
    }
}
