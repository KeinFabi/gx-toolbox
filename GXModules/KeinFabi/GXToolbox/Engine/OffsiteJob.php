<?php
/* --------------------------------------------------------------
   GX-Toolbox by KeinFabi – OffsiteJob.php
   Backup auf externen Speicher kopieren (mode 'put') bzw. von dort zurückholen (mode 'get').
   - Dateien werden in Teilen zu 32 MB übertragen (übersteht Zeitlimits, auch bei mehreren GB)
   - optional verschlüsselt (libsodium, Schlüssel aus der Passphrase); ohne Passphrase nicht lesbar
   - manifest.json wird zuletzt geschrieben: nur Backups mit Manifest gelten extern als vollständig
   - jedes Teil hat eine Prüfsumme; beim Zurückholen wird zusätzlich das ganze Backup geprüft
   -------------------------------------------------------------- */
declare(strict_types=1);

namespace GXModules\KeinFabi\GXToolbox\Engine;

final class OffsiteJob
{
    public const PART  = 33554432;
    private const FILES = ['datenbank.sql.gz', 'dateien.tar.gz', 'info.txt', 'SHA256SUMS'];

    private Job $job;
    private string $p;
    private array $params;
    private ?string $key = null;

    public function __construct(Job $job, string $prefix = '', ?array $params = null)
    {
        $this->job    = $job;
        $this->p      = $prefix;
        $this->params = $params ?? $job->s['params'];
    }

    public static function title(array $p): string
    {
        return ($p['mode'] === 'get' ? 'Externes Backup zurückholen: ' : 'Backup extern speichern: ') . $p['name'];
    }

    public static function steps(array $p): array
    {
        return $p['mode'] === 'get' ? ['manifest', 'download', 'verify'] : ['upload', 'prune'];
    }

    private function &d(string $k, $default = null)
    {
        return $this->job->d($this->p . $k, $default);
    }

    private function cfg(): array
    {
        return (array)($this->job->storage->settings()['remote'] ?? []);
    }

    private function remote(): Remote
    {
        return new Remote($this->cfg());
    }

    private function localDir(): string
    {
        return $this->job->storage->backupDir(new Shop($this->params['shopRoot'])) . '/' . $this->params['name'];
    }

    private function keyFor(string $saltB64): ?string
    {
        $pass = (string)($this->cfg()['passphrase'] ?? '');
        if ($saltB64 === '') {
            return null;
        }
        if ($pass === '') {
            throw new ToolboxException('Dieses externe Backup ist verschlüsselt – bitte die Passphrase in den Einstellungen für externe Backups eintragen.');
        }
        if ($this->key === null) {
            $this->key = sodium_crypto_pwhash(SODIUM_CRYPTO_SECRETBOX_KEYBYTES, $pass, base64_decode($saltB64),
                                              SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE, SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE,
                                              SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
        }
        return $this->key;
    }

    // ================================================================== Hochladen
    public function stepUpload(float $deadline): bool
    {
        $dir = $this->localDir();
        $st  = &$this->d('up', null);
        if ($st === null) {
            if (!is_file("$dir/.komplett")) {
                throw new ToolboxException('Das Backup ist nicht vollständig und wird nicht extern gespeichert.');
            }
            $encrypt = !empty($this->cfg()['encrypt']) && (string)($this->cfg()['passphrase'] ?? '') !== '';
            if (!empty($this->cfg()['encrypt']) && !$encrypt) {
                throw new ToolboxException('Verschlüsselung ist eingeschaltet, aber keine Passphrase eingetragen.');
            }
            $files = [];
            foreach (self::FILES as $f) {
                if (is_file("$dir/$f")) {
                    $files[] = $f;
                }
            }
            $total = 0;
            foreach ($files as $f) {
                $total += filesize("$dir/$f");
            }
            $st = ['files' => $files, 'i' => 0, 'off' => 0, 'n' => 0, 'done' => 0, 'total' => $total,
                   'salt' => $encrypt ? base64_encode(random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES)) : '', 'man' => []];
            $this->job->log('Übertrage ' . count($files) . ' Dateien (' . Util::hsize((float)$total) . ')'
                            . ($encrypt ? ', verschlüsselt' : ', unverschlüsselt') . ' …');
        }
        $remote = $this->remote();
        $name   = $this->params['name'];
        $key    = $this->keyFor($st['salt']);
        $tmp    = $this->job->tmpDir() . '/part';
        while ($st['i'] < count($st['files'])) {
            $f    = $st['files'][$st['i']];
            $size = filesize("$dir/$f");
            if ($st['off'] >= $size && !($size === 0 && $st['n'] === 0)) {
                $st['i']++;
                $st['off'] = 0;
                $st['n']   = 0;
                continue;
            }
            $fh = fopen("$dir/$f", 'rb');
            fseek($fh, $st['off']);
            $buf = $size === 0 ? '' : (string)fread($fh, self::PART);
            fclose($fh);
            $nonce = '';
            if ($key !== null) {
                $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
                $buf   = $nonce . sodium_crypto_secretbox($buf, $nonce, $key);
            }
            file_put_contents($tmp, $buf);
            $part = sprintf('%s.p%04d', $f, $st['n']);
            $remote->put("$name/$part", $tmp);
            $plainLen = $key !== null ? strlen($buf) - SODIUM_CRYPTO_SECRETBOX_NONCEBYTES - SODIUM_CRYPTO_SECRETBOX_MACBYTES : strlen($buf);
            $st['man'][$f][] = ['part' => $part, 'size' => strlen($buf), 'sha256' => hash('sha256', $buf)];
            unset($buf);
            $st['off']  += $plainLen;
            $st['done'] += $plainLen;
            $st['n']++;
            if ($size === 0) {
                $st['off'] = 1;
            }
            $this->job->phase('Übertrage ' . $f . ' …', $st['total'] ? 5 + 90 * $st['done'] / $st['total'] : 50);
            if (microtime(true) >= $deadline) {
                @unlink($tmp);
                return false;
            }
        }
        @unlink($tmp);
        $man = ['name' => $name, 'created' => date('c'), 'toolbox' => SelfUpdate::installedVersion($this->job->storage),
                'encrypted' => $st['salt'] !== '', 'salt' => $st['salt'], 'partSize' => self::PART, 'files' => []];
        foreach ($st['files'] as $f) {
            $man['files'][$f] = ['size' => filesize("$dir/$f"), 'parts' => $st['man'][$f] ?? []];
        }
        $remote->putString("$name/manifest.json", json_encode($man, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $this->job->log('Extern gespeichert: ' . $name . ' (' . Util::hsize((float)$st['total']) . ').');
        $this->job->s['result']['offsite'] = $name;
        return true;
    }

    /** extern nur die eingestellte Anzahl behalten (älteste zuerst weg) */
    public function stepPrune(float $deadline): bool
    {
        $keep = max(1, (int)($this->cfg()['keep'] ?? 7));
        $r    = $this->remote();
        $all  = $r->listDirs();
        foreach (array_slice($all, $keep) as $old) {
            try {
                $m = json_decode($r->getString("$old/manifest.json"), true) ?: [];
                $files = [];
                foreach ((array)($m['files'] ?? []) as $f) {
                    foreach ((array)($f['parts'] ?? []) as $p) {
                        $files[] = $p['part'];
                    }
                }
                $r->deleteBackup($old, $files);
                $this->job->log("Extern entfernt (Aufbewahrung: $keep): $old");
            } catch (\Throwable $e) {
                $this->job->log("Konnte extern $old nicht entfernen: " . $e->getMessage());
            }
        }
        return true;
    }

    // ================================================================== Zurückholen
    public function stepManifest(float $deadline): bool
    {
        $dir = $this->localDir();
        if (is_dir($dir)) {
            throw new ToolboxException('Dieses Backup gibt es hier bereits – es muss nicht zurückgeholt werden.');
        }
        $m = json_decode($this->remote()->getString($this->params['name'] . '/manifest.json'), true);
        if (!is_array($m) || empty($m['files'])) {
            throw new ToolboxException('Das externe Backup ist unvollständig (kein gültiges Manifest).');
        }
        $this->keyFor((string)($m['salt'] ?? ''));       // Passphrase vorhanden?
        $free = Util::freeSpace(dirname($dir));
        $need = array_sum(array_column($m['files'], 'size'));
        if ($free !== null && $free < $need * 1.1) {
            throw new ToolboxException('Nicht genug Speicherplatz: nötig ' . Util::hsize((float)$need) . ', frei ' . Util::hsize($free) . '.');
        }
        Util::mkdirp($dir, 0700);
        $this->d('created', true);
        $this->d('man', $m);
        $this->job->log('Hole ' . count($m['files']) . ' Dateien (' . Util::hsize((float)$need) . ')' . (!empty($m['encrypted']) ? ', verschlüsselt' : '') . ' …');
        return true;
    }

    public function stepDownload(float $deadline): bool
    {
        $m   = $this->d('man');
        $st  = &$this->d('down', ['i' => 0, 'j' => 0, 'done' => 0]);
        $dir = $this->localDir();
        $key = $this->keyFor((string)($m['salt'] ?? ''));
        $r   = $this->remote();
        $tmp = $this->job->tmpDir() . '/part';
        $names = array_keys($m['files']);
        $total = max(1, array_sum(array_column($m['files'], 'size')));
        while ($st['i'] < count($names)) {
            $f     = $names[$st['i']];
            $parts = $m['files'][$f]['parts'];
            if ($st['j'] >= count($parts)) {
                if (filesize("$dir/$f") !== (int)$m['files'][$f]['size']) {
                    throw new ToolboxException("$f hat nach dem Zurückholen die falsche Größe.");
                }
                $st['i']++;
                $st['j'] = 0;
                continue;
            }
            if ($st['j'] === 0 && !is_file("$dir/$f")) {
                touch("$dir/$f");
            }
            $p = $parts[$st['j']];
            $r->get($m['name'] . '/' . $p['part'], $tmp);
            $buf = (string)file_get_contents($tmp);
            if (!hash_equals($p['sha256'], hash('sha256', $buf))) {
                throw new ToolboxException("Teil {$p['part']} ist beschädigt (Prüfsumme).");
            }
            if ($key !== null) {
                $nonce = substr($buf, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
                $buf   = sodium_crypto_secretbox_open(substr($buf, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, $key);
                if ($buf === false) {
                    throw new ToolboxException('Entschlüsseln fehlgeschlagen – falsche Passphrase?');
                }
            }
            file_put_contents("$dir/$f", $buf, FILE_APPEND);
            $st['done'] += strlen($buf);
            unset($buf);
            $st['j']++;
            $this->job->phase("Hole $f …", 5 + 80 * $st['done'] / $total);
            if (microtime(true) >= $deadline) {
                @unlink($tmp);
                return false;
            }
        }
        @unlink($tmp);
        file_put_contents("$dir/.komplett", '');
        return true;
    }

    public function stepVerify(float $deadline): bool
    {
        $st   = &$this->d('verify', []);
        $done = Backups::verify($this->localDir(), $st, $deadline);
        $this->job->phase('Prüfe Backup …', 92);
        if ($done) {
            if (!$st['ok']) {
                throw new ToolboxException('Das zurückgeholte Backup ist fehlerhaft: ' . $st['msg']);
            }
            $this->job->log('Zurückgeholt und geprüft: in Ordnung. Es steht jetzt in der Liste der Backups und kann wiederhergestellt werden.');
            $this->job->s['result']['backup'] = $this->params['name'];
        }
        return $done;
    }

    public function onDone(): void
    {
    }

    public function onError(string $msg): void
    {
        if ($this->params['mode'] === 'get') {
            $dir = $this->localDir();
            if ($this->d('created', false) && is_dir($dir)) {
                Backups::delete($dir);
            }
        }
    }

    public function onCancel(): void
    {
        $this->onError('abgebrochen');
    }
}
