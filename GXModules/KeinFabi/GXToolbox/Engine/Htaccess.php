<?php
/* --------------------------------------------------------------
   GX-Toolbox by KeinFabi – Htaccess.php
   .htaccess im Shop-Hauptverzeichnis auf Gambios neue Vorlage (gm/seo_boost_an/.htaccess) bringen,
   ohne eigene Anpassungen zu verlieren:
   - Testshop-Block (# --- Testshop … # --- Ende Testshop ---) bleibt oben erhalten
   - der Abschnitt „Put your own Redirects and Rewrites here“ wird aus der alten Datei übernommen
   - alle übrigen Zeilen, die es nur in der alten Datei gibt, werden angezeigt; ohne Zustimmung wird dann nichts geändert
   - vorher Sicherung (.htaccess.gxtb-DATUM), nachher Selbsttest der Startseite, bei HTTP 5xx automatisch zurück
   -------------------------------------------------------------- */
declare(strict_types=1);

namespace GXModules\KeinFabi\GXToolbox\Engine;

final class Htaccess
{
    private const TPL      = 'gm/seo_boost_an/.htaccess';
    private const TS_RE    = '/# --- Testshop: nicht indexieren ---.*?# --- Ende Testshop ---\n*/s';
    private const OWN_START = 'Put your own Redirects and Rewrites here - Start';
    private const OWN_END   = 'Put your own Redirects and Rewrites here - End';

    public static function version(string $text): float
    {
        return preg_match('/gambio_htaccessVersion\s+([0-9]+(?:\.[0-9]+)?)/', $text, $m) ? (float)$m[1] : 0.0;
    }

    public static function expected(string $root): float
    {
        $f = "$root/version_info/htaccessVersion.php";
        return is_file($f) && preg_match('/expectedHtaccessVersion\s*=\s*([0-9.]+)/', (string)file_get_contents($f), $m)
            ? (float)$m[1] : 0.0;
    }

    /** Abschnitt für eigene Regeln (Zeilen zwischen den Start-/End-Trennern, ohne die Trenner selbst) */
    private static function ownSection(array $lines): ?array
    {
        $s = $e = null;
        foreach ($lines as $i => $l) {
            if ($s === null && strpos($l, self::OWN_START) !== false) {
                $s = $i;
            } elseif ($s !== null && strpos($l, self::OWN_END) !== false) {
                $e = $i;
                break;
            }
        }
        if ($s === null || $e === null) {
            return null;
        }
        // Trenner-Zeile (# ----) direkt nach Start bzw. vor End gehört zum Rahmen
        $from = $s + 1;
        if (isset($lines[$from]) && preg_match('/^\s*#\s*-{5,}\s*$/', $lines[$from])) {
            $from++;
        }
        $to = $e - 1;
        if (isset($lines[$to]) && preg_match('/^\s*#\s*-{5,}\s*$/', $lines[$to])) {
            $to--;
        }
        return ['from' => $from, 'to' => $to];
    }

    private static function norm(string $l): string
    {
        return preg_replace('/\s+/', ' ', trim($l));
    }

    /** Wirksame Zeilen (keine Kommentare/Leerzeilen, keine Versions-Zeilen) */
    private static function effective(array $lines): array
    {
        $out = [];
        foreach ($lines as $l) {
            $n = self::norm($l);
            if ($n === '' || $n[0] === '#' || stripos($n, 'gambio_htaccessVersion') !== false) {
                continue;
            }
            $out[] = $n;
        }
        return $out;
    }

    /** Stand ermitteln und neue Datei vorbereiten (ohne zu schreiben) */
    public static function plan(string $root): array
    {
        $ht  = "$root/.htaccess";
        $tpl = "$root/" . self::TPL;
        $cur = is_file($ht) ? str_replace("\r\n", "\n", (string)file_get_contents($ht)) : '';
        $r   = ['current' => self::version($cur), 'expected' => self::expected($root), 'template' => is_file($tpl),
                'exists' => $cur !== '', 'outdated' => false, 'testshopBlock' => false, 'ownRules' => 0, 'extra' => [],
                'new' => ''];
        if (!$r['template']) {
            return $r;
        }
        $new = str_replace("\r\n", "\n", (string)file_get_contents($tpl));
        $r['outdated'] = $r['expected'] > 0 ? $r['current'] < $r['expected'] : $r['current'] < self::version($new);

        // 1) Testshop-Block
        $ts = '';
        if (preg_match(self::TS_RE, $cur, $m)) {
            $ts  = rtrim($m[0]) . "\n\n";
            $cur = (string)preg_replace(self::TS_RE, '', $cur, 1);
            $r['testshopBlock'] = true;
        }
        $old  = explode("\n", $cur);
        $newL = explode("\n", $new);

        // 2) Abschnitt „eigene Regeln“ übernehmen
        $oSec = self::ownSection($old);
        $nSec = self::ownSection($newL);
        $own  = [];
        if ($oSec && $nSec) {
            $own = array_slice($old, $oSec['from'], $oSec['to'] - $oSec['from'] + 1);
            $tplOwn = array_slice($newL, $nSec['from'], $nSec['to'] - $nSec['from'] + 1);
            $r['ownRules'] = count(array_diff(self::effective($own), self::effective($tplOwn)));
            array_splice($newL, $nSec['from'], $nSec['to'] - $nSec['from'] + 1, $own);
            // aus dem Vergleich unten herausnehmen
            array_splice($old, $oSec['from'], $oSec['to'] - $oSec['from'] + 1);
        }

        // 3) übrige Zeilen, die nur in der alten Datei stehen
        $inNew = array_flip(self::effective(explode("\n", $new)));
        foreach (self::effective($old) as $l) {
            if (!isset($inNew[$l])) {
                $r['extra'][] = $l;
            }
        }
        $r['extra'] = array_values(array_unique($r['extra']));
        $r['new']   = $ts . implode("\n", $newL);
        return $r;
    }

    /** Ausführen: Sicherung, schreiben, Selbsttest; bei 5xx zurück */
    public static function apply(string $root, string $url, bool $dropExtra): array
    {
        $p = self::plan($root);
        if (!$p['template']) {
            throw new ToolboxException('Gambios Vorlage ' . self::TPL . ' fehlt – erst das Gambio-Update einspielen.');
        }
        if ($p['extra'] && !$dropExtra) {
            throw new ToolboxException('Die alte .htaccess enthält Zeilen, die in Gambios Vorlage fehlen – bitte erst prüfen.');
        }
        $ht  = "$root/.htaccess";
        $bak = '';
        if (is_file($ht)) {
            $bak = $ht . '.gxtb-' . date('Ymd-His');
            if (!@copy($ht, $bak)) {
                throw new ToolboxException('Kann die alte .htaccess nicht sichern (Schreibrechte im Shop-Hauptverzeichnis?).');
            }
            @chmod($bak, 0640);
        }
        $perm = is_file($ht) ? fileperms($ht) & 0777 : 0644;
        $tmp  = $ht . '.gxtb-neu';
        if (@file_put_contents($tmp, $p['new']) !== strlen($p['new']) || !@rename($tmp, $ht)) {
            @unlink($tmp);
            throw new ToolboxException('Kann die .htaccess nicht schreiben (Schreibrechte?). Es wurde nichts geändert.');
        }
        @chmod($ht, $perm ?: 0644);
        // Selbsttest: Startseite darf keinen Serverfehler liefern (401 = Passwortschutz, passt)
        [$code] = Util::http(rtrim($url, '/') . '/', 20);
        if ($code >= 500) {
            if ($bak !== '') {
                @copy($bak, $ht);
            }
            throw new ToolboxException("Mit der neuen .htaccess antwortete der Shop mit HTTP $code – die alte Datei wurde wiederhergestellt.");
        }
        return ['backup' => basename($bak), 'code' => $code, 'version' => self::version($p['new']),
                'ownRules' => $p['ownRules'], 'testshopBlock' => $p['testshopBlock'], 'dropped' => $p['extra']];
    }
}
