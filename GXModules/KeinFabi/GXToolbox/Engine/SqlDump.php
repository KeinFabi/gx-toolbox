<?php
/* --------------------------------------------------------------
   GX-Toolbox by KeinFabi – SqlDump.php
   Datenbank sichern, kopieren und einspielen – in Häppchen, fortsetzbar.
   Das Format ist mit mysqldump kompatibel (auch "zcat | mysql" geht).
   -------------------------------------------------------------- */
declare(strict_types=1);

namespace GXModules\KeinFabi\GXToolbox\Engine;

final class SqlDump
{
    private const ROWS      = 2000;
    private const STMT_SIZE = 1048576;

    private static function q(string $ident): string
    {
        return '`' . str_replace('`', '``', $ident) . '`';
    }

    /** Spalteninfos für die Wert-Formatierung */
    private static function fieldKinds(\mysqli_result $r): array
    {
        $num  = [MYSQLI_TYPE_TINY, MYSQLI_TYPE_SHORT, MYSQLI_TYPE_LONG, MYSQLI_TYPE_LONGLONG, MYSQLI_TYPE_INT24,
                 MYSQLI_TYPE_YEAR, MYSQLI_TYPE_FLOAT, MYSQLI_TYPE_DOUBLE, MYSQLI_TYPE_DECIMAL, MYSQLI_TYPE_NEWDECIMAL];
        $blob = [MYSQLI_TYPE_TINY_BLOB, MYSQLI_TYPE_BLOB, MYSQLI_TYPE_MEDIUM_BLOB, MYSQLI_TYPE_LONG_BLOB,
                 MYSQLI_TYPE_STRING, MYSQLI_TYPE_VAR_STRING, MYSQLI_TYPE_GEOMETRY];
        $k = [];
        foreach ($r->fetch_fields() as $f) {
            if (in_array($f->type, $num, true)) {
                $k[] = 'n';
            } elseif ($f->type === MYSQLI_TYPE_BIT || ($f->charsetnr === 63 && in_array($f->type, $blob, true))) {
                $k[] = 'b';
            } else {
                $k[] = 's';
            }
        }
        return $k;
    }

    private static function rowSql(Db $db, array $row, array $kinds): string
    {
        $v = [];
        foreach ($row as $i => $x) {
            if ($x === null) {
                $v[] = 'NULL';
            } elseif ($kinds[$i] === 'n') {
                $v[] = $x === '' ? "''" : $x;
            } elseif ($kinds[$i] === 'b') {
                $v[] = $x === '' ? "''" : '0x' . bin2hex($x);
            } else {
                $v[] = "'" . $db->m->real_escape_string($x) . "'";
            }
        }
        return '(' . implode(',', $v) . ')';
    }

    /** Primärschlüssel für schnelles Blättern (nur eine ganzzahlige Spalte) */
    private static function intPk(Db $db, string $t): ?string
    {
        $cols = [];
        $r = $db->q('SHOW KEYS FROM ' . self::q($t) . " WHERE Key_name='PRIMARY'");
        while ($row = $r->fetch_assoc()) {
            $cols[] = $row['Column_name'];
        }
        if (count($cols) !== 1) {
            return null;
        }
        $r   = $db->q('SHOW COLUMNS FROM ' . self::q($t) . ' LIKE ' . $db->s($cols[0]));
        $col = $r->fetch_assoc();
        return $col && preg_match('/int/i', $col['Type']) ? $cols[0] : null;
    }

    /**
     * Liest die nächsten Zeilen einer Tabelle als fertige INSERT-Anweisungen.
     * @return array [statements[], fertig?]
     */
    private static function nextRows(Db $db, string $t, array &$c): array
    {
        if ($c['pk'] !== null) {
            $where = $c['last'] === null ? '' : ' WHERE ' . self::q($c['pk']) . ' > ' . $db->s((string)$c['last']);
            $sql   = 'SELECT * FROM ' . self::q($t) . $where . ' ORDER BY ' . self::q($c['pk']) . ' LIMIT ' . self::ROWS;
        } else {
            $sql = 'SELECT * FROM ' . self::q($t) . ' LIMIT ' . (int)$c['offset'] . ',' . self::ROWS;
        }
        $r     = $db->m->query($sql, MYSQLI_STORE_RESULT);
        $kinds = self::fieldKinds($r);
        $pkIdx = null;
        if ($c['pk'] !== null) {
            foreach ($r->fetch_fields() as $i => $f) {
                if ($f->name === $c['pk']) {
                    $pkIdx = $i;
                }
            }
        }
        $stmts = [];
        $cur   = '';
        $n     = 0;
        $head  = 'INSERT INTO ' . self::q($t) . ' VALUES ';
        while ($row = $r->fetch_row()) {
            $n++;
            $one = self::rowSql($db, $row, $kinds);
            if ($cur !== '' && strlen($cur) + strlen($one) > self::STMT_SIZE) {
                $stmts[] = $cur . ";\n";
                $cur     = '';
            }
            $cur .= ($cur === '' ? $head : ',') . $one;
            if ($pkIdx !== null) {
                $c['last'] = $row[$pkIdx];
            }
        }
        if ($cur !== '') {
            $stmts[] = $cur . ";\n";
        }
        $r->free();
        $c['offset'] += $n;
        $c['rows']   += $n;
        return [$stmts, $n < self::ROWS];
    }

    private static function createSql(Db $db, string $t): string
    {
        $row = $db->q('SHOW CREATE TABLE ' . self::q($t))->fetch_row();
        return 'DROP TABLE IF EXISTS ' . self::q($t) . ";\n" . $row[1] . ";\n\n";
    }

    private static function viewSql(Db $db, string $v): string
    {
        $row = $db->q('SHOW CREATE VIEW ' . self::q($v))->fetch_row();
        $sql = preg_replace('/^CREATE .*?VIEW/s', 'CREATE VIEW', $row[1]);
        return 'DROP VIEW IF EXISTS ' . self::q($v) . ";\n" . $sql . ";\n\n";
    }

    /**
     * Gemeinsamer Ablauf für "in Datei sichern" und "in andere DB kopieren".
     * $emit(string $sql, bool $isCreate) bekommt fertige SQL-Anweisungen.
     * $st: ['init'=>bool, 'tables'=>[], 'views'=>[], 'ti'=>int, 'c'=>?array, 'rowsTotal'=>int]
     */
    private static function walk(Db $db, array &$st, float $deadline, callable $emit, callable $progress): bool
    {
        if (empty($st['init'])) {
            $t  = $db->tables();
            $st = ['init' => true, 'tables' => $t['BASE TABLE'], 'views' => $t['VIEW'], 'ti' => 0, 'c' => null,
                   'rowsTotal' => (int)$db->one('SELECT COALESCE(SUM(TABLE_ROWS),0) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()'),
                   'rowsDone' => 0];
        }
        while (microtime(true) < $deadline) {
            if ($st['ti'] >= count($st['tables'])) {
                foreach ($st['views'] as $v) {
                    $emit(self::viewSql($db, $v), true);
                }
                return true;
            }
            $t = $st['tables'][$st['ti']];
            if ($st['c'] === null) {
                $emit(self::createSql($db, $t), true);
                $st['c'] = ['pk' => self::intPk($db, $t), 'last' => null, 'offset' => 0, 'rows' => 0];
            }
            [$stmts, $done] = self::nextRows($db, $t, $st['c']);
            foreach ($stmts as $s) {
                $emit($s, false);
            }
            $st['rowsDone'] += $st['c']['rows'] - ($st['c']['counted'] ?? 0);
            $st['c']['counted'] = $st['c']['rows'];
            if ($done) {
                $st['ti']++;
                $st['c'] = null;
            }
            $progress($st['ti'], count($st['tables']), $t);
        }
        return false;
    }

    /** Datenbank in eine .sql.gz-Datei sichern */
    public static function dump(Db $db, string $gzFile, array &$st, float $deadline, callable $progress): bool
    {
        $gz = gzopen($gzFile, 'ab6');
        try {
            if (empty($st['init'])) {
                gzwrite($gz, "-- GX-Toolbox Datenbank-Sicherung\n-- Datenbank: {$db->name}\n-- Erstellt: " . date('Y-m-d H:i:s')
                             . "\n\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n");
            }
            $done = self::walk($db, $st, $deadline, static function (string $sql) use ($gz) {
                gzwrite($gz, $sql);
            }, $progress);
            if ($done) {
                gzwrite($gz, "SET FOREIGN_KEY_CHECKS=1;\n-- Dump completed on " . date('Y-m-d H:i:s') . "\n");
            }
            return $done;
        } finally {
            gzclose($gz);
        }
    }

    /** Datenbank direkt in eine andere Datenbank kopieren (Testshop) */
    public static function copy(Db $from, Db $to, array &$st, float $deadline, callable $progress): bool
    {
        $to->q('SET FOREIGN_KEY_CHECKS=0');
        $to->q("SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO'");
        return self::walk($from, $st, $deadline, static function (string $sql, bool $isCreate) use ($to) {
            foreach ($isCreate ? self::split($sql) : [rtrim($sql, ";\n")] as $s) {
                $to->m->query($s);
            }
        }, $progress);
    }

    private static function split(string $sql): array
    {
        $out = [];
        foreach (preg_split("/;\n/", $sql) as $s) {
            if (trim($s) !== '') {
                $out[] = $s;
            }
        }
        return $out;
    }

    /** .gz in eine normale Datei entpacken (fortsetzbar) */
    public static function gunzip(string $gzFile, string $out, array &$st, float $deadline): bool
    {
        $st += ['off' => 0];
        $gz = gzopen($gzFile, 'rb');
        if ($st['off']) {
            gzseek($gz, $st['off']);
        } else {
            file_put_contents($out, '');
        }
        $fh = fopen($out, 'ab');
        try {
            while (!gzeof($gz)) {
                $buf = gzread($gz, 1048576);
                if ($buf === false || $buf === '') {
                    break;
                }
                fwrite($fh, $buf);
                $st['off'] += strlen($buf);
                if (microtime(true) >= $deadline) {
                    return gzeof($gz);
                }
            }
            return true;
        } finally {
            gzclose($gz);
            fclose($fh);
        }
    }

    /**
     * SQL-Datei einspielen (eigene Sicherungen und mysqldump, inkl. DELIMITER).
     * $st: ['pos'=>int, 'delim'=>';', 'buf'=>'', 'n'=>int, 'size'=>int]
     */
    public static function import(Db $db, string $sqlFile, array &$st, float $deadline): bool
    {
        $st += ['pos' => 0, 'delim' => ';', 'buf' => '', 'n' => 0, 'size' => (int)filesize($sqlFile)];
        $db->q('SET FOREIGN_KEY_CHECKS=0');
        $db->q("SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO'");
        $fh = fopen($sqlFile, 'rb');
        fseek($fh, $st['pos']);
        try {
            while (microtime(true) < $deadline) {
                $line = fgets($fh);
                if ($line === false) {
                    if (trim($st['buf']) !== '') {
                        $db->m->query(rtrim(trim($st['buf']), $st['delim']));
                        $st['buf'] = '';
                    }
                    return true;
                }
                $st['pos'] = ftell($fh);
                if ($st['buf'] === '') {
                    $t = trim($line);
                    if ($t === '' || strncmp($t, '--', 2) === 0 || $t[0] === '#') {
                        continue;
                    }
                    if (preg_match('/^DELIMITER\s+(\S+)/i', $t, $m)) {
                        $st['delim'] = $m[1];
                        continue;
                    }
                }
                $st['buf'] .= $line;
                $r = rtrim($line);
                if ($r !== '' && substr($r, -strlen($st['delim'])) === $st['delim']) {
                    $stmt = substr(rtrim($st['buf']), 0, -strlen($st['delim']));
                    $st['buf'] = '';
                    if (trim($stmt) !== '') {
                        $db->m->query($stmt);
                        $st['n']++;
                    }
                }
            }
            return false;
        } finally {
            fclose($fh);
        }
    }
}
