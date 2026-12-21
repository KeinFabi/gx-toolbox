<?php
/* --------------------------------------------------------------
   GX-Toolbox by KeinFabi – Cron.php
   Richtet den Cronjob (jede Minute die Cron-Adresse aufrufen) selbst in der Crontab
   des Webserver-Benutzers ein – nur wenn das auf dem Server erlaubt ist.
   Klappt das nicht, zeigt die Oberfläche wie bisher die Adressen für das Hoster-Menü.
   -------------------------------------------------------------- */
declare(strict_types=1);

namespace GXModules\KeinFabi\GXToolbox\Engine;

final class Cron
{
    private const RETRY = 24 * 3600;   // fehlgeschlagenen automatischen Versuch höchstens einmal am Tag wiederholen

    public static function stateFile(Storage $st): string
    {
        return $st->dataDir . '/cron.json';
    }

    private static function marker(string $root): string
    {
        return '# GX-Toolbox ' . substr(md5($root), 0, 10) . ' ' . preg_replace('/[^\w\/.\-]/', '_', $root);
    }

    /** Befehl ausführen -> [Exit-Code, Ausgabe] oder null, wenn der Server das nicht erlaubt */
    private static function sh(string $cmd, ?string $stdin = null): ?array
    {
        if (DIRECTORY_SEPARATOR === '\\' || !function_exists('proc_open')
            || in_array('proc_open', array_map('trim', explode(',', (string)ini_get('disable_functions'))), true)) {
            return null;
        }
        $p = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($p)) {
            return null;
        }
        if ($stdin !== null) {
            fwrite($pipes[0], $stdin);
        }
        fclose($pipes[0]);
        $out = (string)stream_get_contents($pipes[1]) . (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($p), trim($out)];
    }

    private static function bin(string $name): string
    {
        $r = self::sh('command -v ' . escapeshellarg($name) . ' 2>/dev/null');
        return $r && $r[0] === 0 && $r[1] !== '' ? strtok($r[1], "\n") : '';
    }

    /** aktuelle Crontab (ohne Crontab: leer) oder null bei Fehler */
    private static function read(string $crontab): ?string
    {
        $r = self::sh(escapeshellarg($crontab) . ' -l');
        if ($r === null) {
            return null;
        }
        if ($r[0] === 0) {
            return $r[1] === '' ? '' : $r[1] . "\n";
        }
        return stripos($r[1], 'no crontab') !== false ? '' : null;
    }

    private static function strip(string $tab, string $root): string
    {
        $m   = self::marker($root);
        $out = [];
        $skip = false;
        foreach (explode("\n", rtrim($tab, "\n")) as $l) {
            if ($l === $m) {
                $skip = true;          // Markierung + folgende Zeile gehören uns
                continue;
            }
            if ($skip) {
                $skip = false;
                continue;
            }
            $out[] = $l;
        }
        $s = rtrim(implode("\n", $out), "\n");
        return $s === '' ? '' : $s . "\n";
    }

    /** Ist unser Eintrag in der Crontab? null = lässt sich nicht feststellen */
    public static function installed(string $root): ?bool
    {
        $c = self::bin('crontab');
        if ($c === '') {
            return null;
        }
        $tab = self::read($c);
        return $tab === null ? null : strpos($tab, self::marker($root) . "\n") !== false;
    }

    /** Cronjob einrichten (ersetzt einen alten Eintrag dieses Shops) */
    public static function install(Storage $st, string $root, string $url): array
    {
        $res = ['ok' => false, 'when' => time(), 'error' => '', 'tool' => ''];
        try {
            if (!preg_match('#^https?://[^\s\'"]+$#', $url)) {
                throw new ToolboxException('Ungültige Cron-Adresse.');
            }
            if (self::sh('true') === null) {
                throw new ToolboxException('Der Server erlaubt PHP keine Befehle (proc_open gesperrt) – typisch bei Shared Hosting.');
            }
            $crontab = self::bin('crontab');
            if ($crontab === '') {
                throw new ToolboxException('Auf dem Server gibt es kein „crontab“-Programm.');
            }
            if (($curl = self::bin('curl')) !== '') {
                $call = escapeshellarg($curl) . ' -fsS -m 300 -o /dev/null ' . escapeshellarg($url);
                $res['tool'] = 'curl';
            } elseif (($wget = self::bin('wget')) !== '') {
                $call = escapeshellarg($wget) . ' -q -T 300 -O /dev/null ' . escapeshellarg($url);
                $res['tool'] = 'wget';
            } else {
                throw new ToolboxException('Weder curl noch wget sind auf dem Server vorhanden.');
            }
            $tab = self::read($crontab);
            if ($tab === null) {
                throw new ToolboxException('Die Crontab des Webserver-Benutzers lässt sich nicht lesen (keine Berechtigung).');
            }
            // in der Crontab ist % ein Sonderzeichen
            $line = '* * * * * ' . str_replace('%', '\\%', $call) . ' >/dev/null 2>&1';
            $new  = self::strip($tab, $root) . self::marker($root) . "\n" . $line . "\n";
            $w    = self::sh(escapeshellarg($crontab) . ' -', $new);
            if (!$w || $w[0] !== 0) {
                throw new ToolboxException('Eintragen in die Crontab abgelehnt' . ($w && $w[1] !== '' ? ': ' . $w[1] : '') . '.');
            }
            if (self::installed($root) !== true) {
                throw new ToolboxException('Eintrag ist nach dem Speichern nicht in der Crontab – vermutlich vom Server blockiert.');
            }
            $res['ok'] = true;
        } catch (ToolboxException $e) {
            $res['error'] = $e->getMessage();
        }
        Util::writeJson(self::stateFile($st), $res);
        return $res;
    }

    public static function remove(Storage $st, string $root): void
    {
        $crontab = self::bin('crontab');
        $tab     = $crontab !== '' ? self::read($crontab) : null;
        if ($tab === null) {
            throw new ToolboxException('Die Crontab lässt sich auf diesem Server nicht bearbeiten.');
        }
        $new = self::strip($tab, $root);
        $w   = $new === '' ? self::sh(escapeshellarg($crontab) . ' -r') : self::sh(escapeshellarg($crontab) . ' -', $new);
        if (!$w || $w[0] !== 0) {
            throw new ToolboxException('Entfernen abgelehnt.');
        }
        Util::writeJson(self::stateFile($st), ['ok' => false, 'removed' => true, 'when' => time(), 'error' => '']);
    }

    /**
     * Automatisch einrichten, wenn der Zeitplaner gebraucht wird, aber seit 10 Minuten nicht aufgerufen wurde.
     * Nicht im Testshop, nicht nach „Entfernen“ von Hand, fehlgeschlagene Versuche höchstens einmal am Tag.
     */
    public static function ensure(Storage $st, string $root, string $url, bool $needed, int $lastTick, bool $isTestshop): ?array
    {
        if (!$needed || $isTestshop || time() - $lastTick < 600) {
            return null;
        }
        $s = Util::json(self::stateFile($st), []);
        if (!empty($s['removed']) || (!empty($s['when']) && empty($s['ok']) && time() - (int)$s['when'] < self::RETRY)) {
            return null;
        }
        if (!empty($s['ok']) && self::installed($root) === true) {
            return null;   // steht drin – läuft vermutlich gleich bzw. die Adresse ist vom Server aus nicht erreichbar (siehe status)
        }
        return self::install($st, $root, $url);
    }

    /** für die Oberfläche */
    public static function status(Storage $st, string $root, int $lastTick): array
    {
        $s    = Util::json(self::stateFile($st), []);
        $inst = !empty($s['ok']) ? self::installed($root) : false;
        return [
            'installed' => $inst === true,
            'when'      => (int)($s['when'] ?? 0),
            'error'     => (string)($s['error'] ?? ''),
            'removed'   => !empty($s['removed']),
            // eingerichtet, aber nach 3 Minuten noch kein Aufruf -> Adresse vom Server aus nicht erreichbar
            'noTick'    => $inst === true && time() - (int)($s['when'] ?? 0) > 180 && time() - $lastTick > 600,
        ];
    }
}
