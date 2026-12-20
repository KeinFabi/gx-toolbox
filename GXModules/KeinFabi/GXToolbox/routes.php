<?php
/* GX-Toolbox by KeinFabi – Routen der Admin-Seite */
declare(strict_types=1);

use Gambio\Core\Application\Routing\RouteCollector;
use GXModules\KeinFabi\GXToolbox\Admin\App\Actions\Api;
use GXModules\KeinFabi\GXToolbox\Admin\App\Actions\Download;
use GXModules\KeinFabi\GXToolbox\Admin\App\Actions\ShowPage;

return static function (RouteCollector $routeCollector) {
    $routeCollector->get('/admin/gx-toolbox', ShowPage::class);
    $routeCollector->post('/admin/gx-toolbox/api', Api::class);
    $routeCollector->get('/admin/gx-toolbox/download', Download::class);
};
