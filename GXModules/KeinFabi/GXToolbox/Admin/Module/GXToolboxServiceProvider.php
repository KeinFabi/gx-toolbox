<?php
declare(strict_types=1);

namespace GXModules\KeinFabi\GXToolbox\Admin\Module;

use Gambio\Core\Application\DependencyInjection\AbstractServiceProvider;
use GXModules\KeinFabi\GXToolbox\Admin\App\Actions\Api;
use GXModules\KeinFabi\GXToolbox\Admin\App\Actions\Download;
use GXModules\KeinFabi\GXToolbox\Admin\App\Actions\ShowPage;

class GXToolboxServiceProvider extends AbstractServiceProvider
{
    public function provides(): array
    {
        return [ShowPage::class, Api::class, Download::class];
    }

    public function register(): void
    {
        $this->application->registerShared(ShowPage::class);
        $this->application->registerShared(Api::class);
        $this->application->registerShared(Download::class);
    }
}
