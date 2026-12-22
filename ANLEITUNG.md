# GX-Toolbox by KeinFabi – Admin-Modul für Gambio

Backups, automatische Backups, Wiederherstellung, Testshop und Gambio-Updates per Knopfdruck direkt im Gambio-Admin.
Getestet mit Gambio **v26.11.2**, PHP 8.2, MariaDB 10.11. Version 1.3.2.

Kostenlos und quelloffen (GPL-2.0-or-later, siehe `LICENSE.txt`), Nutzung ohne Gewährleistung soweit gesetzlich zulässig.
Kein Produkt der Gambio GmbH.

## Installation (ca. 2 Minuten)

**Am einfachsten (ohne ZIP, ohne chown):** unter https://updates.keinfabi.de/gxtoolbox/ den Installer laden,
die eine Datei `gxtoolbox-installer.php` ins Shop-Hauptverzeichnis hochladen, im Browser aufrufen und
„Jetzt installieren“ klicken. Er lädt die neueste signierte Version, aktiviert das Modul, leert den Cache und
löscht sich selbst. Der manuelle Weg unten bleibt möglich.

1. Den Ordner `GXModules` aus diesem Paket per FTP ins Shop-Hauptverzeichnis hochladen
   (es kommt nur `GXModules/KeinFabi/GXToolbox` dazu, nichts wird überschrieben).
2. Im Admin: **Module → Modul-Center → „GX-Toolbox (Backups & Testshop)“ → Installieren**.
3. **Toolbox → Cache leeren → „Textbausteine“** leeren, damit der Menüeintrag beschriftet ist.
4. Aufrufen über den eigenen Menüpunkt **GX-Toolbox** links im Admin (Unterpunkte: Übersicht, Backups,
   Automatische Backups, Testshop, Gambio-Update).

## Automatische Backups einschalten

- Reiter **Automatische Backups**: Haken setzen, Uhrzeit wählen, speichern.
  Dabei wird die Gambio-Aufgabe „GX-Toolbox: automatische Backups“ automatisch aktiviert.
- Gambios „Zeitgesteuerte Aufgaben“ laufen nur, wenn beim Hoster ein **Cronjob jede Minute** die Adresse
  aufruft, die auf der Seite angezeigt wird (`shop.php?do=Cronjobs/Run&token=…`).
  Alternative ohne Gambio-Aufgaben: die angezeigte `runner.php?action=cron&key=…`-Adresse.
- Die Ampel auf der Übersicht zeigt, ob das letzte Komplett-Backup aktuell ist und ob der Zeitplaner läuft.

## Gambio-Update einspielen (Reiter „Gambio-Update“)

1. **Immer zuerst im Testshop.** Die Toolbox wird beim Erstellen des Testshops mitkopiert, also dort unter
   GX-Toolbox (Menü links) genauso bedienen.
2. Auf <https://www.gambio-support.de/de/downloads> anmelden, beim passenden Paket („Update von vX auf vY“)
   mit der rechten Maustaste auf den Download-Button → **„Adresse des Links kopieren“**.
3. In der Toolbox einfügen → **Herunterladen**. Der Server lädt das Paket selbst (fortsetzbar, nur von
   gambio-support.de). Viele Server werden von gambio-support.de aber blockiert (Meldung „HTTP 403“). Dann
   die ZIP im Browser laden und über **Hochladen** einspielen (in 1-MB-Stücken, Upload-Grenzen des Hosters
   spielen keine Rolle).
4. Die Toolbox prüft automatisch:
   - **Version:** Passt das Paket zum Shop? Zu alt, schon installiert oder Lücke dazwischen → gesperrt. Maßgeblich ist der
     Datenbank-Stand (`INSTALLED_VERSION`), daher lässt sich auch ein unterbrochenes Update abschließen.
   - **PHP-Version und PHP-Erweiterungen** laut Paket (`vendor/composer/platform_check.php`).
   - **Speicherplatz** für das Update, eine Sicherheitskopie und 1 GB Reserve.
   - **Schreibrechte** für jede einzelne Datei des Pakets.
   - **Fremd-Module**, die Gambio-Klassen überladen, die das Update ändert, und eigene Themes auf Basis von Malibu/Honeygrid.
   - ob der **Gambio-Updater automatisch** laufen kann (PHP auf der Kommandozeile).
5. **Installieren:**
   1. Komplett-Backup als Sicherheitskopie.
   2. Shop offline.
   3. Dateien einspielen. Nicht angefasst werden configure-Dateien, `config/.env.php`, `.htaccess` und `robots.txt`.
   4. Gambios eigener Updater (`gambio_updater/update.cli.php`) passt die Datenbank an und räumt alte Dateien weg.
   5. Shop wieder online.

   Im Live-Shop muss zur Bestätigung die Shop-Domain eingetippt werden.
6. Danach leert die Toolbox den Cache automatisch. Theme im Theme-Editor einmal öffnen und speichern, dann Shop und
   Bestellablauf durchklicken. Im Testshop die Gambio-Meldung „robots.txt veraltet“ ignorieren (nicht aktualisieren).
   Die `.htaccess` bringt die Toolbox selbst auf Gambios neue Vorlage (siehe Reiter „Gambio-Update“ → „.htaccess“).

Ist die Kommandozeile beim Hoster gesperrt, spielt die Toolbox nur die Dateien ein und zeigt den Link zu
`/gambio_updater/`. Dort mit dem Admin-Zugang anmelden, das Update ausführen und danach in der Toolbox
„Shop wieder online schalten“ klicken. Schlägt etwas fehl, bleibt der Shop offline. Zurück zum alten Stand geht es über
Backups → Sicherheitskopie „vor-update“ → Wiederherstellen (alles). Oder die Ursache beheben und das Update
erneut starten: Die Toolbox erkennt das unterbrochene Update und schaltet den Shop am Ende wieder so, wie er
vor dem ersten Versuch war.

## Wo liegen die Backups?

Wenn möglich **außerhalb** des Webverzeichnisses (`…/gx-toolbox-<shopordner>`). Bei Shared Hosting geht das
oft nicht, dann in einem gesperrten Ordner mit Zufallsnamen im Modul (`data-xxxxxxxx`, per `.htaccess` gesperrt).
Wichtige Backups zusätzlich **herunterladen** (Knöpfe ⬇ in der Backup-Liste).
Hinweis: Die Sperre per `.htaccess` gilt für Apache. Bei **nginx** muss der Ordner in der Server-Konfiguration
gesperrt werden, oder die Backups liegen außerhalb des Webverzeichnisses.

Backups sind im selben Format wie bei der Kommandozeilen-Version `gambio-toolbox.sh`
(`datenbank.sql.gz`, `dateien.tar.gz`, `info.txt`, `SHA256SUMS`) und lassen sich auch von Hand einspielen
(`zcat datenbank.sql.gz | mysql …`, `tar -xzf dateien.tar.gz`).

## Was passiert bei …

**Backup:** Datenbank (Tabelle für Tabelle) + alle Dateien ohne Cache-Inhalte, danach Prüfsummen und sofortige
Prüfung. Große Shops werden in Häppchen von ca. 20 Sekunden gesichert, das umgeht Zeitlimits beim Hoster.

**Wiederherstellen:** prüft das Backup → legt eine Sicherheitskopie des jetzigen Stands an → Shop offline →
Datenbank und/oder Dateien zurück (Dateien, die es im Backup nicht gab, werden entfernt) → Cache leeren →
Offline-Zustand wie vorher. Nie angefasst werden: `configure.php` (alle vier), `cache/`, Unter-Shops
(z.B. `/testshop`) und die GX-Toolbox selbst. Zur Bestätigung muss die Shop-Adresse eingetippt werden.

**Testshop:** Kopie von Dateien und Datenbank in einen Unterordner (empfohlen) oder auf eine eigene Domain.
Im Testshop werden abgeschaltet: Shop-Key, Gambio Hub/Store-Verbindung, Google Merchant Center / Google Ads / Analytics
(nur lokal getrennt – im Testshop dort NICHT „trennen“ klicken, das widerruft den Zugang auch für den Live-Shop), alle Zahlungsarten, alle Zeitgesteuerten
Aufgaben, automatische E-Mails (wahlweise **alle** E-Mails). Dazu kommen robots.txt „Disallow: /“,
`X-Robots-Tag: noindex` und optional ein Verzeichnisschutz. Der Live-Shop bleibt online und wird nur gelesen
(Ausnahme auf Wunsch: eine `Disallow`-Zeile in seiner robots.txt).

## Sicherungen gegen Bedienfehler

- Live-Datenbank, Live-Domain oder Live-Ordner als Ziel → wird abgelehnt.
- Unterordner-Name, den es im Shop schon gibt (z.B. `admin`, `images`) → wird abgelehnt.
- Ziel sieht wie ein echter Shop aus (Shop-Key, Bestellungen der letzten 14 Tage, kein Schutz) → nur mit „ÜBERSCHREIBEN“.
- Eigene Domain: Prüfung, ob sie im DNS steht und ob sie wirklich auf den angegebenen Ordner zeigt (Probedatei).
- Zu wenig Speicherplatz (inkl. 1 GB Reserve) → Abbruch, bevor etwas verändert wird.
- Immer nur ein Auftrag gleichzeitig; ein geschlossenes Browserfenster pausiert ihn nur.

## Externe Backups (Reiter „Backups“ → „Externer Speicher“)

Backups zusätzlich auf einen zweiten Speicher kopieren – falls der Server ausfällt:
WebDAV (Nextcloud, Hetzner Storage Box), FTP/FTPS, SFTP (wenn der Server es kann) oder S3-kompatibel
(Hetzner Object Storage, AWS, Backblaze, Wasabi …). Große Dateien gehen in Teilen zu 32 MB, jedes Teil mit Prüfsumme.
**Verschlüsseln** (empfohlen) mit einer Passphrase – ohne sie lassen sich die externen Backups nicht öffnen.
Automatisch: tägliche Komplett-Backups (oder alle) gehen zusätzlich extern; extern behalten werden die neuesten N.
„Zurückholen“ lädt ein externes Backup wieder auf den Server, danach normal „Wiederherstellen“.

## Zustand & Sicherheit (eigener Reiter)

- **Ampel-Übersicht:** PHP-Version und Support-Ende, Speicher, SSL-Zertifikat, Erreichbarkeit, Backups, externe Backups,
  Zeitplaner, Gambio-Version (Dateien = Datenbank?), Installationsreste, Schreibschutz der configure.php,
  robots.txt, Fehleranzeige, Admin-Konten (neue Admins!), Cache- und Protokollgröße, Shop offline.
- **Sicherheits-Check:** vergleicht alle Gambio-Dateien mit den signierten Original-Prüfsummen der installierten Version
  (vom Update-Server), sucht PHP-Dateien in Bilder-/Upload-Ordnern, typische Hintertüren/Web-Shells und kürzlich
  geänderte PHP-Dateien. Ändert nichts.
- **Aufräumen:** zeigt erst, was weg kann (Cache, Protokolle > 30 Tage, abgelaufene Sitzungen, Toolbox-Reste,
  altes Update-Paket, alte .htaccess-Sicherungen, Installationsreste) – gelöscht wird nur auf Knopfdruck.

## Testshop auffrischen & Updates erst im Testshop

Nach dem ersten Testshop merkt sich die Toolbox die Einstellungen: **„Testshop jetzt auffrischen“** erstellt ihn mit
einem Klick neu aus dem Live-Shop. Im Reiter „Gambio-Update“ spielt **„Im Testshop einspielen“** das Update zuerst
in den Testshop (auf Wunsch frisch aufgefrischt) – erst danach im Live-Shop.

## Deinstallieren

Modul-Center → Deinstallieren, danach `GXModules/KeinFabi` löschen. Die Backups liegen im angezeigten Ordner und
werden **nicht** automatisch gelöscht. Vorher die automatischen Backups ausschalten
(sonst läuft die Gambio-Aufgabe ins Leere, sie richtet aber keinen Schaden an).

## Versionen

- **1.3.3:** Sicherheits-Check ohne Fehlalarme bei Gambio-Versionen, für die es noch keine eigenen Original-Prüfsummen gibt
  (z.B. v26.09.0): Verglichen wird dann mit der neuesten Gambio-Version. Gambios eigene PHP-Dateien in `media/content/`,
  `images/`, `download/` und `uploads/` gelten damit nicht mehr als verdächtig, werden aber weiter auf Schadcode durchsucht.
  Unterschiede zwischen den Versionen werden nicht als Veränderung gemeldet, und es werden dabei keine Dateien zum Entfernen angeboten.
- **1.3.2:** Sicherheits-Check: Überbleibsel älterer Gambio-Versionen lassen sich entfernen. Angeboten werden nur unveränderte Originale,
  die es in der installierten Version nicht mehr gibt und die kein Code im Shop mehr erwähnt. Was Gambio automatisch lädt oder
  fremde Dienste aufrufen könnten (z.B. system/overloads, actindo, Skripte im Hauptverzeichnis), bleibt liegen.
  Die Dateien werden verschoben (Zurücklegen oder endgültig löschen); antwortet der Shop danach mit einem Fehler, kommen sie automatisch zurück.
  Benötigte Gambio-Dateien, die noch in alter Fassung daliegen, werden jetzt getrennt gemeldet. Referenz ergänzt um Gambio 4.0.0.1, 5.0.1.1, 5.0.2.0 (Service Pack) und 26.09.0.

- **1.3.1:** Cronjob richtet sich selbst ein: Sind automatische Backups oder Updates an und kommt kein Aufruf an, trägt die Toolbox
  in der Crontab des Webserver-Benutzers einen Eintrag ein (jede Minute die Gambio-Cron-Adresse per curl/wget). Nur wenn das nicht geht
  (Shared Hosting, gesperrte Befehle) werden wie bisher die Adressen für das Hoster-Menü gezeigt. Nicht im Testshop; „Entfernen“ jederzeit möglich.

- **1.3.0:** „Backups“ und „Automatische Backups“ sind ein Reiter (mit Sprungmarken: vorhandene Backups, automatische Backups,
  externer Speicher). Neuer Reiter **Zusatzfunktionen**: Wartungsmodus (Shop offline/online), Cache leeren & aufwärmen,
  Aufräumen, Datenbank optimieren, Fehlerprotokolle ansehen, Systeminfo für den Support, PayPal-Hinweis ausblenden.

- **1.2.3:** Sicherheits-Check ohne Fehlalarme: verglichen wird der Code (Zeilenenden, Leerraum, Kommentare zählen nicht),
  unveränderte Dateien älterer Gambio-Versionen (ab 5.0) sowie PdfCreator/ResponsiveFilemanager gelten als Original,
  Gambios eigene Ordner (Update-Sicherungen, Updater) werden übersprungen; lange Listen werden nach Ordner zusammengefasst.

- **1.2.2:** Cache wird nach Installation/Update genauso geleert wie mit Gambios „Cache leeren“ (vorher blieb der
  Modul-Cache `gx_modules-*` stehen); Menüpunkte und Texte werden beim nächsten Admin-Aufruf automatisch neu aufgebaut.

- **1.2.1:** Neue Toolbox-Versionen kommen schneller an: mit automatischer Aktualisierung wird alle 15 Minuten
  kurz nachgesehen (bedingte Abfrage, „unverändert“ kostet nur ein paar hundert Bytes), statt alle 6 Stunden.

- **1.2.0:** Externe Backups (WebDAV/FTP/SFTP/S3, verschlüsselt, automatisch, Zurückholen). Neuer Reiter
  „Zustand & Sicherheit“ mit Ampel-Übersicht, Sicherheits-Check (Original-Prüfsummen, Web-Shells, PHP in Upload-Ordnern)
  und Aufräumen. Testshop mit einem Klick auffrischen, Gambio-Updates erst im Testshop einspielen.
  Update-Kanal stabil/beta, anonyme Versionsangaben (abschaltbar), Lizenz GPL-2.0-or-later.

- **1.1.8:** Eigener Reiter und Menüpunkt „GX-Toolbox aktualisieren“ (neben „Gambio-Update“): neue Version per Klick,
  **automatische Aktualisierung** (alle 6 Stunden, über die zeitgesteuerte Aufgabe oder beim Öffnen der Toolbox),
  **Rollback** auf eine der letzten 3 gesicherten Versionen (die verlassene Version wird danach nicht automatisch
  wieder installiert), ZIP-Upload und Verlauf.
- **1.1.7:** Die Toolbox aktualisiert sich selbst: Übersicht → „GX-Toolbox aktualisieren“ (vom Update-Server
  updates.keinfabi.de oder per ZIP-Upload). Pakete vom Server sind mit Ed25519 signiert und werden nur nach
  bestandener Prüfung installiert. Die vorherige Version wird gesichert (die letzten 3), ein Klick führt zurück.
  Backups und Einstellungen bleiben unberührt. Voraussetzung: Modulordner gehört dem Webserver-Benutzer
  (`chown -R www-data:www-data GXModules/KeinFabi`).
- **1.1.6:** Nach einem Modul-Update löscht die Toolbox Gambios Menü- und Modul-Caches selbst (eigener Menüpunkt und
  PayPal-Zusatzfunktion greifen sofort).
- **1.1.5:** Zusatzfunktion (Übersicht → „Zusatzfunktionen“): Gambios Dauerhinweis „Dein PayPal-Modul ist veraltet“
  ausblenden. Das PayPal3-Modul bleibt installiert und funktioniert weiter. Im Testshop automatisch eingeschaltet.
- **1.1.4:** .htaccess wird nach Gambio-Updates auf die neue Vorlage gebracht (eigene Regeln + Testshop-Schutz bleiben).
- **1.1.3:** Eigener Hauptpunkt „GX-Toolbox“ im Admin-Menü mit Unterpunkten für jeden Reiter (wie bei Werbe-Markt).
  Nach einem Modul-Update baut die Toolbox Menü und Textbausteine beim ersten Öffnen selbst neu auf.
  `.htaccess` wird nach einem Gambio-Update auf die neue Vorlage gebracht: Testshop-Schutz und eigene Regeln
  (Abschnitt „Put your own Redirects and Rewrites here“) bleiben, vorher Sicherung `.htaccess.gxtb-DATUM`,
  danach Selbsttest der Startseite mit automatischem Zurücksetzen bei Serverfehler. Stehen sonstige eigene Zeilen
  in der alten Datei, zeigt der Reiter „Gambio-Update“ sie an und fragt vorher.
- **1.1.2:** Nach dem Update leert die Toolbox den Cache selbst (wie „Cache leeren → alle Einträge“) und setzt die
  configure-Dateien wieder auf 444, die Gambios Updater auf 0777 stellt. Im Testshop Hinweis: „robots.txt veraltet“
  ignorieren.
- **1.1.1:** Behoben: Große Backups (ab ca. 2–3 GB) brachen nach „Dateien gepackt“ mit „Keine Verbindung zum
  Server: Zugriff verweigert“ ab, weil der Zwischenstand der Prüfsumme die Auftragsdatei unlesbar machte.
  Platzprüfung vor dem Update zählt jetzt die Shop-Dateien mit und prüft auch den Backup-Speicherort.
  Gambios Kommandozeilen-Updater (v26.11.2) läuft jetzt durch, Shop-Adresse bei Shops im Unterordner korrigiert.
- **1.1.0:** Update-Service (Reiter „Gambio-Update“), Google-Dienste im Testshop trennen.
- **1.0.0:** Backups, automatische Backups, Wiederherstellen, Testshop.
