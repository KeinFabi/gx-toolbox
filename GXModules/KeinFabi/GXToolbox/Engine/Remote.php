<?php
/* --------------------------------------------------------------
   GX-Toolbox by KeinFabi – Remote.php
   Externer Speicher für Backups (alles über cURL, keine Zusatz-Erweiterungen nötig):
   - webdav : Nextcloud, ownCloud, Hetzner Storage Box (WebDAV), jeder WebDAV-Server
   - ftp    : FTP mit TLS (FTPS explizit) oder ohne
   - sftp   : SFTP (sofern cURL auf dem Server SFTP kann)
   - s3     : Amazon S3 und kompatible (Hetzner Object Storage, Backblaze B2, Wasabi, MinIO, IONOS …)
   Pfade sind immer relativ zum eingestellten Zielordner, Trenner „/“.
   -------------------------------------------------------------- */
declare(strict_types=1);

namespace GXModules\KeinFabi\GXToolbox\Engine;

final class Remote
{
    public const TYPES = ['webdav' => 'WebDAV (Nextcloud, Hetzner Storage Box …)', 'ftp' => 'FTP / FTPS',
                          'sftp' => 'SFTP', 's3' => 'S3-kompatibel (Hetzner Object Storage, AWS, Backblaze …)'];

    private array $c;

    public function __construct(array $cfg)
    {
        $this->c = $cfg + ['type' => '', 'url' => '', 'user' => '', 'pass' => '', 'path' => 'gx-toolbox', 'tls' => true,
                           'bucket' => '', 'region' => 'us-east-1', 'endpoint' => ''];
        if (!function_exists('curl_init')) {
            throw new ToolboxException('PHP-Erweiterung „curl“ fehlt – externe Backups sind nicht möglich.');
        }
        if (!isset(self::TYPES[$this->c['type']])) {
            throw new ToolboxException('Kein externer Speicher eingestellt.');
        }
        if ($this->c['type'] === 'sftp' && !in_array('sftp', curl_version()['protocols'] ?? [], true)) {
            throw new ToolboxException('cURL auf diesem Server kann kein SFTP. Bitte WebDAV, FTPS oder S3 verwenden.');
        }
    }

    /** Einstellungen für die Oberfläche (ohne Passwort) */
    public static function publicCfg(array $c): array
    {
        $c['pass'] = !empty($c['pass']) ? '••••••••' : '';
        $c['passphrase'] = !empty($c['passphrase']) ? '••••••••' : '';
        return $c;
    }

    private function base(): string
    {
        return trim((string)$this->c['path'], '/');
    }

    private function full(string $rel): string
    {
        $p = trim($this->base() . '/' . ltrim($rel, '/'), '/');
        return implode('/', array_map('rawurlencode', explode('/', $p)));
    }

    // ------------------------------------------------------------------ Hilfen
    private function curl(string $url, array $opt): array
    {
        $h = curl_init($url);
        $hdrs = [];
        // Download in eine Datei: CURLOPT_FILE muss zuletzt gesetzt werden und RETURNTRANSFER darf gar nicht vorkommen
        // (RETURNTRANSFER=false leitet die Ausgabe sonst wieder auf stdout um)
        $file = $opt[CURLOPT_FILE] ?? null;
        unset($opt[CURLOPT_FILE], $opt[CURLOPT_RETURNTRANSFER]);
        curl_setopt_array($h, $opt + ($file ? [] : [CURLOPT_RETURNTRANSFER => true]) + [CURLOPT_CONNECTTIMEOUT => 20, CURLOPT_TIMEOUT => 600,
                                      CURLOPT_USERAGENT => 'GX-Toolbox', CURLOPT_FOLLOWLOCATION => false,
                                      CURLOPT_HEADERFUNCTION => static function ($ch, $line) use (&$hdrs) {
                                          if (strpos($line, ':') !== false) {
                                              [$k, $v] = explode(':', $line, 2);
                                              $hdrs[strtolower(trim($k))] = trim($v);
                                          }
                                          return strlen($line);
                                      }]);
        if ($file) {
            curl_setopt($h, CURLOPT_FILE, $file);
        }
        $body = curl_exec($h);
        $code = (int)curl_getinfo($h, CURLINFO_RESPONSE_CODE);
        $err  = curl_error($h);
        curl_close($h);
        if ($body === false && $err !== '') {
            throw new ToolboxException('Verbindung zum externen Speicher fehlgeschlagen: ' . $err);
        }
        return [$code, is_string($body) ? $body : '', $hdrs];
    }

    private function auth(): array
    {
        return [CURLOPT_USERPWD => $this->c['user'] . ':' . $this->c['pass']];
    }

    private function fileUrl(string $rel): string
    {
        $t = $this->c['type'];
        if ($t === 'webdav') {
            return rtrim((string)$this->c['url'], '/') . '/' . $this->full($rel);
        }
        $host = preg_replace('#^[a-z]+://#i', '', rtrim((string)$this->c['url'], '/'));
        if ($t === 'ftp') {
            return 'ftp://' . $host . '/' . $this->full($rel);
        }
        return 'sftp://' . $host . '/' . (strpos($this->base(), '~') === 0 ? '' : '~/') . $this->full($rel);
    }

    private function ftpOpts(): array
    {
        $o = $this->auth() + [CURLOPT_FTP_CREATE_MISSING_DIRS => CURLFTP_CREATE_DIR_RETRY];
        if ($this->c['type'] === 'ftp' && !empty($this->c['tls'])) {
            $o[CURLOPT_USE_SSL] = CURLUSESSL_ALL;
        }
        if ($this->c['type'] === 'sftp') {
            $o[CURLOPT_SSH_AUTH_TYPES] = CURLSSH_AUTH_PASSWORD | CURLSSH_AUTH_KEYBOARD;
        }
        return $o;
    }

    // ------------------------------------------------------------------ S3 (Signatur V4)
    private function s3(string $method, string $rel, array $query = [], $bodyOpt = []): array
    {
        $endpoint = rtrim((string)$this->c['endpoint'], '/') ?: 'https://s3.' . $this->c['region'] . '.amazonaws.com';
        $hostPart = (string)parse_url($endpoint, PHP_URL_HOST) . (parse_url($endpoint, PHP_URL_PORT) ? ':' . parse_url($endpoint, PHP_URL_PORT) : '');
        $uriPath  = '/' . rawurlencode((string)$this->c['bucket']) . ($rel === '' ? '/' : '/' . $this->full($rel));
        ksort($query);
        $qs = [];
        foreach ($query as $k => $v) {
            $qs[] = rawurlencode((string)$k) . '=' . rawurlencode((string)$v);
        }
        $qs     = implode('&', $qs);
        $amzDate = gmdate('Ymd\THis\Z');
        $day     = substr($amzDate, 0, 8);
        $region  = (string)$this->c['region'] ?: 'us-east-1';
        $hash    = 'UNSIGNED-PAYLOAD';
        $canon   = "$method\n$uriPath\n$qs\nhost:$hostPart\nx-amz-content-sha256:$hash\nx-amz-date:$amzDate\n\nhost;x-amz-content-sha256;x-amz-date\n$hash";
        $scope   = "$day/$region/s3/aws4_request";
        $sts     = "AWS4-HMAC-SHA256\n$amzDate\n$scope\n" . hash('sha256', $canon);
        $k       = hash_hmac('sha256', 'aws4_request', hash_hmac('sha256', 's3', hash_hmac('sha256', $region,
                     hash_hmac('sha256', $day, 'AWS4' . $this->c['pass'], true), true), true), true);
        $sig     = hash_hmac('sha256', $sts, $k);
        $hdr     = ["x-amz-date: $amzDate", "x-amz-content-sha256: $hash",
                    "Authorization: AWS4-HMAC-SHA256 Credential={$this->c['user']}/$scope, SignedHeaders=host;x-amz-content-sha256;x-amz-date, Signature=$sig"];
        $url = rtrim($endpoint, '/') . $uriPath . ($qs !== '' ? "?$qs" : '');
        return $this->curl($url, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $hdr] + $bodyOpt);
    }

    // ------------------------------------------------------------------ Grundfunktionen
    /** Datei hochladen (komplett, max. ein Teil) */
    public function put(string $rel, string $local): void
    {
        $fh   = fopen($local, 'rb');
        $size = filesize($local);
        $up   = [CURLOPT_UPLOAD => true, CURLOPT_INFILE => $fh, CURLOPT_INFILESIZE => $size];
        try {
            switch ($this->c['type']) {
                case 'webdav':
                    $this->mkdirs(dirname($rel));
                    [$code] = $this->curl($this->fileUrl($rel), $this->auth() + $up + [CURLOPT_PUT => true]);
                    break;
                case 's3':
                    [$code] = $this->s3('PUT', $rel, [], $up);
                    break;
                default:
                    [$code] = $this->curl($this->fileUrl($rel), $this->ftpOpts() + $up);
                    $code = $code ?: 226;
            }
        } finally {
            fclose($fh);
        }
        if ($code >= 300 || ($this->c['type'] === 'ftp' && $code >= 400)) {
            throw new ToolboxException("Hochladen von $rel fehlgeschlagen (Antwort $code)." . $this->hint((int)$code));
        }
    }

    public function putString(string $rel, string $data): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'gxtb');
        file_put_contents($tmp, $data);
        try {
            $this->put($rel, $tmp);
        } finally {
            @unlink($tmp);
        }
    }

    public function get(string $rel, string $local): void
    {
        $fh = fopen($local, 'wb');
        try {
            $opt = [CURLOPT_FILE => $fh];
            switch ($this->c['type']) {
                case 's3':
                    [$code] = $this->s3('GET', $rel, [], $opt);
                    break;
                case 'webdav':
                    [$code] = $this->curl($this->fileUrl($rel), $this->auth() + $opt);
                    break;
                default:
                    [$code] = $this->curl($this->fileUrl($rel), $this->ftpOpts() + $opt);
                    $code = $code ?: 226;
            }
        } finally {
            fclose($fh);
        }
        if ($code >= 300 && !($this->c['type'] === 'ftp' && $code < 400)) {
            @unlink($local);
            throw new ToolboxException("Herunterladen von $rel fehlgeschlagen (Antwort $code)." . $this->hint((int)$code));
        }
    }

    public function getString(string $rel): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'gxtb');
        try {
            $this->get($rel, $tmp);
            return (string)file_get_contents($tmp);
        } finally {
            @unlink($tmp);
        }
    }

    /** Unterordner direkt im Zielordner (= Backups) */
    public function listDirs(): array
    {
        $out = [];
        switch ($this->c['type']) {
            case 'webdav':
                $this->mkdirs('');
                [$code, $body] = $this->curl(rtrim((string)$this->c['url'], '/') . '/' . $this->full('') . '/',
                                             $this->auth() + [CURLOPT_CUSTOMREQUEST => 'PROPFIND', CURLOPT_HTTPHEADER => ['Depth: 1']]);
                if ($code >= 300) {
                    throw new ToolboxException("Zielordner nicht lesbar (Antwort $code)." . $this->hint($code));
                }
                if (preg_match_all('#<[a-z0-9]*:?href>([^<]+)</[a-z0-9]*:?href>#i', $body, $m)) {
                    foreach ($m[1] as $href) {
                        $n = basename(rawurldecode(rtrim($href, '/')));
                        if (preg_match(Backups::NAME_RE, $n)) {
                            $out[] = $n;
                        }
                    }
                }
                break;
            case 's3':
                $token = '';
                do {
                    $q = ['list-type' => '2', 'prefix' => $this->base() === '' ? '' : $this->base() . '/', 'delimiter' => '/'];
                    if ($token !== '') {
                        $q['continuation-token'] = $token;
                    }
                    [$code, $body] = $this->s3('GET', '', $q);
                    if ($code >= 300) {
                        throw new ToolboxException("Bucket nicht lesbar (Antwort $code)." . $this->hint($code) . ' ' . $this->s3Error($body));
                    }
                    if (preg_match_all('#<Prefix>([^<]+)</Prefix>#', $body, $m)) {
                        foreach ($m[1] as $p) {
                            $n = basename(rtrim(html_entity_decode($p), '/'));
                            if (preg_match(Backups::NAME_RE, $n)) {
                                $out[] = $n;
                            }
                        }
                    }
                    $token = preg_match('#<NextContinuationToken>([^<]+)<#', $body, $mm) ? html_entity_decode($mm[1]) : '';
                } while ($token !== '');
                break;
            default:
                [$code, $body] = $this->curl($this->fileUrl('') . '/', $this->ftpOpts() + [CURLOPT_DIRLISTONLY => true]);
                foreach (preg_split('/\r?\n/', $body) as $n) {
                    $n = basename(trim($n));
                    if (preg_match(Backups::NAME_RE, $n)) {
                        $out[] = $n;
                    }
                }
        }
        $out = array_values(array_unique($out));
        rsort($out);
        return $out;
    }

    /** Backup-Ordner samt Inhalt löschen (Dateinamen aus dem Manifest) */
    public function deleteBackup(string $name, array $files): void
    {
        $rels = array_map(static fn($f) => "$name/$f", $files);
        $rels[] = "$name/manifest.json";
        switch ($this->c['type']) {
            case 'webdav':
                $this->curl(rtrim((string)$this->c['url'], '/') . '/' . $this->full($name) . '/', $this->auth() + [CURLOPT_CUSTOMREQUEST => 'DELETE']);
                break;
            case 's3':
                foreach ($rels as $r) {
                    $this->s3('DELETE', $r);
                }
                break;
            default:
                $cmd = [];
                foreach ($rels as $r) {
                    $cmd[] = ($this->c['type'] === 'sftp' ? 'rm ' : 'DELE ') . $this->pathOnly($r);
                }
                $cmd[] = ($this->c['type'] === 'sftp' ? 'rmdir ' : 'RMD ') . $this->pathOnly($name);
                // jeden Befehl einzeln: fehlt eine Datei, sollen die anderen trotzdem gelöscht werden
                foreach ($cmd as $c) {
                    try {
                        $this->curl($this->fileUrl('') . '/', $this->ftpOpts() + [CURLOPT_QUOTE => [$c], CURLOPT_NOBODY => true]);
                    } catch (\Throwable $e) {
                    }
                }
        }
    }

    private function pathOnly(string $rel): string
    {
        $p = '/' . trim($this->base() . '/' . $rel, '/');
        return $this->c['type'] === 'sftp' && strpos($this->base(), '/') !== 0 ? '~' . $p : $p;
    }

    private function mkdirs(string $rel): void
    {
        if ($this->c['type'] !== 'webdav') {
            return;
        }
        $parts = array_filter(explode('/', trim($this->base() . '/' . trim($rel, '/.'), '/')), 'strlen');
        $cur   = rtrim((string)$this->c['url'], '/');
        foreach ($parts as $p) {
            $cur .= '/' . rawurlencode($p);
            $this->curl($cur . '/', $this->auth() + [CURLOPT_CUSTOMREQUEST => 'MKCOL']);   // 405 = gibt es schon
        }
    }

    private function hint(int $code): string
    {
        if ($code === 401 || $code === 403) {
            return ' Benutzername/Passwort bzw. Schlüssel prüfen.';
        }
        if ($code === 404) {
            return ' Adresse/Zielordner bzw. Bucket prüfen.';
        }
        if ($code === 507) {
            return ' Der externe Speicher ist voll.';
        }
        return '';
    }

    private function s3Error(string $body): string
    {
        return preg_match('#<Message>([^<]+)</Message>#', $body, $m) ? html_entity_decode($m[1]) : '';
    }

    /** Verbindung testen: kleine Datei schreiben, lesen, auflisten, löschen */
    public function test(): string
    {
        $name = date('Y-m-d') . '_000000_db_verbindungstest';
        $this->putString("$name/manifest.json", '{"test":true}');
        $back = $this->getString("$name/manifest.json");
        if (strpos($back, '"test"') === false) {
            throw new ToolboxException('Testdatei konnte geschrieben, aber nicht wieder gelesen werden.');
        }
        $this->listDirs();
        $this->deleteBackup($name, []);
        return 'Verbindung in Ordnung: Schreiben, Lesen, Auflisten und Löschen funktionieren.';
    }
}
