<?php
/* --------------------------------------------------------------
   GX-Toolbox by KeinFabi – Integrity.php  (Auftrag „integrity“)
   Sicherheits-Check: findet typische Spuren eines Einbruchs. Ändert nichts.
   1) Original-Prüfsummen der installierten Gambio-Version vom Update-Server (signiert) –
      veränderte oder fremde PHP-Dateien im Gambio-Kern werden gemeldet
   2) PHP-Dateien in Upload-Ordnern (images/, media/ …) – dort gehören keine hin
   3) verdächtige Code-Muster (eval(base64_decode(…)), Web-Shells …)
   4) PHP-Dateien, die in den letzten 7 Tagen geändert wurden
   -------------------------------------------------------------- */
declare(strict_types=1);

namespace GXModules\KeinFabi\GXToolbox\Engine;

final class Integrity
{
    public const HASH_BASE = 'https://updates.keinfabi.de/gambio-hashes/v2/';
    private const PHP_RE    = '/\.(php\d?|phtml|phar|inc)$/i';
    private const UPLOAD_DIRS = ['images', 'media', 'export', 'download', 'pub', 'uploads', 'upload', 'tmp', 'temp'];
    /** Dateien, die sich in jedem Shop ändern (dürfen) */
    private const EXPECTED  = ['/^(admin\/)?includes\/configure(\.org)?\.php$/', '/^\.htaccess$/', '/^robots\.txt$/', '/^config\//',
                               '/^\.user\.ini$/', '/^cache\//', '/^logs\//', '/^export\//', '/^media\//', '/^images\//', '/(^|\/)index\.html$/'];
    /** Gambios eigene Arbeitsordner: Sicherungen alter Updates, Updater, erzeugte Theme-/Versionsdateien – nicht melden */
    private const GAMBIO_WORK = ['admin/backups/', 'gambio_updater/', 'version_info/', 'public/theme/', 'cache/', 'logs/', 'export/', 'templates_c/'];
    /** Ordner, in denen eigene/fremde PHP-Dateien normal sind */
    private const OWN_CODE  = ['GXModules/', 'GXUserComponents/', 'user_classes/', 'themes/', 'templates/', 'StyleEdit3/', 'vendor/', 'cache/', 'gambio_updater/', 'logs/'];
    private const PATTERNS  = [
        'eval(base64)'      => '/eval\s*\(\s*(base64_decode|gzinflate|gzuncompress|str_rot13|strrev)\s*\(/i',
        'eval($_REQUEST)'   => '/(eval|assert|system|shell_exec|passthru|exec|popen|proc_open)\s*\(\s*[\'"]?\s*\$_(GET|POST|REQUEST|COOKIE|SERVER)/i',
        'Web-Shell'         => '/(FilesMan|WSO\s?[0-9.]+|c99shell|r57shell|b374k|IndoXploit|Alfa\s?Shell|mini\s?shell)/i',
        'create_function'   => '/create_function\s*\(\s*[\'"][\'"]\s*,\s*\$_/i',
        'langer Base64-Block' => '/[\'"][A-Za-z0-9+\/=]{3000,}[\'"]/',
        'Datei-Upload-Hintertür' => '/move_uploaded_file\s*\(\s*\$_FILES\s*\[[^\]]+\]\s*\[\s*[\'"]tmp_name[\'"]\s*\]\s*,\s*\$_(GET|POST|REQUEST)/i',
    ];

    private Job $job;

    public function __construct(Job $job)
    {
        $this->job = $job;
    }

    public static function title(array $p): string
    {
        return 'Sicherheits-Check';
    }

    public static function steps(array $p): array
    {
        return ['reference', 'filelist', 'scan', 'report'];
    }

    private function shop(): Shop
    {
        return new Shop($this->job->s['params']['shopRoot']);
    }

    public static function resultFile(Storage $st): string
    {
        return $st->dataDir . '/integrity.json';
    }

    public static function last(Storage $st): ?array
    {
        $r = Util::json(self::resultFile($st), []);
        return $r ?: null;
    }

    /** Referenz-Prüfsummen holen und Signatur prüfen */
    public function stepReference(float $deadline): bool
    {
        $ver = 'v' . ltrim($this->shop()->version(), 'vV');
        $this->job->d('version', $ver);
        $ref = null;
        try {
            $ctx = stream_context_create(['http' => ['timeout' => 30, 'ignore_errors' => true, 'header' => "User-Agent: GX-Toolbox\r\n"]]);
            $json = @file_get_contents(self::HASH_BASE . rawurlencode($ver) . '.json', false, $ctx);
            $sig  = @file_get_contents(self::HASH_BASE . rawurlencode($ver) . '.json.sig', false, $ctx);
            if ($json && $sig && ($s = base64_decode(trim($sig), true)) !== false && strlen($s) === SODIUM_CRYPTO_SIGN_BYTES
                && sodium_crypto_sign_verify_detached($s, $json, base64_decode(SelfUpdate::PUBKEY))) {
                $j   = json_decode($json, true);
                $ref = isset($j['files']) && is_array($j['files']) ? ['files' => $j['files'], 'known' => (array)($j['known'] ?? [])] : null;
            }
        } catch (\Throwable $e) {
        }
        if (is_array($ref)) {
            file_put_contents($this->job->tmpDir() . '/ref.json', json_encode($ref));
            $this->job->log('Original-Prüfsummen für Gambio ' . $ver . ' geladen (' . count($ref['files']) . ' Dateien, dazu '
                            . count($ref['known']) . ' Dateien älterer Gambio-Versionen).');
            $this->job->d('hasRef', true);
        } else {
            $this->job->log("Für Gambio $ver liegen (noch) keine Original-Prüfsummen vor – es laufen nur die übrigen Prüfungen.");
            $this->job->d('hasRef', false);
        }
        $this->job->phase('Sammle Dateien …', 5);
        return true;
    }

    public function stepFilelist(float $deadline): bool
    {
        $st      = &$this->job->d('walk', []);
        $shop    = $this->shop();
        $exclude = $shop->subShops();
        foreach ([$this->job->storage->dataDir, $this->job->storage->settings()['backupDir']] as $d) {
            if ($d && strncmp($d, $shop->root . '/', strlen($shop->root) + 1) === 0) {
                $exclude[] = substr($d, strlen($shop->root) + 1);
            }
        }
        $done = Walker::walk($shop->root, $this->job->tmpDir() . '/files.lst', $st, $exclude, ['cache'], $deadline);
        $this->job->phase('Dateien gesammelt: ' . $st['count'], 10);
        return $done;
    }

    private static function matches(string $rel, array $res): bool
    {
        foreach ($res as $re) {
            if (preg_match($re, $rel)) {
                return true;
            }
        }
        return false;
    }

    /** Prüfsumme über den Dateiinhalt mit einheitlichen Zeilenenden (24 Hex-Zeichen) */
    public static function lfHash(string $code): string
    {
        return substr(hash('sha256', str_replace(["\r\n", "\r"], "\n", $code)), 0, 24);
    }

    /**
     * Prüfsumme nur über den PHP-Code: Leerraum, Zeilenenden und Kommentare (z.B. Datum im Dateikopf) zählen nicht.
     * Eingeschleuster Code verändert sie immer. Muss genau zu release/gambio-hashes.php passen.
     */
    public static function codeHash(string $code): string
    {
        if (!function_exists('token_get_all')) {
            return '';
        }
        $out = '';
        foreach (@token_get_all(str_replace(["\r\n", "\r"], "\n", $code)) as $t) {
            if (is_array($t)) {
                if ($t[0] === T_WHITESPACE || $t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) {
                    continue;
                }
                $out .= ($t[0] === T_OPEN_TAG || $t[0] === T_CLOSE_TAG || $t[0] === T_INLINE_HTML ? trim($t[1]) : $t[1]) . "\0";
            } else {
                $out .= $t . "\0";
            }
        }
        return substr(hash('sha256', $out), 0, 24);
    }

    private static function startsWithAny(string $rel, array $prefixes): bool
    {
        foreach ($prefixes as $p) {
            if (strncmp($rel, $p, strlen($p)) === 0) {
                return true;
            }
        }
        return false;
    }

    public function stepScan(float $deadline): bool
    {
        $root = $this->shop()->root;
        $list = $this->job->tmpDir() . '/files.lst';
        $st   = &$this->job->d('scan', ['off' => 0, 'n' => 0, 'modified' => [], 'unknown' => [], 'upload' => [], 'suspicious' => [],
                                        'recent' => [], 'checked' => 0, 'legacy' => 0, 'cosmetic' => 0]);
        static $files = null, $known = null;
        if ($files === null) {
            $r     = $this->job->d('hasRef', false) ? (json_decode((string)file_get_contents($this->job->tmpDir() . '/ref.json'), true) ?: []) : [];
            $files = (array)($r['files'] ?? []);
            $known = array_flip((array)($r['known'] ?? []));
        }
        $fh = fopen($list, 'rb');
        fseek($fh, $st['off']);
        $total = max(1, (int)($this->job->d('walk')['count'] ?? 1));
        $eof   = true;
        while (true) {
            if (microtime(true) >= $deadline) {
                $eof = false;
                break;
            }
            if (($line = fgets($fh)) === false) {
                break;
            }
            $st['off'] += strlen($line);
            $st['n']++;
            $line = rtrim($line, "\n");
            if (strncmp($line, "f\t", 2) !== 0) {
                continue;
            }
            $rel   = substr($line, 2);
            $abs   = "$root/$rel";
            $isPhp = (bool)preg_match(self::PHP_RE, $rel);
            if (self::startsWithAny($rel, self::GAMBIO_WORK) || strncmp($rel, 'GXModules/KeinFabi/GXToolbox/', 29) === 0) {
                continue;
            }
            if (isset($files[$rel])) {
                $st['checked']++;
                if (self::matches($rel, self::EXPECTED) || !($isPhp || preg_match('/\.(js|htaccess)$/i', $rel))) {
                    continue;
                }
                [$h, $t] = array_pad(explode(':', (string)$files[$rel], 2), 2, '');
                $code = (string)@file_get_contents($abs);
                if (self::lfHash($code) === $h) {
                    continue;                                    // identisch (ggf. andere Zeilenenden)
                }
                $c = $isPhp ? self::codeHash($code) : '';
                if ($c !== '' && ($c === $t || isset($known[$c]))) {
                    $st[$c === $t ? 'cosmetic' : 'legacy']++;    // nur Kommentare/Leerraum anders bzw. Original einer älteren Version
                    continue;
                }
                $st['modified'][] = $rel;
                $this->pattern($abs, $rel, $st);
                continue;
            }
            if (!$isPhp) {
                continue;
            }
            $top = explode('/', $rel)[0];
            if (in_array($top, self::UPLOAD_DIRS, true) && basename($rel) !== 'index.php') {
                $st['upload'][] = $rel;
                $this->pattern($abs, $rel, $st);
                continue;
            }
            $this->pattern($abs, $rel, $st);
            if ($files && !self::startsWithAny($rel, self::OWN_CODE)) {
                $c = self::codeHash((string)@file_get_contents($abs));
                if ($c !== '' && isset($known[$c])) {
                    $st['legacy']++;                             // Datei einer älteren Gambio-Version, unverändert
                    continue;
                }
                $st['unknown'][] = $rel;
            }
            if (@filemtime($abs) > time() - 7 * 86400) {
                $st['recent'][] = $rel;
            }
        }
        fclose($fh);
        foreach (['modified', 'unknown', 'upload', 'recent'] as $k) {
            if (count($st[$k]) > 2000) {
                $st[$k] = array_slice($st[$k], 0, 2000);
            }
        }
        $this->job->phase('Prüfe Dateien … (' . $st['n'] . ' von ' . $total . ')', 10 + 85 * min(1, $st['n'] / $total));
        return $eof;
    }

    private function pattern(string $abs, string $rel, array &$st): void
    {
        if (count($st['suspicious']) >= 200) {
            return;
        }
        $code = (string)@file_get_contents($abs, false, null, 0, 1048576);
        foreach (self::PATTERNS as $label => $re) {
            if (preg_match($re, $code)) {
                // bekannte, harmlose Fundstellen in Bibliotheken nicht melden
                if ($label === 'langer Base64-Block' && self::startsWithAny($rel, ['vendor/', 'GambioCore/', 'StyleEdit3/', 'GXModules/Gambio/'])) {
                    continue;
                }
                $st['suspicious'][] = ['file' => $rel, 'why' => $label];
                return;
            }
        }
    }

    public function stepReport(float $deadline): bool
    {
        $s  = $this->job->d('scan');
        $lv = 'ok';
        if ($s['suspicious'] || $s['upload']) {
            $lv = 'error';
        } elseif ($s['modified'] || $s['unknown']) {
            $lv = 'warn';
        }
        $r = ['when' => date('d.m.Y H:i'), 'ts' => time(), 'version' => $this->job->d('version'), 'hasRef' => $this->job->d('hasRef'),
              'level' => $lv, 'checked' => $s['checked'], 'legacy' => $s['legacy'], 'cosmetic' => $s['cosmetic'], 'files' => (int)($this->job->d('walk')['count'] ?? 0),
              'suspicious' => $s['suspicious'], 'upload' => $s['upload'], 'modified' => $s['modified'], 'unknown' => $s['unknown'],
              'recent' => $s['recent']];
        Util::writeJson(self::resultFile($this->job->storage), $r);
        $this->job->log(sprintf('Ergebnis: %d verdächtig, %d PHP in Upload-Ordnern, %d veränderte Kerndateien, %d fremde PHP-Dateien, %d kürzlich geändert'
                                . ' (harmlos: %d Originale älterer Versionen, %d nur Kommentare/Zeilenenden anders).',
                                count($s['suspicious']), count($s['upload']), count($s['modified']), count($s['unknown']), count($s['recent']),
                                $s['legacy'], $s['cosmetic']));
        $this->job->s['result']['integrity'] = $lv;
        return true;
    }

    public function onDone(): void
    {
    }

    public function onError(string $msg): void
    {
    }

    public function onCancel(): void
    {
    }
}
