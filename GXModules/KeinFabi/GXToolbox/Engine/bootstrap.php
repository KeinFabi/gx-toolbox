<?php
/* GX-Toolbox by KeinFabi – lädt die Engine (funktioniert mit und ohne Gambio) */
declare(strict_types=1);

foreach (['ToolboxException', 'Util', 'Db', 'Shop', 'Storage', 'Job', 'Walker', 'Tar', 'SqlDump', 'Backups',
          'BackupJob', 'RestoreJob', 'TestshopJob', 'Scheduler', 'Update', 'UpdateFetchJob', 'UpdateJob', 'Htaccess', 'SelfUpdate', 'Remote', 'OffsiteJob', 'Health', 'Integrity', 'Cleanup', 'Extras', 'Cron', 'Leftovers'] as $c) {
    if (!class_exists('GXModules\\KeinFabi\\GXToolbox\\Engine\\' . $c, false)) {
        require_once __DIR__ . '/' . $c . '.php';
    }
}
