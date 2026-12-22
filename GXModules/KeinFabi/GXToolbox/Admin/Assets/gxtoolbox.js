/* GX-Toolbox by KeinFabi – Admin-Oberfläche (ohne Abhängigkeiten) */
(function () {
    'use strict';
    const root = document.getElementById('gxtb');
    if (!root) return;
    const cfg = JSON.parse(root.dataset.config);
    let ov = null;            // letzte Übersicht vom Server
    let lastCheck = null;     // letzte Testshop-Prüfung
    let upd = null, updLoaded = false;   // Gambio-Update
    let selfLoaded = false;              // GX-Toolbox aktualisieren
    let healthLoaded = false;            // Zustand & Sicherheit
    let extrasLoaded = false;            // Zusatzfunktionen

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
            if (v instanceof Blob) fd.append(key, v, v.name || 'file.bin');
            else if (v && typeof v === 'object') form(v, fd, key);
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
          <button type="button" class="btn btn-outline-secondary btn-default" data-goto="extras">Zusatzfunktionen</button>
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

    // ---------- GX-Toolbox aktualisieren ----------
    async function loadSelf() {
        selfLoaded = true;
        const p = pane('self');
        let s;
        try { s = (await api('selfInfo')).self; } catch (e) { p.innerHTML = `<div class="gxtb-msg err">${esc(e.message)}</div>`; return; }
        if (s.autoInstalled) { p.innerHTML = `<div class="gxtb-msg ok">${esc(s.autoInstalled)} – Seite wird neu geladen …</div>`; setTimeout(() => location.reload(), 2000); return; }
        const c = s.check, tabBtn = $('.gxtb-tabs button[data-tab=self]');
        if (tabBtn) tabBtn.innerHTML = 'GX-Toolbox aktualisieren' + (c && c.newer ? ' <span class="gxtb-badge bad">neu</span>' : '');
        let top;
        if (!c) top = `<div class="gxtb-msg warn">Update-Server nicht erreichbar: ${esc(s.checkError || '')}<br>Du kannst eine neue Version auch unten als ZIP hochladen.</div>`;
        else if (c.newer) top = `<div class="gxtb-msg info"><b>Neue ${c.beta ? 'Beta-' : ''}Version ${esc(c.latest)}</b>${c.date ? ' vom ' + esc(c.date) : ''} verfügbar (installiert: ${esc(s.current)}).
              ${c.notes.length ? '<ul>' + c.notes.map(n => `<li>${esc(n)}</li>`).join('') + '</ul>' : ''}
              ${s.skipped === c.latest ? '<div class="gxtb-muted">Diese Version hast du per Rollback verlassen – sie wird nicht automatisch wieder installiert.</div>' : ''}
              <button type="button" class="btn btn-primary btn-sm" data-act="self-update">Jetzt auf ${esc(c.latest)} aktualisieren</button></div>`;
        else top = `<div class="gxtb-msg ok">✔ Installiert ist Version <b>${esc(s.current)}</b> – das ist die neueste.</div>`;
        const when = t => t ? new Date(t * 1000).toLocaleString('de-DE', {dateStyle: 'short', timeStyle: 'short'}) : 'noch nie';
        const hist = s.history.length ? `<table class="table gxtb-table"><thead><tr><th>Wann</th><th>Wie</th><th>Version</th><th>Ergebnis</th></tr></thead><tbody>
              ${s.history.map(h => `<tr><td>${esc(h.date)}</td><td>${esc(h.how)}</td><td>${h.to ? esc(h.from) + ' → ' + esc(h.to) : esc(h.from)}</td>
                <td>${h.ok ? '<span class="gxtb-badge auto">OK</span> ' : '<span class="gxtb-badge bad">Fehler</span> '}${esc(h.text)}</td></tr>`).join('')}</tbody></table>`
            : '<div class="gxtb-muted">Noch keine Aktualisierung über die Toolbox.</div>';
        const backups = s.backups.length ? `<table class="table gxtb-table"><thead><tr><th>Version</th><th>Gesichert am</th><th></th></tr></thead><tbody>
              ${s.backups.map(b => `<tr><td><b>${esc(b.version)}</b>${b.version === s.current ? ' <span class="gxtb-muted">(= installiert)</span>' : ''}</td><td>${esc(b.date)}</td>
                <td><button type="button" class="btn btn-outline-secondary btn-default btn-sm" data-act="self-rollback" data-file="${esc(b.file)}" data-version="${esc(b.version)}">Zurück zu ${esc(b.version)}</button></td></tr>`).join('')}</tbody></table>`
            : '<div class="gxtb-muted">Noch keine Sicherung – sie entsteht automatisch beim ersten Update über die Toolbox.</div>';
        p.innerHTML = `
          <p>Hier hältst du die GX-Toolbox selbst aktuell. Updates kommen signiert vom Update-Server und werden vor der Installation geprüft;
             die jetzige Version wird vorher gesichert. Backups und Einstellungen bleiben immer unberührt.</p>
          ${top}
          <div class="gxtb-self-out"></div>
          <div class="gxtb-card"><h4>Automatisch aktualisieren</h4>
            <label style="display:flex;gap:8px;align-items:flex-start;font-weight:normal">
              <input type="checkbox" data-act="self-auto" ${s.auto ? 'checked' : ''} style="margin-top:4px">
              <span><b>Neue Versionen automatisch installieren</b><br>
              <span class="gxtb-muted">Alle 15 Minuten wird kurz nachgesehen (über die zeitgesteuerte Aufgabe bzw. beim Öffnen der Toolbox) – neue Versionen sind so spätestens nach einer Viertelstunde da.
                Zuletzt nachgesehen: ${esc(when(s.lastAutoCheck))}.
                ${s.auto && !s.cronOk ? '<br><b>Hinweis:</b> Die zeitgesteuerte Aufgabe lief in den letzten Stunden nicht – dann wird nur beim Öffnen der Toolbox aktualisiert (siehe Reiter „Backups“ → „Automatische Backups“ → Cronjob).' : ''}</span></span>
            </label></div>
          <div class="gxtb-card"><h4>Update-Kanal &amp; Datenschutz</h4>
            <label style="display:flex;gap:8px;align-items:flex-start;font-weight:normal">
              <input type="checkbox" data-act="self-beta" ${s.channel === 'beta' ? 'checked' : ''} style="margin-top:4px">
              <span><b>Beta-Versionen erhalten</b><br><span class="gxtb-muted">Neue Funktionen früher – zum Ausprobieren, am besten im Testshop. Für den Live-Shop: aus lassen.</span></span></label>
            <label style="display:flex;gap:8px;align-items:flex-start;font-weight:normal;margin-top:8px">
              <input type="checkbox" data-act="self-stats" ${s.stats ? 'checked' : ''} style="margin-top:4px">
              <span><b>Anonyme Versionsangaben mitsenden</b><br><span class="gxtb-muted">Beim Nachsehen nach Updates werden nur die Versionsnummern von GX-Toolbox, Gambio und PHP übertragen –
                keine Shop-Adresse, keine Kennung. Hilft zu entscheiden, welche Versionen weiter unterstützt werden.</span></span></label></div>
          <div class="gxtb-card"><h4>Zurück zu einer früheren Version (Rollback)</h4>
            <div class="gxtb-muted" style="margin-bottom:6px">Die letzten 3 Versionen werden bei jeder Aktualisierung gesichert. Nach einem Rollback wird die verlassene Version nicht automatisch wieder installiert.</div>
            ${backups}</div>
          <div class="gxtb-card"><h4>Per ZIP installieren</h4>
            <div class="gxtb-muted" style="margin-bottom:6px">Für den Fall, dass der Update-Server nicht erreichbar ist. Die ZIP-Datei der GX-Toolbox auswählen.</div>
            <input type="file" name="selfZip" accept=".zip" style="display:inline-block">
            <button type="button" class="btn btn-outline-secondary btn-default btn-sm" data-act="self-upload">Installieren</button></div>
          <div class="gxtb-card"><h4>Verlauf</h4>${hist}</div>
          <div class="gxtb-card"><h4>Über die GX-Toolbox</h4>
            <p>Kostenlos und quelloffen (Lizenz GPL-2.0-or-later) von KeinFabi. Kein offizielles Produkt der Gambio GmbH.</p>
            <p class="gxtb-muted">Die Nutzung erfolgt auf eigene Verantwortung und ohne Gewährleistung, soweit gesetzlich zulässig.
              Bitte Updates und Wiederherstellungen zuerst im Testshop ausprobieren und immer ein aktuelles Backup haben.</p>
            ${c && c.donate ? `<a class="btn btn-outline-secondary btn-default btn-sm" href="${esc(c.donate)}" target="_blank" rel="noopener">☕ Projekt unterstützen</a>
              <span class="gxtb-muted">Freiwillig – die Toolbox bleibt kostenlos.</span>` : ''}</div>`;
    }

    async function selfRun(t, action, data, question) {
        if (!confirm(question)) return;
        const out = $('.gxtb-self-out', pane('self'));
        t.disabled = true;
        msg(out, 'info', 'Bitte warten …');
        out.scrollIntoView({block: 'nearest'});
        try {
            const r = await api(action, data);
            msg(out, 'ok', esc(r.message));
            setTimeout(() => { location.href = location.pathname + '?tab=self'; }, 2500);
        } catch (e) { msg(out, 'err', esc(e.message)); t.disabled = false; }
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
              ${b.complete && ov.remote.type ? '<button type="button" class="btn btn-outline-secondary btn-default" data-act="offsite-put" title="Auf den externen Speicher kopieren">☁ extern</button>' : ''}
              <button type="button" class="btn btn-outline-secondary btn-default" data-act="delete" title="Löschen">🗑</button>
            </td>
          </tr>`).join('');
        $('.gxtb-b-list', pane('backups')).innerHTML = `
          <div class="gxtb-actions">
            <button type="button" class="btn btn-primary" data-act="backup" data-type="voll">Komplett-Backup</button>
            <button type="button" class="btn btn-outline-secondary btn-default" data-act="backup" data-type="db">Nur Datenbank</button>
            <button type="button" class="btn btn-outline-secondary btn-default" data-act="backup" data-type="dateien">Nur Dateien</button>
          </div>
          <div class="gxtb-restore-slot"></div>
          ${ov.backups.length ? `<table class="gxtb-table"><thead><tr><th>Datum</th><th>Inhalt</th><th>Anlass</th><th>Größe</th><th>Gambio</th><th>Prüfung</th><th></th></tr></thead><tbody>${rows}</tbody></table>`
                              : '<div class="gxtb-msg info">Noch keine Backups vorhanden.</div>'}
          <p class="gxtb-muted" style="margin-top:10px">Ordner: <code>${esc(ov.storage.backupDir)}</code> · frei: ${esc(ov.storage.free)}</p>`;
        loadRemote();
    }

    // ---------- Externer Speicher ----------
    async function loadRemote() {
        const box = $('.gxtb-remote', pane('backups'));
        if (!box) return;
        let r;
        try { r = await api('remoteInfo'); } catch (e) { box.innerHTML = `<div class="gxtb-msg err">${esc(e.message)}</div>`; return; }
        const c = r.remote, opt = Object.entries(r.types).filter(([k]) => k !== 'sftp' || r.sftp)
            .map(([k, v]) => `<option value="${k}" ${c.type === k ? 'selected' : ''}>${esc(v)}</option>`).join('');
        box.innerHTML = `<div class="gxtb-card"><h4>☁ Backups zusätzlich an einem zweiten Ort</h4>
          <p class="gxtb-muted">Fällt der Server aus, sind Backups auf demselben Server mit weg. Hier richtest du einen zweiten Speicherort ein –
            z.B. eine Hetzner Storage Box, Nextcloud, einen FTP-Server oder S3-Speicher. Große Backups werden in Teilen übertragen.</p>
          <div class="gxtb-form gxtb-rform">
            <label class="l">Art</label><select class="form-control" name="r_type"><option value="">– aus –</option>${opt}</select>
            <label class="l r-x r-webdav r-ftp r-sftp">Adresse</label><div class="r-x r-webdav r-ftp r-sftp"><input class="form-control" name="r_url" value="${esc(c.url)}" placeholder="https://u12345.your-storagebox.de bzw. ftp.example.com">
              <small class="r-x r-webdav">Nextcloud: https://cloud.example.de/remote.php/dav/files/BENUTZER · Storage Box: https://uXXXXX.your-storagebox.de</small></div>
            <label class="l r-x r-s3">Endpoint</label><div class="r-x r-s3"><input class="form-control" name="r_endpoint" value="${esc(c.endpoint)}" placeholder="https://fsn1.your-objectstorage.com">
              <small>Leer lassen für Amazon AWS (dann Region angeben).</small></div>
            <label class="l r-x r-s3">Bucket / Region</label><div class="r-x r-s3" style="display:flex;gap:8px;max-width:520px"><input class="form-control" name="r_bucket" value="${esc(c.bucket)}" placeholder="Bucket">
              <input class="form-control" name="r_region" value="${esc(c.region)}" placeholder="Region, z.B. fsn1 / eu-central-1"></div>
            <label class="l r-x r-webdav r-ftp r-sftp r-s3"><span class="r-x r-webdav r-ftp r-sftp">Benutzer</span><span class="r-x r-s3">Access Key</span></label>
              <input class="form-control r-x r-webdav r-ftp r-sftp r-s3" name="r_user" value="${esc(c.user)}" autocomplete="off">
            <label class="l r-x r-webdav r-ftp r-sftp r-s3"><span class="r-x r-webdav r-ftp r-sftp">Passwort</span><span class="r-x r-s3">Secret Key</span></label>
              <input class="form-control r-x r-webdav r-ftp r-sftp r-s3" type="password" name="r_pass" value="${esc(c.pass)}" autocomplete="new-password">
            <label class="l r-x r-ftp">Verschlüsselte Verbindung</label><label class="gxtb-check r-x r-ftp"><input type="checkbox" name="r_tls" ${c.tls ? 'checked' : ''}> FTPS (TLS) verwenden – empfohlen</label>
            <label class="l r-x r-webdav r-ftp r-sftp r-s3">Zielordner</label><input class="form-control r-x r-webdav r-ftp r-sftp r-s3" name="r_path" value="${esc(c.path)}">
            <label class="l r-x r-webdav r-ftp r-sftp r-s3">Verschlüsseln</label><div class="r-x r-webdav r-ftp r-sftp r-s3">
              <label class="gxtb-check"><input type="checkbox" name="r_encrypt" ${c.encrypt ? 'checked' : ''}> Backups vor dem Hochladen verschlüsseln (empfohlen – sie enthalten Kundendaten)</label>
              <input class="form-control" type="password" name="r_passphrase" value="${esc(c.passphrase)}" placeholder="Passphrase (mind. 12 Zeichen)" autocomplete="new-password" style="max-width:360px;margin-top:4px">
              <small><b>Unbedingt notieren!</b> Ohne Passphrase lassen sich die externen Backups nicht mehr öffnen – auch nicht von uns.</small></div>
            <label class="l r-x r-webdav r-ftp r-sftp r-s3">Automatisch</label><div class="r-x r-webdav r-ftp r-sftp r-s3">
              <label class="gxtb-check"><input type="checkbox" name="r_auto" ${c.auto ? 'checked' : ''}> Automatische Backups zusätzlich extern speichern</label>
              <select class="form-control" name="r_autoWhat" style="max-width:360px;margin-top:4px"><option value="voll" ${c.autoWhat !== 'alle' ? 'selected' : ''}>nur Komplett-Backups (täglich)</option><option value="alle" ${c.autoWhat === 'alle' ? 'selected' : ''}>alle (auch die Datenbank-Backups alle paar Stunden)</option></select></div>
            <label class="l r-x r-webdav r-ftp r-sftp r-s3">Extern behalten</label><div class="r-x r-webdav r-ftp r-sftp r-s3"><input class="form-control" type="number" min="1" max="365" name="r_keep" value="${esc(String(c.keep || 7))}" style="max-width:100px;display:inline-block"> neueste Backups</div>
          </div>
          <div class="gxtb-actions"><button type="button" class="btn btn-outline-secondary btn-default" data-act="remote-test">Verbindung testen</button>
            <button type="button" class="btn btn-primary" data-act="remote-save">Speichern</button></div>
          <div class="gxtb-remote-msg"></div>
          <div class="gxtb-remote-list"></div></div>`;
        const sel = $('select[name=r_type]', box), sync = () => $$('.r-x', box).forEach(el => { el.hidden = !el.classList.contains('r-' + sel.value); });
        sel.addEventListener('change', sync); sync();
        if (c.type) loadRemoteList();
    }

    function remoteForm() {
        const box = $('.gxtb-remote', pane('backups')), v = n => $(`[name=r_${n}]`, box);
        const o = {};
        ['type', 'url', 'endpoint', 'bucket', 'region', 'user', 'pass', 'path', 'passphrase', 'keep', 'autoWhat'].forEach(k => { o[k] = v(k).value; });
        ['tls', 'encrypt', 'auto'].forEach(k => { o[k] = v(k).checked; });
        return {remote: o};
    }

    async function loadRemoteList() {
        const el = $('.gxtb-remote-list', pane('backups'));
        if (!el) return;
        el.innerHTML = '<div class="gxtb-muted">Lade Liste vom externen Speicher …</div>';
        try {
            const l = (await api('remoteList')).list;
            el.innerHTML = `<h4 style="margin-top:14px">Extern gespeichert (${l.length})</h4>` + (l.length ? `<table class="gxtb-table"><tbody>${l.map(b => `
              <tr data-rname="${esc(b.name)}"><td>${esc(b.name)}</td><td>${b.local ? '<span class="gxtb-badge auto">auch hier vorhanden</span>' : '<span class="gxtb-muted">nur extern</span>'}</td>
                <td class="act">${b.local ? '' : '<button type="button" class="btn btn-outline-secondary btn-default" data-act="offsite-get">Zurückholen</button>'}
                <button type="button" class="btn btn-outline-secondary btn-default" data-act="remote-del" title="Extern löschen">🗑</button></td></tr>`).join('')}</tbody></table>`
              : '<div class="gxtb-muted">Noch nichts extern gespeichert.</div>');
        } catch (e) { el.innerHTML = `<div class="gxtb-msg err">${esc(e.message)}</div>`; }
    }

    // ---------- Zustand & Sicherheit ----------
    async function loadHealth() {
        healthLoaded = true;
        const p = pane('health');
        p.innerHTML = '<div class="gxtb-loading">Prüfe …</div>';
        let r;
        try { r = await api('health'); } catch (e) { p.innerHTML = `<div class="gxtb-msg err">${esc(e.message)}</div>`; return; }
        const h = r.health, ig = r.integrity, ic = {ok: '✔', info: 'i', warn: '!', error: '✖'};
        const rows = h.items.map(i => `<tr><td style="width:34px"><div class="gxtb-dot ${i.level === 'info' ? 'ok' : i.level}" style="width:24px;height:24px;font-size:13px">${ic[i.level]}</div></td>
            <td style="width:190px"><b>${esc(i.label)}</b></td><td>${esc(i.text)}${i.hint ? `<div class="gxtb-muted">${esc(i.hint)}</div>` : ''}</td></tr>`).join('');
        // lange Listen nach Ordner zusammenfassen (Ordner mit vielen Dateien = meist ein Modul / eine Bibliothek)
        const grouped = arr => {
            if (arr.length <= 25) return arr.join('\n');
            const g = {};
            arr.forEach(f => { const p = f.split('/'); const k = p.length > 2 ? p.slice(0, 2).join('/') + '/' : (p.length > 1 ? p[0] + '/' : '(Hauptverzeichnis)'); (g[k] = g[k] || []).push(f); });
            return Object.entries(g).sort((a, b) => b[1].length - a[1].length)
                .map(([k, v]) => v.length > 3 ? `${k}  (${v.length} Dateien)` : v.join('\n')).join('\n');
        };
        const list = (title, arr, fmt, hint) => arr && arr.length ? `<details style="margin-top:6px"><summary><b>${esc(title)}</b> (${arr.length}${arr.length >= 2000 ? '+' : ''})</summary>
            ${hint ? `<div class="gxtb-muted" style="margin:4px 0">${hint}</div>` : ''}
            <pre style="max-height:260px;overflow:auto;background:#fff;padding:8px;border:1px solid #ddd">${esc(fmt ? arr.map(fmt).join('\n') : grouped(arr))}</pre></details>` : '';
        const left = ig && ig.leftover ? Object.keys(ig.leftover) : [];
        const sets = (r.leftoverSets || []).map(x => `<div class="gxtb-msg info">Aufgehoben am ${esc(x.date)}: ${x.count} entfernte alte Gambio-Dateien.
              <button type="button" class="btn btn-outline-secondary btn-default btn-sm" data-act="left-undo" data-id="${esc(x.id)}">Zurücklegen</button>
              <button type="button" class="btn btn-outline-secondary btn-default btn-sm" data-act="left-purge" data-id="${esc(x.id)}">Endgültig löschen</button></div>`).join('');
        let igHtml = '<div class="gxtb-muted">Noch nicht durchgeführt.</div>';
        if (ig) {
            const lv = {ok: ['ok', 'Keine Auffälligkeiten gefunden.'], warn: ['warn', 'Es gibt Abweichungen – bitte ansehen (oft harmlose Anpassungen).'],
                        error: ['err', 'Verdächtige Funde! Bitte sofort ansehen – im Zweifel einen Fachmann fragen.']}[ig.level];
            igHtml = `<div class="gxtb-msg ${lv[0]}"><b>${esc(lv[1])}</b> Geprüft am ${esc(ig.when)} · ${ig.files} Dateien
              ${!ig.hasRef ? `· für ${esc(ig.version)} liegen noch keine Original-Prüfsummen vor`
                : ig.refFallback ? `· für ${esc(ig.version)} gibt es noch keine eigenen Original-Prüfsummen, deshalb mit Gambio ${esc(ig.refVersion)} verglichen (${ig.checked} Gambio-Dateien erkannt)`
                : `· ${ig.checked} Gambio-Dateien mit dem Original (${esc(ig.version)}) verglichen`}
              ${ig.other ? `<br><span class="gxtb-muted">ℹ ${ig.other} Gambio-Dateien unterscheiden sich von ${esc(ig.refVersion)} (normal bei einer anderen Version). Sie wurden auf Schadcode durchsucht.</span>` : ''}
              ${ig.legacy ? `<br><span class="gxtb-muted">✔ ${ig.legacy} Dateien sind unveränderte Originale älterer Gambio-Versionen (kein Einbruch).${ig.leftover ? '' : ' Zum Entfernen den Sicherheits-Check bitte einmal neu starten.'}</span>` : ''}
              ${ig.cosmetic ? `<br><span class="gxtb-muted">✔ ${ig.cosmetic} Dateien unterscheiden sich nur in Kommentaren/Zeilenenden – harmlos.</span>` : ''}</div>
              ${left.length ? `<div class="gxtb-msg info"><b>🧹 ${left.length} Überbleibsel älterer Gambio-Versionen können weg.</b>
                Gambio ${esc(ig.version)} enthält sie nicht mehr, und kein Code im Shop erwähnt sie noch. Sie werden nur verschoben und lassen sich zurückholen.
                ${list('Dateien ansehen', left, x => x)}
                <button type="button" class="btn btn-primary btn-sm" data-act="left-remove" style="margin-top:8px">${left.length} Dateien entfernen</button></div>` : ''}
              ${list('Überbleibsel, die besser bleiben', ig.leftoverUsed, x => x.file + '   ← ' + x.why, 'Alte Gambio-Dateien, die noch benutzt werden könnten. Rechts steht der Grund, z.B. welche Datei sie erwähnt.')}
              ${list('Gambio-Dateien in alter Fassung', ig.outdated, null, 'Nicht löschen: Gambio braucht diese Dateien, es liegt aber noch die Fassung einer älteren Version da. Vermutlich wurden sie bei einem Update nicht überschrieben (z.B. fehlende Schreibrechte). Abhilfe: diese Dateien aus dem Paket deiner Gambio-Version neu hochladen.')}
              ${list('Verdächtiger Code', ig.suspicious, x => x.file + '   ← ' + x.why, 'Bitte ansehen: Solcher Code ist typisch für Hintertüren. Manche Module nutzen ihn aber auch harmlos – im Zweifel den Modul-Hersteller oder einen Fachmann fragen.')}
              ${list('PHP-Dateien in Upload-Ordnern', ig.upload, null, 'In Bilder-/Upload-Ordnern haben PHP-Dateien nichts zu suchen – typischer Ort für eingeschleuste Dateien.')}
              ${list('Veränderte Gambio-Dateien', ig.modified, null, 'Code weicht vom Original ab. Häufig gewollte Anpassungen (z.B. von einer Agentur) – unbekannte Änderungen ansehen.')}
              ${list('Fremde PHP-Dateien', ig.unknown, null, 'Weder in Gambio noch in einer älteren Gambio-Version enthalten – meist Zusatzmodule oder hochgeladene Ordner. Unbekanntes ansehen.')}
              ${list('In den letzten 7 Tagen geänderte PHP-Dateien', ig.recent, null, 'Passt das zu Updates/Modul-Installationen der letzten Tage?')}`;
        }
        p.innerHTML = `
          <div class="gxtb-actions"><button type="button" class="btn btn-outline-secondary btn-default" data-act="health-reload">Neu prüfen</button>
            <span class="gxtb-muted">Stand ${esc(h.when)} · ${h.sum.error} Fehler · ${h.sum.warn} Warnungen</span></div>
          <table class="gxtb-table"><tbody>${rows}</tbody></table>
          <div class="gxtb-card" style="margin-top:18px"><h4>🛡 Sicherheits-Check</h4>
            <p class="gxtb-muted">Sucht nach typischen Spuren eines Einbruchs: veränderte Gambio-Dateien (Vergleich mit den Original-Prüfsummen), PHP-Dateien in Bilder-/Upload-Ordnern,
              verdächtigen Code (z.B. Web-Shells) und kürzlich geänderte PHP-Dateien. Ändert nichts. Dauert je nach Shop 1–5 Minuten.</p>
            ${igHtml}
            ${sets}
            <div class="gxtb-actions"><button type="button" class="btn btn-primary" data-act="integrity">Sicherheits-Check starten</button></div></div>
          <p class="gxtb-muted" style="margin-top:14px">Aufräumen (Cache, alte Protokolle, Reste) findest du jetzt unter <a href="#" data-goto="extras">Zusatzfunktionen</a>.</p>`;
    }

    // ---------- Zusatzfunktionen ----------
    async function loadExtras() {
        extrasLoaded = true;
        const p = pane('extras');
        let x;
        try { x = (await api('extrasInfo')).extras; } catch (e) { p.innerHTML = `<div class="gxtb-msg err">${esc(e.message)}</div>`; return; }
        const logs = x.logs.length ? `<table class="gxtb-table"><tbody>${x.logs.map(l => `<tr>
              <td>${l.error ? '<span class="gxtb-badge bad">Fehler</span> ' : ''}<code>${esc(l.name)}</code></td><td class="gxtb-muted" style="white-space:nowrap">${esc(l.date)} · ${esc(l.size)}</td>
              <td class="act"><button type="button" class="btn btn-outline-secondary btn-default btn-sm" data-act="log-view" data-name="${esc(l.name)}">Ansehen</button></td></tr>`).join('')}</tbody></table>
              <div class="gxtb-log-slot"></div>` : '<p class="gxtb-muted">Keine Protokolle im Ordner <code>logs/</code>.</p>';
        p.innerHTML = `<p class="gxtb-muted">Kleine Helfer für den Alltag. Nichts davon läuft von selbst – alles erst auf Knopfdruck.</p>
        <div class="gxtb-xgrid">
          <div class="gxtb-card"><h4>🚧 Wartungsmodus</h4>
            <p>Der Shop ist gerade <b>${x.offline ? '<span class="gxtb-badge bad">OFFLINE</span>' : '<span class="gxtb-badge auto">online</span>'}</b>.
              Offline sehen Kunden Gambios Wartungsseite; angemeldete Admins kommen weiterhin in den Shop.</p>
            <button type="button" class="btn ${x.offline ? 'btn-primary' : 'btn-outline-secondary btn-default'}" data-act="maint" data-off="${x.offline ? 0 : 1}">${x.offline ? 'Shop wieder online schalten' : 'Shop offline schalten'}</button></div>

          <div class="gxtb-card"><h4>⚡ Cache leeren &amp; aufwärmen</h4>
            <p>Leert alle Gambio-Caches (wie Toolbox → Cache leeren → alle Einträge) und ruft danach Startseite und die wichtigsten Seiten einmal auf,
              damit der erste Kunde nicht warten muss.</p>
            <div class="gxtb-actions" style="margin:0"><button type="button" class="btn btn-primary" data-act="cache-all">Cache leeren &amp; aufwärmen</button>
              <button type="button" class="btn btn-outline-secondary btn-default" data-act="cache-warm">Nur aufwärmen</button></div>
            <div class="gxtb-cache-msg"></div></div>

          <div class="gxtb-card"><h4>🧹 Aufräumen</h4>
            <p class="gxtb-muted">Zeigt, was gefahrlos weg kann – gelöscht wird erst auf Knopfdruck.</p>
            <div class="gxtb-cleanup"><button type="button" class="btn btn-outline-secondary btn-default" data-act="cleanup-scan">Nachsehen, was weg kann</button></div></div>

          <div class="gxtb-card"><h4>🗄 Datenbank optimieren</h4>
            <p class="gxtb-muted">Tabellen, aus denen viel gelöscht wurde (z.B. Sitzungen, Protokolle), belegen ungenutzten Platz. Optimieren gibt ihn frei.
              Die Tabelle ist dabei kurz gesperrt – am besten, wenn wenig los ist.</p>
            <div class="gxtb-dbopt"><button type="button" class="btn btn-outline-secondary btn-default" data-act="db-scan">Nachsehen</button></div></div>

          <div class="gxtb-card"><h4>📋 Systeminfo für den Support</h4>
            <p class="gxtb-muted">Alles, was ein Entwickler oder der Gambio-Support als Erstes fragt. Enthält keine Passwörter.</p>
            <textarea class="form-control gxtb-sysinfo" rows="8" readonly style="font:12px Consolas,monospace">${esc(x.system)}</textarea>
            <button type="button" class="btn btn-outline-secondary btn-default" data-act="sys-copy" style="margin-top:8px">In die Zwischenablage kopieren</button></div>

          <div class="gxtb-card"><h4>💳 PayPal-Hinweis</h4>
            <label style="display:flex;gap:8px;align-items:flex-start;font-weight:normal">
            <input type="checkbox" data-act="extra" data-key="hidePaypal3Notice" ${x.hidePaypal3Notice ? 'checked' : ''} style="margin-top:4px">
            <span><b>Hinweis „Dein PayPal-Modul ist veraltet“ ausblenden</b><br>
              <span class="gxtb-muted">Nur der Hinweis verschwindet – das PayPal3-Modul bleibt installiert und funktioniert wie bisher.
              ${x.paypal3Installed ? 'PayPal3 ist in diesem Shop installiert.' : 'PayPal3 ist in diesem Shop nicht installiert (dann erscheint der Hinweis ohnehin nicht).'}
              Gambio stellt PayPal3 ein – der Umstieg auf PayPal über den Gambio Payment Hub bleibt nötig.</span></span></label></div>
        </div>
        <div class="gxtb-card" style="margin-top:14px"><h4>📄 Fehlerprotokolle</h4>
          <p class="gxtb-muted">Die neuesten Protokolle aus <code>logs/</code> – ohne FTP. Angezeigt werden die letzten 300 Zeilen.</p>${logs}</div>`;
    }

    async function cleanupScan() {
        const el = $('.gxtb-cleanup', pane('extras'));
        el.innerHTML = '<div class="gxtb-muted">Sehe nach …</div>';
        try {
            const items = (await api('cleanupScan')).items;
            el.innerHTML = `<table class="gxtb-table"><tbody>${items.map(i => `<tr data-cid="${esc(i.id)}" ${i.js ? 'data-js="1"' : ''}>
              <td><b>${esc(i.label)}</b><div class="gxtb-muted">${esc(i.desc)}</div></td>
              <td style="white-space:nowrap">${esc(i.sizeText)}${i.count !== null ? (i.sizeText ? ' · ' : '') + i.count + ' Stück' : ''}</td>
              <td class="act">${(i.count === 0 || i.size === 0) ? '<span class="gxtb-muted">nichts zu tun</span>' : '<button type="button" class="btn btn-outline-secondary btn-default" data-act="cleanup-run">Aufräumen</button>'}</td></tr>`).join('')}</tbody></table>`;
        } catch (e) { el.innerHTML = `<div class="gxtb-msg err">${esc(e.message)}</div>`; }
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
            ${cronCard(a, c, tickOk)}
          </div>`;
    }

    function cronCard(a, c, tickOk) {
        const L = c.local || {}, links = `
            <p>Der Hoster-Cronjob muss jede Minute diese Adresse aufrufen:</p>
            ${c.gambioUrl ? `<p><code>${esc(c.gambioUrl)}</code></p>` : ''}
            <p class="gxtb-muted">Alternativ (ohne Gambio-Aufgaben) diese Adresse:<br><code>${esc(c.directUrl)}</code></p>`;
        let h;
        if (ov.shop.isTestshop) {
            h = '<p class="gxtb-muted">Im Testshop werden keine Cronjobs eingerichtet – automatische Backups gehören in den Live-Shop.</p>';
        } else if (L.installed && !L.noTick) {
            h = `<div class="gxtb-msg ok">✔ <b>Läuft automatisch:</b> Die Toolbox hat ${L.when ? 'am ' + fmtTime(L.when) + ' ' : ''}auf diesem Server einen Cronjob eingerichtet,
                  der jede Minute den Zeitplaner aufruft (startet auch Gambios eigene zeitgesteuerte Aufgaben). Beim Hoster muss nichts eingetragen werden.</div>
                 <details><summary class="gxtb-muted">Andere Möglichkeiten / Cronjob entfernen</summary>${links}
                   <button type="button" class="btn btn-outline-secondary btn-default btn-sm" data-act="cron-remove">Cronjob vom Server entfernen</button></details>`;
        } else if (L.installed && L.noTick) {
            h = `<div class="gxtb-msg warn">Der Cronjob ist auf dem Server eingerichtet, aber der Zeitplaner wurde noch nicht aufgerufen.
                  Vermutlich erreicht der Server seine eigene Shop-Adresse nicht (z.B. Firewall oder Verzeichnisschutz). Dann bitte beim Hoster eintragen:</div>${links}
                 <button type="button" class="btn btn-outline-secondary btn-default btn-sm" data-act="cron-remove">Eigenen Cronjob wieder entfernen</button>`;
        } else {
            h = `${L.error ? `<div class="gxtb-msg info">Automatisch einrichten ging hier nicht: ${esc(L.error)}</div>` : ''}
                 ${L.removed ? '<div class="gxtb-msg info">Der Cronjob der Toolbox wurde von Hand entfernt.</div>' : ''}
                 ${!tickOk ? `<p><button type="button" class="btn btn-primary btn-sm" data-act="cron-install">Cronjob automatisch auf dem Server einrichten</button>
                    <span class="gxtb-muted">Klappt auf eigenen Servern/vServern meist, bei Shared Hosting meist nicht.</span></p>` : ''}
                 ${links}`;
        }
        return h + `
            <div class="gxtb-msg ${!a.active ? 'info' : tickOk ? 'ok' : 'warn'}">
              Zeitplaner zuletzt aufgerufen: <b>${fmtTime(c.lastTick)}</b>.
              ${a.active && !tickOk ? 'Er wurde in den letzten 10 Minuten nicht aufgerufen.' : ''}
              Gambio-Aufgabe: <b>${c.gambioActive ? 'aktiv' : 'nicht aktiv'}</b>.
            </div>
            <button type="button" class="btn btn-outline-secondary btn-default" data-act="tick">Zeitplaner jetzt von Hand anstoßen</button>`;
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
          ${ov.testshopSaved && !s.isTestshop ? `<div class="gxtb-card" style="margin-bottom:14px"><h4>🔄 Testshop auffrischen</h4>
            ${ov.testshopSaved.exists ? `<p>Dein Testshop <a href="${esc(ov.testshopSaved.targetUrl)}/" target="_blank">${esc(ov.testshopSaved.targetUrl)}</a> wurde am ${esc(ov.testshopSaved.created)} erstellt.
              Mit einem Klick wird er mit den gleichen Einstellungen neu aus dem Live-Shop erstellt (aktuelle Artikel, Bestellungen, Einstellungen).
              Alles, was du im Testshop geändert hast, geht dabei verloren.</p>
              <button type="button" class="btn btn-primary" data-act="ts-refresh">Testshop jetzt auffrischen</button>`
              : `<p class="gxtb-muted">Der zuletzt erstellte Testshop (${esc(ov.testshopSaved.targetUrl)}) ist nicht mehr vorhanden. Unten neu erstellen.</p>`}</div>` : ''}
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
    function htaccessCard(h) {
        if (!h || !h.template) return '';
        const head = `<h3 style="margin-top:24px">.htaccess im Shop-Hauptverzeichnis</h3>`;
        if (!h.outdated) return head + `<div class="gxtb-msg ok">✔ Aktuell (Version ${esc(String(h.current))}).</div>`;
        const kept = [h.testshopBlock ? 'Testshop-Schutz (Passwort + noindex)' : '', h.ownRules ? `${h.ownRules} eigene Weiterleitung(en)/Regel(n)` : '']
            .filter(Boolean).join(' und ');
        return head + `<div class="gxtb-msg warn">
            Veraltet: Version ${esc(String(h.current || 'unbekannt'))}, Gambio erwartet ${esc(String(h.expected))}.
            Die Toolbox übernimmt Gambios Vorlage (<code>gm/seo_boost_an/.htaccess</code>)${kept ? ` und behält ${esc(kept)}` : ''}.
            Vorher wird die alte Datei gesichert, danach die Startseite getestet – bei einem Serverfehler kommt automatisch die alte Datei zurück.
            ${h.extra.length ? `<br><br><b>Diese Zeilen stehen nur in deiner alten Datei</b> (alte Gambio-Regeln oder eigene Anpassungen außerhalb des Abschnitts für eigene Regeln).
              Sie fallen beim Aktualisieren weg, bleiben aber in der Sicherung:
              <pre style="max-height:200px;overflow:auto;background:#fff;padding:8px;border:1px solid #ddd">${esc(h.extra.join('\n'))}</pre>
              <label><input type="checkbox" name="htDrop"> Verstanden – trotzdem aktualisieren</label><br>` : '<br>'}
            <button type="button" class="btn btn-primary btn-sm" data-act="ht-update" style="margin-top:8px">.htaccess jetzt aktualisieren</button>
          </div>`;
    }

    function stagingCard(u) {
        if (!u.package || (ov && ov.shop.isTestshop)) return '';
        const tested = u.staging && u.staging.sha256 && u.package && u.staging.to === u.package.to;
        if (!u.testshop) return `<div class="gxtb-msg warn" style="margin-top:12px">Noch kein Testshop vorhanden – empfohlen: erst im <a href="#" data-goto="testshop">Testshop</a> testen, dann live einspielen.</div>`;
        return `<div class="gxtb-card" style="margin-top:12px"><h4>🧪 Erst im Testshop ausprobieren</h4>
          ${tested ? `<div class="gxtb-msg ok">✔ v${esc(u.package.to)} wurde am ${esc(u.staging.date)} im Testshop eingespielt. Wenn dort alles läuft, oben im Live-Shop einspielen.</div>`
                   : `<div class="gxtb-msg info">Spielt v${esc(u.package.to)} zuerst in deinen Testshop (<a href="${esc(u.testshop.targetUrl)}/" target="_blank">${esc(u.testshop.targetUrl)}</a>) ein. Der Live-Shop bleibt unberührt.</div>`}
          <label class="gxtb-check"><input type="checkbox" name="tsRefreshFirst" checked> Testshop vorher auffrischen (empfohlen – dann testest du mit dem aktuellen Stand)</label>
          <div class="gxtb-actions"><button type="button" class="btn btn-${tested ? 'outline-secondary btn-default' : 'primary'}" data-act="upd-start-test">Im Testshop einspielen</button></div></div>`;
    }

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
          ${stagingCard(u)}
          <div class="gxtb-upd-result"></div>
          ${htaccessCard(u.htaccess)}`;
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

    // Gambios eigene „Cache leeren“-Aktionen (wie Toolbox → Cache leeren → alle Einträge ausführen)
    async function clearGambioCache(out) {
        const base = cfg.apiUrl.replace(/\/gx-toolbox\/api$/, '') + '/admin.php?do=AdminCacheAjax';
        const steps = [['page', 'Seiten-Cache (Theme/CSS)'], ['module', 'Modul-Cache'], ['category', 'Kategorien-Cache'],
                       ['variant', 'Eigenschaften-Cache'], ['filter', 'Filter-Cache'], ['text', 'Textbausteine'],
                       ['email', 'E-Mail-Vorlagen']];
        const failed = [];
        try { await api('updateFlags', {op: 'save'}); } catch (e) { /* weiter */ }
        for (const [id, name] of steps) {
            msg(out, 'info', `Cache wird neu aufgebaut: ${esc(name)} …`);
            try {
                const r = await fetch(`${base}&action=${id}&pageToken=${encodeURIComponent(cfg.pageToken || '')}`, {credentials: 'same-origin'});
                const j = await r.json();
                if (!j.success) failed.push(name);
            } catch (e) { failed.push(name); }
        }
        try { await api('updateFlags', {op: 'restore'}); } catch (e) { /* weiter */ }
        return failed;
    }

    function showUpdateResult(st, failed) {
        const out = $('.gxtb-upd-result', pane('update'));
        const r = st.result || {};
        if (st.status === 'done' && r.manual) {
            msg(out, 'warn', `Dateien sind eingespielt. <b>Jetzt das Datenbank-Update:</b> <a href="${esc(r.updaterUrl)}" target="_blank" rel="noopener">${esc(r.updaterUrl)}</a>
                öffnen, mit dem Admin-Zugang anmelden und das Update ausführen. Der Shop ist bis dahin offline.<br>
                Danach: <button type="button" class="btn btn-primary btn-sm" data-act="upd-online">Shop wieder online schalten</button>`);
        } else if (st.status === 'done') {
            msg(out, failed && failed.length ? 'warn' : 'ok', `✔ Update auf <b>v${esc(r.version)}</b> fertig${r.safety ? ` (Sicherheitskopie: ${esc(r.safety)})` : ''}.<br>
                ${failed && failed.length
                    ? `Cache leeren hat nicht ganz geklappt (${esc(failed.join(', '))}) – bitte Toolbox → Cache leeren → diese Einträge von Hand ausführen.`
                    : 'Cache ist neu aufgebaut, configure-Dateien sind wieder schreibgeschützt.'}<br>
                Jetzt bitte: <b>diese Seite neu laden</b>, Theme im Theme-Editor einmal öffnen und speichern, dann Shop + Bestellablauf durchklicken.
                ${r.testshop ? '<br>Hinweis: Meldet Gambio im Testshop „robots.txt veraltet“, das <b>ignorieren und nicht aktualisieren</b> – die robots.txt sperrt den Testshop absichtlich für Suchmaschinen.' : ''}`);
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
            if (!selfLoaded) loadSelf();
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

    // Reiter wechseln; ?tab=… in der Adresse (Menüpunkte links) wählt den Reiter beim Öffnen
    const TABS = ['overview', 'backups', 'testshop', 'health', 'extras', 'update', 'self'];
    function showTab(name) {
        if (name === 'auto') {               // früherer Reiter „Automatische Backups“ -> Abschnitt im Reiter Backups
            showTab('backups');
            setTimeout(() => { const e = document.getElementById('gxtb-sec-auto'); if (e) e.scrollIntoView({behavior: 'smooth'}); }, 50);
            return;
        }
        if (!TABS.includes(name)) name = 'overview';
        if (name === 'extras' && !extrasLoaded) loadExtras();
        if (name === 'update' && !updLoaded) loadUpdate();
        if (name === 'self' && !selfLoaded) loadSelf();
        if (name === 'health' && !healthLoaded) loadHealth();
        $$('.gxtb-tabs button').forEach(b => b.classList.toggle('active', b.dataset.tab === name));
        $$('.gxtb-pane').forEach(p => p.classList.toggle('active', p.dataset.pane === name));
        const u = new URL(location.href);
        if (u.searchParams.get('tab') !== name) {
            u.searchParams.set('tab', name);
            history.replaceState(null, '', u);
        }
    }

    root.addEventListener('click', async ev => {
        const j = ev.target.closest('[data-jump]');
        if (j) { ev.preventDefault(); const e = document.getElementById(j.dataset.jump); if (e) e.scrollIntoView({behavior: 'smooth'}); return; }
        const t = ev.target.closest('[data-tab],[data-goto],[data-act],.gxtb-mode');
        if (!t) return;
        if (t.dataset.tab || t.dataset.goto) {
            ev.preventDefault();
            showTab(t.dataset.tab || t.dataset.goto);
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
                let failed = null;
                if (st && st.status === 'done' && !(st.result || {}).manual) failed = await clearGambioCache($('.gxtb-upd-result', p));
                if (st) showUpdateResult(st, failed);
                break;
            }
            case 'ht-update': {
                const p = pane('update'), drop = $('input[name=htDrop]', p);
                if (drop && !drop.checked) { alert('Bitte erst die Zeilen prüfen und „Verstanden – trotzdem aktualisieren“ anhaken.'); return; }
                if (!confirm('.htaccess jetzt auf Gambios aktuelle Vorlage bringen?\n\nDie alte Datei wird vorher gesichert.')) return;
                t.disabled = true;
                try { const r = await api('htaccessUpdate', {dropExtra: drop ? 1 : 0}); alert(r.message); } catch (e) { alert(e.message); }
                await loadUpdate();
                break;
            }
            case 'offsite-put':
                if (!confirm('Backup „' + name + '“ jetzt auf den externen Speicher kopieren?')) return;
                await startJob('offsitePut', {name});
                break;
            case 'offsite-get': {
                const rn = t.closest('tr[data-rname]').dataset.rname;
                if (!confirm('„' + rn + '“ vom externen Speicher zurückholen?\n\nDanach steht es in der Liste und kann wiederhergestellt werden.')) return;
                await startJob('offsiteGet', {name: rn});
                break;
            }
            case 'remote-del': {
                const rn = t.closest('tr[data-rname]').dataset.rname;
                if (!confirm('„' + rn + '“ auf dem externen Speicher endgültig löschen?')) return;
                try { const r = await api('remoteDelete', {name: rn}); alert(r.message); } catch (e) { alert(e.message); }
                loadRemoteList();
                break;
            }
            case 'remote-test': case 'remote-save': {
                const out = $('.gxtb-remote-msg', pane('backups'));
                t.disabled = true; msg(out, 'info', act === 'remote-test' ? 'Teste Verbindung …' : 'Speichere …');
                try {
                    const r = await api(act === 'remote-test' ? 'remoteTest' : 'remoteSave', remoteForm());
                    msg(out, 'ok', esc(r.message));
                    if (act === 'remote-save') { ov = await api('overview'); cfg.csrf = ov.csrf; renderBackups(); }
                } catch (e) { msg(out, 'err', esc(e.message)); }
                t.disabled = false;
                break;
            }
            case 'health-reload':
                await loadHealth();
                break;
            case 'integrity':
                await startJob('integrityStart', {});
                await loadHealth();
                break;
            case 'cron-install':
            case 'cron-remove':
                if (act === 'cron-remove' && !confirm('Den Cronjob der Toolbox vom Server entfernen?')) return;
                t.disabled = true;
                try { const r = await api(act === 'cron-install' ? 'cronInstall' : 'cronRemove'); alert(r.message); } catch (e) { alert(e.message); }
                await load();
                break;
            case 'maint': {
                const off = t.dataset.off === '1';
                if (off && !confirm('Shop jetzt offline schalten?\n\nKunden sehen dann die Wartungsseite und können nicht bestellen.')) return;
                try { const r = await api('setMaintenance', {off: off ? 1 : 0}); alert(r.message); } catch (e) { alert(e.message); }
                await loadExtras(); await load();
                break;
            }
            case 'cache-all':
            case 'cache-warm': {
                const out = $('.gxtb-cache-msg', pane('extras'));
                t.disabled = true;
                let failed = [];
                if (act === 'cache-all') failed = await clearGambioCache(out);
                msg(out, 'info', 'Wärme auf: rufe Startseite und verlinkte Seiten auf …');
                try {
                    const r = await api('cacheWarm');
                    msg(out, failed.length ? 'warn' : 'ok', (act === 'cache-all' ? (failed.length ? `Cache teilweise geleert (fehlgeschlagen: ${esc(failed.join(', '))}). ` : 'Cache geleert. ') : '') + esc(r.text));
                } catch (e) { msg(out, 'err', esc(e.message)); }
                t.disabled = false;
                break;
            }
            case 'db-scan':
            case 'db-opt': {
                const el = $('.gxtb-dbopt', pane('extras'));
                if (act === 'db-opt') {
                    if (!confirm('Tabelle „' + t.dataset.table + '“ jetzt optimieren?')) return;
                    t.disabled = true; t.textContent = 'läuft …';
                    try { const r = await api('dbOptimize', {table: t.dataset.table}); alert(r.message); } catch (e) { alert(e.message); }
                }
                el.innerHTML = '<div class="gxtb-muted">Sehe nach …</div>';
                try {
                    const r = await api('dbScan');
                    el.innerHTML = r.tables.length
                        ? `<p>Datenbank ${esc(r.dbSize)}, davon <b>${esc(r.totalText)}</b> ungenutzt:</p><table class="gxtb-table"><tbody>${r.tables.map(x => `<tr><td><code>${esc(x.table)}</code></td>
                            <td class="gxtb-muted">${esc(x.sizeText)} belegt, ${esc(x.freeText)} frei</td>
                            <td class="act"><button type="button" class="btn btn-outline-secondary btn-default btn-sm" data-act="db-opt" data-table="${esc(x.table)}">Optimieren</button></td></tr>`).join('')}</tbody></table>`
                        : `<div class="gxtb-msg ok">✔ Nichts zu tun – die Datenbank (${esc(r.dbSize)}) hat keinen nennenswerten ungenutzten Platz.</div>`;
                } catch (e) { el.innerHTML = `<div class="gxtb-msg err">${esc(e.message)}</div>`; }
                break;
            }
            case 'log-view': {
                const slot = $('.gxtb-log-slot', pane('extras'));
                slot.innerHTML = '<div class="gxtb-muted">Lade …</div>';
                try {
                    const r = await api('logTail', {name: t.dataset.name});
                    slot.innerHTML = `<h5 style="margin-top:12px">${esc(t.dataset.name)} <span class="gxtb-muted">(letzte Zeilen, neueste unten)</span></h5><div class="gxtb-log-view">${esc(r.text) || '(leer)'}</div>`;
                    const v = $('.gxtb-log-view', slot); v.scrollTop = v.scrollHeight;
                    slot.scrollIntoView({behavior: 'smooth', block: 'start'});
                } catch (e) { slot.innerHTML = `<div class="gxtb-msg err">${esc(e.message)}</div>`; }
                break;
            }
            case 'sys-copy': {
                const ta = $('.gxtb-sysinfo', pane('extras'));
                try { await navigator.clipboard.writeText(ta.value); } catch (e) { ta.select(); document.execCommand('copy'); }
                t.textContent = '✔ Kopiert';
                setTimeout(() => { t.textContent = 'In die Zwischenablage kopieren'; }, 2000);
                break;
            }
            case 'left-remove':
            case 'left-undo':
            case 'left-purge': {
                const op = act.slice(5);
                if (!confirm({remove: 'Überbleibsel jetzt entfernen?\n\nDie Dateien werden nur verschoben. Danach wird der Shop getestet; bei einem Fehler kommen sie automatisch zurück.',
                              undo: 'Diese Dateien wieder in den Shop zurücklegen?', purge: 'Aufgehobene Dateien endgültig löschen?\n\nDas lässt sich nicht rückgängig machen.'}[op])) return;
                t.disabled = true;
                try { alert((await api('leftovers', {op, id: t.dataset.id || ''})).message); } catch (e) { alert(e.message); }
                await loadHealth();
                break;
            }
            case 'cleanup-scan':
                await cleanupScan();
                break;
            case 'cleanup-run': {
                const tr = t.closest('tr[data-cid]'), id = tr.dataset.cid;
                if (!confirm('Jetzt aufräumen: ' + tr.querySelector('b').textContent + '?')) return;
                t.disabled = true;
                try {
                    if (tr.dataset.js) { const f = await clearGambioCache($('.gxtb-cleanup', pane('extras'))); alert(f && f.length ? 'Teilweise fehlgeschlagen: ' + f.join(', ') : 'Gambio-Cache geleert.'); }
                    else { const r = await api('cleanupRun', {id}); alert(r.message); }
                } catch (e) { alert(e.message); }
                await cleanupScan();
                break;
            }
            case 'ts-refresh':
                if (!confirm('Testshop jetzt neu aus dem Live-Shop erstellen?\n\nAlle Änderungen im Testshop gehen verloren. Der Live-Shop bleibt online und wird nur gelesen.')) return;
                await startJob('testshopRefresh', {});
                break;
            case 'upd-start-test': {
                const p = pane('update'), refresh = ($('input[name=tsRefreshFirst]', p) || {}).checked;
                if (!confirm('Update v' + upd.package.to + ' im Testshop einspielen?' + (refresh ? '\n\nVorher wird der Testshop aufgefrischt.' : ''))) return;
                if (refresh) {
                    const r1 = await startJob('testshopRefresh', {});
                    if (!r1 || r1.status !== 'done') return;
                }
                const st = await startJob('updateStart', {target: 'testshop', backup: false});
                if (st && st.status === 'done') alert('Fertig: Das Update ist im Testshop. Bitte dort alles durchklicken – danach hier im Live-Shop einspielen.');
                await loadUpdate();
                break;
            }
            case 'self-update':
                await selfRun(t, 'selfUpdate', {}, 'GX-Toolbox jetzt aktualisieren?\n\nDie jetzige Version wird vorher gesichert.');
                break;
            case 'self-rollback':
                await selfRun(t, 'selfRollback', {file: t.dataset.file}, `Zurück zu Version ${t.dataset.version}?\n\nDie jetzige Version wird vorher ebenfalls gesichert.`);
                break;
            case 'self-upload': {
                const f = $('input[name=selfZip]', pane('self')).files[0];
                if (!f) { alert('Bitte zuerst die ZIP-Datei auswählen.'); return; }
                await selfRun(t, 'selfUpload', {zip: f}, `„${f.name}“ installieren?\n\nDie jetzige Version wird vorher gesichert.`);
                break;
            }
            case 'self-auto':
                try { const r = await api('saveSelfSettings', {auto: t.checked ? 1 : 0}); alert(r.message); }
                catch (e) { alert(e.message); t.checked = !t.checked; }
                break;
            case 'self-beta':
                if (t.checked && !confirm('Beta-Versionen erhalten?\n\nBetas sind neuer, aber weniger erprobt. Empfohlen nur im Testshop.')) { t.checked = false; return; }
                try { const r = await api('saveSelfSettings', {channel: t.checked ? 'beta' : 'stable'}); alert(r.message); loadSelf(); }
                catch (e) { alert(e.message); t.checked = !t.checked; }
                break;
            case 'self-stats':
                try { await api('saveSelfSettings', {stats: t.checked ? 1 : 0}); }
                catch (e) { alert(e.message); t.checked = !t.checked; }
                break;
            case 'extra':
                try { const r = await api('setExtra', {key: t.dataset.key, on: t.checked ? 1 : 0}); alert(r.message + ' Wirkt beim nächsten Seitenaufruf im Admin.'); }
                catch (e) { alert(e.message); t.checked = !t.checked; }
                break;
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
    { const t0 = new URL(location.href).searchParams.get('tab'); if (t0 && t0 !== 'overview') showTab(t0); }
})();
