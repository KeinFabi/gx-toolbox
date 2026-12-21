<?php
/* --------------------------------------------------------------
   GX-Toolbox by KeinFabi – UpdateFetchJob.php
   Update-Paket von gambio-support.de laden (oder hochgeladenes übernehmen)
   und als Gambio-Updatepaket erkennen. Am Shop wird nichts verändert.
   -------------------------------------------------------------- */
declare(strict_types=1);

namespace GXModules\KeinFabi\GXToolbox\Engine;

final class UpdateFetchJob
{
    private Job $job;

    public function __construct(Job $job)
    {
        $this->job = $job;
    }

    public static function title(array $p): string
    {
        return !empty($p['url']) ? 'Gambio-Update herunterladen' : 'Update-Paket prüfen';
    }

    public static function steps(array $p): array
    {
        return !empty($p['url']) ? ['download', 'inspect'] : ['inspect'];
    }

    public function stepDownload(float $deadline): bool
    {
        $st   = &$this->job->d('dl', ['got' => 0, 'total' => 0]);
        $done = Update::download($this->job->s['params']['url'], Update::part($this->job->storage), $st, $deadline);
        $this->job->phase('Lade herunter: ' . Util::hsize((float)$st['got'])
                          . ($st['total'] ? ' von ' . Util::hsize((float)$st['total']) : ''),
                          $st['total'] ? 3 + 85 * $st['got'] / $st['total'] : 30);
        if ($done) {
            $this->job->log('Heruntergeladen: ' . ($st['name'] ?? 'Update-Paket') . ' (' . Util::hsize((float)$st['got']) . ').');
        }
        return $done;
    }

    public function stepInspect(float $deadline): bool
    {
        $this->job->phase('Prüfe das Paket …', 92);
        $part = Update::part($this->job->storage);
        if (!is_file($part)) {
            throw new ToolboxException('Keine Paket-Datei vorhanden.');
        }
        $meta           = Update::inspect($part);
        $meta['source'] = $this->job->s['params']['url'] ?: 'hochgeladen: ' . ($this->job->s['params']['upload'] ?? '');
        $meta['when']   = time();
        rename($part, Update::zip($this->job->storage));
        Util::writeJson(Update::dir($this->job->storage) . '/package.json', $meta);
        $this->job->log("Gambio-Updatepaket erkannt: {$meta['name']} → v{$meta['to']}, {$meta['files']} Dateien.");
        $this->job->s['result']['package'] = $meta['name'];
        return true;
    }

    public function onDone(): void
    {
    }

    public function onError(string $msg): void
    {
        @unlink(Update::part($this->job->storage));
    }

    public function onCancel(): void
    {
        $this->onError('abgebrochen');
    }
}
