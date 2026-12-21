<?php
/* --------------------------------------------------------------
   GX-Toolbox by KeinFabi – Tar.php
   tar.gz schreiben und lesen, in Häppchen und fortsetzbar.
   Kompatibel mit GNU tar (dateien.tar.gz der Shell-Toolbox) – lange Namen
   über PAX- und GNU-LongLink-Einträge.
   -------------------------------------------------------------- */
declare(strict_types=1);

namespace GXModules\KeinFabi\GXToolbox\Engine;

final class Tar
{
    private const CHUNK = 1048576;

    private static function header(string $name, int $size, int $mode, int $mtime, string $type, string $link = ''): string
    {
        $h = str_pad($name, 100, "\0")
             . sprintf("%07o\0", $mode & 07777)
             . sprintf("%07o\0", 0) . sprintf("%07o\0", 0)
             . sprintf("%011o\0", $size)
             . sprintf("%011o\0", max(0, $mtime))
             . '        '
             . $type
             . str_pad($link, 100, "\0")
             . "ustar\0" . '00'
             . str_pad('root', 32, "\0") . str_pad('root', 32, "\0")
             . str_repeat("\0", 16) . str_repeat("\0", 155);
        $h   = str_pad($h, 512, "\0");
        $sum = 0;
        for ($i = 0; $i < 512; $i++) {
            $sum += ord($h[$i]);
        }
        return substr_replace($h, sprintf("%06o\0 ", $sum), 148, 8);
    }

    private static function paxRecord(string $key, string $value): string
    {
        $body = " $key=$value\n";
        $len  = strlen($body) + 1;
        while (strlen((string)$len) + strlen($body) !== $len) {
            $len = strlen((string)$len) + strlen($body);
        }
        return $len . $body;
    }

    /** Header (+ PAX-Header bei langen Namen) für einen Eintrag */
    private static function entryHeaders(string $name, int $size, int $mode, int $mtime, string $type, string $link = ''): string
    {
        $out = '';
        if (strlen($name) > 99 || strlen($link) > 99) {
            $pax = self::paxRecord('path', $name) . ($link !== '' ? self::paxRecord('linkpath', $link) : '');
            $out .= self::header('PaxHeader/' . substr(basename($name), 0, 80), strlen($pax), 0644, $mtime, 'x');
            $out .= str_pad($pax, (int)(ceil(strlen($pax) / 512) * 512), "\0");
            $name = substr($name, 0, 99);
            $link = substr($link, 0, 99);
        }
        return $out . self::header($name, $size, $mode, $mtime, $type, $link);
    }

    /**
     * Schreibt die Einträge aus $listFile (von Walker) nach $gzFile.
     * $st: ['pos'=>int, 'cur'=>?array, 'n'=>int, 'bytes'=>int]
     */
    public static function write(string $root, string $listFile, string $gzFile, array &$st, float $deadline): bool
    {
        $st += ['pos' => 0, 'cur' => null, 'n' => 0, 'bytes' => 0];
        $gz   = gzopen($gzFile, 'ab6');
        $list = fopen($listFile, 'rb');
        fseek($list, $st['pos']);
        try {
            while (microtime(true) < $deadline) {
                if ($st['cur']) {   // laufende (große) Datei fortsetzen
                    $c  = &$st['cur'];
                    $fh = @fopen("$root/{$c['rel']}", 'rb');
                    if ($fh) {
                        fseek($fh, $c['done']);
                    }
                    while ($c['done'] < $c['size'] && microtime(true) < $deadline) {
                        $want = (int)min(self::CHUNK, $c['size'] - $c['done']);
                        $buf  = $fh ? (string)fread($fh, $want) : '';
                        if ($buf === '') {          // Datei wurde kürzer -> mit Nullen auffüllen
                            $buf = str_repeat("\0", $want);
                        }
                        gzwrite($gz, $buf);
                        $c['done']   += strlen($buf);
                        $st['bytes'] += strlen($buf);
                    }
                    if ($fh) {
                        fclose($fh);
                    }
                    if ($c['done'] < $c['size']) {
                        break;          // Frist erreicht, nächstes Mal weiter
                    }
                    $pad = (512 - $c['size'] % 512) % 512;
                    if ($pad) {
                        gzwrite($gz, str_repeat("\0", $pad));
                    }
                    unset($c);
                    $st['cur'] = null;
                    continue;
                }
                $line = fgets($list);
                if ($line === false) {           // fertig: Endmarke
                    gzwrite($gz, str_repeat("\0", 1024));
                    return true;
                }
                $st['pos'] = ftell($list);
                [$type, $rel] = explode("\t", rtrim($line, "\n"), 2);
                $abs = "$root/$rel";
                $st['n']++;
                if ($type === 'd') {
                    $mode = @fileperms($abs) ?: 0755;
                    gzwrite($gz, self::entryHeaders($rel . '/', 0, $mode, (int)@filemtime($abs), '5'));
                } elseif ($type === 'l') {
                    $target = (string)@readlink($abs);
                    gzwrite($gz, self::entryHeaders($rel, 0, 0777, (int)@filemtime($abs), '2', $target));
                } elseif (is_file($abs)) {
                    $size = (int)filesize($abs);
                    gzwrite($gz, self::entryHeaders($rel, $size, (int)fileperms($abs), (int)filemtime($abs), '0'));
                    $st['cur'] = ['rel' => $rel, 'size' => $size, 'done' => 0];
                }
            }
            return false;
        } finally {
            gzclose($gz);
            fclose($list);
        }
    }

    private static function octal(string $field): int
    {
        if ($field !== '' && (ord($field[0]) & 0x80)) {      // GNU base-256 (sehr große Dateien)
            $n = 0;
            for ($i = 1, $l = strlen($field); $i < $l; $i++) {
                $n = $n * 256 + ord($field[$i]);
            }
            return $n;
        }
        return (int)octdec(trim($field, "\0 "));
    }

    private static function safeRel(string $name): ?string
    {
        $name = ltrim(preg_replace('#^\./#', '', $name), '/');
        $name = rtrim($name, '/');
        if ($name === '' || $name === '.') {
            return null;
        }
        foreach (explode('/', $name) as $part) {
            if ($part === '..') {
                return null;
            }
        }
        return $name;
    }

    /**
     * Entpackt $gzFile nach $dest. $accept($type, $rel): bool entscheidet, ob ein Eintrag
     * geschrieben wird (type: d|f|l). $st: ['off'=>int, 'cur'=>?array, 'next'=>[], 'n'=>int]
     */
    public static function extract(string $gzFile, string $dest, array &$st, float $deadline, callable $accept): bool
    {
        $st += ['off' => 0, 'cur' => null, 'next' => [], 'n' => 0, 'bytes' => 0];
        $gz = gzopen($gzFile, 'rb');
        if ($st['off'] > 0) {
            gzseek($gz, $st['off']);
        }
        try {
            while (microtime(true) < $deadline) {
                if ($st['cur']) {
                    $c  = &$st['cur'];
                    $fh = $c['write'] ? fopen("$dest/{$c['rel']}", 'ab') : null;
                    while ($c['remain'] > 0 && microtime(true) < $deadline) {
                        $buf = gzread($gz, (int)min(self::CHUNK, $c['remain']));
                        if ($buf === '' || $buf === false) {
                            throw new ToolboxException('Archiv ist beschädigt oder unvollständig (' . $c['rel'] . ').');
                        }
                        if ($fh) {
                            fwrite($fh, $buf);
                        }
                        $c['remain']  -= strlen($buf);
                        $st['off']    += strlen($buf);
                        $st['bytes']  += strlen($buf);
                    }
                    if ($fh) {
                        fclose($fh);
                    }
                    if ($c['remain'] > 0) {
                        break;
                    }
                    if ($c['pad']) {
                        gzread($gz, $c['pad']);
                        $st['off'] += $c['pad'];
                    }
                    if ($c['write'] && $c['mtime']) {
                        @touch("$dest/{$c['rel']}", $c['mtime']);
                    }
                    unset($c);
                    $st['cur'] = null;
                    continue;
                }
                $h = gzread($gz, 512);
                if ($h === false || strlen($h) < 512 || trim($h, "\0") === '') {
                    return true;   // Ende des Archivs
                }
                $st['off'] += 512;
                $name   = rtrim(substr($h, 0, 100), "\0");
                $prefix = substr($h, 257, 5) === 'ustar' ? rtrim(substr($h, 345, 155), "\0") : '';
                if ($prefix !== '') {
                    $name = $prefix . '/' . $name;
                }
                $size  = self::octal(substr($h, 124, 12));
                $mtime = self::octal(substr($h, 136, 12));
                $mode  = self::octal(substr($h, 100, 8));
                $type  = $h[156];
                $link  = rtrim(substr($h, 157, 100), "\0");
                $pad   = (512 - $size % 512) % 512;

                if (in_array($type, ['x', 'g', 'L', 'K'], true)) {   // Metadaten-Einträge
                    $data = $size ? (string)gzread($gz, $size + $pad) : '';
                    $st['off'] += $size + $pad;
                    $data = substr($data, 0, $size);
                    if ($type === 'x') {
                        while ($data !== '' && preg_match('/^(\d+) /', $data, $m)) {
                            $rec  = substr($data, 0, (int)$m[1]);
                            $data = substr($data, (int)$m[1]);
                            if (preg_match('/^\d+ (path|linkpath)=(.*)\n$/s', $rec, $kv)) {
                                $st['next'][$kv[1]] = $kv[2];
                            }
                        }
                    } elseif ($type === 'L') {
                        $st['next']['path'] = rtrim($data, "\0");
                    } elseif ($type === 'K') {
                        $st['next']['linkpath'] = rtrim($data, "\0");
                    }
                    continue;
                }
                $name = $st['next']['path'] ?? $name;
                $link = $st['next']['linkpath'] ?? $link;
                $st['next'] = [];
                $st['n']++;
                $rel = self::safeRel($name);
                $t   = $type === '5' ? 'd' : ($type === '2' ? 'l' : (in_array($type, ['0', "\0", '7'], true) ? 'f' : ''));
                $write = $rel !== null && $t !== '' && $accept($t, $rel);
                if ($write) {
                    $abs = "$dest/$rel";
                    if ($t === 'd') {
                        Util::mkdirp($abs, 0755);
                        @chmod($abs, $mode & 07777 ?: 0755);
                    } else {
                        Util::mkdirp(dirname($abs), 0755);
                        if (is_link($abs) || is_file($abs)) {
                            @unlink($abs);
                        }
                        if ($t === 'l') {
                            @symlink($link, $abs);
                        } else {
                            file_put_contents($abs, '');
                            @chmod($abs, $mode & 07777 ?: 0644);
                        }
                    }
                }
                if ($size > 0 && $t !== 'd' && $t !== 'l') {
                    $st['cur'] = ['rel' => $rel, 'remain' => $size, 'pad' => $pad, 'write' => $write && $t === 'f',
                                  'mtime' => $mtime];
                } elseif ($size > 0) {
                    gzread($gz, $size + $pad);
                    $st['off'] += $size + $pad;
                } elseif ($write && $t === 'f' && $mtime) {
                    @touch("$dest/$rel", $mtime);
                }
            }
            return false;
        } finally {
            gzclose($gz);
        }
    }
}
