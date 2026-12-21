<?php
/* --------------------------------------------------------------
   GX-Toolbox by KeinFabi – Extras.php
   Kleine Helfer für den Reiter „Zusatzfunktionen“:
   Wartungsmodus, Cache aufwärmen, Datenbank optimieren, Fehlerprotokolle ansehen, Systeminfo für den Support.
   -------------------------------------------------------------- */
declare(strict_types=1);

namespace GXModules\KeinFabi\GXToolbox\Engine;

final class Extras
{
    // ------------------------------------------------------------------ Wartungsmodus
    public static function isOffline(Db $db): bool
    {
        return (string)$db->conf('gm_configuration/GM_SHOP_OFFLINE') === 'checked';
    }

    public static function setOffline(Db $db, bool $off): void
    {
        $db->setConf('gm_configuration/GM_SHOP_OFFLINE', $off ? 'checked' : '');
    }

    // ------------------------------------------------------------------ Cache aufwärmen
    /** Startseite und die dort verlinkten Shop-Seiten einmal aufrufen, damit Gambio den Cache neu aufbaut */
    public static function warm(Shop $shop, float $deadline): array
    {
        $base = rtrim($shop->url, '/');
        [$code, $html, $final] = self::get($base . '/', 30);
        if ($final !== '') {
            $base = rtrim((string)preg_replace('#^(https?://[^/]+).*$#', '$1', $final), '/');
        }
        if ($code === 401) {
            return ['pages' => 0, 'text' => 'Der Shop hat einen Verzeichnisschutz (Testshop) – Aufwärmen nicht möglich, ist hier aber auch nicht nötig.'];
        }
        if ($code === 0 || $code >= 500) {
            throw new ToolboxException("Startseite antwortet mit HTTP $code.");
        }
        $host  = (string)parse_url($base, PHP_URL_HOST);
        $links = [];
        if (preg_match_all('/<a\s[^>]*href="([^"#]+)"/i', $html, $m)) {
            foreach ($m[1] as $h) {
                $h = html_entity_decode($h);
                if (strpos($h, '//') === 0) {
                    $h = 'https:' . $h;
                } elseif ($h[0] === '/') {
                    $h = (string)preg_replace('#^(https?://[^/]+).*$#', '$1', $base) . $h;
                } elseif (!preg_match('#^https?://#i', $h)) {
                    continue;
                }
                // nur eigene Seiten, keine Aktionen (Warenkorb, Login, Sprache …)
                if (parse_url($h, PHP_URL_HOST) !== $host
                    || preg_match('/(logoff|login|account|shopping_cart|checkout|wish|action=|language=|currency=|\.(jpe?g|png|gif|webp|pdf|zip)$)/i', $h)) {
                    continue;
                }
                $links[$h] = true;
            }
        }
        $n = 1;
        $ms = [];
        foreach (array_slice(array_keys($links), 0, 25) as $u) {
            if (microtime(true) > $deadline) {
                break;
            }
            $t0 = microtime(true);
            self::get($u, 20);
            $ms[] = (int)((microtime(true) - $t0) * 1000);
            $n++;
        }
        return ['pages' => $n, 'text' => "$n Seiten aufgerufen" . ($ms ? ' (Ø ' . (int)(array_sum($ms) / count($ms)) . ' ms je Seite)' : '') . ' – der Cache ist aufgewärmt.'];
    }

    /** GET mit Weiterleitungen -> [code, body, letzte Adresse] */
    private static function get(string $url, int $timeout): array
    {
        $ctx  = stream_context_create(['http' => ['timeout' => $timeout, 'ignore_errors' => true, 'follow_location' => 1, 'max_redirects' => 5,
                                                  'header' => "User-Agent: GX-Toolbox (Cache aufwärmen)\r\n"],
                                       'ssl'  => ['verify_peer' => false, 'verify_peer_name' => false]]);
        $body = @file_get_contents($url, false, $ctx);
        $code = 0;
        $last = '';
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) {
                $code = (int)$m[1];
            } elseif (preg_match('#^Location:\s*(\S+)#i', $h, $m) && preg_match('#^https?://#i', $m[1])) {
                $last = $m[1];
            }
        }
        return [$code, $body === false ? '' : $body, $last];
    }

    // ------------------------------------------------------------------ Datenbank optimieren
    /** Tabellen mit ungenutztem Platz (Data_free) */
    public static function dbScan(Db $db): array
    {
        $rows  = $db->rows('SHOW TABLE STATUS');
        $list  = [];
        $total = 0;
        $size  = 0;
        foreach ($rows as $r) {
            $free = (int)($r['Data_free'] ?? 0);
            $len  = (int)($r['Data_length'] ?? 0) + (int)($r['Index_length'] ?? 0);
            $size += $len;
            // InnoDB meldet bei gemeinsamer Tablespace-Datei für alle Tabellen denselben Wert – dann nur große Lücken relativ zur Tabelle zählen
            if ($free >= 1048576 && $free > $len * 0.1) {
                $list[] = ['table' => $r['Name'], 'free' => $free, 'freeText' => Util::hsize((float)$free), 'size' => $len,
                           'sizeText' => Util::hsize((float)$len), 'engine' => (string)$r['Engine']];
                $total += $free;
            }
        }
        usort($list, static fn($a, $b) => $b['free'] <=> $a['free']);
        return ['tables' => $list, 'total' => $total, 'totalText' => Util::hsize((float)$total), 'dbSize' => Util::hsize((float)$size)];
    }

    public static function dbOptimize(Db $db, string $table): string
    {
        $names = $db->col('SHOW TABLES');
        if (!in_array($table, $names, true)) {
            throw new ToolboxException('Unbekannte Tabelle.');
        }
        $before = (int)($db->rows('SHOW TABLE STATUS LIKE ' . $db->s($table))[0]['Data_free'] ?? 0);
        $db->rows('OPTIMIZE TABLE `' . str_replace('`', '', $table) . '`');
        $after = (int)($db->rows('SHOW TABLE STATUS LIKE ' . $db->s($table))[0]['Data_free'] ?? 0);
        return "$table: " . Util::hsize((float)max(0, $before - $after)) . ' freigegeben';
    }

    // ------------------------------------------------------------------ Protokolle
    private static function logDir(string $root): string
    {
        return $root . '/logs';
    }

    public static function logs(string $root): array
    {
        $d = self::logDir($root);
        if (!is_dir($d)) {
            return [];
        }
        $out = [];
        $it  = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($d, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile() && preg_match('/\.(log|txt)$/i', $f->getFilename())) {
                $out[] = ['name' => substr($f->getPathname(), strlen($d) + 1), 'mtime' => $f->getMTime(),
                          'date' => date('d.m.Y H:i', $f->getMTime()), 'size' => Util::hsize((float)$f->getSize()),
                          'error' => (bool)preg_match('/error|exception|fatal/i', $f->getFilename())];
            }
        }
        usort($out, static fn($a, $b) => $b['mtime'] <=> $a['mtime']);
        return array_slice($out, 0, 20);
    }

    /** letzte Zeilen eines Protokolls (nur Dateien innerhalb von logs/) */
    public static function tail(string $root, string $name, int $lines = 300): string
    {
        $d    = realpath(self::logDir($root));
        $file = realpath(self::logDir($root) . '/' . $name);
        if (!$d || !$file || strncmp($file, $d . '/', strlen($d) + 1) !== 0 || !is_file($file)) {
            throw new ToolboxException('Protokoll nicht gefunden.');
        }
        $size = filesize($file);
        $fh   = fopen($file, 'rb');
        fseek($fh, max(0, $size - 262144));
        $data = (string)stream_get_contents($fh);
        fclose($fh);
        $arr = explode("\n", rtrim($data));
        if ($size > 262144) {
            array_shift($arr);   // angeschnittene erste Zeile
        }
        return implode("\n", array_slice($arr, -$lines));
    }

    // ------------------------------------------------------------------ Systeminfo
    public static function systemInfo(Shop $shop, Storage $st, string $toolboxVersion): string
    {
        $db   = $shop->connect();
        $ext  = ['curl', 'gd', 'imagick', 'intl', 'mbstring', 'mysqli', 'openssl', 'soap', 'sodium', 'xml', 'zip', 'zlib', 'opcache', 'apcu'];
        $have = array_values(array_filter($ext, 'extension_loaded'));
        $miss = array_values(array_diff($ext, $have));
        $mods = [];
        foreach (glob($shop->root . '/GXModules/*/*', GLOB_ONLYDIR) ?: [] as $m) {
            if (strpos($m, '/GXModules/Gambio/') === false) {
                $mods[] = substr($m, strlen($shop->root . '/GXModules/'));
            }
        }
        $pay = array_filter(explode(';', (string)$db->conf('configuration/MODULE_PAYMENT_INSTALLED')));
        $lines = [
            'Gambio'          => $shop->version(),
            'GX-Toolbox'      => $toolboxVersion,
            'PHP'             => PHP_VERSION . ' (' . PHP_SAPI . ')',
            'Datenbank'       => (string)$db->one('SELECT VERSION()'),
            'Webserver'       => (string)($_SERVER['SERVER_SOFTWARE'] ?? '?'),
            'Betriebssystem'  => PHP_OS_FAMILY . ' ' . php_uname('r'),
            'memory_limit'    => (string)ini_get('memory_limit'),
            'max_execution_time' => (string)ini_get('max_execution_time'),
            'upload_max_filesize' => ini_get('upload_max_filesize') . ' / post_max_size ' . ini_get('post_max_size'),
            'max_input_vars'  => (string)ini_get('max_input_vars'),
            'Erweiterungen'   => implode(', ', $have) . ($miss ? ' – fehlen: ' . implode(', ', $miss) : ''),
            'Speicher frei'   => Util::hsize((float)@disk_free_space($shop->root)),
            'Shop offline'    => self::isOffline($db) ? 'ja' : 'nein',
            'Zahlungsarten'   => implode(', ', array_map(static fn($p) => preg_replace('/\.php$/', '', $p), $pay)) ?: '–',
            'Zusatzmodule'    => $mods ? implode(', ', $mods) : '–',
            'Zeitzone'        => date_default_timezone_get() . ' (jetzt ' . date('d.m.Y H:i') . ')',
        ];
        $out = "Systeminfo (GX-Toolbox) – Stand " . date('d.m.Y H:i') . "\n" . str_repeat('-', 60) . "\n";
        foreach ($lines as $k => $v) {
            $out .= str_pad($k, 22) . $v . "\n";
        }
        return $out;
    }
}
