<?php
/* --------------------------------------------------------------
   GX-Toolbox by KeinFabi – Job.php
   Ein Auftrag (Backup, Wiederherstellung, Testshop) wird in kurzen Häppchen
   abgearbeitet. Der Zustand liegt in einer Datei, so übersteht er Zeitlimits,
   neue Aufrufe und sogar das Zurückspielen der Datenbank.
   -------------------------------------------------------------- */
declare(strict_types=1);

namespace GXModules\KeinFabi\GXToolbox\Engine;

final class Job
{
    public Storage $storage;
    public array   $s;
    /** @var resource|null */
    private $lock;

    private const TYPES = ['backup' => BackupJob::class, 'restore' => RestoreJob::class, 'testshop' => TestshopJob::class,
                             'fetch' => UpdateFetchJob::class, 'update' => UpdateJob::class,
                             'offsite' => OffsiteJob::class, 'integrity' => Integrity::class];

    private function __construct(Storage $storage, array $state)
    {
        $this->storage = $storage;
        $this->s       = $state;
    }

    public static function create(Storage $storage, string $type, array $params): self
    {
        if (!isset(self::TYPES[$type])) {
            throw new ToolboxException("Unbekannter Auftrag: $type");
        }
        if ($running = self::running($storage)) {
            throw new ToolboxException('Es läuft bereits ein Auftrag (' . $running['title'] . '). Bitte warten, bis er fertig ist.');
        }
        $class = self::TYPES[$type];
        $id    = date('Ymd-His') . '-' . substr(Util::randomToken(4), 0, 6);
        $job   = new self($storage, [
            'id'        => $id,
            'type'      => $type,
            'title'     => $class::title($params),
            'token'     => Util::randomToken(),
            'created'   => time(),
            'heartbeat' => time(),
            'status'    => 'running',
            'step'      => 0,
            'steps'     => $class::steps($params),
            'params'    => $params,
            'data'      => [],
            'log'       => [],
            'progress'  => 0,
            'phase'     => 'Vorbereitung',
            'result'    => [],
        ]);
        $job->save();
        return $job;
    }

    public static function load(Storage $storage, string $id): self
    {
        if (!preg_match('/^[0-9a-f-]+$/i', $id)) {
            throw new ToolboxException('Ungültige Auftrags-ID');
        }
        $f = $storage->dataDir . "/jobs/$id.json";
        if (!is_file($f)) {
            throw new ToolboxException('Auftrag nicht gefunden');
        }
        return new self($storage, Util::json($f));
    }

    /** laufender Auftrag (nur einer gleichzeitig) – hängende nach 30 Min. Stillstand gelten als beendet */
    public static function running(Storage $storage): ?array
    {
        foreach (glob($storage->dataDir . '/jobs/*.json') ?: [] as $f) {
            $s = Util::json($f);
            if (($s['status'] ?? '') === 'running') {
                if (time() - (int)($s['heartbeat'] ?? 0) > 1800 && empty($s['params']['auto'])) {
                    continue;
                }
                return $s;
            }
        }
        return null;
    }

    public function save(): void
    {
        $this->s['heartbeat'] = time();
        Util::writeJson($this->storage->dataDir . '/jobs/' . $this->s['id'] . '.json', $this->s);
    }

    public function log(string $msg): void
    {
        $this->s['log'][] = [date('H:i:s'), $msg];
        if (count($this->s['log']) > 400) {
            $this->s['log'] = array_slice($this->s['log'], -400);
        }
    }

    public function phase(string $phase, ?float $progress = null): void
    {
        $this->s['phase'] = $phase;
        if ($progress !== null) {
            $this->s['progress'] = max(0, min(100, (int)round($progress)));
        }
    }

    public function &d(string $key, $default = null)
    {
        if (!array_key_exists($key, $this->s['data'])) {
            $this->s['data'][$key] = $default;
        }
        return $this->s['data'][$key];
    }

    public function tmpDir(): string
    {
        $d = $this->storage->dataDir . '/tmp/' . $this->s['id'];
        Util::mkdirp($d, 0700);
        return $d;
    }

    /** Arbeitet bis zur Frist. Gibt den öffentlichen Zustand zurück. */
    public function run(float $budgetSeconds): array
    {
        $this->lock = fopen($this->storage->dataDir . '/jobs/' . $this->s['id'] . '.lock', 'c');
        if (!$this->lock || !flock($this->lock, LOCK_EX | LOCK_NB)) {
            return $this->publicState() + ['busy' => true];
        }
        // frisch laden (ein anderer Aufruf kann inzwischen weiter sein)
        $this->s = Util::json($this->storage->dataDir . '/jobs/' . $this->s['id'] . '.json', $this->s);
        $deadline = microtime(true) + $budgetSeconds;
        $class    = self::TYPES[$this->s['type']];
        $handler  = new $class($this);
        try {
            while ($this->s['status'] === 'running' && microtime(true) < $deadline) {
                if (!empty($this->s['cancel'])) {
                    $handler->onCancel();
                    $this->s['status'] = 'cancelled';
                    $this->log('Abgebrochen.');
                    break;
                }
                $name = $this->s['steps'][$this->s['step']];
                $done = $handler->{'step' . ucfirst($name)}($deadline);
                if ($done) {
                    $this->s['step']++;
                    if ($this->s['step'] >= count($this->s['steps'])) {
                        $this->s['status']   = 'done';
                        $this->s['progress'] = 100;
                        $handler->onDone();
                    }
                }
                $this->save();
            }
        } catch (\Throwable $e) {
            $this->s['status'] = 'error';
            $msg = $e instanceof ToolboxException ? $e->getMessage()
                : $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')';
            $this->s['error'] = $msg;
            $this->log('FEHLER: ' . $msg);
            try {
                $handler->onError($msg);
            } catch (\Throwable $e2) {
                $this->log('Aufräumen nach Fehler fehlgeschlagen: ' . $e2->getMessage());
            }
        }
        $this->save();
        flock($this->lock, LOCK_UN);
        fclose($this->lock);
        if ($this->s['status'] !== 'running') {
            $this->cleanupTmp();
        }
        return $this->publicState();
    }

    public function publicState(): array
    {
        return [
            'id'       => $this->s['id'],
            'type'     => $this->s['type'],
            'title'    => $this->s['title'],
            'status'   => $this->s['status'],
            'progress' => $this->s['progress'],
            'phase'    => $this->s['phase'],
            'log'      => array_slice($this->s['log'], -60),
            'error'    => $this->s['error'] ?? '',
            'result'   => $this->s['result'],
        ];
    }

    public function cleanupTmp(): void
    {
        $d = $this->storage->dataDir . '/tmp/' . $this->s['id'];
        if (is_dir($d)) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($d, \FilesystemIterator::SKIP_DOTS),
                                                \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            }
            @rmdir($d);
        }
    }

    /** alte, abgeschlossene Aufträge wegräumen (behält die letzten 20) */
    public static function gc(Storage $storage): void
    {
        $files = glob($storage->dataDir . '/jobs/*.json') ?: [];
        rsort($files);
        foreach (array_slice($files, 20) as $f) {
            $s = Util::json($f);
            if (($s['status'] ?? '') !== 'running') {
                @unlink($f);
                @unlink(substr($f, 0, -5) . '.lock');
            }
        }
    }
}
