<?php
/* --------------------------------------------------------------
   GX-Toolbox Installer by KeinFabi
   1. Diese eine Datei ins Hauptverzeichnis des Gambio-Shops hochladen (dort, wo auch „admin“ und „GXModules“ liegen)
   2. Im Browser aufrufen: https://ihr-shop.de/gxtoolbox-installer.php
   3. „Jetzt installieren“ klicken – fertig. Die Datei löscht sich danach selbst.

   Sicherheit: Es wird ausschließlich das signierte Paket vom Update-Server installiert (Ed25519-Signatur
   wird geprüft). Die Datei nimmt keine Eingaben entgegen, die etwas anderes installieren könnten.
   -------------------------------------------------------------- */
declare(strict_types=1);

const GXTB_FEED   = 'https://updates.keinfabi.de/gxtoolbox/latest.json';
const GXTB_PUBKEY = 'G5mmoz4oMZZdVNgXPcbBm2VijMiX8M3S7An+wlX0dHY=';
const GXTB_PREFIX = 'GXModules/KeinFabi/GXToolbox/';

header('Content-Type: text/html; charset=utf-8');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
@set_time_limit(300);

$root = __DIR__;

function h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

function fetch(string $url, int $timeout): array
{
    if (function_exists('curl_init')) {
        $c = curl_init($url);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => $timeout,
                               CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_USERAGENT => 'GX-Toolbox-Installer']);
        $body = curl_exec($c);
        $code = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        $err  = curl_error($c);
        curl_close($c);
        return [$body === false ? 0 : $code, (string)$body, $err];
    }
    if (!ini_get('allow_url_fopen')) {
        return [0, '', 'weder cURL noch allow_url_fopen verfügbar'];
    }
    $ctx  = stream_context_create(['http' => ['timeout' => $timeout, 'ignore_errors' => true, 'header' => "User-Agent: GX-Toolbox-Installer\r\n"]]);
    $body = @file_get_contents($url, false, $ctx);
    $code = 0;
    foreach ($http_response_header ?? [] as $hd) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $hd, $m)) {
            $code = (int)$m[1];
        }
    }
    return [$body === false ? 0 : $code, (string)$body, $body === false ? (string)(error_get_last()['message'] ?? '') : ''];
}

function installedVersion(string $root): string
{
    $f = "$root/" . GXTB_PREFIX . 'Admin/App/Actions/ShowPage.php';
    return is_file($f) && preg_match("/VERSION\s*=\s*'([\d.]+)'/", (string)file_get_contents($f), $m) ? $m[1] : '';
}

/** Vorab-Prüfungen: [Text, ok, Hinweis] */
function checks(string $root): array
{
    $c   = [];
    $gx  = is_file("$root/includes/configure.php") && is_dir("$root/GXModules") && is_dir("$root/admin");
    $c[] = ['Gambio-Shop gefunden', $gx, 'Die Datei muss im Hauptverzeichnis des Shops liegen – dort, wo auch die Ordner „admin“ und „GXModules“ sind.'];
    $c[] = ['PHP ' . PHP_VERSION, version_compare(PHP_VERSION, '8.0', '>='), 'Mindestens PHP 8.0 nötig (beim Hoster umstellbar).'];
    $c[] = ['PHP-Erweiterung „zip“', class_exists('ZipArchive'), 'Beim Hoster die PHP-Erweiterung „zip“ aktivieren lassen.'];
    $c[] = ['PHP-Erweiterung „sodium“ (Signaturprüfung)', function_exists('sodium_crypto_sign_verify_detached'), 'Beim Hoster die PHP-Erweiterung „sodium“ aktivieren lassen.'];
    $c[] = ['Internetzugriff des Servers', function_exists('curl_init') || ini_get('allow_url_fopen'), 'cURL oder allow_url_fopen muss erlaubt sein.'];
    if ($gx) {
        $dir = is_dir("$root/GXModules/KeinFabi") ? "$root/GXModules/KeinFabi" : "$root/GXModules";
        $c[] = ['Schreibrechte im Ordner GXModules', is_writable($dir), 'Der Webserver darf im Ordner „' . basename($dir) . '“ nicht schreiben. '
                . 'Im FTP-Programm die Rechte des Ordners auf 755 (bzw. 775) setzen oder den Hoster fragen.'];
    }
    return $c;
}

/**
 * Wie Gambios „Cache leeren“: alle cache/*.cache außer den geschützten Namensräumen (Warenkörbe, Wunschzettel …)
 * und alle cache/*.pdc. Der Merker sorgt dafür, dass die GX-Toolbox beim nächsten Admin-Aufruf Texte und
 * Admin-Menü neu aufbaut (das geht nur innerhalb von Gambio). Gibt die Zahl der Dateien zurück, die NICHT
 * gelöscht werden konnten (fehlende Rechte).
 */
function clearCaches(string $root): int
{
    $keep = ['post-installation', 'shopping_carts_to_reset', 'wishlists_to_reset', 'gxapi_v3_sessions', 'paypal2hub'];
    $fail = 0;
    foreach (array_merge(glob("$root/cache/*.cache") ?: [], glob("$root/cache/*.pdc") ?: []) as $f) {
        $ns = preg_replace('/-[0-9a-f]{32}\.cache$/', '', basename($f));
        if (is_file($f) && !in_array($ns, $keep, true) && !@unlink($f)) {
            $fail++;
        }
    }
    @file_put_contents("$root/cache/gxtoolbox-rebuild.flag", (string)time());
    return $fail;
}

/** Im Modul-Center als installiert + aktiv eintragen (wie „Installieren“ im Modul-Center) */
function markInstalled(string $root): string
{
    try {
        (static function () use ($root) {
            require_once "$root/includes/configure.php";
        })();
        if (!defined('DB_SERVER') || !defined('DB_DATABASE')) {
            return 'Datenbank-Zugang in configure.php nicht gefunden.';
        }
        $host = (string)DB_SERVER;
        $port = null;
        $sock = null;
        if (strpos($host, ':') !== false) {
            [$host, $p] = explode(':', $host, 2);
            is_numeric($p) ? $port = (int)$p : $sock = $p;
        }
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $db = new mysqli($host, (string)DB_SERVER_USERNAME, (string)DB_SERVER_PASSWORD, (string)DB_DATABASE, $port, $sock);
        $db->set_charset('utf8mb4');
        foreach (['gm_configuration/MODULE_CENTER_KEINFABIGXTOOLBOX_INSTALLED' => '1', 'modules/KeinFabiGXToolbox/active' => '1'] as $k => $v) {
            $st = $db->prepare('INSERT INTO gx_configurations (`key`,`value`) VALUES (?,?) ON DUPLICATE KEY UPDATE `value`=VALUES(`value`)');
            $st->bind_param('ss', $k, $v);
            $st->execute();
        }
        $db->close();
        return '';
    } catch (Throwable $e) {
        return $e->getMessage();
    }
}

function adminUrl(): string
{
    $base = defined('HTTPS_SERVER') && HTTPS_SERVER ? HTTPS_SERVER : (defined('HTTP_SERVER') ? HTTP_SERVER : '');
    $path = defined('DIR_WS_CATALOG') ? (string)DIR_WS_CATALOG : (rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/') . '/');
    return $base !== '' ? rtrim($base, '/') . '/' . ltrim($path, '/') . 'admin/gx-toolbox' : 'admin/gx-toolbox';
}

function install(string $root): array
{
    $log = [];
    [$code, $body, $err] = fetch(GXTB_FEED, 20);
    $f = json_decode($body, true);
    if ($code !== 200 || !is_array($f) || !preg_match('/^\d+\.\d+\.\d+$/', (string)($f['version'] ?? ''))
        || !preg_match('/^gx-toolbox-modul-\d+\.\d+\.\d+\.zip$/', (string)($f['file'] ?? ''))) {
        throw new RuntimeException('Update-Server nicht erreichbar (HTTP ' . $code . ($err ? ', ' . $err : '') . '). Bitte später erneut versuchen.');
    }
    $log[] = "Neueste Version: {$f['version']}";
    if (!empty($f['minPhp']) && version_compare(PHP_VERSION, (string)$f['minPhp'], '<')) {
        throw new RuntimeException("Diese Version braucht mindestens PHP {$f['minPhp']}.");
    }
    [$code, $zip] = fetch(dirname(GXTB_FEED) . '/' . $f['file'], 120);
    if ($code !== 200) {
        throw new RuntimeException("Download fehlgeschlagen (HTTP $code).");
    }
    if (!hash_equals((string)$f['sha256'], hash('sha256', $zip))) {
        throw new RuntimeException('Download beschädigt (Prüfsumme falsch). Bitte erneut versuchen.');
    }
    $sig = base64_decode((string)$f['sig'], true);
    if ($sig === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES
        || !sodium_crypto_sign_verify_detached($sig, $zip, base64_decode(GXTB_PUBKEY))) {
        throw new RuntimeException('Signatur ungültig – das Paket wird NICHT installiert.');
    }
    $log[] = 'Paket geladen, Signatur geprüft ✔';

    $tmp = tempnam(sys_get_temp_dir(), 'gxtb');
    file_put_contents($tmp, $zip);
    $z = new ZipArchive();
    if ($z->open($tmp) !== true) {
        @unlink($tmp);
        throw new RuntimeException('Paket lässt sich nicht öffnen.');
    }
    $n = 0;
    try {
        for ($i = 0; $i < $z->numFiles; $i++) {
            $name = (string)$z->getNameIndex($i);
            if (strpos($name, GXTB_PREFIX) !== 0 || substr($name, -1) === '/' || strpos($name, '\\') !== false
                || preg_match('#(^|/)\.\.?(/|$)#', $name)) {
                continue;
            }
            $rel = substr($name, strlen(GXTB_PREFIX));
            if ($rel === 'datadir.php' || strncmp($rel, 'data-', 5) === 0) {
                continue;
            }
            $dst = "$root/$name";
            if (!is_dir(dirname($dst)) && !@mkdir(dirname($dst), 0755, true)) {
                throw new RuntimeException('Kann den Ordner ' . dirname($name) . ' nicht anlegen (Schreibrechte?).');
            }
            if (@file_put_contents($dst, $z->getFromIndex($i)) === false) {
                throw new RuntimeException("Kann $name nicht schreiben (Schreibrechte?).");
            }
            @chmod($dst, 0644);
            $n++;
        }
    } finally {
        $z->close();
        @unlink($tmp);
    }
    $log[] = "$n Dateien installiert";

    $dbErr = markInstalled($root);
    $log[] = $dbErr === '' ? 'Im Modul-Center als installiert eingetragen ✔'
        : 'Konnte das Modul nicht automatisch aktivieren (' . $dbErr . ') – bitte unter Module → Modul-Center „GX-Toolbox“ installieren.';
    $fail  = clearCaches($root);
    $log[] = $fail === 0 ? 'Gambio-Cache geleert ✔ (Menü und Texte werden beim ersten Admin-Aufruf neu aufgebaut)'
        : "Gambio-Cache teilweise geleert – $fail Datei(en) durfte der Webserver nicht löschen. Bitte im Admin einmal „Toolbox → Cache leeren“ klicken.";
    return ['version' => $f['version'], 'log' => $log, 'activated' => $dbErr === ''];
}

// ---------------------------------------------------------------------------
session_name('gxtb_installer');
session_start();
if (empty($_SESSION['t'])) {
    $_SESSION['t'] = bin2hex(random_bytes(16));
}
$checks = checks($root);
$allOk  = !in_array(false, array_column($checks, 1), true);
$have   = installedVersion($root);
$result = null;
$error  = '';
$deleted = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && hash_equals($_SESSION['t'], (string)($_POST['t'] ?? ''))) {
    if (($_POST['do'] ?? '') === 'install' && $allOk) {
        $lock = fopen(sys_get_temp_dir() . '/gxtb-installer-' . md5($root) . '.lock', 'c');
        if ($lock && flock($lock, LOCK_EX | LOCK_NB)) {
            try {
                $result  = install($root);
                $deleted = @unlink(__FILE__);
            } catch (Throwable $e) {
                $error = $e->getMessage();
            }
            flock($lock, LOCK_UN);
        } else {
            $error = 'Die Installation läuft bereits in einem anderen Fenster.';
        }
    } elseif (($_POST['do'] ?? '') === 'delete') {
        // bereits installiert: Modul-Center-Eintrag und Cache trotzdem in Ordnung bringen, dann aufräumen
        $log = [];
        if ($have !== '') {
            $dbErr = markInstalled($root);
            $log[] = $dbErr === '' ? 'Im Modul-Center als installiert eingetragen ✔' : 'Modul-Center: ' . $dbErr;
            $fail  = clearCaches($root);
            $log[] = $fail === 0 ? 'Gambio-Cache geleert ✔ (Menü und Texte werden beim ersten Admin-Aufruf neu aufgebaut)'
                : "Gambio-Cache teilweise geleert – $fail Datei(en) durfte der Webserver nicht löschen.";
        }
        $deleted = @unlink(__FILE__);
        $log[]   = $deleted ? 'Installer gelöscht.' : 'Installer konnte sich nicht löschen – bitte per FTP entfernen.';
        $result  = ['version' => $have, 'log' => $log, 'activated' => true, 'onlyDelete' => true];
    }
}
?>
<!DOCTYPE html>
<html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow"><title>GX-Toolbox installieren</title>
<style>
 body{font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#f3f4f6;color:#111827;margin:0;padding:32px 16px}
 .box{max-width:640px;margin:0 auto;background:#fff;border-radius:14px;box-shadow:0 4px 24px rgba(0,0,0,.08);overflow:hidden}
 .head{background:#0f172a;color:#fff;padding:22px 26px}.head h1{margin:0;font-size:22px}.head p{margin:4px 0 0;color:#cbd5e1;font-size:14px}
 .head b{color:#facc15}.body{padding:22px 26px}ul.c{list-style:none;padding:0;margin:0 0 18px}ul.c li{padding:7px 0;border-bottom:1px solid #eef0f3}
 .ok{color:#15803d;font-weight:700}.no{color:#b91c1c;font-weight:700}.hint{display:block;color:#6b7280;font-size:13px;margin:2px 0 0 22px}
 .btn{display:inline-block;background:#0f172a;color:#fff;border:0;border-radius:8px;padding:12px 20px;font-size:16px;cursor:pointer;text-decoration:none}
 .btn.sec{background:#e5e7eb;color:#111827}.msg{padding:12px 14px;border-radius:8px;margin:0 0 16px}.msg.err{background:#fee2e2;color:#7f1d1d}
 .msg.good{background:#dcfce7;color:#14532d}.msg.warn{background:#fef3c7;color:#78350f}.small{color:#6b7280;font-size:13px}
</style></head><body><div class="box">
<div class="head"><h1>GX-Toolbox installieren</h1><p>by <b>KeinFabi</b> · Backups, Testshop &amp; Updates für Gambio GX</p></div>
<div class="body">
<?php if ($result): ?>
  <div class="msg good"><b><?= !empty($result['onlyDelete']) ? 'Erledigt.' : 'Fertig! GX-Toolbox ' . h($result['version']) . ' ist installiert.' ?></b></div>
  <ul class="c"><?php foreach ($result['log'] as $l): ?><li><?= h($l) ?></li><?php endforeach; ?></ul>
  <?php if ($deleted): ?><p class="small">Diese Installer-Datei wurde automatisch gelöscht.</p>
  <?php else: ?><div class="msg warn">Bitte die Datei <b>gxtoolbox-installer.php</b> jetzt per FTP löschen (sie konnte sich nicht selbst löschen).</div><?php endif; ?>
  <p><a class="btn" href="<?= h(adminUrl()) ?>">Zur GX-Toolbox im Admin</a></p>
  <p class="small">Falls die Toolbox nicht sofort im Menü erscheint: einmal im Admin abmelden und wieder anmelden.
     Künftige Versionen installierst du direkt in der Toolbox unter „GX-Toolbox aktualisieren“.</p>
<?php else: ?>
  <?php if ($error): ?><div class="msg err"><b>Installation fehlgeschlagen:</b> <?= h($error) ?></div><?php endif; ?>
  <?php if ($have !== ''): ?>
    <div class="msg good">Die GX-Toolbox ist hier bereits installiert (Version <?= h($have) ?>). Updates gibt es direkt in der Toolbox unter „GX-Toolbox aktualisieren“.</div>
    <form method="post"><input type="hidden" name="t" value="<?= h($_SESSION['t']) ?>">
      <a class="btn" href="<?= h(adminUrl()) ?>">Zur GX-Toolbox</a>
      <button class="btn sec" name="do" value="delete">Cache leeren &amp; Installer löschen</button></form>
  <?php else: ?>
    <p>Dieser Assistent lädt die neueste GX-Toolbox vom Update-Server, prüft die digitale Signatur und installiert sie in deinem Shop.
       Danach findest du sie im Admin links im Menü unter <b>GX-Toolbox</b>.</p>
    <ul class="c"><?php foreach ($checks as [$t, $ok, $hint]): ?>
      <li><?= $ok ? '<span class="ok">✔</span>' : '<span class="no">✖</span>' ?> <?= h($t) ?><?php if (!$ok): ?><span class="hint"><?= h($hint) ?></span><?php endif; ?></li>
    <?php endforeach; ?></ul>
    <?php if ($allOk): ?>
      <form method="post" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').textContent='Installiere … bitte warten';">
        <input type="hidden" name="t" value="<?= h($_SESSION['t']) ?>"><input type="hidden" name="do" value="install">
        <button class="btn">Jetzt installieren</button></form>
      <p class="small">Es werden nur Dateien im Ordner GXModules/KeinFabi/GXToolbox angelegt. Dein Shop, Theme und Daten bleiben unverändert.</p>
    <?php else: ?>
      <div class="msg warn">Bitte zuerst die rot markierten Punkte beheben und die Seite neu laden.</div>
    <?php endif; ?>
  <?php endif; ?>
<?php endif; ?>
</div></div></body></html>
