<?php
/* --------------------------------------------------------------
   GX-Toolbox by KeinFabi – Backups.php
   Backups auflisten, prüfen, löschen, aufräumen (Aufbewahrung).
   Gleiches Format wie die Shell-Toolbox:
     <Ordner>/<JJJJ-MM-TT_HHMMSS>_<voll|db|dateien>_<manuell|auto|vor-wiederherstellung>/
       datenbank.sql.gz  dateien.tar.gz  info.txt  SHA256SUMS  .komplett
   -------------------------------------------------------------- */
declare(strict_types=1);

namespace GXModules\KeinFabi\GXToolbox\Engine;

final class Backups
{
    public const NAME_RE = '/^(\d{4}-\d{2}-\d{2})_(\d{6})_(voll|db|dateien)_([a-z-]+)$/';

    public static function list(string $dir): array
    {
        $out = [];
        foreach (glob($dir . '/20??-??-??_*', GLOB_ONLYDIR) ?: [] as $d) {
            $name = basename($d);
            if (!preg_match(self::NAME_RE, $name, $m)) {
                continue;
            }
            $size = 0;
            foreach (glob("$d/*") ?: [] as $f) {
                $size += (int)@filesize($f);
            }
            $info = self::info($d);
            $out[] = [
                'name'     => $name,
                'date'     => $m[1] . ' ' . substr($m[2], 0, 2) . ':' . substr($m[2], 2, 2),
                'ts'       => (int)strtotime($m[1] . ' ' . substr($m[2], 0, 2) . ':' . substr($m[2], 2, 2) . ':' . substr($m[2], 4, 2)),
                'type'     => $m[3],
                'trigger'  => $m[4],
                'complete' => is_file("$d/.komplett"),
                'size'     => $size,
                'sizeText' => Util::hsize($size),
                'version'  => $info['Gambio-Version'] ?? '',
                'hasDb'    => is_file("$d/datenbank.sql.gz"),
                'hasFiles' => is_file("$d/dateien.tar.gz"),
            ];
        }
        usort($out, static fn($a, $b) => strcmp($b['name'], $a['name']));
        return $out;
    }

    public static function path(string $dir, string $name): string
    {
        if (!preg_match(self::NAME_RE, $name)) {
            throw new ToolboxException('Ungültiger Backup-Name');
        }
        $p = "$dir/$name";
        if (!is_dir($p)) {
            throw new ToolboxException('Backup nicht gefunden');
        }
        return $p;
    }

    public static function info(string $d): array
    {
        $out = [];
        foreach (@file("$d/info.txt", FILE_IGNORE_NEW_LINES) ?: [] as $l) {
            if (preg_match('/^([^:]+):\s*(.*)$/', $l, $m)) {
                $out[trim($m[1])] = $m[2];
            }
        }
        return $out;
    }

    public static function delete(string $d): void
    {
        foreach (glob("$d/{,.}*", GLOB_BRACE) ?: [] as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
        @rmdir($d);
    }

    /**
     * Prüfsummen + Lesbarkeit prüfen, in Häppchen. $st: ['files'=>[], 'i'=>0, 'off'=>0, 'ctx'=>?string, 'sums'=>[]]
     * @return bool fertig (Ergebnis in $st['ok'], $st['msg'])
     */
    public static function verify(string $d, array &$st, float $deadline): bool
    {
        if (empty($st['init'])) {
            $st = ['init' => true, 'i' => 0, 'off' => 0, 'ctx' => null, 'ok' => true, 'msg' => 'in Ordnung', 'sums' => []];
            if (!is_file("$d/.komplett")) {
                $st['ok']  = false;
                $st['msg'] = 'unvollständig (abgebrochen)';
                return true;
            }
            foreach (@file("$d/SHA256SUMS", FILE_IGNORE_NEW_LINES) ?: [] as $l) {
                if (preg_match('/^([0-9a-f]{64})\s+\*?(.+)$/', $l, $m)) {
                    $st['sums'][] = [$m[2], $m[1]];
                }
            }
            if (!$st['sums']) {
                $st['ok']  = false;
                $st['msg'] = 'Prüfsummen fehlen';
                return true;
            }
        }
        while ($st['i'] < count($st['sums'])) {
            [$file, $want] = $st['sums'][$st['i']];
            $path = "$d/" . basename($file);
            if (!is_file($path)) {
                $st['ok']  = false;
                $st['msg'] = "$file fehlt";
                return true;
            }
            $ctx = $st['ctx'] ? unserialize(base64_decode($st['ctx']), ['allowed_classes' => [\HashContext::class]]) : hash_init('sha256');
            $fh  = fopen($path, 'rb');
            fseek($fh, $st['off']);
            while (!feof($fh)) {
                $buf = fread($fh, 4194304);
                hash_update($ctx, $buf);
                $st['off'] += strlen($buf);
                if (microtime(true) >= $deadline && !feof($fh)) {
                    fclose($fh);
                    $st['ctx'] = base64_encode(serialize($ctx));   // Binärdaten JSON-sicher ablegen
                    return false;
                }
            }
            fclose($fh);
            if (hash_final($ctx) !== $want) {
                $st['ok']  = false;
                $st['msg'] = "$file ist beschädigt (Prüfsumme falsch)";
                return true;
            }
            $st['i']++;
            $st['off'] = 0;
            $st['ctx'] = null;
        }
        return true;
    }

    /** Aufbewahrung nach Großvater-Vater-Sohn – nur automatische Backups */
    public static function prune(string $dir, array $auto, ?string $keepName = null): array
    {
        $removed = [];
        $now     = time();
        $list    = self::list($dir);
        foreach ($list as $b) {       // abgebrochene Läufe nach einem Tag wegräumen
            if (!$b['complete'] && $b['name'] !== $keepName && $now - (int)@filemtime("$dir/{$b['name']}") > 86400) {
                self::delete("$dir/{$b['name']}");
                $removed[] = $b['name'] . ' (unvollständig)';
            }
        }
        $full = array_values(array_filter($list, static fn($b) => $b['type'] === 'voll' && $b['trigger'] === 'auto' && $b['complete']));
        $keep = [];
        if ($full) {
            $keep[$full[0]['name']] = true;
        }
        $seen = ['d' => [], 'w' => [], 'm' => []];
        $lim  = ['d' => (int)$auto['keepDaily'], 'w' => (int)$auto['keepWeekly'], 'm' => (int)$auto['keepMonthly']];
        foreach ($full as $b) {
            $keys = ['d' => date('Y-m-d', $b['ts']), 'w' => date('o-W', $b['ts']), 'm' => date('Y-m', $b['ts'])];
            foreach ($keys as $k => $v) {
                if (!isset($seen[$k][$v]) && count($seen[$k]) < $lim[$k]) {
                    $seen[$k][$v]       = true;
                    $keep[$b['name']]   = true;
                }
            }
        }
        foreach ($full as $b) {
            if (empty($keep[$b['name']])) {
                self::delete("$dir/{$b['name']}");
                $removed[] = $b['name'];
            }
        }
        foreach ($list as $b) {
            if ($b['type'] === 'db' && $b['trigger'] === 'auto' && $now - $b['ts'] > (int)$auto['keepDbHours'] * 3600) {
                self::delete("$dir/{$b['name']}");
                $removed[] = $b['name'];
            }
        }
        return $removed;
    }

    public static function setStatus(string $dir, string $status, string $text): void
    {
        @file_put_contents("$dir/.status", "$status\t" . time() . "\t$text\n");
    }

    public static function status(string $dir): ?array
    {
        $l = @file_get_contents("$dir/.status");
        if (!$l) {
            return null;
        }
        $p = explode("\t", trim($l), 3);
        return ['status' => $p[0] ?? '', 'ts' => (int)($p[1] ?? 0), 'text' => $p[2] ?? ''];
    }
}
