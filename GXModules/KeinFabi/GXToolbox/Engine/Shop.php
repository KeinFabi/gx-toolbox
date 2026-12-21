<?php
/* --------------------------------------------------------------
   GX-Toolbox by KeinFabi – Shop.php
   Liest Pfade, Domain und Datenbankzugang eines Gambio-Shops aus seinen
   configure-Dateien. Läuft OHNE Gambio (auch während einer Wiederherstellung).
   -------------------------------------------------------------- */
declare(strict_types=1);

namespace GXModules\KeinFabi\GXToolbox\Engine;

final class Shop
{
    public string $root;
    public string $url = '';
    public string $host = '';
    public array  $db = ['host' => '', 'user' => '', 'pass' => '', 'name' => ''];

    public function __construct(string $root)
    {
        $real = realpath($root);
        if ($real === false || !is_file($real . '/includes/configure.php')) {
            throw new ToolboxException("In {$root} liegt kein Gambio-Shop (includes/configure.php fehlt).");
        }
        $this->root = $real;
        $cfg        = (string)file_get_contents($real . '/includes/configure.php');
        $this->db   = self::readDb($cfg);
        $this->url  = self::readUrl($cfg) . self::webPath($real, $cfg);
        $this->host = (string)parse_url($this->url, PHP_URL_HOST);
        if ($port = parse_url($this->url, PHP_URL_PORT)) {
            $this->host .= ':' . $port;
        }
    }

    /** Zugang aus define_database(...) (GX v26, mit // Kommentaren) oder define('DB_...') */
    public static function readDb(string $cfg): array
    {
        $q   = '(["\'])((?:\\\\.|(?!\1).)*)\1';
        $sep = '\s*,(?:[ \t]*\/\/[^\n]*)?\s*';
        if (preg_match('/^\s*define_database\(\s*' . $q . $sep . $q . $sep . $q . $sep . $q . '/ms', $cfg, $m)) {
            $u = static fn(string $s): string => preg_replace('/\\\\([\'\\\\])/', '$1', $s);
            return ['host' => $u($m[2]), 'user' => $u($m[4]), 'pass' => $u($m[6]), 'name' => $u($m[8])];
        }
        $out = [];
        foreach (['host' => 'DB_SERVER', 'user' => 'DB_SERVER_USERNAME', 'pass' => 'DB_SERVER_PASSWORD', 'name' => 'DB_DATABASE'] as $k => $c) {
            $out[$k] = preg_match('/^\s*define\(\s*["\']' . $c . '["\']\s*,\s*["\'](.*?)["\']\s*\)/m', $cfg, $m) ? $m[1] : '';
        }
        return $out;
    }

    /**
     * Unterordner des Shops unter der Domain ("/testshop" oder ""). Gambio berechnet DIR_WS_CATALOG
     * zur Laufzeit aus DOCUMENT_ROOT; der Installer schreibt den Document-Root zusätzlich als
     * Rückfallwert ($t_document_root = '...') in die configure.php – beides wird hier genutzt.
     */
    public static function webPath(string $root, string $cfg): string
    {
        $cands = [];
        if (!empty($_SERVER['DOCUMENT_ROOT'])) {
            $cands[] = (string)$_SERVER['DOCUMENT_ROOT'];
        }
        if (preg_match_all('/\$t_document_root\s*=\s*["\']([^"\']+)["\']/', $cfg, $m)) {
            array_push($cands, ...$m[1]);
        }
        foreach ($cands as $d) {
            $d = rtrim(str_replace('\\', '/', realpath($d) ?: $d), '/');
            if ($d !== '' && strpos($root . '/', $d . '/') === 0) {
                return rtrim(substr($root, strlen($d)), '/');
            }
        }
        return '';
    }

    public static function readUrl(string $cfg): string
    {
        $ssl = (bool)preg_match('/^\s*define\(\s*["\']ENABLE_SSL["\']\s*,\s*["\']?true/mi', $cfg);
        $u   = [];
        foreach (['HTTPS_SERVER', 'HTTP_SERVER'] as $c) {
            if (preg_match('/^\s*define\(\s*["\']' . $c . '["\']\s*,\s*["\'](.*?)["\']/m', $cfg, $m)) {
                $u[$c] = $m[1];
            }
        }
        $url = $ssl ? ($u['HTTPS_SERVER'] ?? $u['HTTP_SERVER'] ?? '') : ($u['HTTP_SERVER'] ?? $u['HTTPS_SERVER'] ?? '');
        return rtrim($url, '/');
    }

    public function version(): string
    {
        $f = $this->root . '/GambioCore/Application/Application.php';
        if (is_file($f) && preg_match("/const VERSION = '([^']+)'/", (string)file_get_contents($f), $m)) {
            return $m[1];
        }
        $f = $this->root . '/release_info.php';
        if (is_file($f) && preg_match("/gx_version\s*=\s*'([^']+)'/", (string)file_get_contents($f), $m)) {
            return $m[1];
        }
        return 'unbekannt';
    }

    public function connect(): Db
    {
        return new Db($this->db['host'], $this->db['user'], $this->db['pass'], $this->db['name']);
    }

    public function slug(): string
    {
        return preg_replace('/[^A-Za-z0-9.-]/', '_', $this->host !== '' ? $this->host : basename($this->root));
    }

    /** Unterordner, die selbst ein Gambio-Shop sind (z.B. ein Testshop im Live-Shop) */
    public function subShops(): array
    {
        $out = [];
        foreach (glob($this->root . '/*', GLOB_ONLYDIR) ?: [] as $d) {
            if (is_file("$d/includes/configure.php") && is_file("$d/admin/includes/configure.php")) {
                $out[] = basename($d);
            }
        }
        return $out;
    }
}
