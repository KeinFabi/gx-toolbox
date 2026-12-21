# GX-Toolbox

Kostenloses Zusatzmodul für **Gambio GX**: Backups, Testshop, Gambio-Updates und Sicherheits-Check direkt im Admin-Bereich.

- **Backups:** Datenbank und Dateien, automatisch nach Zeitplan, auf Wunsch zusätzlich extern (WebDAV, FTP, SFTP, S3), verschlüsselt
- **Wiederherstellen** mit automatischer Sicherheitskopie
- **Testshop:** Kopie des Shops zum Ausprobieren, ohne Zahlungsarten, Hub und E-Mails
- **Gambio-Updates** prüfen und mit Sicherheitskopie einspielen, auf Wunsch erst im Testshop
- **Zustand & Sicherheit:** Ampel-Übersicht, Vergleich mit den Original-Dateien, Suche nach eingeschleustem Code
- **Zusatzfunktionen:** Wartungsmodus, Cache, Aufräumen, Datenbank optimieren, Protokolle, Systeminfo
- **Selbst-Update** mit signierten Paketen und Rollback

## Installation

Am einfachsten mit dem Web-Installer: [updates.keinfabi.de/gxtoolbox](https://updates.keinfabi.de/gxtoolbox/)

Oder von Hand: den Ordner `GXModules` ins Hauptverzeichnis des Shops kopieren und das Modul im Gambio-Admin installieren.
Alles Weitere steht in der [Anleitung](ANLEITUNG.md).

Getestet mit Gambio v26.11.2 und PHP 8.2/8.3. Vorher ein Backup machen und Neues zuerst im Testshop ausprobieren.

## Versionen

Jede Version gibt es als [Release](../../releases) mit fertiger ZIP. Was sich geändert hat, steht dort und im [Versionsverlauf](CHANGELOG.md).

## Datenschutz

Bei der Suche nach Updates fragt das Modul `updates.keinfabi.de` ab und schickt dabei die Versionsnummern von Toolbox, Gambio und PHP mit.
Das lässt sich im Reiter „GX-Toolbox aktualisieren“ abschalten. Shop-Adressen werden nicht übertragen.

## Lizenz und Haftung

GPL-2.0-or-later, siehe [LICENSE.txt](GXModules/KeinFabi/GXToolbox/LICENSE.txt). Kostenlos und ohne Gewähr.
„Gambio“ ist eine Marke der Gambio GmbH; die GX-Toolbox ist ein unabhängiges Zusatzmodul und kein Produkt der Gambio GmbH.
