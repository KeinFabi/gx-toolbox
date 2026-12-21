<?php
/* --------------------------------------------------------------
   GX-Toolbox by KeinFabi – Zeitgesteuerte Aufgabe "automatische Backups".
   Läuft jede Minute; was wann gesichert wird, steuern die Einstellungen
   auf der Seite Werkzeuge > GX-Toolbox. Jeder Aufruf arbeitet max. 20 s.
   -------------------------------------------------------------- */
declare(strict_types=1);

use GXModules\KeinFabi\GXToolbox\Engine\Scheduler;
use GXModules\KeinFabi\GXToolbox\Engine\Storage;

class GXToolboxBackupCronjobTask extends AbstractCronjobTask
{
    public function getCallback($cronjobStartAsMicrotime)
    {
        return function () {
            $this->logger->lastRun();
            $root = rtrim(DIR_FS_CATALOG, '/');
            require_once $root . '/GXModules/KeinFabi/GXToolbox/Engine/bootstrap.php';
            try {
                $result = Scheduler::tick(new Storage($root), $root, 20.0);
                if ($result !== 'nichts fällig' && $result !== 'automatische Backups aus') {
                    $this->logger->log(['GX-Toolbox' => $result]);
                }
                $this->logger->lastSuccess();
            } catch (\Throwable $e) {
                $this->logger->logError(['GX-Toolbox' => $e->getMessage()]);
            }
            return true;
        };
    }
}
