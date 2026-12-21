=== WP Backup API ===
Contributors: christianhilgenberg
Tags: backup, rest-api, n8n, automation
Requires at least: 6.0
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 1.5.6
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
Fallback `wp-content/wp-backup-api`). Backups verfallen nicht nach einer Frist.
Pro Website läuft maximal ein Backup.

== Installation ==

1. `wp-backup-api/` nach `wp-content/plugins/` kopieren (oder ZIP aktivieren).
2. Plugin aktivieren.
3. *Einstellungen → WP Backup API* öffnen, Schlüssel erzeugen und in n8n hinterlegen.

== Changelog ==

= 1.5.9 =
* Große Datenbankexporte können in Abschnitten heruntergeladen werden.
  Der Paketempfänger prüft jeden Abschnitt und anschließend den gesamten Export.

= 1.5.8 =
* Paket-Downloads unterstützen optionalen Base64-Transport (`?encoding=base64`,
  Kennung im Antwort-Header `X-WP-Backup-Transfer: base64`). Schutz vor Proxys,
  die Binary-Bodies verfälschen (z. B. WorldSpace). Standard bleibt Binär.

= 1.5.7 =
* Autorisierung akzeptiert zusätzlich den Header `X-WP8BU-Key` mit demselben
  Schlüssel (Fallback für Hosts/Proxys, die den `Authorization`-Header entfernen,
  z. B. WorldSpace). `Authorization: Bearer` bleibt der bevorzugte Weg.

= 1.5.6 =
* Bei der Erstaktivierung sind automatische Updates standardmäßig eingeschaltet.
  Bestehende Einstellungen bleiben erhalten.

= 1.5.5 =
* WordPress erkennt die Unterstützung automatischer Updates auch bei bereits aktueller Plugin-Version.

= 1.5.4 =
* Testrelease für die GitHub-Updateprüfung ab Version 1.5.3.

= 1.5.3 =
* „Nach Updates suchen“ fragt GitHub sofort ab und öffnet die WordPress-Aktualisierungen.

= 1.5.2 =
* Das Manifest von Paket-Backups enthält zusätzlich die PHP-Version der
  Quell-Installation (neben der WordPress-Version).

= 1.5.1 =
* Die automatische Fristlöschung und ihre Einstellung wurden entfernt.

= 1.5.0 =
* Paketmodus: Datenbank-Snapshot, fortsetzbare Dateiteile und SHA-256-Manifest.
  WordPress entfernt lokale Teile erst nach Transferbestätigung.

= 1.4.1 =
* Die Live-Statusabfrage wird nicht mehr vom Handler der Admin-Formulare abgefangen.

= 1.4.0 =
* Live-Anzeige mit Backup-Phase, Laufzeit und letztem Lebenszeichen im WordPress-Admin.

= 1.3.0 =
* Geplante und laufende Backups lassen sich im WordPress-Admin abbrechen.

= 1.2.0 =
* Der Status-Endpunkt meldet bei laufenden Backups die aktuelle Phase und
  den Zeitpunkt des letzten Worker-Heartbeats.
* Neuer Endpunkt DELETE /backups/{id}: entfernt Archiv und Job-Eintrag eines
  abgeschlossenen Backups (läuft ein Backup noch, antwortet die API mit 409).

= 1.1.0 =
* GitHub-Updater: prüft automatisch auf neuere Versionen (GitHub-Releases) und
  bietet sie im normalen WP-Aktualisierungen-Bildschirm an.

= 1.0.0 =
* Erstversion: REST-API, Bearer-Auth, ZIP-Backups, Aufbewahrung, Admin-UI.
