<?php
/* GX-Toolbox by KeinFabi – Admin-Seite */
declare(strict_types=1);

namespace GXModules\KeinFabi\GXToolbox\Admin\App\Actions;

use Gambio\Admin\Application\Http\AdminModuleAction;
use Gambio\Core\Application\Http\Request;
use Gambio\Core\Application\Http\Response;
use GXModules\KeinFabi\GXToolbox\Engine\Storage;

require_once __DIR__ . '/../../../Engine/bootstrap.php';

class ShowPage extends AdminModuleAction
{
    public const VERSION = '1.1.1';

    public function handle(Request $request, Response $response): Response
    {
        $error = '';
        try {
            Api::storage();     // legt beim ersten Aufruf den Datenordner an
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }
        $base = rtrim($this->url->base(), '/');
        $data = [
            'gxtb' => [
                'apiUrl'      => $this->url->admin() . '/gx-toolbox/api',
                'downloadUrl' => $this->url->admin() . '/gx-toolbox/download',
                'runnerUrl'   => $base . '/' . Storage::MODULE_REL . '/runner.php',
                'assets'      => $base . '/' . Storage::MODULE_REL . '/Admin/Assets',
                'csrf'        => Api::csrf(),
                // Gambio prüft bei jedem POST im Admin seinen eigenen Seiten-Token (Header X-CSRF-Token)
                'pageToken'   => isset($_SESSION['coo_page_token']) && is_object($_SESSION['coo_page_token'])
                                 ? (string)$_SESSION['coo_page_token']->generate_token() : '',
                'version'     => self::VERSION,
                'assetVer'    => self::VERSION . '-' . (int)@filemtime(__DIR__ . '/../../Assets/gxtoolbox.js'),
                'error'       => $error,
            ],
        ];
        $data['gxtbJson'] = json_encode($data['gxtb'], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $title = $this->translate('page_title', 'gxtoolbox');
        if ($title === 'page_title') {
            // Textbausteine des Moduls sind noch nicht im Gambio-Cache (Menü zeigt dann "menu_title") -> einmalig neu aufbauen
            try {
                \MainFactory::create_object('PhraseCacheBuilder', [])->build();
            } catch (\Throwable $e) {
            }
            $title = 'GX-Toolbox by KeinFabi';
        }
        return $response->write($this->render($title, __DIR__ . '/../Templates/toolbox.html', $data));
    }
}
