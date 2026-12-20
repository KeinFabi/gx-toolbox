/* GX-Toolbox by KeinFabi – Admin-Oberfläche (ohne Abhängigkeiten) */
(function () {
    'use strict';
    const root = document.getElementById('gxtb');
    if (!root) return;
    const cfg = JSON.parse(root.dataset.config);
    let ov = null;            // letzte Übersicht vom Server
    let lastCheck = null;     // letzte Testshop-Prüfung
    let upd = null, updLoaded = false;   // Gambio-Update

    // ---------- Helfer ----------
    const $ = (sel, el = root) => el.querySelector(sel);
    const $$ = (sel, el = root) => Array.from(el.querySelectorAll(sel));
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
    const sleep = ms => new Promise(r => setTimeout(r, ms));
    const pane = name => $(`[data-pane="${name}"]`);
    const fmtTime = ts => ts ? new Date(ts * 1000).toLocaleString('de-DE') : 'nie';
    const randPw = () => Array.from(crypto.getRandomValues(new Uint8Array(12)), b => 'abcdefghjkmnpqrstuvwxyzACDEFGHJKLMNPQRSTUVWXYZ23456789'[b % 55]).join('');

    function form(obj, fd = new FormData(), prefix = '') {
        for (const [k, v] of Object.entries(obj)) {
            const key = prefix ? `${prefix}[${k}]` : k;
            if (v && typeof v === 'object') form(v, fd, key);
            else fd.append(key, v === true ? '1' : v === false ? '' : String(v ?? ''));
        }
        return fd;
    }

    async function api(action, data = {}) {
        const res = await fetch(cfg.apiUrl, {method: 'POST', credentials: 'same-origin',
                                             headers: {'X-CSRF-Token': cfg.pageToken || ''},
                                             body: form({do: action, csrf: cfg.csrf, pageToken: cfg.pageToken || '', ...data})});
        let j;
        try { j = await res.json(); } catch (e) { throw new Error('Unerwartete Antwort vom Server (HTTP ' + res.status + '). Evtl. abgemeldet – Seite neu laden.'); }
        if (!j.ok) throw new Error(j.error || 'Fehler');
        return j;
    }

    function msg(el, type, html) {
        el.innerHTML = `<div class="gxtb-msg ${type}">${html}</div>`;
    }

    // ---------- Auftrags-Fenster ----------
    const overlay = $('.gxtb-overlay');
    async function runJob(job) {
        overlay.hidden = false;
        $('.gxtb-job-title', overlay).textContent = job.title || 'Auftrag';
        $('.gxtb-close', overlay).hidden = true;
        const cancelBtn = $('.gxtb-cancel', overlay);
        cancelBtn.hidden = false;
        cancelBtn.disabled = false;
        let cancel = false;
        cancelBtn.onclick = () => {
            if (confirm('Auftrag wirklich abbrechen?')) { cancel = true; cancelBtn.disabled = true; }
        };
        let fails = 0, state = null;
        while (true) {
            try {
                const res = await fetch(cfg.runnerUrl, {method: 'POST', body: form({action: cancel ? 'cancel' : 'run', id: job.id, token: job.token})});
                state = await res.json();
                if (state.error && !state.status) throw new Error(state.error);
                fails = 0;
            } catch (e) {
                if (++fails > 20) {
                    $('.gxtb-phase', overlay).textContent = 'Keine Verbindung zum Server: ' + e.message;
                    break;
                }
                $('.gxtb-phase', overlay).textContent = 'Verbindung unterbrochen – neuer Versuch (' + fails + ') …';
                await sleep(3000);
                continue;
            }
            $('.gxtb-bar', overlay).style.width = state.progress + '%';
            $('.gxtb-pct', overlay).textContent = state.progress + ' %';
            $('.gxtb-phase', overlay).textContent = state.status === 'running' ? state.phase + ' …'
                : state.status === 'done' ? '✔ Fertig' : state.status === 'cancelled' ? 'Abgebrochen' : '✖ Fehler: ' + state.error;
            const log = $('.gxtb-log', overlay);
            log.innerHTML = state.log.map(([t, m]) => `<span class="${/^FEHLER/.test(m) ? 'e' : /WARNUNG/.test(m) ? 'w' : ''}">${esc(t)}  ${esc(m)}</span>`).join('\n');
            log.scrollTop = log.scrollHeight;
            if (state.status !== 'running') break;
            await sleep(state.busy ? 2000 : 250);
        }
        cancelBtn.hidden = true;
        const close = $('.gxtb-close', overlay);
        close.hidden = false;
        await new Promise(r => { close.onclick = r; });
        overlay.hidden = true;
        await load();
        return state;
    }

    async function startJob(action, data) {
        try {
            const j = await api(action, data);
            return await runJob(j.job);
        } catch (e) {
            alert(e.message);
        }
    }

    // ---------- Übersicht ----------
    function renderOverview() {
        const h = ov.health, s = ov.shop;
        const icon = {ok: '✔', warn: '!', error: '✖'}[h.level];
        const st = ov.storage;
        pane('overview').innerHTML = `
        <div class="gxtb-grid">
          <div class="gxtb-card">
            <h4>Backup-Status</h4>
            <div class="gxtb-health"><div class="gxtb-dot ${h.level}">${icon}</div>
              <div><div>${esc(h.text)}</div>
              <div class="gxtb-muted">${h.count} Backup(s) vorhanden · Automatisch: <b>${ov.settings.auto.active ? 'AN' : 'aus'}</b></div>
              ${h.level === 'error' ? '<button type="button" class="btn btn-outline-secondary btn-default btn-sm" data-act="dismiss" style="margin-top:6px">Meldung ausblenden</button>' : ''}
              </div></div>
          </div>
          <div class="gxtb-card">
            <h4>Dieser Shop</h4>
            <dl><dt>Adresse</dt><dd>${esc(s.url)}</dd>
                <dt>Gambio</dt><dd>${esc(s.version)}</dd>
                <dt>Datenbank</dt><dd>${esc(s.db)} (${esc(s.dbSize)})</dd>
                <dt>Status</dt><dd>${s.offline ? '<span class="gxtb-badge bad">offline</span>' : '<span class="gxtb-badge auto">online</span>'}
                  ${s.isTestshop ? ' <span class="gxtb-badge safety">Testshop</span>' : ''}</dd></dl>
          </div>
          <div class="gxtb-card">
            <h4>Speicherort der Backups</h4>
            <dl><dt>Ordner</dt><dd><code>${esc(st.backupDir)}</code></dd><dt>Frei</dt><dd>${esc(st.free)}</dd></dl>
            ${st.insideWebroot ? '<div class="gxtb-msg warn">Die Backups liegen im Webverzeichnis (gesperrter Ordner mit Zufallsnamen). Sicherer ist ein Ordner außerhalb – und laden Sie wichtige Backups zusätzlich herunter.</div>' : ''}
          </div>
        </div>
        <div class="gxtb-actions">
          <button type="button" class="btn btn-primary" data-act="backup" data-type="voll">Jetzt Komplett-Backup erstellen</button>
          <button type="button" class="btn btn-outline-secondary btn-default" data-goto="testshop">Testshop erstellen</button>
          <button type="button" class="btn btn-outline-secondary btn-default" data-goto="auto">Automatische Backups einstellen</button>
        </div>
        <div class="gxtb-card"><h4>So funktioniert die GX-Toolbox</h4>
          <ul style="margin:0;padding-left:18px">
            <li><b>Backups</b> sichern Datenbank und Dateien (ohne Cache). Jedes Backup wird mit Prüfsummen versehen und gleich nach dem Erstellen geprüft.</li>
            <li><b>Wiederherstellen</b> legt vorher automatisch eine Sicherheitskopie des jetzigen Stands an. Die Zugangsdaten (configure.php) bleiben immer unverändert.</li>
            <li><b>Automatische Backups</b>: täglich ein Komplett-Backup, zusätzlich alle paar Stunden die Datenbank. Alte Backups werden nach Plan gelöscht (z.B. 7 Tage, 4 Wochen, 6 Monate).</li>
            <li><b>Testshop</b>: eine Kopie des Shops zum Testen von Updates und Modulen – ohne Zahlungsarten, Gambio Hub, Shop-Key, Google-Verbindung (Merchant Center/Ads), Cronjobs und (wahlweise) ohne E-Mails.</li>
            <li><b>Gambio-Update</b>: Download-Link von gambio-support.de einfügen – die Toolbox lädt, prüft (Version, PHP, Platz, Rechte, Module) und installiert mit Sicherheitskopie.</li>
            <li>Die Backups sind mit der Kommandozeilen-Version (<code>gambio-toolbox.sh</code>) kompatibel.</li>
          </ul></div>`;
    }

    // ---------- Backups ----------
    const TYPE = {voll: 'Komplett', db: 'Datenbank', dateien: 'Dateien'};
    function renderBackups() {
        const rows = ov.backups.map(b => `
          <tr data-name="${esc(b.name)}">
            <td>${esc(b.date)}</td>
            <td>${TYPE[b.type] || esc(b.type)}</td>
            <td><span class="gxtb-badge ${b.trigger === 'auto' ? 'auto' : /^vor-/.test(b.trigger) ? 'safety' : ''}">${esc(b.trigger)}</span></td>
            <td>${esc(b.sizeText)}</td>
            <td>${esc(b.version)}</td>
            <td>${b.complete ? '<span class="gxtb-check-res">–</span>' : '<span class="gxtb-badge bad">unvollständig</span>'}</td>
            <td class="act">
              ${b.complete ? '<button type="button" class="btn btn-outline-secondary btn-default" data-act="verify">Prüfen</button>' : ''}
              ${b.hasDb ? `<a class="btn btn-outline-secondary btn-default" href="${cfg.downloadUrl}?name=${encodeURIComponent(b.name)}&file=datenbank.sql.gz&csrf=${cfg.csrf}">⬇ DB</a>` : ''}
              ${b.hasFiles ? `<a class="btn btn-outline-secondary btn-default" href="${cfg.downloadUrl}?name=${encodeURIComponent(b.name)}&file=dateien.tar.gz&csrf=${cfg.csrf}">⬇ Dateien</a>` : ''}
              ${b.complete ? '<button type="button" class="btn btn-warning" data-act="restore">Wiederherstellen</button>' : ''}
              <button type="button" class="btn btn-outline-secondary btn-default" data-act="delete" title="Löschen">🗑</button>
            </td>
          </tr>`).join('');
        pane('backups').innerHTML = `
          <div class="gxtb-actions">
            <button type="button" class="btn btn-primary" data-act="backup" data-type="voll">Komplett-Backup</button>
            <button type="button" class="btn btn-outline-secondary btn-default" data-act="backup" data-type="db">Nur Datenbank</button>
            <button type="button" class="btn btn-outline-secondary btn-default" data-act="backup" data-type="dateien">Nur Dateien</button>
          </div>
          <div class="gxtb-restore-slot"></div>
          ${ov.backups.length ? `<table class="gxtb-table"><thead><tr><th>Datum</th><th>Inhalt</th><th>Anlass</th><th>Größe</th><th>Gambio</th><th>Prüfung</th><th></th></tr></thead><tbody>${rows}</tbody></table>`
                              : '<div class="gxtb-msg info">Noch keine Backups vorhanden.</div>'}
          <p class="gxtb-muted" style="margin-top:10px">Ordner: <code>${esc(ov.storage.backupDir)}</code> · frei: ${esc(ov.storage.free)}</p>`;
    }

    function showRestore(name) {
        const b = ov.backups.find(x => x.name === name);
        const host = ov.shop.host.replace(/:\d+$/, '');
        const slot = $('.gxtb-restore-slot', pane('backups'));
        const verWarn = b.version && b.version !== ov.shop.version
            ? `<div class="gxtb-msg warn">Achtung: Das Backup stammt von Gambio <b>${esc(b.version)}</b>, der Shop läuft jetzt mit <b>${esc(ov.shop.version)}</b>. Nur Datenbank ODER nur Dateien zurückzuspielen passt dann nicht zusammen – nehmen Sie „alles“.</div>` : '';
        slot.innerHTML = `
          <div class="gxtb-restore">
            <h4 style="margin-top:0">Wiederherstellen: ${esc(b.date)} (${TYPE[b.type]})</h4>
            ${verWarn}
            <div class="gxtb-form">
              <label class="l">Was zurückspielen?</label>
              <div>
                ${b.hasDb && b.hasFiles ? '<label class="gxtb-check"><input type="radio" name="what" value="alles" checked> alles (Datenbank + Dateien)</label>' : ''}
                ${b.hasDb ? `<label class="gxtb-check"><input type="radio" name="what" value="db" ${!b.hasFiles ? 'checked' : ''}> nur Datenbank (Bestellungen, Kunden, Artikel, Einstellungen)</label>` : ''}
                ${b.hasFiles ? `<label class="gxtb-check"><input type="radio" name="what" value="dateien" ${!b.hasDb ? 'checked' : ''}> nur Dateien (Programm, Bilder, Vorlagen)</label>` : ''}
              </div>
              <label class="l">Sicherheitskopie</label>
              <label class="gxtb-check"><input type="checkbox" name="safety" checked> vorher den jetzigen Stand sichern (empfohlen)</label>
              <div class="full gxtb-msg warn">Alles, was seit dem Backup passiert ist (z.B. neue <b>Bestellungen</b>), geht beim Zurückspielen der Datenbank verloren.
                Der Shop ist währenddessen offline. configure-Dateien, Cache, Unter-Shops und die GX-Toolbox selbst bleiben unverändert.</div>
              <label class="l">Zur Bestätigung „${esc(host)}“ eintippen</label>
              <input type="text" class="form-control" name="confirm" autocomplete="off">
              <div class="full gxtb-actions">
                <button type="button" class="btn btn-danger" data-act="restore-go" data-name="${esc(name)}">Jetzt wiederherstellen</button>
                <button type="button" class="btn btn-outline-secondary btn-default" data-act="restore-cancel">Abbrechen</button>
              </div>
            </div>
          </div>`;
        slot.scrollIntoView({behavior: 'smooth', block: 'start'});
    }

    // ---------- Automatische Backups ----------
    function renderAuto() {
        const a = ov.settings.auto, c = ov.cron;
        const tickOk = c.lastTick && (Date.now() / 1000 - c.lastTick) < 600;
        pane('auto').innerHTML = `
          <div class="gxtb-card" style="margin-bottom:14px">
          <div class="gxtb-form">
            <label class="l">Automatische Backups</label>
            <label class="gxtb-check"><input type="checkbox" name="active" ${a.active ? 'checked' : ''}> eingeschaltet</label>
            <label class="l">Komplett-Backup täglich um</label>
            <div><input type="time" class="form-control" name="time" value="${esc(a.time)}"><small>Am besten nachts, wenn wenig los ist.</small></div>
            <label class="l">Zusätzlich Datenbank alle</label>
            <div><select class="form-control" name="dbEveryHours" style="max-width:220px">
              ${[0, 1, 2, 3, 4, 6, 8, 12].map(h => `<option value="${h}" ${+a.dbEveryHours === h ? 'selected' : ''}>${h === 1 ? 'jede Stunde' : h ? h + ' Stunden' : 'nie'}</option>`).join('')}
            </select><small>Schützt Bestellungen des Tages. Datenbank-Backups sind klein und schnell.</small></div>
            <div class="full"><h4 style="margin:10px 0 4px">Aufbewahrung (ältere werden automatisch gelöscht)</h4></div>
            <label class="l">Tägliche Komplett-Backups</label><input type="number" class="form-control" name="keepDaily" min="1" max="60" value="${a.keepDaily}">
            <label class="l">Wöchentliche</label><input type="number" class="form-control" name="keepWeekly" min="0" max="52" value="${a.keepWeekly}">
            <label class="l">Monatliche</label><input type="number" class="form-control" name="keepMonthly" min="0" max="36" value="${a.keepMonthly}">
            <label class="l">Datenbank-Backups behalten (Std.)</label><input type="number" class="form-control" name="keepDbHours" min="1" max="720" value="${a.keepDbHours}">
            <div class="full"><small>Manuelle Backups und Sicherheitskopien werden nie automatisch gelöscht.</small></div>
            <div class="full gxtb-actions"><button type="button" class="btn btn-primary" data-act="save-auto">Speichern</button></div>
            <div class="full gxtb-auto-msg"></div>
          </div></div>

          <div class="gxtb-card">
            <h4>Wer startet die automatischen Backups?</h4>
            <p>Die Backups laufen über Gambios <b>Zeitgesteuerte Aufgaben</b> (Aufgabe „GX-Toolbox: automatische Backups“, wird beim Speichern automatisch ein-/ausgeschaltet).
               Damit diese laufen, muss beim Hoster ein <b>Cronjob</b> eingerichtet sein, der jede Minute diese Adresse aufruft:</p>
            ${c.gambioUrl ? `<p><code>${esc(c.gambioUrl)}</code></p>` : ''}
            <p class="gxtb-muted">Alternativ (ohne Gambio-Aufgaben) kann der Cronjob auch direkt diese Adresse aufrufen:<br><code>${esc(c.directUrl)}</code></p>
            <div class="gxtb-msg ${!a.active ? 'info' : tickOk ? 'ok' : 'warn'}">
              Zeitplaner zuletzt aufgerufen: <b>${fmtTime(c.lastTick)}</b>.
              ${a.active && !tickOk ? 'Er wurde in den letzten 10 Minuten nicht aufgerufen – bitte den Cronjob beim Hoster prüfen.' : ''}
              Gambio-Aufgabe: <b>${c.gambioActive ? 'aktiv' : 'nicht aktiv'}</b>.
            </div>
            <button type="button" class="btn btn-outline-secondary btn-default" data-act="tick">Zeitplaner jetzt von Hand anstoßen</button>
          </div>`;
    }

    // ---------- Testshop ----------
    function renderTestshop() {
        const s = ov.shop;
        const existing = ov.testshops.length ? `<div class="gxtb-msg info">Vorhandene Unterordner-Shops: ${ov.testshops.map(t => `<a href="${esc(t.url)}/" target="_blank">/${esc(t.sub)}</a>`).join(', ')}</div>` : '';
        pane('testshop').innerHTML = `
          ${s.isTestshop ? '<div class="gxtb-msg warn">Dieser Shop ist selbst ein Testshop. Einen Testshop erstellt man im LIVE-Shop.</div>' : ''}
          <p>Erstellt eine Kopie dieses Shops zum Testen von Updates und Modulen. Der Live-Shop bleibt dabei <b>online</b> und wird nur gelesen.
             Im Testshop werden Zahlungsarten, Gambio Hub, Shop-Key, Google Merchant Center / Google Ads / Analytics, Zeitgesteuerte Aufgaben und automatische E-Mails abgeschaltet.</p>
          ${existing}
          <div class="gxtb-card"><div class="gxtb-form">
            <label class="l">Wo soll der Testshop liegen?</label>
            <div class="gxtb-modes">
              <label class="gxtb-mode sel"><input type="radio" name="mode" value="sub" checked hidden>
                <b>Unterordner (empfohlen, einfach)</b> z.B. <code>${esc(s.url)}/testshop</code><br><span class="gxtb-muted">Kein Hoster-Menü nötig, nur eine leere Datenbank.</span></label>
              <label class="gxtb-mode"><input type="radio" name="mode" value="domain" hidden>
                <b>Eigene (Sub-)Domain</b> z.B. <code>test.${esc(s.host.replace(/^www\./, ''))}</code><br><span class="gxtb-muted">Domain + Ordner vorher beim Hoster anlegen.</span></label>
            </div>
            <label class="l m-sub">Ordnername</label><input class="form-control m-sub" type="text" name="sub" value="testshop">
            <label class="l m-dom" hidden>Domain des Testshops</label><input class="form-control m-dom" type="text" name="host" placeholder="test.meinshop.de" hidden>
            <label class="l m-dom" hidden>Ordner auf dem Server</label><div class="m-dom" hidden><input class="form-control" type="text" name="dir" placeholder="/var/www/test"><small>Der Ordner, auf den die Domain beim Hoster zeigt (vollständiger Pfad). Live-Shop liegt in <code>${esc(s.root)}</code>.</small></div>
            <div class="full"><h4 style="margin:10px 0 0">Datenbank für den Testshop</h4><small>Beim Hoster eine neue, leere Datenbank anlegen und die Zugangsdaten hier eintragen. Niemals die Live-Datenbank!</small></div>
            <label class="l">Server</label><input class="form-control" type="text" name="dbHost" value="localhost">
            <label class="l">Datenbank-Name</label><input class="form-control" type="text" name="dbName">
            <label class="l">Benutzer</label><input class="form-control" type="text" name="dbUser" autocomplete="off">
            <label class="l">Passwort</label><input class="form-control" type="password" name="dbPass" autocomplete="new-password">
            <div class="full"><h4 style="margin:10px 0 0">Schutz &amp; Optionen</h4></div>
            <label class="l">Verzeichnisschutz</label>
            <div><div style="display:flex;gap:8px;max-width:520px"><input class="form-control" type="text" name="authUser" value="tester" placeholder="Benutzer">
                 <input class="form-control" type="text" name="authPass" value="${randPw()}" placeholder="Passwort"></div>
                 <small>Nur wer diese Daten kennt, sieht den Testshop. Leer lassen = vorhandenen Schutz behalten bzw. keiner. Bitte notieren!</small></div>
            <label class="l">E-Mails</label><label class="gxtb-check"><input type="checkbox" name="mailBlock" checked> ALLE E-Mails blockieren (auch von Hand verschickte). Empfohlen – der Testshop hat echte Kundenadressen.</label>
            <label class="l">Offline</label><label class="gxtb-check"><input type="checkbox" name="offline"> Testshop auf „offline“ stellen (Admins kommen trotzdem rein)</label>
            <label class="l m-sub">Suchmaschinen</label><label class="gxtb-check m-sub"><input type="checkbox" name="liveRobots" checked> im Live-Shop die robots.txt um <code>Disallow: /&lt;Ordnername&gt;/</code> ergänzen</label>
            <div class="full gxtb-actions"><button type="button" class="btn btn-outline-secondary btn-default" data-act="ts-check">1. Prüfen</button>
                 <button type="button" class="btn btn-primary" data-act="ts-start" disabled>2. Testshop jetzt erstellen</button></div>
            <div class="full gxtb-ts-result"></div>
          </div></div>`;
    }

    function tsData() {
        const p = pane('testshop'), d = {};
        $$('input', p).forEach(i => {
            if (i.type === 'radio') { if (i.checked) d[i.name] = i.value; }
            else if (i.type === 'checkbox') d[i.name] = i.checked;
            else d[i.name] = i.value;
        });
        const conf = $('input[name=confirm]', p);
        if (conf) d.confirm = conf.value;
        return d;
    }

    function setMode(mode) {
        const p = pane('testshop');
        $$('.gxtb-mode', p).forEach(m => m.classList.toggle('sel', $('input', m).value === mode));
        $$('.m-sub', p).forEach(e => e.hidden = mode !== 'sub');
        $$('.m-dom', p).forEach(e => e.hidden = mode !== 'domain');
        invalidateCheck();
    }

    function invalidateCheck() {
        lastCheck = null;
        const b = $('[data-act="ts-start"]', pane('testshop'));
        if (b) b.disabled = true;
    }

    function showCheck(r, url, dir) {
        const c = r.check, out = $('.gxtb-ts-result', pane('testshop'));
        const list = a => '<ul>' + a.map(x => `<li>${esc(x)}</li>`).join('') + '</ul>';
        let h = '';
        if (c.errors.length) h += `<div class="gxtb-msg err"><b>Das geht so nicht:</b>${list(c.errors)}</div>`;
        if (c.warnings.length) h += `<div class="gxtb-msg warn"><b>Bitte beachten:</b>${list(c.warnings)}</div>`;
        if (c.info.length) h += `<div class="gxtb-msg info">${list(c.info)}</div>`;
        if (c.lookalike.length) h += `<div class="gxtb-redbox"><h4>⚠ Das Ziel sieht wie ein ECHTER Shop aus!</h4>${list(c.lookalike)}
              <p>Wenn Sie sicher sind, dass das der alte Testshop ist: <b>ÜBERSCHREIBEN</b> eintippen.</p>
              <input class="form-control" type="text" name="confirm" style="max-width:260px" autocomplete="off"></div>`;
        if (!c.errors.length) h += `<div class="gxtb-msg ok">Bereit: Testshop unter <b>${esc(url)}</b> (Ordner <code>${esc(dir)}</code>).
              Ein vorhandener alter Testshop dort wird <b>komplett ersetzt</b>.</div>`;
        out.innerHTML = h;
        $('[data-act="ts-start"]', pane('testshop')).disabled = !!c.errors.length;
        lastCheck = c.errors.length ? null : r;
    }


    // ---------- Gambio-Update ----------
    function renderUpdate(u) {
        upd = u;
        const p = pane('update'), pk = u.package, c = u.check;
        const list = a => '<ul>' + a.map(x => `<li>${esc(x)}</li>`).join('') + '</ul>';
        let checkHtml = '';
        if (c) {
            if (c.errors.length) checkHtml += `<div class="gxtb-msg err"><b>Das Update kann so nicht eingespielt werden:</b>${list(c.errors)}</div>`;
            if (c.warnings.length) checkHtml += `<div class="gxtb-msg warn"><b>Bitte beachten:</b>${list(c.warnings)}</div>`;
            if (c.info.length) checkHtml += `<div class="gxtb-msg info">${list(c.info)}</div>`;
        }
        p.innerHTML = `
          <p>Spielt ein offizielles Gambio-Update ein: herunterladen → prüfen → Sicherheitskopie → Dateien → Datenbank (Gambios eigener Updater) → fertig.
             Ihr Shop: <b>Gambio ${esc(u.shopVersion)}</b> · PHP ${esc(u.php)}</p>
          ${ov && !ov.shop.isTestshop ? '<div class="gxtb-msg warn"><b>Live-Shop:</b> Spielen Sie jedes Update zuerst im <a href="#" data-goto="testshop">Testshop</a> ein – die GX-Toolbox ist dort ebenfalls installiert (Testshop-Admin → Werkzeuge → GX-Toolbox).</div>' : ''}
          <div class="gxtb-card" style="margin-bottom:14px"><h4>1. Update-Paket holen</h4>
            <ol class="gxtb-steps">
              <li><a href="https://www.gambio-support.de/de/downloads" target="_blank" rel="noopener">gambio-support.de/de/downloads</a> öffnen und anmelden.</li>
              <li>Beim passenden Update (<i>„Update von v… auf v…“</i>) mit der <b>rechten Maustaste</b> auf den Download-Button klicken → <b>„Adresse des Links kopieren“</b>.</li>
              <li>Hier einfügen und „Herunterladen“ klicken – der Server lädt das Paket direkt und prüft es.</li>
            </ol>
            <div class="gxtb-upd-row"><input class="form-control" type="url" name="url" placeholder="https://www.gambio-support.de/de/downloads/download/…" autocomplete="off">
              <button type="button" class="btn btn-primary" data-act="upd-fetch">Herunterladen</button></div>
            <p class="gxtb-muted" style="margin:12px 0 4px">Klappt der Download nicht (manche Server werden von gambio-support.de blockiert)? Die ZIP im Browser herunterladen und hier hochladen:</p>
            <div class="gxtb-upd-row"><input class="form-control" type="file" name="zip" accept=".zip,application/zip">
              <button type="button" class="btn btn-outline-secondary btn-default" data-act="upd-upload">Hochladen</button></div>
            <div class="gxtb-upd-msg"></div>
          </div>
          ${pk ? `
          <div class="gxtb-card gxtb-upd-pkg" style="margin-bottom:14px"><h4>2. Prüfung</h4>
            <dl><dt>Paket</dt><dd>${esc(pk.name)} (${esc(pk.sizeText)}, entpackt ${esc(pk.bytesText)})</dd>
                <dt>Version</dt><dd>${pk.from ? 'für Shops ab v' + esc(pk.from) + ' ' : ''}→ <b>v${esc(pk.to)}</b></dd>
                <dt>Benötigt PHP</dt><dd>${pk.phpMin ? 'ab ' + esc(pk.phpMin) : 'unbekannt'}</dd>
                <dt>Herkunft</dt><dd><small>${esc(pk.source)}</small></dd></dl>
            ${checkHtml}
            <div class="gxtb-actions">
              <button type="button" class="btn btn-outline-secondary btn-default btn-sm" data-act="upd-recheck">Erneut prüfen</button>
              <button type="button" class="btn btn-outline-secondary btn-default btn-sm" data-act="upd-discard">Paket verwerfen</button></div>
          </div>
          <div class="gxtb-card"><h4>3. Installieren</h4>
            <ol class="gxtb-steps">
              <li>Komplett-Backup als Sicherheitskopie</li>
              <li>Shop offline (Admins kommen weiter rein)</li>
              <li>Dateien einspielen – configure-Dateien, .htaccess und robots.txt bleiben unverändert</li>
              <li>${c && c.cli ? 'Gambio-Updater passt die Datenbank automatisch an' : 'Datenbank: Gambio-Updater im Browser öffnen (der Link kommt am Ende)'}</li>
              <li>Shop wieder wie vorher (online/offline)</li></ol>
            <div class="gxtb-form">
              <label class="l">Sicherheitskopie</label>
              <label class="gxtb-check"><input type="checkbox" name="backup" checked> vorher Komplett-Backup erstellen (empfohlen – damit lässt sich alles zurückdrehen)</label>
              ${c && c.needConfirm ? `<label class="l">Zur Bestätigung „${esc(u.host)}“ eintippen</label><input type="text" class="form-control" name="confirm" autocomplete="off">` : ''}
              <div class="full gxtb-actions"><button type="button" class="btn btn-danger" data-act="upd-start" ${c && c.errors.length ? 'disabled' : ''}>Update auf v${esc(pk.to)} jetzt installieren</button></div>
            </div>
          </div>` : ''}
          <div class="gxtb-upd-result"></div>`;
    }

    async function loadUpdate() {
        updLoaded = true;
        try { renderUpdate((await api('updateInfo')).update); }
        catch (e) { pane('update').innerHTML = `<div class="gxtb-msg err">${esc(e.message)}</div>`; }
    }

    async function uploadZip(file, out) {
        const CH = 1024 * 1024;
        for (let off = 0; off < file.size;) {
            const fd = form({do: 'updateUpload', csrf: cfg.csrf, pageToken: cfg.pageToken || '', offset: off, total: file.size, name: file.name});
            fd.append('chunk', file.slice(off, off + CH), 'chunk.bin');
            const res = await fetch(cfg.apiUrl, {method: 'POST', credentials: 'same-origin', headers: {'X-CSRF-Token': cfg.pageToken || ''}, body: fd});
            let j;
            try { j = await res.json(); } catch (e) { throw new Error('Unerwartete Antwort vom Server (HTTP ' + res.status + ').'); }
            if (!j.ok) throw new Error(j.error || 'Fehler');
            off = Math.min(file.size, off + CH);
            msg(out, 'info', `Lade hoch: ${Math.round(off / file.size * 100)} % (${(off / 1048576).toFixed(1)} von ${(file.size / 1048576).toFixed(1)} MB)`);
            if (j.job) { out.innerHTML = ''; return j.job; }
        }
        throw new Error('Upload unvollständig – bitte erneut versuchen.');
    }

    function showUpdateResult(st) {
        const out = $('.gxtb-upd-result', pane('update'));
        const r = st.result || {};
        if (st.status === 'done' && r.manual) {
            msg(out, 'warn', `Dateien sind eingespielt. <b>Jetzt das Datenbank-Update:</b> <a href="${esc(r.updaterUrl)}" target="_blank" rel="noopener">${esc(r.updaterUrl)}</a>
                öffnen, mit dem Admin-Zugang anmelden und das Update ausführen. Der Shop ist bis dahin offline.<br>
                Danach: <button type="button" class="btn btn-primary btn-sm" data-act="upd-online">Shop wieder online schalten</button>`);
        } else if (st.status === 'done') {
            msg(out, 'ok', `✔ Update auf <b>v${esc(r.version)}</b> fertig${r.safety ? ` (Sicherheitskopie: ${esc(r.safety)})` : ''}.<br>
                Jetzt bitte: <b>diese Seite neu laden</b>, dann Toolbox → Cache leeren → alle Einträge ausführen (baut Theme/CSS neu) und Shop + Bestellablauf durchklicken.`);
        } else {
            msg(out, 'err', `Das Update wurde nicht fertig: ${esc(st.error || st.status)}
                ${r.safety ? `<br>Zurück zum alten Stand: Reiter <a href="#" data-goto="backups">Backups</a> → „${esc(r.safety)}“ → Wiederherstellen (alles).` : ''}
                <br>Der Shop ist offline. <button type="button" class="btn btn-outline-secondary btn-default btn-sm" data-act="upd-online">Shop trotzdem online schalten</button>`);
        }
        out.scrollIntoView({behavior: 'smooth', block: 'center'});
    }

    // ---------- Laden + Ereignisse ----------
    async function load() {
        try {
            const keepTs = pane('testshop').innerHTML && tsData();
            ov = await api('overview');
            cfg.csrf = ov.csrf;
            renderOverview();
            renderBackups();
            renderAuto();
            if (!keepTs) renderTestshop();
            if (updLoaded) await loadUpdate();
            if (ov.running) {
                const j = ov.running;
                if (confirm('Es läuft noch ein Auftrag: „' + j.title + '“. Fortsetzen und anzeigen?')) runJob(j);
            }
        } catch (e) {
            pane('overview').innerHTML = `<div class="gxtb-msg err">${esc(e.message)}</div>`;
        }
    }

    root.addEventListener('click', async ev => {
        const t = ev.target.closest('[data-tab],[data-goto],[data-act],.gxtb-mode');
        if (!t) return;
        if (t.dataset.tab || t.dataset.goto) {
            ev.preventDefault();
            const name = t.dataset.tab || t.dataset.goto;
            if (name === 'update' && !updLoaded) loadUpdate();
            $$('.gxtb-tabs button').forEach(b => b.classList.toggle('active', b.dataset.tab === name));
            $$('.gxtb-pane').forEach(p => p.classList.toggle('active', p.dataset.pane === name));
            return;
        }
        if (t.classList.contains('gxtb-mode')) {
            setMode($('input', t).value);
            return;
        }
        const act = t.dataset.act, row = t.closest('tr[data-name]'), name = row && row.dataset.name;
        switch (act) {
            case 'backup':
                await startJob('backup', {type: t.dataset.type});
                break;
            case 'verify':
                t.disabled = true; t.textContent = 'prüfe …';
                try {
                    const r = await api('verify', {name});
                    row.querySelector('.gxtb-check-res').outerHTML = r.verifyOk ? '<span class="gxtb-badge auto">✔ in Ordnung</span>' : `<span class="gxtb-badge bad">✖ ${esc(r.message)}</span>`;
                } catch (e) { alert(e.message); }
                t.remove();
                break;
            case 'delete':
                if (!confirm('Backup vom ' + name.slice(0, 10) + ' wirklich löschen? Das kann nicht rückgängig gemacht werden.')) return;
                try { await api('delete', {name}); await load(); } catch (e) { alert(e.message); }
                break;
            case 'restore':
                showRestore(name);
                break;
            case 'restore-cancel':
                $('.gxtb-restore-slot').innerHTML = '';
                break;
            case 'restore-go': {
                const box = t.closest('.gxtb-restore');
                const what = ($('input[name=what]:checked', box) || {}).value;
                await startJob('restore', {name: t.dataset.name, what, safety: $('input[name=safety]', box).checked,
                                           confirm: $('input[name=confirm]', box).value});
                break;
            }
            case 'save-auto': {
                const p = pane('auto'), auto = {};
                $$('input,select', p).forEach(i => auto[i.name] = i.type === 'checkbox' ? i.checked : i.value);
                try { const r = await api('saveSettings', {auto}); await load(); msg($('.gxtb-auto-msg', pane('auto')), 'ok', esc(r.message)); }
                catch (e) { msg($('.gxtb-auto-msg', p), 'err', esc(e.message)); }
                break;
            }
            case 'tick':
                try { const r = await api('runScheduler'); alert('Zeitplaner: ' + r.message); await load(); } catch (e) { alert(e.message); }
                break;
            case 'dismiss':
                await api('dismissStatus'); await load();
                break;
            case 'upd-fetch': {
                const url = $('input[name=url]', pane('update')).value.trim();
                if (!url) { alert('Bitte zuerst die Download-Adresse einfügen.'); return; }
                await startJob('updateFetch', {url});
                break;
            }
            case 'upd-upload': {
                const f = $('input[name=zip]', pane('update')).files[0];
                if (!f) { alert('Bitte die ZIP-Datei auswählen.'); return; }
                const out = $('.gxtb-upd-msg', pane('update'));
                t.disabled = true;
                try { const job = await uploadZip(f, out); await runJob(job); }
                catch (e) { msg(out, 'err', esc(e.message)); t.disabled = false; }
                break;
            }
            case 'upd-recheck':
                t.disabled = true; t.textContent = 'prüfe …';
                await loadUpdate();
                break;
            case 'upd-discard':
                if (!confirm('Update-Paket verwerfen?')) return;
                try { await api('updateDiscard'); } catch (e) { alert(e.message); }
                await loadUpdate();
                break;
            case 'upd-start': {
                const p = pane('update'), backup = $('input[name=backup]', p).checked;
                if (!backup && !confirm('Wirklich OHNE Sicherheitskopie?\n\nGeht etwas schief, gibt es keinen einfachen Weg zurück.')) return;
                if (!confirm('Update auf v' + upd.package.to + ' jetzt installieren?\n\nDer Shop ist währenddessen offline. Bitte dieses Fenster offen lassen.')) return;
                const st = await startJob('updateStart', {backup, confirm: ($('input[name=confirm]', p) || {}).value || ''});
                if (st) showUpdateResult(st);
                break;
            }
            case 'upd-online':
                try { const r = await api('setOnline'); alert(r.message); await load(); } catch (e) { alert(e.message); }
                break;
            case 'ts-check':
                t.disabled = true; t.textContent = 'prüfe …';
                try { const r = await api('testshopCheck', tsData()); showCheck(r, r.targetUrl, r.targetDir); }
                catch (e) { msg($('.gxtb-ts-result', pane('testshop')), 'err', esc(e.message)); }
                t.disabled = false; t.textContent = '1. Prüfen';
                break;
            case 'ts-start': {
                const d = tsData();
                if (!confirm('Testshop jetzt erstellen?\n\n' + lastCheck.targetUrl + '\n\nEin alter Testshop dort wird komplett ersetzt.')) return;
                const st = await startJob('testshopStart', d);
                if (st && st.status === 'done') {
                    const r = st.result;
                    msg($('.gxtb-ts-result', pane('testshop')), 'ok',
                        `Fertig! Testshop: <a href="${esc(r.url)}/" target="_blank">${esc(r.url)}</a> · Admin: <a href="${esc(r.admin)}" target="_blank">${esc(r.admin)}</a>` +
                        (d.authUser ? `<br>Verzeichnisschutz: Benutzer <b>${esc(d.authUser)}</b>, Passwort <b>${esc(d.authPass)}</b> (bitte notieren)` : '') +
                        '<br>Anmelden im Testshop-Admin mit denselben Zugangsdaten wie im Live-Shop. Dort zuerst <b>Toolbox → Cache leeren → alle Einträge ausführen</b> (baut Theme/CSS neu).');
                }
                break;
            }
        }
    });
    root.addEventListener('input', ev => { if (ev.target.closest('[data-pane="testshop"]') && ev.target.name !== 'confirm') invalidateCheck(); });

    if (cfg.error) return;
    load();
})();
