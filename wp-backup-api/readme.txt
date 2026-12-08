=== WP Backup API ===
Contributors: christianhilgenberg
Tags: backup, rest-api, n8n, automation
Requires at least: 6.0
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 1.2.0
License: MIT
License URI: https://opensource.org/licenses/MIT

Sichere REST-API für remote gesteuerte Backups – gedacht für externe Steuerer (z. B. n8n).

== Description ==

Erzeugt ZIP-Backups aus der Datenbank sowie `uploads/`, `plugins/` und `themes/` und
stellt sie über eine API mit Bearer-Schlüssel-Authentifizierung bereit.

* `POST /wp-json/wp-backup/v1/backups` – Backup starten (idempotent)
* `GET /wp-json/wp-backup/v1/backups` – Liste der Backups
* `GET /wp-json/wp-backup/v1/backups/{id}` – Status abfragen
* `GET /wp-json/wp-backup/v1/backups/{id}/download` – ZIP herunterladen
* `DELETE /wp-json/wp-backup/v1/backups/{id}` – abgeschlossenes Backup
  löschen (Archiv + Job-Eintrag; gedacht für den Steuerer nach erfolgreichem
  Download)

Der API-Schlüssel wird unter *Einstellungen → WP Backup API* erzeugt, rotiert und
wiederufen; in der Datenbank liegt nur sein Hash. Alle Aufrufe erfordern HTTPS
(`WP_BACKUP_API_ALLOW_HTTP` als Test-Ausnahme). Backups werden in einem gegen
Webzugriff abgesicherten Verzeichnis abgelegt (`wp-content/../wp-backup-api`,
Fallback `wp-content/wp-backup-api`) und nach der Aufbewahrungsfrist
(Default: 14 Tage) automatisch gelöscht. Pro Website läuft maximal ein Backup.

== Installation ==

1. `wp-backup-api/` nach `wp-content/plugins/` kopieren (oder ZIP aktivieren).
2. Plugin aktivieren.
3. *Einstellungen → WP Backup API* öffnen, Schlüssel erzeugen und in n8n hinterlegen.

== Changelog ==

= 1.2.0 =
* Neuer Endpunkt DELETE /backups/{id}: entfernt Archiv und Job-Eintrag eines
  abgeschlossenen Backups (läuft ein Backup noch, antwortet die API mit 409).

= 1.1.0 =
* GitHub-Updater: prüft automatisch auf neuere Versionen (GitHub-Releases) und
  bietet sie im normalen WP-Aktualisierungen-Bildschirm an.

= 1.0.0 =
* Erstversion: REST-API, Bearer-Auth, ZIP-Backups, Aufbewahrung, Admin-UI.
