<?php
/* --------------------------------------------------------------
   GX-Toolbox by KeinFabi – Db.php
   Schlanke mysqli-Hülle (unabhängig von Gambio).
   -------------------------------------------------------------- */
declare(strict_types=1);

namespace GXModules\KeinFabi\GXToolbox\Engine;

final class Db
{
    public \mysqli $m;
    public string  $name;

    public function __construct(string $host, string $user, string $pass, string $name)
    {
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $port = null;
        $sock = null;
        if (strpos($host, ':') !== false) {
            [$host, $rest] = explode(':', $host, 2);
            ctype_digit($rest) ? $port = (int)$rest : $sock = $rest;
        }
        try {
            $this->m = new \mysqli($host, $user, $pass, $name, $port, $sock);
        } catch (\mysqli_sql_exception $e) {
            throw new ToolboxException("Keine Verbindung zur Datenbank '{$name}' ({$user}@{$host}): " . $e->getMessage());
        }
        $this->m->set_charset('utf8mb4');
        $this->m->query("SET SESSION sql_mode = ''");
        $this->name = $name;
    }

    public function q(string $sql)
    {
        return $this->m->query($sql);
    }

    public function one(string $sql)
    {
        $r = $this->m->query($sql);
        $row = $r ? $r->fetch_row() : null;
        return $row[0] ?? null;
    }

    public function m(): \mysqli
    {
        return $this->m;
    }

    /** alle Zeilen als assoziative Arrays */
    public function rows(string $sql): array
    {
        $r   = $this->q($sql);
        $out = [];
        while ($row = $r->fetch_assoc()) {
            $out[] = $row;
        }
        return $out;
    }

    public function col(string $sql): array
    {
        $out = [];
        $r = $this->m->query($sql);
        while ($row = $r->fetch_row()) {
            $out[] = $row[0];
        }
        return $out;
    }

    public function s(?string $v): string
    {
        return $v === null ? 'NULL' : "'" . $this->m->real_escape_string($v) . "'";
    }

    public function conf(string $key): ?string
    {
        try {
            $v = $this->one("SELECT `value` FROM gx_configurations WHERE `key`=" . $this->s($key));
            return $v === null ? null : (string)$v;
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function setConf(string $key, string $value): void
    {
        $this->q("UPDATE gx_configurations SET `value`=" . $this->s($value) . " WHERE `key`=" . $this->s($key));
    }

    /** Wert setzen und Eintrag bei Bedarf anlegen */
    public function putConf(string $key, string $value): void
    {
        $this->q("DELETE FROM gx_configurations WHERE `key`=" . $this->s($key));
        $this->q("INSERT INTO gx_configurations (`key`,`value`) VALUES (" . $this->s($key) . ',' . $this->s($value) . ')');
    }

    /** Basistabellen und Views der Datenbank */
    public function tables(): array
    {
        $t = ['BASE TABLE' => [], 'VIEW' => []];
        $r = $this->m->query('SHOW FULL TABLES');
        while ($row = $r->fetch_row()) {
            $t[$row[1] === 'VIEW' ? 'VIEW' : 'BASE TABLE'][] = $row[0];
        }
        return $t;
    }

    public function size(): int
    {
        return (int)$this->one("SELECT COALESCE(SUM(data_length+index_length),0) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()");
    }

    public function dropAll(): void
    {
        $t = $this->tables();
        $this->q('SET FOREIGN_KEY_CHECKS=0');
        foreach ($t['VIEW'] as $v) {
            $this->q("DROP VIEW IF EXISTS `" . str_replace('`', '``', $v) . "`");
        }
        foreach ($t['BASE TABLE'] as $b) {
            $this->q("DROP TABLE IF EXISTS `" . str_replace('`', '``', $b) . "`");
        }
        $this->q('SET FOREIGN_KEY_CHECKS=1');
    }

    /** "@@hostname:@@port/DB" – um festzustellen, ob zwei Zugänge dieselbe DB meinen */
    public function identity(): string
    {
        return (string)$this->one("SELECT CONCAT(@@hostname,':',@@port,'/',DATABASE())");
    }
}
