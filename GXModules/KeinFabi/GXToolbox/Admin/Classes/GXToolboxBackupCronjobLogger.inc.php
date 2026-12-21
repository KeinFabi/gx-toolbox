<?php
declare(strict_types=1);

class GXToolboxBackupCronjobLogger extends AbstractCronjobLogger
{
    public function log(array $context = [])
    {
        $this->logger->info('GX-Toolbox Backup', $context);
    }

    public function logError(array $context = [])
    {
        $this->logger->error('GX-Toolbox Backup Fehler', $context);
    }
}
