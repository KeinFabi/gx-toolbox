<?php
/* --------------------------------------------------------------
   GX-Toolbox by KeinFabi – Leftovers.php
   Überbleibsel älterer Gambio-Versionen entfernen (gefunden vom Sicherheits-Check).
   Es wird nichts gelöscht, sondern in den Datenordner der Toolbox verschoben – mit Rückgängig.
   Antwortet der Shop danach mit einem Fehler, kommen die Dateien automatisch zurück.
   -------------------------------------------------------------- */
declare(strict_types=1);

namespace GXModules\KeinFabi\GXToolbox\Engine;

final class Leftovers
{
    private const SUFFIX = '.weg';   // damit im Ablageordner nichts als PHP ausführbar ist

    private static function dir(Storage $st): string
    {
        return $st->dataDir . '/leftovers';
    }

    /** abgelegte Pakete, neueste zuerst */
    public static function sets(Storage $st): array
    {
        $out = [];
        foreach (glob(self::dir($st) . '/*/liste.json') ?: [] as $f) {
            $j     = Util::json($f, []);
            $out[] = ['id' => basename(dirname($f)), 'date' => (string)($j['date'] ?? ''), 'count' => count((array)($j['files'] ?? []))];
        }
        usort($out, static fn($a, $b) => strcmp($b['id'], $a['id']));
        return $out;
    }

    private static function setDir(Storage $st, string $id): string
    {
        $d = self::dir($st) . '/' . $id;
        if (!preg_match('/^\d{8}-\d{6}$/', $id) || !is_file("$d/liste.json")) {
            throw new ToolboxException('Diese Ablage gibt es nicht (mehr).');
        }
        return $d;
    }

    private static function safeRel(string $rel): bool
    {
        return $rel !== '' && $rel[0] !== '/' && !preg_match('#(^|/)\.\.(/|$)|\\\\|\0#', $rel);
    }

    /** Statuscodes von Startseite und Admin-Anmeldung */
    private static function probe(Shop $shop): array
    {
        $base = rtrim($shop->url, '/');
        return [Util::http($base . '/', 30)[0], Util::http($base . '/login_admin.php', 30)[0]];
    }

    public static function remove(Storage $st, Shop $shop): string
    {
        $r = Integrity::last($st);
        if (!$r || !isset($r['leftover'])) {
            throw new ToolboxException('Bitte zuerst den Sicherheits-Check neu starten.');
        }
        if (time() - (int)$r['ts'] > 86400 || $r['version'] !== 'v' . ltrim($shop->version(), 'vV')) {
            throw new ToolboxException('Das Ergebnis ist älter als ein Tag oder von einer anderen Gambio-Version – bitte den Sicherheits-Check neu starten.');
        }
        if (!$r['leftover']) {
            throw new ToolboxException('Es gibt nichts zu entfernen.');
        }
        $before = self::probe($shop);
        $id     = date('Ymd-His');
        $dir    = self::dir($st) . '/' . $id;
        Util::mkdirp($dir);
        // Liste VOR dem Verschieben schreiben: bricht etwas ab, funktioniert „Rückgängig“ trotzdem
        $all = array_keys($r['leftover']);
        Util::writeJson("$dir/liste.json", ['date' => date('d.m.Y H:i'), 'version' => $r['version'], 'files' => $all]);
        $moved = [];
        $skip  = 0;
        $bad   = [];
        foreach ($r['leftover'] as $rel => $x) {
            $abs = $shop->root . '/' . $rel;
            // Inhalt muss noch genau dem geprüften Original entsprechen, sonst bleibt sie samt allem, was sie braucht
            if (!self::safeRel((string)$rel) || is_link($abs) || !is_file($abs) || !is_writable(dirname($abs))
                || Integrity::codeHash((string)@file_get_contents($abs)) !== $x['code']) {
                $bad[$rel] = true;
            }
        }
        for ($todo = array_keys($bad); $todo;) {
            foreach ($r['leftover'][array_pop($todo)]['needs'] ?? [] as $o) {
                if (!isset($bad[$o])) {
                    $bad[$o] = true;
                    $todo[]  = $o;
                }
            }
        }
        foreach ($r['leftover'] as $rel => $x) {
            if (isset($bad[$rel])) {
                $skip++;
                continue;
            }
            $to = "$dir/files/$rel" . self::SUFFIX;
            Util::mkdirp(dirname($to));
            if (!@rename($shop->root . '/' . $rel, $to)) {
                self::undo($st, $shop, $id);
                throw new ToolboxException("„{$rel}“ ließ sich nicht verschieben. Alle Dateien wurden zurückgelegt, es wurde nichts verändert.");
            }
            $moved[] = $rel;
        }
        if (!$moved) {
            self::rmTree($dir);
            throw new ToolboxException('Keine Datei ließ sich verschieben – der Webserver darf diese Ordner nicht ändern. Es wurde nichts verändert.');
        }
        Util::writeJson("$dir/liste.json", ['date' => date('d.m.Y H:i'), 'version' => $r['version'], 'files' => $moved]);
        Util::clearModuleCaches($shop->root);
        $after = self::probe($shop);
        foreach ($after as $i => $c) {
            if ($before[$i] > 0 && $before[$i] < 500 && ($c === 0 || $c >= 500)) {
                self::undo($st, $shop, $id);
                throw new ToolboxException("Der Shop antwortete danach mit einem Fehler (HTTP $c). Alle Dateien wurden automatisch zurückgelegt.");
            }
        }
        $r['leftover'] = array_diff_key($r['leftover'], array_flip($moved));
        Util::writeJson(Integrity::resultFile($st), $r);
        $tested = $before[0] > 0 && $before[0] < 400 ? ' Startseite und Admin-Anmeldung antworten weiterhin.'
                                                     : ' Der Shop ließ sich vom Server aus nicht testen – bitte kurz selbst ansehen.';
        return count($moved) . ' Dateien entfernt und zur Sicherheit aufgehoben.' . $tested
               . ($skip ? " $skip Dateien blieben liegen (keine Schreibrechte, inzwischen geändert oder von so einer Datei gebraucht)." : '');
    }

    public static function undo(Storage $st, Shop $shop, string $id): string
    {
        $dir  = self::setDir($st, $id);
        $j    = Util::json("$dir/liste.json", []);
        $n    = 0;
        $fail = [];
        foreach ((array)($j['files'] ?? []) as $rel) {
            $from = "$dir/files/$rel" . self::SUFFIX;
            $to   = $shop->root . '/' . $rel;
            if (!self::safeRel((string)$rel) || !is_file($from)) {
                continue;
            }
            if (!is_dir(dirname($to))) {
                @mkdir(dirname($to), 0755, true);
            }
            if (!file_exists($to) && @rename($from, $to)) {
                $n++;
            } else {
                $fail[] = $rel;
            }
        }
        Util::clearModuleCaches($shop->root);
        if ($fail) {
            Util::writeJson("$dir/liste.json", ['files' => $fail] + $j);
            throw new ToolboxException("$n Dateien zurückgelegt, " . count($fail) . ' nicht (am Ziel liegt schon eine Datei oder keine Schreibrechte) – sie bleiben aufgehoben.');
        }
        self::rmTree($dir);
        return "$n Dateien zurückgelegt.";
    }

    public static function purge(Storage $st, string $id): string
    {
        self::rmTree(self::setDir($st, $id));
        return 'Endgültig gelöscht.';
    }

    private static function rmTree(string $dir): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }
}
