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
        $token   = class_exists('LogControl') ? \LogControl::get_secure_token() : '';
        $testshops = [];
        foreach ($shop->subShops() as $s) {
            $testshops[] = ['sub' => $s, 'url' => $shop->url . '/' . $s];
        }
        return [
            'shop'      => ['url' => $shop->url, 'host' => $shop->host, 'root' => $shop->root, 'version' => $shop->version(),
                            'db' => $shop->db['name'], 'dbSize' => Util::hsize((float)$db->size()),
                            'offline' => (string)$db->conf('gm_configuration/GM_SHOP_OFFLINE') === 'checked',
                            'isTestshop' => is_file($shop->root . '/robots.txt')
                                            && trim(str_replace("\r", '', (string)file_get_contents($shop->root . '/robots.txt'))) === "User-agent: *\nDisallow: /"],
            'health'    => Scheduler::health($st, $shop),
            'settings'  => ['auto' => $set['auto'], 'backupDir' => $set['backupDir']],
            'storage'   => ['dataDir' => $st->dataDir, 'backupDir' => $dir, 'insideWebroot' => $st->insideWebroot,
                            'free' => ($f = Util::freeSpace($dir)) === null ? '?' : Util::hsize($f)],
            'backups'   => Backups::list($dir),
            'running'   => $running ? ['id' => $running['id'], 'token' => $running['token'], 'title' => $running['title'],
                                       'type' => $running['type']] : null,
            'cron'      => [
                'gambioActive' => $gambioCron,
                'gambioUrl'    => $token !== '' ? $shop->url . '/shop.php?do=Cronjobs/Run&token=' . $token : '',
                'directUrl'    => $shop->url . '/' . Storage::MODULE_REL . '/runner.php?action=cron&key=' . $set['cronKey'],
                'lastTick'     => (int)(Util::json(Scheduler::stateFile($st))['lastTick'] ?? 0),
            ],
            'testshops' => $testshops,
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
        // Zeitgesteuerte Aufgabe in Gambio passend ein-/ausschalten
        $db = (new Shop(self::shopRoot()))->connect();
        foreach (['active' => $set['auto']['active'] ? 'true' : 'false', 'interval' => '* * * * *'] as $k => $v) {
            if ($k === 'interval' && $db->conf("cronjobs/GXToolboxBackup/interval") !== null) {
                continue;
            }
            $db->q("INSERT INTO gx_configurations (`key`,`value`) VALUES (" . $db->s("cronjobs/GXToolboxBackup/$k") . ',' . $db->s($v)
                   . ') ON DUPLICATE KEY UPDATE `value`=VALUES(`value`)');
        }
        return ['message' => $set['auto']['active'] ? 'Gespeichert – automatische Backups sind AN.' : 'Gespeichert – automatische Backups sind aus.'];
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
        ]];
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
