<?php
/* --------------------------------------------------------------
   GX-Toolbox by KeinFabi – Scheduler.php
   Automatische Backups. Wird jede Minute angestoßen (Gambio "Zeitgesteuerte
   Aufgaben" oder direkt per Cron-URL) und
     - setzt einen laufenden automatischen Auftrag fort,
     - startet täglich zur eingestellten Uhrzeit ein Komplett-Backup,
     - startet alle N Stunden ein Datenbank-Backup.
   Aufbewahrung + Status erledigt der BackupJob selbst.
   -------------------------------------------------------------- */
declare(strict_types=1);

namespace GXModules\KeinFabi\GXToolbox\Engine;

final class Scheduler
{
    public static function stateFile(Storage $s): string
    {
        return $s->dataDir . '/auto-state.json';
    }

    /** @return string kurze Beschreibung, was passiert ist */
    public static function tick(Storage $storage, string $shopRoot, float $budget = 20.0): string
    {
        $lock = fopen($storage->dataDir . '/scheduler.lock', 'c');
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            return 'läuft bereits';
        }
        try {
            $state            = Util::json(self::stateFile($storage), []);
            $state['lastTick'] = time();
            Util::writeJson(self::stateFile($storage), $state);

            $running = Job::running($storage);
            if ($running) {
                if (empty($running['params']['auto'])) {
                    return 'manueller Auftrag läuft – warte';
                }
                $r = Job::load($storage, $running['id'])->run($budget);
                return 'setze fort: ' . $r['title'] . ' (' . $r['progress'] . '%)';
            }
            $su = SelfUpdate::autoTick($storage);
            if ($su !== null) {
                return $su;       // neuer Code liegt jetzt bereit – Backups beim nächsten Aufruf
            }
            $auto = $storage->settings()['auto'];
            if (empty($auto['active'])) {
                return 'automatische Backups aus';
            }
            $now  = time();
            $type = null;
            [$hh, $mm] = array_map('intval', explode(':', $auto['time'] . ':0'));
            $todayAt = mktime($hh, $mm, 0);
            if ($now >= $todayAt && ($state['lastFullDay'] ?? '') !== date('Y-m-d')) {
                $type = 'voll';
            } elseif ((int)$auto['dbEveryHours'] > 0
                      && $now - max((int)($state['lastDb'] ?? 0), (int)($state['lastFull'] ?? 0)) >= (int)$auto['dbEveryHours'] * 3600 - 60) {
                $type = 'db';
            }
            if ($type === null) {
                return 'nichts fällig';
            }
            if ($type === 'voll') {
                $state['lastFullDay'] = date('Y-m-d');
                $state['lastFull']    = $now;
            } else {
                $state['lastDb'] = $now;
            }
            Util::writeJson(self::stateFile($storage), $state);
            Job::gc($storage);
            $rem = (array)($storage->settings()['remote'] ?? []);
            $job = Job::create($storage, 'backup', ['shopRoot' => $shopRoot, 'type' => $type, 'trigger' => 'auto', 'auto' => true,
                                                    'offsite' => !empty($rem['auto']) && !empty($rem['type'])
                                                                 && ($type === 'voll' || ($rem['autoWhat'] ?? 'voll') === 'alle')]);
            $r   = $job->run($budget);
            return 'gestartet: ' . $r['title'] . ' (' . $r['progress'] . '%)';
        } catch (\Throwable $e) {
            return 'Fehler: ' . $e->getMessage();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Ampel für die Übersicht – gleiche Regeln wie die Shell-Toolbox */
    public static function health(Storage $storage, Shop $shop): array
    {
        $dir   = $storage->backupDir($shop);
        $auto  = $storage->settings()['auto'];
        $list  = Backups::list($dir);
        $full  = array_values(array_filter($list, static fn($b) => $b['type'] === 'voll' && $b['complete']));
        $st    = Backups::status($dir);
        $state = Util::json(self::stateFile($storage), []);
        $out   = ['level' => 'ok', 'text' => '', 'lastFull' => $full[0] ?? null, 'count' => count($list),
                  'lastTick' => (int)($state['lastTick'] ?? 0), 'status' => $st];
        $age   = $full ? (time() - $full[0]['ts']) / 3600 : null;
        if ($st && $st['status'] === 'FEHLER') {
            $out['level'] = 'error';
            $out['text']  = 'Letztes automatisches Backup fehlgeschlagen: ' . $st['text'];
        } elseif ($st && $st['status'] === 'WARNUNG') {
            $out['level'] = 'warn';
            $out['text']  = $st['text'];
        } elseif (!$full) {
            $out['level'] = 'warn';
            $out['text']  = 'Es gibt noch kein Komplett-Backup.';
        } elseif (!empty($auto['active']) && $age > 26) {
            $out['level'] = 'warn';
            $out['text']  = 'Letztes Komplett-Backup ist ' . (int)$age . ' Stunden alt – laufen die automatischen Backups?';
        } else {
            $out['text'] = 'Letztes Komplett-Backup vor ' . ($age < 1 ? 'weniger als einer Stunde' : (int)$age . ' Std.') . '.';
        }
        if (!empty($auto['active']) && $out['level'] === 'ok' && time() - $out['lastTick'] > 3 * 3600) {
            $out['level'] = 'warn';
            $out['text']  .= ' Achtung: Der Zeitplaner wurde seit über 3 Stunden nicht aufgerufen.';
        }
        if (!$storage->insideWebroot) {
            return $out;
        }
        $out['webroot'] = true;
        return $out;
    }
}
