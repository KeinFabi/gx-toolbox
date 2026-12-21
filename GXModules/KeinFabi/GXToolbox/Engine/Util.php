<?php
/* GX-Toolbox by KeinFabi – kleine Helfer */
declare(strict_types=1);

namespace GXModules\KeinFabi\GXToolbox\Engine;

final class Util
{
    public static function hsize(float $b): string
    {
        $u = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        while ($b >= 1024 && $i < 4) {
            $b /= 1024;
            $i++;
        }
        return ($i ? number_format($b, 1, ',', '.') : (string)(int)$b) . ' ' . $u[$i];
    }

    public static function randomToken(int $bytes = 24): string
    {
        return bin2hex(random_bytes($bytes));
    }

    /** relativer Pfad liegt in einem der Präfixe ("cache/" schützt "cache" und alles darunter) */
    public static function inPrefixes(string $rel, array $prefixes): bool
    {
        foreach ($prefixes as $p) {
            $p = rtrim($p, '/');
            if ($rel === $p || strncmp($rel, $p . '/', strlen($p) + 1) === 0) {
                return true;
            }
        }
        return false;
    }

    public static function mkdirp(string $dir, int $mode = 0755): void
    {
        if (!is_dir($dir) && !@mkdir($dir, $mode, true) && !is_dir($dir)) {
            throw new ToolboxException("Ordner kann nicht angelegt werden: {$dir}");
        }
    }

    /** Ordner gegen Zugriff aus dem Internet sperren (Apache) + leere index.html */
    public static function protectDir(string $dir): void
    {
        self::mkdirp($dir, 0700);
        if (!is_file("$dir/.htaccess")) {
            file_put_contents("$dir/.htaccess", "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Deny from all\n</IfModule>\n");
        }
        if (!is_file("$dir/index.html")) {
            file_put_contents("$dir/index.html", '');
        }
    }

    public static function freeSpace(string $path): ?float
    {
        while ($path !== '' && $path !== '/' && !file_exists($path)) {
            $path = dirname($path);
        }
        $f = @disk_free_space($path);
        return $f === false ? null : (float)$f;
    }

    public static function json(string $file, $default = [])
    {
        if (!is_file($file)) {
            return $default;
        }
        $d = json_decode((string)file_get_contents($file), true);
        return is_array($d) ? $d : $default;
    }

    public static function writeJson(string $file, array $data): void
    {
        $tmp  = $file . '.tmp' . getmypid();
        $json = (string)json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        // nie eine gute Datei durch eine halbe ersetzen (z.B. wenn der Speicher voll ist)
        if ($json === '' || $json === 'false') {
            throw new ToolboxException('Interner Fehler: Zustand von ' . basename($file) . ' lässt sich nicht speichern (' . json_last_error_msg() . ').');
        }
        if (@file_put_contents($tmp, $json) !== strlen($json)) {
            @unlink($tmp);
            throw new ToolboxException('Kann ' . basename($file) . ' nicht speichern – ist der Speicherplatz voll?');
        }
        @chmod($tmp, 0600);
        rename($tmp, $file);
    }

    /** Größe eines Ordners in Bytes (ohne die genannten Unterordner), höchstens bis $deadline gezählt */
    /**
     * Gambios Caches für Menü, Modul-Dateiliste und Überladungen direkt löschen (Gambio baut sie beim nächsten Aufruf neu).
     * Nötig nach dem Hochladen einer neuen Modulversion – sonst bleiben altes Menü und alte Überladungen aktiv.
     */
    /** Namensräume, die Gambios „Cache leeren“ ebenfalls stehen lässt (keine reinen Zwischenspeicher) */
    public const PRESERVED_CACHES = ['post-installation', 'shopping_carts_to_reset', 'wishlists_to_reset', 'gxapi_v3_sessions', 'paypal2hub'];
    public const REBUILD_FLAG     = 'cache/gxtoolbox-rebuild.flag';

    /**
     * Wie Gambios „Cache leeren“ (CacheControl::clear_data_cache): alle cache/*.cache außer den geschützten
     * Namensräumen und alle cache/*.pdc. Dazu ein Merker, damit beim nächsten Admin-Aufruf die Texte
     * (Menüpunkte) und das Admin-Menü neu aufgebaut werden – das geht nur innerhalb von Gambio.
     */
    public static function clearModuleCaches(string $root): int
    {
        $n = 0;
        foreach (array_merge(glob("$root/cache/*.cache") ?: [], glob("$root/cache/*.pdc") ?: []) as $f) {
            $ns = preg_replace('/-[0-9a-f]{32}\.cache$/', '', basename($f));
            if (is_file($f) && !in_array($ns, self::PRESERVED_CACHES, true) && @unlink($f)) {
                $n++;
            }
        }
        @file_put_contents("$root/" . self::REBUILD_FLAG, (string)time());
        return $n;
    }

    public static function treeSize(string $root, array $skipRel, string $skipAbs, float $deadline): int
    {
        $skip = array_map(static fn($r) => rtrim($root, '/') . '/' . trim($r, '/'), $skipRel);
        $skip[] = rtrim($skipAbs, '/');
        $sum = 0;
        $it  = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            static fn(\SplFileInfo $f) => !($f->isDir() && in_array($f->getPathname(), $skip, true)) && !$f->isLink()
        ), \RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD);
        foreach ($it as $f) {
            if ($f->isFile()) {
                $sum += $f->getSize();
            }
            if (microtime(true) > $deadline) {
                break;
            }
        }
        return $sum;
    }

    /** Cache eines Shops leeren (Struktur + .htaccess/index.html bleiben) */
    public static function clearCache(string $shopRoot): void
    {
        $c = $shopRoot . '/cache';
        foreach (['', '/cronjobs', '/sessions', '/smarty'] as $sub) {
            self::mkdirp($c . $sub, 0777);
            if (!is_file("$c$sub/index.html")) {
                @file_put_contents("$c$sub/index.html", '');
            }
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($c, \FilesystemIterator::SKIP_DOTS),
                                            \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            if ($f->isDir()) {
                @chmod($f->getPathname(), 0777);
            } elseif (!in_array($f->getFilename(), ['.htaccess', 'index.html'], true)) {
                @unlink($f->getPathname());
            }
        }
        @chmod($c, 0777);
    }

    /** einfache HTTP-Abfrage ohne Weiterleitung -> [code, body] (für Schnelltests) */
    public static function http(string $url, int $timeout = 10, string $user = '', string $pass = ''): array
    {
        $hdr = "User-Agent: GX-Toolbox\r\n" . ($user !== '' ? 'Authorization: Basic ' . base64_encode("$user:$pass") . "\r\n" : '');
        $ctx = stream_context_create(['http' => ['timeout' => $timeout, 'ignore_errors' => true, 'follow_location' => 0,
                                                 'header' => $hdr],
                                      'ssl'  => ['verify_peer' => false, 'verify_peer_name' => false]]);
        $body = @file_get_contents($url, false, $ctx);
        $code = 0;
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) {
                $code = (int)$m[1];
            }
        }
        return [$code, $body === false ? '' : $body];
    }
}
