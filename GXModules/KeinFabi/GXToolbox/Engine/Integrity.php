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

    /** lädt Gambio von selbst (Ordner/URL) oder rufen fremde Dienste auf – „nirgends erwähnt“ heißt hier nicht „unbenutzt“ */
    private const AUTO_LOADED = '#^(system/overloads/|GambioAdmin/Modules/|GambioApi/|GXMainComponents/Modules/|GXMainComponents/Controllers/'
                              . '|actindo/|ext/|api|callback/|(?!security-update-)[^/]+$)#i';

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
        return ['reference', 'filelist', 'scan', 'usage', 'report'];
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
        // erst die Prüfsummen genau dieser Version; gibt es keine, die der neuesten Gambio-Version (dann nur eingeschränkter Vergleich)
        $ref = self::loadRef(rawurlencode($ver));
        $fb  = false;
        if ($ref === null && ($ref = self::loadRef('newest')) !== null) {
            $fb = true;
        }
        $this->job->d('refFallback', $fb);
        if (is_array($ref)) {
            $rv = (string)($ref['version'] ?? '');
            unset($ref['version']);
            file_put_contents($this->job->tmpDir() . '/ref.json', json_encode($ref));
            $this->job->d('refVersion', $fb ? $rv : $ver);
            $this->job->log($fb
                ? "Für Gambio $ver gibt es keine eigenen Original-Prüfsummen – verglichen wird mit Gambio $rv (" . count($ref['files'])
                  . ' Dateien, dazu ' . count($ref['known']) . ' Dateien älterer Versionen). Gambio-Dateien, die sich zwischen den Versionen'
                  . ' unterscheiden, werden nur auf Schadcode durchsucht.'
                : 'Original-Prüfsummen für Gambio ' . $ver . ' geladen (' . count($ref['files']) . ' Dateien, dazu '
                  . count($ref['known']) . ' Dateien älterer Gambio-Versionen).');
            $this->job->d('hasRef', true);
        } else {
            $this->job->log("Für Gambio $ver liegen (noch) keine Original-Prüfsummen vor – es laufen nur die übrigen Prüfungen.");
            $this->job->d('hasRef', false);
        }
        $this->job->phase('Sammle Dateien …', 5);
        return true;
    }

    /** signierte Original-Prüfsummen vom Update-Server laden (null, wenn es keine gibt oder die Signatur nicht passt) */
    private static function loadRef(string $name): ?array
    {
        try {
            $ctx  = stream_context_create(['http' => ['timeout' => 30, 'ignore_errors' => true, 'header' => "User-Agent: GX-Toolbox\r\n"]]);
            $json = @file_get_contents(self::HASH_BASE . $name . '.json', false, $ctx);
            $sig  = @file_get_contents(self::HASH_BASE . $name . '.json.sig', false, $ctx);
            if ($json && $sig && ($s = base64_decode(trim($sig), true)) !== false && strlen($s) === SODIUM_CRYPTO_SIGN_BYTES
                && sodium_crypto_sign_verify_detached($s, $json, base64_decode(SelfUpdate::PUBKEY))) {
                $j = json_decode($json, true);
                if (isset($j['files']) && is_array($j['files'])) {
                    return ['version' => (string)($j['version'] ?? ''), 'files' => $j['files'], 'known' => (array)($j['known'] ?? []),
                            'old' => (array)($j['old'] ?? [])];
                }
            }
        } catch (\Throwable $e) {
        }
        return null;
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
                                        'recent' => [], 'checked' => 0, 'legacy' => 0, 'cosmetic' => 0, 'outdated' => [], 'cand' => [],
                                        'other' => 0]);
        $fb   = (bool)$this->job->d('refFallback', false);
        static $files = null, $known = null, $old = [];
        if ($files === null) {
            $r     = $this->job->d('hasRef', false) ? (json_decode((string)file_get_contents($this->job->tmpDir() . '/ref.json'), true) ?: []) : [];
            $files = (array)($r['files'] ?? []);
            $known = array_flip((array)($r['known'] ?? []));
            $old   = (array)($r['old'] ?? []);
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
                    if ($isPhp) {
                        $this->pattern($abs, $rel, $st);         // z.B. media/content/*.php: Gambio-Datei, trotzdem auf Schadcode prüfen
                    }
                    continue;
                }
                [$h, $t] = array_pad(explode(':', (string)$files[$rel], 2), 2, '');
                $code = (string)@file_get_contents($abs);
                if (self::lfHash($code) === $h) {
                    continue;                                    // identisch (ggf. andere Zeilenenden)
                }
                $c = $isPhp ? self::codeHash($code) : '';
                if ($c !== '' && ($c === $t || isset($known[$c]))) {
                    if ($c === $t) {
                        $st['cosmetic']++;                       // nur Kommentare/Leerraum anders
                    } elseif (!$fb) {
                        $st['outdated'][] = $rel;                // Gambio braucht die Datei, sie liegt aber in alter Fassung da
                    }
                    continue;
                }
                if ($fb) {
                    $st['other']++;                              // andere Gambio-Version als die Referenz: kein Urteil möglich
                    $this->pattern($abs, $rel, $st);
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
                    // entfernbar nur, wenn sie auch genau an dieser Stelle zu einer alten Version gehörte
                    // (nicht beim Vergleich mit einer anderen Version: was die neueste nicht mehr hat, kann diese noch brauchen)
                    if (!$fb && in_array($c, explode(',', (string)($old[$rel] ?? '')), true) && strncmp($rel, 'callback/', 9) !== 0) {
                        $st['cand'][$rel] = $c;
                    }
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

    private static function words(string $text): array
    {
        preg_match_all('/[A-Za-z0-9_\-]{2,}/', $text, $m);
        $w = [];
        foreach ($m[0] as $x) {
            $w[strtolower($x)] = true;
            foreach (explode('-', $x) as $y) {
                $w[strtolower($y)] = true;
            }
        }
        return $w;
    }

    /**
     * Woran erkennt man, dass eine Datei noch benutzt wird?
     * [Wörter, Zusatz]: eines der Wörter kommt vor und (falls gesetzt) auch der Zusatztext.
     * Klasse mit Namespace -> Klassenname + Anfang des Namespace; sonst Klassen-/Dateiname;
     * Allerweltsnamen wie routes.php -> „Ordner/routes.php“.
     */
    private static function usageKey(string $rel, string $code, bool $generic): array
    {
        $base = strtolower(basename($rel));
        $stem = explode('.', $base)[0];
        preg_match_all('/^\s*(?:(?:abstract|final|readonly)\s+)*(?:class|interface|trait|enum)\s+(\w+)/mi', $code, $m);
        $cls = array_map('strtolower', $m[1]);
        if ($cls && preg_match('/^\s*(?:<\?php\s+)?namespace\s+([\w\\\\]+)/mi', $code, $n)) {
            return [$cls, strtolower(implode('\\', array_slice(explode('\\', $n[1]), 0, 4)))];
        }
        if ($cls) {
            return [array_values(array_unique(array_merge($cls, $generic ? [] : [$stem]))), ''];
        }
        return [[$stem], $generic ? strtolower(basename(dirname($rel))) . '/' . $base : ''];
    }

    /** welche Kandidaten erwähnt dieser Text? */
    private static function mentions(string $text, array $keys, array $byWord): array
    {
        $hit = [];
        $low = null;
        foreach (array_intersect_key($byWord, self::words($text)) as $rels) {
            foreach ($rels as $rel) {
                if ($keys[$rel][1] !== '') {
                    $low = $low ?? strtolower(str_replace('\\\\', '\\', $text));
                    if (strpos($low, $keys[$rel][1]) === false) {
                        continue;
                    }
                }
                $hit[$rel] = true;
            }
        }
        return array_keys($hit);
    }

    /**
     * Welche Überbleibsel werden noch benutzt? Wer benutzt wird, zieht alles mit, was er selbst erwähnt,
     * seinen ganzen Modulordner und gleichnamige Begleitklassen.
     */
    public function stepUsage(float $deadline): bool
    {
        $cand = $this->job->d('scan')['cand'];
        if (!$cand) {
            return true;
        }
        $root = $this->shop()->root;
        $lst  = $this->job->tmpDir() . '/files.lst';
        $st   = &$this->job->d('usage', ['off' => 0, 'n' => 0, 'used' => [], 'keys' => [], 'needs' => []]);
        if (!$st['keys']) {
            $names = [];
            foreach ($cand as $rel => $_) {
                $names[strtolower(basename((string)$rel))] = false;
            }
            $fh = fopen($lst, 'rb');
            while (($line = fgets($fh)) !== false) {
                $rel = substr(rtrim($line, "\n"), 2);
                $b   = strtolower(basename($rel));
                if (isset($names[$b]) && !isset($cand[$rel])) {
                    $names[$b] = true;                       // Dateiname kommt auch sonst vor -> Allerweltsname
                }
            }
            fclose($fh);
            foreach ($cand as $rel => $_) {
                $st['keys'][$rel] = self::usageKey((string)$rel, (string)@file_get_contents("$root/$rel"), $names[strtolower(basename((string)$rel))]);
            }
            // installierte Zahlungs-/Versandmodule stehen nur mit Dateinamen in der Datenbank
            $inst = self::words(preg_replace('/\.php\b/', '', implode(' ', $this->shop()->connect()->col("SELECT `value` FROM gx_configurations WHERE `key` LIKE '%\\_INSTALLED'"))));
            foreach ($cand as $rel => $_) {
                if (preg_match(self::AUTO_LOADED, (string)$rel)) {
                    $st['used'][$rel] = 'kann automatisch oder von außen aufgerufen werden';
                }
                if (isset($inst[explode('.', strtolower(basename((string)$rel)))[0]])) {
                    $st['used'][$rel] = 'installiertes Modul (Datenbank)';
                }
            }
        }
        $byWord = [];
        foreach ($st['keys'] as $rel => $k) {
            foreach ($k[0] as $w) {
                $byWord[$w][] = (string)$rel;
            }
        }
        $fh = fopen($lst, 'rb');
        fseek($fh, $st['off']);
        $total = max(1, (int)($this->job->d('walk')['count'] ?? 1));
        while (($line = fgets($fh)) !== false) {
            $st['off'] += strlen($line);
            $st['n']++;
            $rel = substr(rtrim($line, "\n"), 2);
            if ($line[0] === 'f' && !isset($cand[$rel]) && preg_match('/\.(php\d?|phtml|inc|html?|tpl|js|json|xml|ya?ml|ini|htaccess)$/i', $rel)
                && !self::startsWithAny($rel, self::GAMBIO_WORK) && strncmp($rel, 'GXModules/KeinFabi/GXToolbox/', 29) !== 0) {
                foreach (self::mentions((string)@file_get_contents("$root/$rel"), $st['keys'], $byWord) as $c) {
                    $st['used'] += [$c => $rel];
                }
            }
            if (microtime(true) >= $deadline) {
                fclose($fh);
                $this->job->phase('Prüfe, ob alte Dateien noch benutzt werden …', 95 + 4 * min(1, $st['n'] / $total));
                return false;
            }
        }
        fclose($fh);

        // welche anderen alten Dateien braucht/zieht jede alte Datei mit?
        $mods = $cls = [];
        foreach ($st['keys'] as $rel => $k) {
            if (preg_match('#^(.*?/Modules/[^/]+)/#', (string)$rel, $m)) {
                $mods[$m[1]][] = (string)$rel;                // Modulordner: nur als Ganzes
            }
            $cls[(string)$rel] = $k[0][0];
        }
        foreach ($cand as $rel => $_) {
            $rel  = (string)$rel;
            $with = self::mentions((string)@file_get_contents("$root/$rel"), $st['keys'], $byWord);
            if (preg_match('#^(.*?/Modules/[^/]+)/#', $rel, $m)) {
                $with = array_merge($with, $mods[$m[1]]);
            }
            if (strlen($cls[$rel]) >= 8) {
                foreach ($cls as $o => $name) {               // Namensregel: FooModule -> FooModuleController
                    if (strncmp($name, $cls[$rel], strlen($cls[$rel])) === 0) {
                        $with[] = $o;
                    }
                }
            }
            $st['needs'][$rel] = array_values(array_diff(array_unique($with), [$rel]));
        }
        $todo = array_keys($st['used']);
        while ($todo) {
            $rel = (string)array_pop($todo);
            foreach ($st['needs'][$rel] as $o) {
                if (!isset($st['used'][$o])) {
                    $st['used'][$o] = 'gehört zu ' . $rel;
                    $todo[]         = $o;
                }
            }
        }
        return true;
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
        } elseif ($s['modified'] || $s['unknown'] || $s['outdated']) {
            $lv = 'warn';
        }
        $u    = (array)$this->job->d('usage', []);
        $left = $keep = [];
        foreach ($s['cand'] as $rel => $c) {
            if (isset($u['used'][$rel])) {
                $keep[] = ['file' => $rel, 'why' => $u['used'][$rel]];
            } else {
                $left[$rel] = ['code' => $c, 'needs' => $u['needs'][$rel]];
            }
        }
        $r = ['when' => date('d.m.Y H:i'), 'ts' => time(), 'version' => $this->job->d('version'), 'hasRef' => $this->job->d('hasRef'),
              'refFallback' => (bool)$this->job->d('refFallback', false), 'refVersion' => (string)$this->job->d('refVersion', ''),
              'other' => (int)($s['other'] ?? 0),
              'level' => $lv, 'checked' => $s['checked'], 'legacy' => $s['legacy'], 'cosmetic' => $s['cosmetic'], 'files' => (int)($this->job->d('walk')['count'] ?? 0),
              'suspicious' => $s['suspicious'], 'upload' => $s['upload'], 'modified' => $s['modified'], 'unknown' => $s['unknown'],
              'recent' => $s['recent'], 'outdated' => $s['outdated'], 'leftover' => $left, 'leftoverUsed' => $keep];
        Util::writeJson(self::resultFile($this->job->storage), $r);
        $this->job->log(sprintf('Ergebnis: %d verdächtig, %d PHP in Upload-Ordnern, %d veränderte Kerndateien, %d fremde PHP-Dateien, %d kürzlich geändert'
                                . ' (dazu %d Überbleibsel älterer Versionen, davon %d entfernbar; %d benötigte Dateien in alter Fassung; %d nur Kommentare/Zeilenenden anders).',
                                count($s['suspicious']), count($s['upload']), count($s['modified']), count($s['unknown']), count($s['recent']),
                                $s['legacy'], count($left), count($s['outdated']), $s['cosmetic']));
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
