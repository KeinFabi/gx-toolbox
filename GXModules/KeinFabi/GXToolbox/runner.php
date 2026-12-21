<?php
/* --------------------------------------------------------------
   GX-Toolbox by KeinFabi – runner.php
   Arbeitet Aufträge in Häppchen ab, OHNE Gambio zu laden. Das ist nötig, weil
   während einer Wiederherstellung die Datenbank des Shops ausgetauscht wird
   und Gambio dann nicht startet.

   Zugriff nur mit:
     - Auftrags-ID + geheimem Auftrags-Token (vergibt das Admin-Modul), oder
     - geheimem Cron-Schlüssel (?action=cron&key=...) für automatische Backups.
   -------------------------------------------------------------- */
declare(strict_types=1);

use GXModules\KeinFabi\GXToolbox\Engine\Job;
use GXModules\KeinFabi\GXToolbox\Engine\Scheduler;
use GXModules\KeinFabi\GXToolbox\Engine\Storage;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

ignore_user_abort(true);
@set_time_limit(180);
@ini_set('memory_limit', '512M');
@ini_set('display_errors', '0');

function gxtb_out(int $code, array $data): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

require __DIR__ . '/Engine/bootstrap.php';

try {
    $shopRoot = dirname(__DIR__, 3);
    if (!is_file(__DIR__ . '/datadir.php')) {
        gxtb_out(404, ['error' => 'nicht eingerichtet']);
    }
    $storage = new Storage($shopRoot);
    $action  = (string)($_REQUEST['action'] ?? 'run');

    if ($action === 'cron') {
        $key  = (string)($_GET['key'] ?? '');
        $want = (string)($storage->settings()['cronKey'] ?? '');
        if ($want === '' || !hash_equals($want, $key)) {
            gxtb_out(403, ['error' => 'Zugriff verweigert']);
        }
        gxtb_out(200, ['ok' => true, 'result' => Scheduler::tick($storage, $shopRoot, 25.0)]);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        gxtb_out(405, ['error' => 'nur POST']);
    }
    $job = Job::load($storage, (string)($_POST['id'] ?? ''));
    if ((string)($job->s['token'] ?? '') === '') {
        gxtb_out(500, ['error' => 'Die Auftragsdatei ist leer oder beschädigt – meist ist der Speicherplatz voll. '
                                 . 'Platz schaffen, Seite neu laden und den Vorgang neu starten.']);
    }
    if (!hash_equals((string)$job->s['token'], (string)($_POST['token'] ?? ''))) {
        gxtb_out(403, ['error' => 'Zugriff verweigert']);
    }
    if ($action === 'cancel') {
        if ($job->s['status'] === 'running') {
            $job->s['cancel'] = true;
            $job->save();
            $job->run(2.0);
        }
        gxtb_out(200, $job->publicState());
    }
    if ($action === 'state' || $job->s['status'] !== 'running') {
        gxtb_out(200, $job->publicState());
    }
    gxtb_out(200, $job->run(20.0));
} catch (\Throwable $e) {
    gxtb_out(500, ['error' => $e->getMessage()]);
}
