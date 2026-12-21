<?php
/* --------------------------------------------------------------
   GX-Toolbox by KeinFabi – Health.php
   Gesundheits-Übersicht: schnelle Prüfungen mit Ampel und verständlichem Hinweis.
   Jede Prüfung: ['id','label','level'(ok|info|warn|error),'text','hint'].
   Nur lesend – hier wird nichts verändert.
   -------------------------------------------------------------- */
declare(strict_types=1);

namespace GXModules\KeinFabi\GXToolbox\Engine;

final class Health
{
    /** Ende der Sicherheits-Updates je PHP-Version (php.net/supported-versions) */
    private const PHP_EOL = ['7.4' => '2022-11-28', '8.0' => '2023-11-26', '8.1' => '2025-12-31', '8.2' => '2026-12-31',
                             '8.3' => '2027-12-31', '8.4' => '2028-12-31', '8.5' => '2029-12-31'];

    private static function item(string $id, string $label, string $level, string $text, string $hint = ''): array
    {
        return compact('id', 'label', 'level', 'text', 'hint');
    }

    public static function run(Storage $st, Shop $shop): array
    {
        $out  = [];
        $root = $shop->root;
        $isTest = is_file("$root/robots.txt") && trim(str_replace("\r", '', (string)file_get_contents("$root/robots.txt"))) === "User-agent: *\nDisallow: /";
        foreach (['php', 'limits', 'disk', 'ssl', 'reach', 'backup', 'offsite', 'cron', 'version', 'installer', 'configure',
                  'robots', 'errors', 'admins', 'cache', 'logs', 'offline'] as $c) {
            try {
                $r = self::{'c' . ucfirst($c)}($st, $shop, $isTest);
                if ($r) {
                    $out[] = $r;
                }
            } catch (\Throwable $e) {
                $out[] = self::item($c, $c, 'info', 'Konnte nicht geprüft werden: ' . $e->getMessage());
            }
        }
        $order = ['error' => 0, 'warn' => 1, 'info' => 2, 'ok' => 3];
        usort($out, static fn($a, $b) => $order[$a['level']] <=> $order[$b['level']]);
        $sum = ['error' => 0, 'warn' => 0, 'info' => 0, 'ok' => 0];
        foreach ($out as $o) {
            $sum[$o['level']]++;
        }
        return ['items' => $out, 'sum' => $sum, 'when' => date('d.m.Y H:i'), 'isTestshop' => $isTest];
    }

    private static function cPhp(): array
    {
        $v   = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
        $eol = self::PHP_EOL[$v] ?? null;
        if ($eol === null) {
            return self::item('php', 'PHP-Version', 'info', 'PHP ' . PHP_VERSION);
        }
        $days = (int)floor((strtotime($eol) - time()) / 86400);
        if ($days < 0) {
            return self::item('php', 'PHP-Version', 'error', 'PHP ' . PHP_VERSION . ' bekommt seit ' . date('d.m.Y', strtotime($eol)) . ' keine Sicherheits-Updates mehr.',
                              'Beim Hoster auf eine neuere PHP-Version umstellen – vorher im Testshop prüfen, welche Gambio unterstützt.');
        }
        if ($days < 120) {
            return self::item('php', 'PHP-Version', 'warn', 'PHP ' . PHP_VERSION . ' bekommt nur noch bis ' . date('d.m.Y', strtotime($eol)) . " Sicherheits-Updates ($days Tage).",
                              'Rechtzeitig auf eine neuere PHP-Version umstellen (erst im Testshop testen).');
        }
        return self::item('php', 'PHP-Version', 'ok', 'PHP ' . PHP_VERSION . ' (Sicherheits-Updates bis ' . date('d.m.Y', strtotime($eol)) . ')');
    }

    private static function bytes(string $v): int
    {
        $v = trim($v);
        if ($v === '' || $v === '-1') {
            return PHP_INT_MAX;
        }
        $n = (int)$v;
        switch (strtolower(substr($v, -1))) {
            case 'g': return $n * 1073741824;
            case 'm': return $n * 1048576;
            case 'k': return $n * 1024;
        }
        return $n;
    }

    private static function cLimits(): array
    {
        $mem = (string)ini_get('memory_limit');
        if (self::bytes($mem) < 256 * 1048576) {
            return self::item('limits', 'PHP-Speicher', 'warn', "memory_limit ist $mem.", 'Gambio empfiehlt mindestens 256M (beim Hoster oder in .user.ini einstellbar).');
        }
        return self::item('limits', 'PHP-Speicher', 'ok', "memory_limit $mem, max_execution_time " . (int)ini_get('max_execution_time') . ' s');
    }

    private static function cDisk(Storage $st, Shop $shop): array
    {
        $free  = @disk_free_space($shop->root);
        $total = @disk_total_space($shop->root);
        if (!$free || !$total) {
            return self::item('disk', 'Speicherplatz', 'info', 'Freier Speicher nicht ermittelbar (beim Hoster nachsehen).');
        }
        $pct  = $free / $total * 100;
        $text = Util::hsize((float)$free) . ' frei von ' . Util::hsize((float)$total) . ' (' . round($pct) . ' %)';
        if ($free < 2 * 1073741824) {
            return self::item('disk', 'Speicherplatz', 'error', $text, 'Sehr knapp: Backups und Updates können fehlschlagen. Alte Backups löschen oder extern speichern, „Aufräumen“ nutzen.');
        }
        if ($pct < 10) {
            return self::item('disk', 'Speicherplatz', 'warn', $text, 'Wird knapp – unter „Zusatzfunktionen → Aufräumen“ und bei den Backups nachsehen.');
        }
        return self::item('disk', 'Speicherplatz', 'ok', $text);
    }

    private static function cSsl(Storage $st, Shop $shop): ?array
    {
        if (stripos($shop->url, 'https://') !== 0) {
            return self::item('ssl', 'SSL-Zertifikat', 'warn', 'Der Shop läuft ohne https.', 'Beim Hoster ein (kostenloses) Let’s-Encrypt-Zertifikat aktivieren.');
        }
        $host = (string)parse_url($shop->url, PHP_URL_HOST);
        $port = (int)(parse_url($shop->url, PHP_URL_PORT) ?: 443);
        $ctx  = stream_context_create(['ssl' => ['capture_peer_cert' => true, 'verify_peer' => false, 'verify_peer_name' => false, 'SNI_enabled' => true, 'peer_name' => $host]]);
        $s    = @stream_socket_client("ssl://$host:$port", $en, $es, 10, STREAM_CLIENT_CONNECT, $ctx);
        if (!$s) {
            return self::item('ssl', 'SSL-Zertifikat', 'info', "Zertifikat von $host nicht abrufbar ($es).");
        }
        $cert = openssl_x509_parse(stream_context_get_params($s)['options']['ssl']['peer_certificate'] ?? '');
        fclose($s);
        if (!$cert) {
            return self::item('ssl', 'SSL-Zertifikat', 'info', 'Zertifikat nicht lesbar.');
        }
        $days = (int)floor(((int)$cert['validTo_time_t'] - time()) / 86400);
        $text = 'gültig bis ' . date('d.m.Y', (int)$cert['validTo_time_t']) . " ($days Tage), ausgestellt von " . ($cert['issuer']['O'] ?? $cert['issuer']['CN'] ?? '?');
        if ($days < 3) {
            return self::item('ssl', 'SSL-Zertifikat', 'error', $text, 'Läuft gleich ab – Besucher sehen dann eine Warnung. Beim Hoster die Verlängerung prüfen.');
        }
        if ($days < 14) {
            return self::item('ssl', 'SSL-Zertifikat', 'warn', $text, 'Normalerweise verlängert sich Let’s Encrypt automatisch ~30 Tage vorher – hier offenbar nicht. Beim Hoster prüfen.');
        }
        return self::item('ssl', 'SSL-Zertifikat', 'ok', $text);
    }

    private static function cReach(Storage $st, Shop $shop, bool $isTest): array
    {
        $t0 = microtime(true);
        [$code] = Util::http(rtrim($shop->url, '/') . '/', 20);
        $ms = (int)((microtime(true) - $t0) * 1000);
        if ($code === 0 || $code >= 500) {
            return self::item('reach', 'Startseite', 'error', "Startseite antwortet mit HTTP $code.", 'Fehlerprotokoll prüfen (logs/ bzw. beim Hoster).');
        }
        if ($code === 401 && $isTest) {
            return self::item('reach', 'Startseite', 'ok', "Passwortschutz aktiv (Testshop), Antwort in $ms ms");
        }
        $lvl = $ms > 3000 ? 'warn' : 'ok';
        return self::item('reach', 'Startseite', $lvl, "HTTP $code in $ms ms", $lvl === 'warn' ? 'Langsam: Cache leeren/aufwärmen, Bilder prüfen, ggf. Hosting-Tarif.' : '');
    }

    private static function cBackup(Storage $st, Shop $shop): array
    {
        $h = Scheduler::health($st, $shop);
        $lvl = ['ok' => 'ok', 'warn' => 'warn', 'error' => 'error'][$h['level']] ?? 'info';
        return self::item('backup', 'Backups', $lvl, $h['text'], $lvl !== 'ok' ? 'Reiter „Backups“.' : '');
    }

    private static function cOffsite(Storage $st, Shop $shop, bool $isTest): ?array
    {
        if ($isTest) {
            return null;
        }
        $r = (array)($st->settings()['remote'] ?? []);
        if (empty($r['type'])) {
            return self::item('offsite', 'Externe Backups', 'warn', 'Backups liegen nur auf diesem Server.',
                              'Fällt der Server aus, sind die Backups mit weg. Unter „Backups“ → „Extern speichern“ einen externen Speicher einrichten.');
        }
        if (empty($r['auto'])) {
            return self::item('offsite', 'Externe Backups', 'info', 'Externer Speicher eingerichtet, automatische Backups werden aber nicht extern gespeichert.');
        }
        return self::item('offsite', 'Externe Backups', 'ok', 'Automatische Backups werden zusätzlich extern gespeichert (' . (Remote::TYPES[$r['type']] ?? $r['type']) . ').');
    }

    private static function cCron(Storage $st): ?array
    {
        $set = $st->settings();
        if (empty($set['auto']['active']) && empty($set['selfUpdate']['auto'])) {
            return null;
        }
        $last = (int)(Util::json(Scheduler::stateFile($st))['lastTick'] ?? 0);
        if (time() - $last > 3 * 3600) {
            return self::item('cron', 'Zeitplaner', 'warn', $last ? 'Zuletzt gelaufen: ' . date('d.m.Y H:i', $last) : 'Noch nie gelaufen.',
                              'Automatische Backups/Updates brauchen den Cronjob – Reiter „Backups“ → „Automatische Backups“.');
        }
        return self::item('cron', 'Zeitplaner', 'ok', 'Läuft (zuletzt ' . date('H:i', $last) . ' Uhr).');
    }

    private static function cVersion(Storage $st, Shop $shop): array
    {
        $file = ltrim($shop->version(), 'vV');
        $db   = preg_match('/(\d+(?:\.\d+)+)/', (string)$shop->connect()->conf('gm_configuration/INSTALLED_VERSION'), $m) ? $m[1] : '';
        if ($db !== '' && $file !== '' && version_compare($file, $db, '!=')) {
            return self::item('version', 'Gambio-Version', 'error', "Dateien sind v$file, die Datenbank meldet v$db.",
                              'Ein Update ist nicht vollständig durchgelaufen. Den Gambio-Updater (/gambio_updater) erneut ausführen.');
        }
        return self::item('version', 'Gambio-Version', 'info', 'Gambio v' . ($file ?: $db) . ' – Updates prüfen auf gambio-support.de, einspielen im Reiter „Gambio-Update“.');
    }

    private static function cInstaller(Storage $st, Shop $shop): ?array
    {
        $root = $shop->root;
        if (is_dir("$root/gambio_installer")) {
            return self::item('installer', 'Installations-Ordner', 'error', 'Der Ordner „gambio_installer“ liegt noch im Shop.',
                              'Sicherheitsrisiko: Darüber lässt sich der Shop neu einrichten. Den Ordner per FTP löschen (oder unter „Zusatzfunktionen → Aufräumen“).');
        }
        if (is_file("$root/gxtoolbox-installer.php")) {
            return self::item('installer', 'Installations-Datei', 'warn', 'gxtoolbox-installer.php liegt noch im Shop.', 'Wird nicht mehr gebraucht – unter „Zusatzfunktionen → Aufräumen“ löschen.');
        }
        return null;
    }

    private static function cConfigure(Storage $st, Shop $shop): array
    {
        $w = [];
        foreach (['includes/configure.php', 'admin/includes/configure.php', 'includes/configure.org.php', 'admin/includes/configure.org.php'] as $f) {
            if (is_file($shop->root . "/$f") && is_writable($shop->root . "/$f")) {
                $w[] = $f;
            }
        }
        if ($w) {
            return self::item('configure', 'Schreibschutz configure', 'warn', 'Beschreibbar: ' . implode(', ', $w),
                              'Per FTP die Rechte auf 444 setzen (Gambio meldet das auch im Admin).');
        }
        return self::item('configure', 'Schreibschutz configure', 'ok', 'Die Zugangsdaten-Dateien sind schreibgeschützt.');
    }

    private static function cRobots(Storage $st, Shop $shop, bool $isTest): ?array
    {
        if ($isTest) {
            return self::item('robots', 'Suchmaschinen', 'ok', 'Testshop: für Suchmaschinen gesperrt (richtig so).');
        }
        $r = (string)@file_get_contents($shop->root . '/robots.txt');
        if (preg_match('/^\s*Disallow:\s*\/\s*$/mi', $r) && !preg_match('/^\s*Disallow:\s*\/\S/mi', $r)) {
            return self::item('robots', 'Suchmaschinen', 'error', 'robots.txt sperrt den kompletten Live-Shop für Suchmaschinen.',
                              'Vermutlich aus einem Testshop übernommen. Im Admin unter SEO/robots.txt neu erzeugen lassen.');
        }
        return null;
    }

    private static function cErrors(): ?array
    {
        if (filter_var(ini_get('display_errors'), FILTER_VALIDATE_BOOLEAN) || ini_get('display_errors') === 'stdout') {
            return self::item('errors', 'Fehleranzeige', 'warn', 'PHP zeigt Fehlermeldungen öffentlich an (display_errors).',
                              'Verrät Pfade und Details an Besucher. Beim Hoster display_errors ausschalten.');
        }
        return null;
    }

    private static function cAdmins(Storage $st, Shop $shop): array
    {
        $db   = $shop->connect();
        $rows = $db->rows("SELECT customers_id, customers_firstname, customers_lastname, customers_email_address, customers_date_added
                           FROM customers WHERE customers_status = 0 ORDER BY customers_date_added DESC");
        $new  = array_filter($rows, static fn($r) => strtotime((string)$r['customers_date_added']) > time() - 30 * 86400);
        $list = implode(', ', array_map(static fn($r) => trim($r['customers_firstname'] . ' ' . $r['customers_lastname']) . ' <' . $r['customers_email_address'] . '>', array_slice($rows, 0, 6)));
        if ($new) {
            return self::item('admins', 'Admin-Konten', 'warn', count($rows) . ' Admins, davon ' . count($new) . ' in den letzten 30 Tagen neu: ' . $list,
                              'Sind alle bekannt? Unbekannte Admins sind ein typisches Zeichen für einen Einbruch.');
        }
        return self::item('admins', 'Admin-Konten', count($rows) > 5 ? 'info' : 'ok', count($rows) . ' Admin-Konto/-Konten: ' . $list);
    }

    private static function cCache(Storage $st, Shop $shop): array
    {
        $size = Cleanup::dirSize($shop->root . '/cache', microtime(true) + 5);
        if ($size > 3 * 1073741824) {
            return self::item('cache', 'Cache', 'warn', 'Cache belegt ' . Util::hsize((float)$size) . '.', 'Unter „Zusatzfunktionen → Aufräumen“ leeren.');
        }
        return self::item('cache', 'Cache', 'ok', 'Cache belegt ' . Util::hsize((float)$size) . '.');
    }

    private static function cLogs(Storage $st, Shop $shop): ?array
    {
        $d = $shop->root . '/logs';
        if (!is_dir($d)) {
            return null;
        }
        $size = Cleanup::dirSize($d, microtime(true) + 5);
        $recent = 0;
        foreach (glob("$d/*error*") ?: [] as $f) {
            if (filemtime($f) > time() - 86400) {
                $recent++;
            }
        }
        $txt = 'Protokolle belegen ' . Util::hsize((float)$size) . ($recent ? ", $recent Fehlerprotokoll(e) in den letzten 24 Std. geändert" : '');
        if ($size > 1073741824) {
            return self::item('logs', 'Protokolle', 'warn', $txt, 'Unter „Zusatzfunktionen → Aufräumen“ alte Protokolle löschen.');
        }
        return self::item('logs', 'Protokolle', $recent ? 'info' : 'ok', $txt, $recent ? 'Bei Problemen im Ordner logs/ die neuesten Fehlerprotokolle ansehen.' : '');
    }

    private static function cOffline(Storage $st, Shop $shop, bool $isTest): ?array
    {
        $off = (string)$shop->connect()->conf('gm_configuration/GM_SHOP_OFFLINE') === 'checked';
        if ($off && !$isTest) {
            return self::item('offline', 'Shop-Status', 'warn', 'Der Shop ist offline – Kunden sehen die Wartungsseite.', 'Unter „Zusatzfunktionen → Wartungsmodus“ wieder online schalten.');
        }
        return null;
    }
}
