# GX-Toolbox

Kostenloses Zusatzmodul für **Gambio GX**: Backups, Testshop, Gambio-Updates und Sicherheits-Check direkt im Admin-Bereich.

## Installation

### [⬇ Installer herunterladen](https://github.com/KeinFabi/gx-toolbox/releases/latest/download/gxtoolbox-installer.php)

1. Die Datei `gxtoolbox-installer.php` per FTP ins **Hauptverzeichnis des Shops** hochladen (dort, wo auch `admin` und `GXModules` liegen).
2. Gleich danach im Browser aufrufen: `https://ihr-shop.de/gxtoolbox-installer.php`
3. **„Jetzt installieren“** klicken. Fertig.

Der Installer holt immer die neueste Version, prüft ihre Signatur, leert den Gambio-Cache und löscht sich danach selbst.
Klappt das Löschen wegen fehlender Rechte nicht, sagt er Bescheid; dann die Datei bitte per FTP entfernen.

Nötig ist mindestens PHP 8.0, getestet ist die Toolbox mit Gambio v26.11.2 und PHP 8.2/8.3.
Vorher ein Backup machen und Neues zuerst im Testshop ausprobieren.

<details>
<summary>Ohne Installer, von Hand</summary>

Die `gx-toolbox-modul-….zip` aus dem [neuesten Release](../../releases/latest) entpacken, den Ordner `GXModules` ins Hauptverzeichnis
des Shops kopieren und das Modul im Gambio-Admin installieren. Alles Weitere steht in der [Anleitung](ANLEITUNG.md).

</details>

## Funktionen

- **Backups:** Datenbank und Dateien, automatisch nach Zeitplan, auf Wunsch zusätzlich extern (WebDAV, FTP, SFTP, S3), verschlüsselt
- **Wiederherstellen** mit automatischer Sicherheitskopie
- **Testshop:** Kopie des Shops zum Ausprobieren, ohne Zahlungsarten, Hub und E-Mails
- **Gambio-Updates** prüfen und mit Sicherheitskopie einspielen, auf Wunsch erst im Testshop
- **Zustand & Sicherheit:** Ampel-Übersicht, Vergleich mit den Original-Dateien, Suche nach eingeschleustem Code
- **Zusatzfunktionen:** Wartungsmodus, Cache, Aufräumen, Datenbank optimieren, Protokolle, Systeminfo
- **Selbst-Update** mit signierten Paketen und Rollback

Wie alles funktioniert, steht in der [Anleitung](ANLEITUNG.md).

## Server-Skript für SSH

Wer Zugriff per SSH hat, bekommt mit `gambio-toolbox.sh` dieselben Funktionen im Terminal – auch dann, wenn der Gambio-Admin
nicht mehr erreichbar ist. Dazu kommen ein Testshop mit eigener Domain samt Datenbank und Webserver-Eintrag, Backups mit
Spiegelung auf einen zweiten Server sowie Wiederherstellen.

```bash
curl -fsSLO https://updates.keinfabi.de/gambio-toolbox.sh && bash gambio-toolbox.sh
```

Ersatzquelle, falls der Update-Server nicht erreichbar ist:

```bash
curl -fsSLO https://raw.githubusercontent.com/KeinFabi/gx-toolbox/main/gambio-toolbox.sh && bash gambio-toolbox.sh
```

Das Skript prüft beim Start, ob es eine neuere Fassung gibt, und tauscht sich nur aus, wenn die Signatur stimmt.
Für Zustand & Sicherheit, Zusatzfunktionen und Gambio-Update nutzt es das Modul im Shop (installiert es bei Bedarf)
und braucht dafür PHP 8 auf der Kommandozeile.

## Versionen

Jede Version gibt es als [Release](../../releases) mit fertiger ZIP. Was sich geändert hat, steht dort und im [Versionsverlauf](CHANGELOG.md).

## Datenschutz

Bei der Suche nach Updates fragt das Modul `updates.keinfabi.de` ab und schickt dabei die Versionsnummern von Toolbox, Gambio und PHP mit.
Das lässt sich im Reiter „GX-Toolbox aktualisieren“ abschalten. Shop-Adressen werden nicht übertragen.

## Lizenz und Haftung

GPL-2.0-or-later, siehe [LICENSE.txt](GXModules/KeinFabi/GXToolbox/LICENSE.txt). Kostenlos und ohne Gewähr.
„Gambio“ ist eine Marke der Gambio GmbH; die GX-Toolbox ist ein unabhängiges Zusatzmodul und kein Produkt der Gambio GmbH.
