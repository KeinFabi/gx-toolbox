<?php
/* GX-Toolbox by KeinFabi – Backup-Datei herunterladen (nur Admins) */
declare(strict_types=1);

namespace GXModules\KeinFabi\GXToolbox\Admin\App\Actions;

use Gambio\Admin\Application\Http\AdminModuleAction;
use Gambio\Core\Application\Http\Request;
use Gambio\Core\Application\Http\Response;
use GXModules\KeinFabi\GXToolbox\Engine\Backups;
use GXModules\KeinFabi\GXToolbox\Engine\Shop;

require_once __DIR__ . '/../../../Engine/bootstrap.php';

class Download extends AdminModuleAction
{
    public function handle(Request $request, Response $response): Response
    {
        $q    = $request->getQueryParams();
        $file = (string)($q['file'] ?? '');
        if (!in_array($file, ['datenbank.sql.gz', 'dateien.tar.gz', 'info.txt'], true)
            || empty($_SESSION['gxtb_csrf']) || !hash_equals($_SESSION['gxtb_csrf'], (string)($q['csrf'] ?? ''))) {
            return $response->withStatus(403)->write('Zugriff verweigert');
        }
        try {
            $dir = Backups::path(Api::storage()->backupDir(new Shop(Api::shopRoot())), (string)($q['name'] ?? ''));
        } catch (\Throwable $e) {
            return $response->withStatus(404)->write($e->getMessage());
        }
        $path = "$dir/$file";
        if (!is_file($path)) {
            return $response->withStatus(404)->write('Datei nicht vorhanden');
        }
        @set_time_limit(0);
        while (ob_get_level()) {
            ob_end_clean();
        }
        header('Content-Type: application/octet-stream');
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: attachment; filename="' . basename($dir) . '_' . $file . '"');
        header('Cache-Control: no-store');
        readfile($path);
        exit;
    }
}
