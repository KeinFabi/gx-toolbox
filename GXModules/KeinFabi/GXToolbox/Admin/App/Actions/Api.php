<?php
/* --------------------------------------------------------------
   GX-Toolbox by KeinFabi – Api.php
   Alle Aktionen der Admin-Seite (nur für angemeldete Admins, mit CSRF-Schutz).
   Lange Arbeiten werden als Auftrag angelegt; abgearbeitet werden sie von
   runner.php (ohne Gambio), damit sie auch eine Wiederherstellung überstehen.
   -------------------------------------------------------------- */
declare(strict_types=1);

namespace GXModules\KeinFabi\GXToolbox\Admin\App\Actions;

use Gambio\Admin\Application\Http\AdminModuleAction;
use Gambio\Core\Application\Http\Request;
use Gambio\Core\Application\Http\Response;
use GXModules\KeinFabi\GXToolbox\Engine\Backups;
use GXModules\KeinFabi\GXToolbox\Engine\Job;
use GXModules\KeinFabi\GXToolbox\Engine\Scheduler;
use GXModules\KeinFabi\GXToolbox\Engine\Shop;
use GXModules\KeinFabi\GXToolbox\Engine\Storage;
use GXModules\KeinFabi\GXToolbox\Engine\TestshopJob;
use GXModules\KeinFabi\GXToolbox\Engine\Update;
use GXModules\KeinFabi\GXToolbox\Engine\Htaccess;
use GXModules\KeinFabi\GXToolbox\Engine\SelfUpdate;
use GXModules\KeinFabi\GXToolbox\Engine\Remote;
use GXModules\KeinFabi\GXToolbox\Engine\Health;
use GXModules\KeinFabi\GXToolbox\Engine\Integrity;
use GXModules\KeinFabi\GXToolbox\Engine\Cleanup;
use GXModules\KeinFabi\GXToolbox\Engine\Extras;
use GXModules\KeinFabi\GXToolbox\Engine\Cron;
use GXModules\KeinFabi\GXToolbox\Engine\Leftovers;
use GXModules\KeinFabi\GXToolbox\Engine\ToolboxException;
use GXModules\KeinFabi\GXToolbox\Engine\Util;

require_once __DIR__ . '/../../../Engine/bootstrap.php';

class Api extends AdminModuleAction
{
    public static function shopRoot(): string
    {
        return dirname(__DIR__, 6);
    }

    public static function storage(): Storage
    {
        return new Storage(self::shopRoot(), $_SERVER['DOCUMENT_ROOT'] ?? null);
    }

    public static function csrf(): string
    {
        if (empty($_SESSION['gxtb_csrf'])) {
            $_SESSION['gxtb_csrf'] = Util::randomToken(16);
        }
        return $_SESSION['gxtb_csrf'];
    }

    public function handle(Request $request, Response $response): Response
    {
        @set_time_limit(180);
        $in = (array)$request->getParsedBody();
        try {
            if (empty($_SESSION['gxtb_csrf']) || !hash_equals($_SESSION['gxtb_csrf'], (string)($in['csrf'] ?? ''))) {
                throw new ToolboxException('Sitzung abgelaufen – bitte die Seite neu laden.');
            }
            $do = (string)($in['do'] ?? '');
            if (!preg_match('/^[a-zA-Z]+$/', $do) || !method_exists($this, 'do' . ucfirst($do))) {
                throw new ToolboxException('Unbekannte Aktion');
            }
            $data = $this->{'do' . ucfirst($do)}($in);
            return $response->withJson(['ok' => true] + $data);
        } catch (ToolboxException $e) {
            return $response->withJson(['ok' => false, 'error' => $e->getMessage()]);
        } catch (\Throwable $e) {
            return $response->withJson(['ok' => false, 'error' => 'Interner Fehler: ' . $e->getMessage()
                                                                 . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')']);
        }
    }

    // ------------------------------------------------------------------
    private function doOverview(array $in): array
    {
        $st   = self::storage();
        $shop = new Shop(self::shopRoot());
        $set  = $st->settings();
        if ($set['cronKey'] === '') {
            $set['cronKey'] = Util::randomToken(16);
            $st->saveSettings($set);
        }
        $dir     = $st->backupDir($shop);
        $running = Job::running($st);
        $db      = $shop->connect();
        $gambioCron = (string)$db->conf('cronjobs/GXToolboxBackup/active') === 'true';
        $testshops = [];
        foreach ($shop->subShops() as $s) {
            $testshops[] = ['sub' => $s, 'url' => $shop->url . '/' . $s];
        }
        $isTestshop = self::isTestshop($shop);
        $cronUrls   = self::cronUrls($shop, $set);
        $cronAuto   = self::ensureCron($set, $isTestshop);
        $lastTick   = (int)(Util::json(Scheduler::stateFile($st))['lastTick'] ?? 0);
        return [
            'shop'      => ['url' => $shop->url, 'host' => $shop->host, 'root' => $shop->root, 'version' => $shop->version(),
                            'db' => $shop->db['name'], 'dbSize' => Util::hsize((float)$db->size()),
                            'offline' => (string)$db->conf('gm_configuration/GM_SHOP_OFFLINE') === 'checked',
                            'isTestshop' => $isTestshop],
            'health'    => Scheduler::health($st, $shop),
            'settings'  => ['auto' => $set['auto'], 'backupDir' => $set['backupDir']],
            'storage'   => ['dataDir' => $st->dataDir, 'backupDir' => $dir, 'insideWebroot' => $st->insideWebroot,
                            'free' => ($f = Util::freeSpace($dir)) === null ? '?' : Util::hsize($f)],
            'backups'   => Backups::list($dir),
            'running'   => $running ? ['id' => $running['id'], 'token' => $running['token'], 'title' => $running['title'],
                                       'type' => $running['type']] : null,
            'cron'      => [
                'gambioActive' => $gambioCron,
                'gambioUrl'    => $cronUrls['gambio'],
                'directUrl'    => $cronUrls['direct'],
                'lastTick'     => $lastTick,
                'local'        => Cron::status($st, $shop->root, $lastTick) + ['justInstalled' => $cronAuto !== null && $cronAuto['ok'],
                                                                              'needed' => !empty($set['auto']['active']) || !empty($set['selfUpdate']['auto'])],
            ],
            'testshops' => $testshops,
            'remote'    => ['type' => (string)($set['remote']['type'] ?? ''), 'auto' => !empty($set['remote']['auto'])],
            'testshopSaved' => ($ts = self::savedTestshop()) ? array_diff_key($ts, ['params' => 1]) : null,
            'extras'    => [
                'hidePaypal3Notice' => (string)$db->conf('modules/KeinFabiGXToolbox/hidePaypal3Notice') === '1',
                'paypal3Installed'  => in_array('paypal3.php', explode(';', (string)$db->conf('configuration/MODULE_PAYMENT_INSTALLED')), true),
            ],
            'csrf'      => self::csrf(),
        ];
    }

    private function newJob(string $type, array $params): array
    {
        $st = self::storage();
        Job::gc($st);
        $job = Job::create($st, $type, $params);
        return ['job' => ['id' => $job->s['id'], 'token' => $job->s['token'], 'title' => $job->s['title']]];
    }

    private function doBackup(array $in): array
    {
        $type = (string)($in['type'] ?? 'voll');
        if (!in_array($type, ['voll', 'db', 'dateien'], true)) {
            throw new ToolboxException('Ungültige Backup-Art');
        }
        return $this->newJob('backup', ['shopRoot' => self::shopRoot(), 'type' => $type, 'trigger' => 'manuell']);
    }

    private function backupPath(array $in): string
    {
        $st = self::storage();
        return Backups::path($st->backupDir(new Shop(self::shopRoot())), (string)($in['name'] ?? ''));
    }

    private function doVerify(array $in): array
    {
        $dir = $this->backupPath($in);
        $st  = [];
        $end = microtime(true) + 120;
        while (!Backups::verify($dir, $st, microtime(true) + 10)) {
            if (microtime(true) > $end) {
                throw new ToolboxException('Backup ist zu groß, um es hier in einem Zug zu prüfen. Die Prüfung läuft bei jeder Wiederherstellung automatisch.');
            }
        }
        return ['verifyOk' => $st['ok'], 'message' => $st['msg']];
    }

    private function doDelete(array $in): array
    {
        $dir = $this->backupPath($in);
        Backups::delete($dir);
        if (is_dir($dir)) {
            throw new ToolboxException('Backup konnte nicht vollständig gelöscht werden (Rechte?).');
        }
        return [];
    }

    private function doRestore(array $in): array
    {
        $shop = new Shop(self::shopRoot());
        $this->backupPath($in);
        $what = (string)($in['what'] ?? 'alles');
        if (!in_array($what, ['alles', 'db', 'dateien'], true)) {
            throw new ToolboxException('Ungültige Auswahl');
        }
        if (strcasecmp(trim((string)($in['confirm'] ?? '')), preg_replace('/:\d+$/', '', $shop->host)) !== 0) {
            throw new ToolboxException('Zur Bestätigung bitte genau die Shop-Adresse eintippen: ' . preg_replace('/:\d+$/', '', $shop->host));
        }
        return $this->newJob('restore', ['shopRoot' => $shop->root, 'backup' => (string)$in['name'], 'what' => $what,
                                         'safety' => !empty($in['safety'])]);
    }

    private function doSaveSettings(array $in): array
    {
        $st  = self::storage();
        $set = $st->settings();
        $a   = (array)($in['auto'] ?? []);
        $int = static function ($v, int $min, int $max, int $def): int {
            return is_numeric($v) ? max($min, min($max, (int)$v)) : $def;
        };
        $time = (string)($a['time'] ?? '03:15');
        if (!preg_match('/^([01]?\d|2[0-3]):[0-5]\d$/', $time)) {
            throw new ToolboxException('Uhrzeit bitte als HH:MM angeben, z.B. 03:15');
        }
        $set['auto'] = [
            'active'       => !empty($a['active']) && $a['active'] !== 'false',
            'time'         => $time,
            'dbEveryHours' => $int($a['dbEveryHours'] ?? 4, 0, 24, 4),
            'keepDbHours'  => $int($a['keepDbHours'] ?? 48, 1, 24 * 30, 48),
            'keepDaily'    => $int($a['keepDaily'] ?? 7, 1, 60, 7),
            'keepWeekly'   => $int($a['keepWeekly'] ?? 4, 0, 52, 4),
            'keepMonthly'  => $int($a['keepMonthly'] ?? 6, 0, 36, 6),
        ];
        $st->saveSettings($set);
        self::syncCron($set);
        $c = self::ensureCron($set);
        return ['message' => ($set['auto']['active'] ? 'Gespeichert – automatische Backups sind AN.' : 'Gespeichert – automatische Backups sind aus.')
                             . ($c && $c['ok'] ? ' Der Cronjob wurde auf dem Server automatisch eingerichtet.' : '')];
    }

    private static function isTestshop(Shop $shop): bool
    {
        return is_file($shop->root . '/robots.txt')
            && trim(str_replace("\r", '', (string)file_get_contents($shop->root . '/robots.txt'))) === "User-agent: *\nDisallow: /";
    }

    private static function cronUrls(Shop $shop, array $set): array
    {
        $token = class_exists('LogControl') ? (string)\LogControl::get_secure_token() : '';
        return ['gambio' => $token !== '' ? $shop->url . '/shop.php?do=Cronjobs/Run&token=' . $token : '',
                'direct' => $shop->url . '/' . Storage::MODULE_REL . '/runner.php?action=cron&key=' . $set['cronKey']];
    }

    /** Cronjob auf dem Server selbst einrichten, falls nötig und möglich (Gambio-Adresse: startet auch Gambios eigene Aufgaben) */
    private static function ensureCron(array $set, ?bool $isTestshop = null): ?array
    {
        if ($set['cronKey'] === '') {
            return null;
        }
        $st   = self::storage();
        $shop = new Shop(self::shopRoot());
        $u    = self::cronUrls($shop, $set);
        try {
            return Cron::ensure($st, $shop->root, $u['gambio'] ?: $u['direct'],
                                !empty($set['auto']['active']) || !empty($set['selfUpdate']['auto']),
                                (int)(Util::json(Scheduler::stateFile($st))['lastTick'] ?? 0), $isTestshop ?? self::isTestshop($shop));
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function doCronInstall(array $in): array
    {
        $set  = self::storage()->settings();
        $shop = new Shop(self::shopRoot());
        $u    = self::cronUrls($shop, $set);
        $r    = Cron::install(self::storage(), $shop->root, $u['gambio'] ?: $u['direct']);
        if (!$r['ok']) {
            throw new ToolboxException('Automatisch einrichten geht hier nicht: ' . $r['error'] . ' Bitte den Cronjob beim Hoster eintragen (Adresse siehe unten).');
        }
        return ['message' => 'Cronjob auf dem Server eingerichtet (ruft jede Minute den Zeitplaner auf). In 1–2 Minuten sollte „zuletzt aufgerufen“ aktuell sein.'];
    }

    private function doCronRemove(array $in): array
    {
        Cron::remove(self::storage(), self::shopRoot());
        return ['message' => 'Cronjob vom Server entfernt. Automatische Backups/Updates laufen jetzt nur noch über einen Cronjob beim Hoster.'];
    }

    /** Gambios zeitgesteuerte Aufgabe läuft, wenn automatische Backups ODER automatische Modul-Updates an sind */
    private static function syncCron(array $set): void
    {
        $on = !empty($set['auto']['active']) || !empty($set['selfUpdate']['auto']);
        $db = (new Shop(self::shopRoot()))->connect();
        foreach (['active' => $on ? 'true' : 'false', 'interval' => '* * * * *'] as $k => $v) {
            if ($k === 'interval' && $db->conf("cronjobs/GXToolboxBackup/interval") !== null) {
                continue;
            }
            $db->q("INSERT INTO gx_configurations (`key`,`value`) VALUES (" . $db->s("cronjobs/GXToolboxBackup/$k") . ',' . $db->s($v)
                   . ') ON DUPLICATE KEY UPDATE `value`=VALUES(`value`)');
        }
    }

    private function doRunScheduler(array $in): array
    {
        return ['message' => Scheduler::tick(self::storage(), self::shopRoot(), 2.0)];
    }

    private function doTestshopCheck(array $in): array
    {
        $shop = new Shop(self::shopRoot());
        $p    = TestshopJob::normalize($shop, $in);
        $r    = TestshopJob::preflight(self::storage(), $p);
        return ['check' => $r, 'targetUrl' => $p['targetUrl'], 'targetDir' => $p['targetDir']];
    }

    /** zuletzt erstellter Testshop (für Auffrischen und Update-Probelauf) */
    private static function savedTestshop(): ?array
    {
        $t = Util::json(self::storage()->dataDir . '/testshop.json', []);
        if (empty($t['params']['targetDir'])) {
            return null;
        }
        $dir = $t['params']['targetDir'];
        return ['targetUrl' => $t['params']['targetUrl'], 'targetDir' => $dir, 'created' => date('d.m.Y H:i', (int)$t['created']),
                'exists' => is_file("$dir/includes/configure.php"), 'params' => $t['params']];
    }

    private function doTestshopRefresh(array $in): array
    {
        $t = self::savedTestshop();
        if (!$t) {
            throw new ToolboxException('Es wurde noch kein Testshop mit der Toolbox erstellt.');
        }
        $p = $t['params'];
        $p['shopRoot'] = self::shopRoot();
        $r = TestshopJob::preflight(self::storage(), $p, true);
        if ($r['errors']) {
            throw new ToolboxException(implode(' ', $r['errors']));
        }
        if (!empty($r['needConfirm'])) {
            throw new ToolboxException('Am gespeicherten Ort liegt inzwischen kein Testshop mehr – bitte im Formular neu erstellen.');
        }
        return $this->newJob('testshop', $p);
    }

    private function doTestshopStart(array $in): array
    {
        $shop = new Shop(self::shopRoot());
        $p    = TestshopJob::normalize($shop, $in);
        $r    = TestshopJob::preflight(self::storage(), $p, true);
        if ($r['errors']) {
            throw new ToolboxException(implode(' ', $r['errors']));
        }
        if (!empty($r['needConfirm'])) {
            throw new ToolboxException('Das Ziel sieht nach einem echten Shop aus. Zum Überschreiben bitte „ÜBERSCHREIBEN“ eintippen.');
        }
        return $this->newJob('testshop', $p);
    }

    // ---------- Gambio-Updates ----------
    private function doUpdateInfo(array $in): array
    {
        $st   = self::storage();
        $shop = new Shop(self::shopRoot());
        $meta = Update::meta($st);
        return ['update' => [
            'package'     => $meta ? array_intersect_key($meta, array_flip(['name', 'from', 'to', 'phpMin', 'files', 'bytes', 'size', 'source', 'when']))
                                     + ['sizeText' => Util::hsize((float)$meta['size']), 'bytesText' => Util::hsize((float)$meta['bytes'])] : null,
            'check'       => $meta ? Update::analyze($st, $shop, $meta) : null,
            'shopVersion' => $shop->version(),
            'php'         => PHP_VERSION,
            'host'        => preg_replace('/:\d+$/', '', $shop->host),
            'htaccess'    => array_diff_key(Htaccess::plan(self::shopRoot()), ['new' => 1]),
            'testshop'    => ($ts = self::savedTestshop()) && $ts['exists'] ? array_diff_key($ts, ['params' => 1]) : null,
            'staging'     => Util::json($st->dataDir . '/staging.json', []) ?: null,
        ]];
    }

    /** .htaccess auf Gambios aktuelle Vorlage bringen (eigene Regeln + Testshop-Block bleiben) */
    private function doHtaccessUpdate(array $in): array
    {
        $shop = new Shop(self::shopRoot());
        $r    = Htaccess::apply($shop->root, $shop->url, !empty($in['dropExtra']) && $in['dropExtra'] !== 'false');
        return ['message' => '.htaccess ist jetzt auf Version ' . $r['version'] . '. Sicherung der alten Datei: ' . $r['backup']
                             . ($r['ownRules'] ? " · {$r['ownRules']} eigene Regel(n) übernommen" : '')
                             . ($r['testshopBlock'] ? ' · Testshop-Schutz übernommen' : '')
                             . ($r['dropped'] ? ' · ' . count($r['dropped']) . ' alte Zeile(n) entfernt (stehen in der Sicherung)' : '')
                             . " · Startseite: HTTP {$r['code']}."];
    }

    private function doUpdateFetch(array $in): array
    {
        $url = Update::checkUrl((string)($in['url'] ?? ''));
        $st  = self::storage();
        if (Job::running($st)) {
            throw new ToolboxException('Es läuft bereits ein Auftrag – bitte warten.');
        }
        Update::discard($st);
        return $this->newJob('fetch', ['url' => $url]);
    }

    /** ZIP in 1-MB-Stücken hochladen (umgeht Upload-Grenzen des Hosters) */
    private function doUpdateUpload(array $in): array
    {
        $st    = self::storage();
        $part  = Update::part($st);
        $off   = (int)($in['offset'] ?? -1);
        $total = (int)($in['total'] ?? 0);
        $name  = basename((string)($in['name'] ?? ''));
        if (!preg_match('/\.zip$/i', $name)) {
            throw new ToolboxException('Bitte die ZIP-Datei des Updates auswählen.');
        }
        if ($total <= 0 || $total > 3 * 1024 ** 3) {
            throw new ToolboxException('Ungültige Dateigröße.');
        }
        if ($off === 0) {
            if (Job::running($st)) {
                throw new ToolboxException('Es läuft bereits ein Auftrag – bitte warten.');
            }
            Update::discard($st);
        }
        clearstatcache(true, $part);
        if ((is_file($part) ? (int)filesize($part) : 0) !== $off) {
            throw new ToolboxException('Der Upload ist aus dem Tritt geraten – bitte erneut hochladen.');
        }
        $f = $_FILES['chunk'] ?? null;
        if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
            throw new ToolboxException('Upload fehlgeschlagen (Fehler ' . ($f['error'] ?? '?') . ').');
        }
        if (file_put_contents($part, (string)file_get_contents($f['tmp_name']), FILE_APPEND) === false) {
            throw new ToolboxException('Kann die Datei nicht speichern (Speicherplatz?).');
        }
        clearstatcache(true, $part);
        $have = (int)filesize($part);
        if ($have >= $total) {
            return $this->newJob('fetch', ['url' => '', 'upload' => $name]);
        }
        return ['have' => $have];
    }

    /**
     * Gambios Merker für die Nacharbeiten nach einem Update (cache/execute_post_update_…) dürfen beim
     * Cache-Leeren nicht verloren gehen: vorher merken ('save'), danach fehlende wieder anlegen ('restore').
     */
    private function doUpdateFlags(array $in): array
    {
        $cache = self::shopRoot() . '/cache';
        $mem   = Update::dir(self::storage()) . '/flags.json';
        $names = ['execute_post_update_shop_extenders', 'execute_post_update_admin_extenders', 'update_shop_offline_page_css.flag'];
        if (($in['op'] ?? '') === 'save') {
            Util::writeJson($mem, array_values(array_filter($names, static fn($n) => is_file("$cache/$n"))));
            return [];
        }
        $back = 0;
        foreach (Util::json($mem) as $n) {
            if (in_array($n, $names, true) && !is_file("$cache/$n") && @touch("$cache/$n")) {
                $back++;
            }
        }
        @unlink($mem);
        return ['restored' => $back];
    }

    // ---------- Modul-Update (die Toolbox aktualisiert sich selbst) ----------
    private function doSelfInfo(array $in): array
    {
        $st = self::storage();
        // automatische Aktualisierung auch beim Öffnen der Toolbox (falls der Zeitplaner nicht läuft)
        if (!Job::running($st) && ($msg = SelfUpdate::autoTick($st)) !== null) {
            return ['self' => ['autoInstalled' => $msg]];
        }
        SelfUpdate::configure($st);
        $su = (array)($st->settings()['selfUpdate'] ?? []);
        $r = ['current' => ShowPage::VERSION, 'backups' => SelfUpdate::backups($st), 'history' => SelfUpdate::history($st),
              'channel' => SelfUpdate::channel(), 'stats' => ($su['stats'] ?? true) !== false,
              'auto' => !empty($st->settings()['selfUpdate']['auto']), 'lastAutoCheck' => SelfUpdate::lastAutoCheck($st),
              'skipped' => SelfUpdate::skipped($st),
              'cronOk' => time() - (int)(Util::json(Scheduler::stateFile($st))['lastTick'] ?? 0) < 3 * 3600, 'feed' => SelfUpdate::FEED];
        try {
            $r['check'] = SelfUpdate::check(ShowPage::VERSION);
        } catch (ToolboxException $e) {
            $r['checkError'] = $e->getMessage();
        }
        return ['self' => $r];
    }

    private function doSaveSelfSettings(array $in): array
    {
        $st  = self::storage();
        $set = $st->settings();
        $b = static fn($v) => !empty($v) && $v !== 'false' && $v !== '0';
        if (isset($in['channel'])) {
            $set['selfUpdate']['channel'] = $in['channel'] === 'beta' ? 'beta' : 'stable';
            $st->saveSettings($set);
            return ['message' => $set['selfUpdate']['channel'] === 'beta' ? 'Beta-Kanal aktiv: Du bekommst neue Versionen früher (zum Testen).' : 'Stabiler Kanal aktiv.'];
        }
        if (isset($in['stats'])) {
            $set['selfUpdate']['stats'] = $b($in['stats']);
            $st->saveSettings($set);
            return ['message' => 'Gespeichert.'];
        }
        $set['selfUpdate']['auto'] = $b($in['auto'] ?? false);
        $st->saveSettings($set);
        self::syncCron($set);
        self::ensureCron($set);
        return ['message' => $set['selfUpdate']['auto']
            ? 'Automatische Aktualisierung ist AN – neue Versionen werden alle paar Stunden gesucht und installiert.'
            : 'Automatische Aktualisierung ist aus.'];
    }

    private function selfGuard(): \GXModules\KeinFabi\GXToolbox\Engine\Storage
    {
        $st = self::storage();
        if (Job::running($st)) {
            throw new ToolboxException('Es läuft gerade ein Auftrag (Backup/Update) – bitte warten, bis er fertig ist.');
        }
        return $st;
    }

    private static function selfMsg(array $r, string $how = 'manuell'): array
    {
        SelfUpdate::log(self::storage(), $how, true, "Sicherung der vorherigen Version: {$r['backup']}", $r['from'], $r['to']);
        return ['message' => "GX-Toolbox ist jetzt auf Version {$r['to']} (vorher {$r['from']}, gesichert als {$r['backup']}). Die Seite wird neu geladen."];
    }

    private function doSelfUpdate(array $in): array
    {
        try {
            $st = $this->selfGuard();
            SelfUpdate::skip($st, '');
            return self::selfMsg(SelfUpdate::updateFromServer($st, ShowPage::VERSION));
        } catch (ToolboxException $e) {
            SelfUpdate::log(self::storage(), 'manuell', false, $e->getMessage(), ShowPage::VERSION);
            throw $e;
        }
    }

    private function doSelfUpload(array $in): array
    {
        $st = $this->selfGuard();
        $f  = $_FILES['zip'] ?? null;
        if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
            throw new ToolboxException('Upload fehlgeschlagen (Fehler ' . ($f['error'] ?? '?') . ').');
        }
        if (!preg_match('/\.zip$/i', (string)$f['name']) || $f['size'] > 20 * 1024 * 1024) {
            throw new ToolboxException('Bitte die ZIP-Datei der GX-Toolbox auswählen.');
        }
        $p = SelfUpdate::dir($st) . '/upload.zip';
        if (!move_uploaded_file($f['tmp_name'], $p)) {
            throw new ToolboxException('Kann die Datei nicht speichern.');
        }
        try {
            return self::selfMsg(SelfUpdate::install($st, $p, ShowPage::VERSION), 'ZIP-Upload');
        } finally {
            @unlink($p);
        }
    }

    private function doSelfRollback(array $in): array
    {
        $st = $this->selfGuard();
        $r  = SelfUpdate::rollback($st, (string)($in['file'] ?? ''), ShowPage::VERSION);
        if (version_compare($r['from'], $r['to'], '>')) {
            SelfUpdate::skip($st, $r['from']);      // sonst spielt die automatische Aktualisierung sie gleich wieder ein
        }
        return self::selfMsg($r, 'Rollback');
    }

    // ---------- Zustand & Sicherheit ----------
    private function doHealth(array $in): array
    {
        $st = self::storage();
        return ['health' => Health::run($st, new Shop(self::shopRoot())), 'integrity' => Integrity::last($st),
                'leftoverSets' => Leftovers::sets($st)];
    }

    private function doIntegrityStart(array $in): array
    {
        return $this->newJob('integrity', ['shopRoot' => self::shopRoot()]);
    }

    private function doLeftovers(array $in): array
    {
        $st = self::storage();
        $op = (string)($in['op'] ?? '');
        if ($op !== 'purge' && Job::running($st)) {
            throw new ToolboxException('Es läuft gerade ein Auftrag (z.B. ein Backup) – bitte danach noch einmal.');
        }
        @set_time_limit(300);
        $id = (string)($in['id'] ?? '');
        switch ($op) {
            case 'remove':
                return ['message' => Leftovers::remove($st, new Shop(self::shopRoot()))];
            case 'undo':
                return ['message' => Leftovers::undo($st, new Shop(self::shopRoot()), $id)];
            case 'purge':
                return ['message' => Leftovers::purge($st, $id)];
        }
        throw new ToolboxException('Unbekannte Aktion.');
    }

    private function doCleanupScan(array $in): array
    {
        return ['items' => Cleanup::scan(self::storage(), new Shop(self::shopRoot()))];
    }

    private function doCleanupRun(array $in): array
    {
        return ['message' => Cleanup::run(self::storage(), new Shop(self::shopRoot()), (string)($in['id'] ?? ''))];
    }

    // ---------- Externer Speicher ----------
    private function doRemoteInfo(array $in): array
    {
        $cfg = (array)(self::storage()->settings()['remote'] ?? []);
        return ['remote' => Remote::publicCfg($cfg), 'types' => Remote::TYPES,
                'sftp' => function_exists('curl_version') && in_array('sftp', curl_version()['protocols'] ?? [], true)];
    }

    private function remoteFromInput(array $in): array
    {
        $st  = self::storage();
        $old = (array)($st->settings()['remote'] ?? []);
        $r   = (array)($in['remote'] ?? []);
        $type = (string)($r['type'] ?? '');
        if ($type !== '' && !isset(Remote::TYPES[$type])) {
            throw new ToolboxException('Unbekannte Speicher-Art.');
        }
        $bool = static fn($v) => !empty($v) && $v !== 'false' && $v !== '0';
        $new  = [
            'type'     => $type,
            'url'      => trim((string)($r['url'] ?? '')),
            'user'     => trim((string)($r['user'] ?? '')),
            'pass'     => ($r['pass'] ?? '') === '' || ($r['pass'] ?? '') === '••••••••' ? (string)($old['pass'] ?? '') : (string)$r['pass'],
            'path'     => trim((string)($r['path'] ?? 'gx-toolbox-backups'), "/ 	") ?: 'gx-toolbox-backups',
            'tls'      => $bool($r['tls'] ?? true),
            'bucket'   => trim((string)($r['bucket'] ?? '')),
            'region'   => trim((string)($r['region'] ?? '')),
            'endpoint' => trim((string)($r['endpoint'] ?? '')),
            'encrypt'  => $bool($r['encrypt'] ?? false),
            'passphrase' => ($r['passphrase'] ?? '') === '' || ($r['passphrase'] ?? '') === '••••••••' ? (string)($old['passphrase'] ?? '') : (string)$r['passphrase'],
            'keep'     => max(1, min(365, (int)($r['keep'] ?? 7))),
            'auto'     => $bool($r['auto'] ?? false),
            'autoWhat' => ($r['autoWhat'] ?? 'voll') === 'alle' ? 'alle' : 'voll',
        ];
        if ($type === 'webdav' && !preg_match('#^https?://#i', $new['url'])) {
            throw new ToolboxException('Bitte die WebDAV-Adresse mit https:// angeben (z.B. https://u12345.your-storagebox.de).');
        }
        if ($type === 's3' && ($new['bucket'] === '' || $new['endpoint'] === '' && $new['region'] === '')) {
            throw new ToolboxException('Für S3 bitte Bucket und Endpoint (oder AWS-Region) angeben.');
        }
        if ($new['encrypt'] && strlen($new['passphrase']) < 12) {
            throw new ToolboxException('Die Passphrase für die Verschlüsselung muss mindestens 12 Zeichen haben.');
        }
        return $new;
    }

    private function doRemoteSave(array $in): array
    {
        $st  = self::storage();
        $set = $st->settings();
        $set['remote'] = $this->remoteFromInput($in);
        $st->saveSettings($set);
        return ['message' => 'Gespeichert.' . ($set['remote']['encrypt'] ? ' WICHTIG: Die Passphrase sicher notieren – ohne sie lassen sich die externen Backups nicht mehr öffnen.' : '')];
    }

    private function doRemoteTest(array $in): array
    {
        return ['message' => (new Remote($this->remoteFromInput($in)))->test()];
    }

    private function doRemoteList(array $in): array
    {
        $cfg = (array)(self::storage()->settings()['remote'] ?? []);
        if (empty($cfg['type'])) {
            return ['list' => []];
        }
        $local = array_column(Backups::list(self::storage()->backupDir(new Shop(self::shopRoot()))), 'name');
        $out   = [];
        foreach ((new Remote($cfg))->listDirs() as $n) {
            $out[] = ['name' => $n, 'local' => in_array($n, $local, true)];
        }
        return ['list' => $out];
    }

    private function doOffsitePut(array $in): array
    {
        $name = (string)($in['name'] ?? '');
        Backups::path(self::storage()->backupDir(new Shop(self::shopRoot())), $name);
        return $this->newJob('offsite', ['mode' => 'put', 'name' => $name, 'shopRoot' => self::shopRoot()]);
    }

    private function doOffsiteGet(array $in): array
    {
        $name = (string)($in['name'] ?? '');
        if (!preg_match(Backups::NAME_RE, $name)) {
            throw new ToolboxException('Ungültiger Name.');
        }
        return $this->newJob('offsite', ['mode' => 'get', 'name' => $name, 'shopRoot' => self::shopRoot()]);
    }

    private function doRemoteDelete(array $in): array
    {
        $name = (string)($in['name'] ?? '');
        if (!preg_match(Backups::NAME_RE, $name)) {
            throw new ToolboxException('Ungültiger Name.');
        }
        $r = new Remote((array)self::storage()->settings()['remote']);
        $m = json_decode($r->getString("$name/manifest.json"), true) ?: [];
        $files = [];
        foreach ((array)($m['files'] ?? []) as $f) {
            foreach ((array)($f['parts'] ?? []) as $p) {
                $files[] = $p['part'];
            }
        }
        $r->deleteBackup($name, $files);
        return ['message' => "Extern gelöscht: $name"];
    }

    // ---------- Zusatzfunktionen ----------
    private function doExtrasInfo(array $in): array
    {
        $shop = new Shop(self::shopRoot());
        $db   = $shop->connect();
        return ['extras' => [
            'hidePaypal3Notice' => (string)$db->conf('modules/KeinFabiGXToolbox/hidePaypal3Notice') === '1',
            'paypal3Installed'  => in_array('paypal3.php', explode(';', (string)$db->conf('configuration/MODULE_PAYMENT_INSTALLED')), true),
            'offline'           => Extras::isOffline($db),
            'logs'              => Extras::logs($shop->root),
            'system'            => Extras::systemInfo($shop, self::storage(), ShowPage::VERSION),
        ]];
    }

    private function doSetMaintenance(array $in): array
    {
        $off = !empty($in['off']) && $in['off'] !== 'false' && $in['off'] !== '0';
        Extras::setOffline((new Shop(self::shopRoot()))->connect(), $off);
        return ['message' => $off ? 'Der Shop ist jetzt OFFLINE – Kunden sehen die Wartungsseite, angemeldete Admins kommen weiter rein.'
                                  : 'Der Shop ist wieder online.'];
    }

    private function doCacheWarm(array $in): array
    {
        return Extras::warm(new Shop(self::shopRoot()), microtime(true) + 40);
    }

    private function doDbScan(array $in): array
    {
        return Extras::dbScan((new Shop(self::shopRoot()))->connect());
    }

    private function doDbOptimize(array $in): array
    {
        if (Job::running(self::storage())) {
            throw new ToolboxException('Es läuft gerade ein Auftrag (z.B. ein Backup) – bitte danach optimieren.');
        }
        @set_time_limit(300);
        return ['message' => Extras::dbOptimize((new Shop(self::shopRoot()))->connect(), (string)($in['table'] ?? ''))];
    }

    private function doLogTail(array $in): array
    {
        return ['text' => Extras::tail(self::shopRoot(), (string)($in['name'] ?? ''))];
    }

    /** Zusatzfunktionen ein-/ausschalten */
    private function doSetExtra(array $in): array
    {
        $allowed = ['hidePaypal3Notice'];
        $key     = (string)($in['key'] ?? '');
        if (!in_array($key, $allowed, true)) {
            throw new ToolboxException('Unbekannte Zusatzfunktion.');
        }
        $on = !empty($in['on']) && $in['on'] !== 'false' && $in['on'] !== '0';
        (new Shop(self::shopRoot()))->connect()->putConf("modules/KeinFabiGXToolbox/$key", $on ? '1' : '0');
        Util::clearModuleCaches(self::shopRoot());   // Gambio merkt sich Überladungen im Cache -> neu einlesen lassen
        return ['message' => $on ? 'Eingeschaltet.' : 'Ausgeschaltet.'];
    }

    private function doUpdateDiscard(array $in): array
    {
        Update::discard(self::storage());
        return [];
    }

    private function doUpdateStart(array $in): array
    {
        $st   = self::storage();
        $shop = new Shop(self::shopRoot());
        $meta = Update::meta($st);
        if (!$meta) {
            throw new ToolboxException('Kein Update-Paket vorhanden.');
        }
        if (($in['target'] ?? '') === 'testshop') {
            $ts = self::savedTestshop();
            if (!$ts || !$ts['exists']) {
                throw new ToolboxException('Kein Testshop gefunden – bitte zuerst im Reiter „Testshop“ einen erstellen.');
            }
            $r = Update::analyze($st, new Shop($ts['targetDir']), $meta);
            if ($r['errors']) {
                throw new ToolboxException('Testshop: ' . implode(' ', $r['errors']));
            }
            return $this->newJob('update', ['shopRoot' => $ts['targetDir'], 'backup' => !empty($in['backup']) && $in['backup'] !== 'false',
                                            'sha256' => $meta['sha256'], 'to' => $meta['to'], 'target' => 'testshop']);
        }
        $r = Update::analyze($st, $shop, $meta);
        if ($r['errors']) {
            throw new ToolboxException(implode(' ', $r['errors']));
        }
        $host = preg_replace('/:\d+$/', '', $shop->host);
        if ($r['needConfirm'] && strtolower(trim((string)($in['confirm'] ?? ''))) !== strtolower($host)) {
            throw new ToolboxException("Das ist der Live-Shop: zur Bestätigung bitte „{$host}“ eintippen.");
        }
        return $this->newJob('update', ['shopRoot' => self::shopRoot(), 'backup' => !empty($in['backup']),
                                        'sha256' => $meta['sha256'], 'to' => $meta['to']]);
    }

    private function doSetOnline(array $in): array
    {
        (new Shop(self::shopRoot()))->connect()->setConf('gm_configuration/GM_SHOP_OFFLINE', '');
        @unlink(Update::dir(self::storage()) . '/offline-before.txt');
        return ['message' => 'Der Shop ist wieder online.'];
    }

    private function doDismissStatus(array $in): array
    {
        $st  = self::storage();
        $dir = $st->backupDir(new Shop(self::shopRoot()));
        @unlink($dir . '/.status');
        return [];
    }
}
