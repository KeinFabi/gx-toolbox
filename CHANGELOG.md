# Versionsverlauf

Zu den Versionen ohne Link (1.0.0 und 1.1.2 bis 1.1.7) gibt es kein aufbewahrtes Paket, deshalb haben sie keinen eigenen Stand im Repository.

## [1.3.3](../../tree/v1.3.3)

Sicherheits-Check ohne Fehlalarme bei Gambio-Versionen, für die es noch keine eigenen Original-Prüfsummen gibt
(z.B. v26.09.0): Verglichen wird dann mit der neuesten Gambio-Version. Gambios eigene PHP-Dateien in `media/content/`,
`images/`, `download/` und `uploads/` gelten damit nicht mehr als verdächtig, werden aber weiter auf Schadcode durchsucht.
Unterschiede zwischen den Versionen werden nicht als Veränderung gemeldet, und es werden dabei keine Dateien zum Entfernen angeboten.

## [1.3.2](../../tree/v1.3.2)

Sicherheits-Check: Überbleibsel älterer Gambio-Versionen lassen sich entfernen. Angeboten werden nur unveränderte Originale,
die es in der installierten Version nicht mehr gibt und die kein Code im Shop mehr erwähnt. Was Gambio automatisch lädt oder
fremde Dienste aufrufen könnten (z.B. system/overloads, actindo, Skripte im Hauptverzeichnis), bleibt liegen.
Die Dateien werden verschoben (Zurücklegen oder endgültig löschen); antwortet der Shop danach mit einem Fehler, kommen sie automatisch zurück.
Benötigte Gambio-Dateien, die noch in alter Fassung daliegen, werden jetzt getrennt gemeldet. Referenz ergänzt um Gambio 4.0.0.1, 5.0.1.1, 5.0.2.0 (Service Pack) und 26.09.0.

## [1.3.1](../../tree/v1.3.1)

Cronjob richtet sich selbst ein: Sind automatische Backups oder Updates an und kommt kein Aufruf an, trägt die Toolbox
in der Crontab des Webserver-Benutzers einen Eintrag ein (jede Minute die Gambio-Cron-Adresse per curl/wget). Nur wenn das nicht geht
(Shared Hosting, gesperrte Befehle) werden wie bisher die Adressen für das Hoster-Menü gezeigt. Nicht im Testshop; „Entfernen“ jederzeit möglich.

## [1.3.0](../../tree/v1.3.0)

„Backups“ und „Automatische Backups“ sind ein Reiter (mit Sprungmarken: vorhandene Backups, automatische Backups,
externer Speicher). Neuer Reiter **Zusatzfunktionen**: Wartungsmodus (Shop offline/online), Cache leeren & aufwärmen,
Aufräumen, Datenbank optimieren, Fehlerprotokolle ansehen, Systeminfo für den Support, PayPal-Hinweis ausblenden.

## [1.2.3](../../tree/v1.2.3)

Sicherheits-Check ohne Fehlalarme: verglichen wird der Code (Zeilenenden, Leerraum, Kommentare zählen nicht),
unveränderte Dateien älterer Gambio-Versionen (ab 5.0) sowie PdfCreator/ResponsiveFilemanager gelten als Original,
Gambios eigene Ordner (Update-Sicherungen, Updater) werden übersprungen; lange Listen werden nach Ordner zusammengefasst.

## [1.2.2](../../tree/v1.2.2)

Cache wird nach Installation/Update genauso geleert wie mit Gambios „Cache leeren“ (vorher blieb der
Modul-Cache `gx_modules-*` stehen); Menüpunkte und Texte werden beim nächsten Admin-Aufruf automatisch neu aufgebaut.

## [1.2.1](../../tree/v1.2.1)

Neue Toolbox-Versionen kommen schneller an: mit automatischer Aktualisierung wird alle 15 Minuten
kurz nachgesehen (bedingte Abfrage, „unverändert“ kostet nur ein paar hundert Bytes), statt alle 6 Stunden.

## [1.2.0](../../tree/v1.2.0)

Externe Backups (WebDAV/FTP/SFTP/S3, verschlüsselt, automatisch, Zurückholen). Neuer Reiter
„Zustand & Sicherheit“ mit Ampel-Übersicht, Sicherheits-Check (Original-Prüfsummen, Web-Shells, PHP in Upload-Ordnern)
und Aufräumen. Testshop mit einem Klick auffrischen, Gambio-Updates erst im Testshop einspielen.
Update-Kanal stabil/beta, anonyme Versionsangaben (abschaltbar), Lizenz GPL-2.0-or-later.

## [1.1.8](../../tree/v1.1.8)

Eigener Reiter und Menüpunkt „GX-Toolbox aktualisieren“ (neben „Gambio-Update“): neue Version per Klick,
**automatische Aktualisierung** (alle 6 Stunden, über die zeitgesteuerte Aufgabe oder beim Öffnen der Toolbox),
**Rollback** auf eine der letzten 3 gesicherten Versionen (die verlassene Version wird danach nicht automatisch
wieder installiert), ZIP-Upload und Verlauf.

## 1.1.7

Die Toolbox aktualisiert sich selbst: Übersicht → „GX-Toolbox aktualisieren“ (vom Update-Server
updates.keinfabi.de oder per ZIP-Upload). Pakete vom Server sind mit Ed25519 signiert und werden nur nach
bestandener Prüfung installiert. Die vorherige Version wird gesichert (die letzten 3), ein Klick führt zurück.
Backups und Einstellungen bleiben unberührt. Voraussetzung: Modulordner gehört dem Webserver-Benutzer
(`chown -R www-data:www-data GXModules/KeinFabi`).

## 1.1.6

Nach einem Modul-Update löscht die Toolbox Gambios Menü- und Modul-Caches selbst (eigener Menüpunkt und
PayPal-Zusatzfunktion greifen sofort).

## 1.1.5

Zusatzfunktion (Übersicht → „Zusatzfunktionen“): Gambios Dauerhinweis „Dein PayPal-Modul ist veraltet“
ausblenden. Das PayPal3-Modul bleibt installiert und funktioniert weiter. Im Testshop automatisch eingeschaltet.

## 1.1.4

.htaccess wird nach Gambio-Updates auf die neue Vorlage gebracht (eigene Regeln + Testshop-Schutz bleiben).

## 1.1.3

Eigener Hauptpunkt „GX-Toolbox“ im Admin-Menü mit Unterpunkten für jeden Reiter (wie bei Werbe-Markt).
Nach einem Modul-Update baut die Toolbox Menü und Textbausteine beim ersten Öffnen selbst neu auf.
`.htaccess` wird nach einem Gambio-Update auf die neue Vorlage gebracht: Testshop-Schutz und eigene Regeln
(Abschnitt „Put your own Redirects and Rewrites here“) bleiben, vorher Sicherung `.htaccess.gxtb-DATUM`,
danach Selbsttest der Startseite mit automatischem Zurücksetzen bei Serverfehler. Stehen sonstige eigene Zeilen
in der alten Datei, zeigt der Reiter „Gambio-Update“ sie an und fragt vorher.

## 1.1.2

Nach dem Update leert die Toolbox den Cache selbst (wie „Cache leeren → alle Einträge“) und setzt die
configure-Dateien wieder auf 444, die Gambios Updater auf 0777 stellt. Im Testshop Hinweis: „robots.txt veraltet“
ignorieren.

## [1.1.1](../../tree/v1.1.1)

Behoben: Große Backups (ab ca. 2–3 GB) brachen nach „Dateien gepackt“ mit „Keine Verbindung zum
Server: Zugriff verweigert“ ab, weil der Zwischenstand der Prüfsumme die Auftragsdatei unlesbar machte.
Platzprüfung vor dem Update zählt jetzt die Shop-Dateien mit und prüft auch den Backup-Speicherort.
Gambios Kommandozeilen-Updater (v26.11.2) läuft jetzt durch, Shop-Adresse bei Shops im Unterordner korrigiert.

## [1.1.0](../../tree/v1.1.0)

Update-Service (Reiter „Gambio-Update“), Google-Dienste im Testshop trennen.

## 1.0.0

Backups, automatische Backups, Wiederherstellen, Testshop.
