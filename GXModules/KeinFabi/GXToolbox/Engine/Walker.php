<?php
/* --------------------------------------------------------------
   GX-Toolbox by KeinFabi – Walker.php
   Durchläuft einen Ordnerbaum in Häppchen und schreibt eine Liste
   ("d|f|l <TAB> relativer Pfad") – fortsetzbar über mehrere Aufrufe.
   -------------------------------------------------------------- */
declare(strict_types=1);

namespace GXModules\KeinFabi\GXToolbox\Engine;

final class Walker
{
    /**
     * @param array  $st       Zustand (wird fortgeschrieben): ['stack'=>[], 'started'=>bool, 'count'=>int, 'bytes'=>int]
     * @param array  $exclude  relative Pfade, die samt Inhalt ausgelassen werden
     * @param array  $emptyDirs relative Ordner, deren INHALT ausgelassen wird (Ordner selbst bleibt), z.B. cache
     * @return bool fertig?
     */
    public static function walk(string $root, string $listFile, array &$st, array $exclude, array $emptyDirs, float $deadline): bool
    {
        if (empty($st['started'])) {
            $st = ['started' => true, 'stack' => [''], 'count' => 0, 'bytes' => 0];
            file_put_contents($listFile, '');
        }
        $out = fopen($listFile, 'ab');
        while ($st['stack'] && microtime(true) < $deadline) {
            $rel = array_pop($st['stack']);
            $abs = $rel === '' ? $root : "$root/$rel";
            $dh  = @opendir($abs);
            if (!$dh) {
                continue;
            }
            $subdirs = [];
            while (($e = readdir($dh)) !== false) {
                if ($e === '.' || $e === '..') {
                    continue;
                }
                $r = $rel === '' ? $e : "$rel/$e";
                if (Util::inPrefixes($r, $exclude)) {
                    continue;
                }
                $a = "$root/$r";
                if (is_link($a)) {
                    fwrite($out, "l\t$r\n");
                } elseif (is_dir($a)) {
                    fwrite($out, "d\t$r\n");
                    if (!in_array($r, $emptyDirs, true)) {
                        $subdirs[] = $r;
                    }
                } elseif (is_file($a)) {
                    fwrite($out, "f\t$r\n");
                    $st['bytes'] += (int)@filesize($a);
                }
                $st['count']++;
            }
            closedir($dh);
            rsort($subdirs);
            foreach ($subdirs as $s) {
                $st['stack'][] = $s;
            }
        }
        fclose($out);
        return !$st['stack'];
    }

    /**
     * Löscht einen Ordnerbaum in Häppchen (Inhalt; den Ordner selbst nur mit $self).
     * $keep: relative Pfade, die erhalten bleiben (samt Inhalt).
     */
    public static function delete(string $root, array &$st, array $keep, float $deadline, bool $self = false): bool
    {
        if (!is_dir($root)) {
            return true;
        }
        if (empty($st['started'])) {
            $st = ['started' => true, 'stack' => [['', false]], 'count' => 0];
        }
        while ($st['stack'] && microtime(true) < $deadline) {
            [$rel, $visited] = array_pop($st['stack']);
            $abs = $rel === '' ? $root : "$root/$rel";
            if ($visited) {
                if ($rel !== '' || $self) {
                    @rmdir($abs);   // klappt nicht, wenn darin etwas behalten wurde – gewollt
                }
                continue;
            }
            $st['stack'][] = [$rel, true];
            foreach (@scandir($abs) ?: [] as $e) {
                if ($e === '.' || $e === '..') {
                    continue;
                }
                $r = $rel === '' ? $e : "$rel/$e";
                if (Util::inPrefixes($r, $keep)) {
                    continue;
                }
                $a = "$root/$r";
                if (is_dir($a) && !is_link($a)) {
                    $st['stack'][] = [$r, false];
                } else {
                    @unlink($a);
                    $st['count']++;
                }
            }
        }
        return !$st['stack'];
    }
}
