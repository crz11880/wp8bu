# Projektanweisung – WP Backup API

## Rollen

| Rolle | Wer | Aufgabe |
|---|---|---|
| **Master** | ChatGPT (GPT-6.2) | Architektur, Spezifikation, Review, Abnahme. Master-Entscheidungen sind verbindlich. |
| **Slave** | Qwen (OpenCode-Agent) | Implementierung, Bugfixes, Umsetzung der Review-Punkte, Tests/Demos. |

### Arbeitsweise

1. Master definiert Umfang und Spezifikation.
2. Slave implementiert im Repo.
3. Master reviewed (Sicherheit, Korrektheit, Stil, Doku).
4. Slave setzt alle Review-Punkte um, bis der Master abnimmt.

**Regeln für den Slave:**
- Kein Scope Creep – nur umsetzen, was der Master/das User definiert hat.
- Bei Unklarheit: Master (bzw. User) fragen statt raten.
- Änderungen minimal und reviewbar halten.
- Bestehende Muster im Code zuerst prüfen, dann ergänzen.

## Projekt

WordPress-Plugin **„WP Backup API"**: Sichere REST-API für remote gesteuerte Backups,
hauptsächlich consumption durch einen **n8n-Workflow** (Zeitplan → Backup starten →
Status pollen → Archiv laden → Prüfsumme prüfen → verschlüsselte Ablage).

### Funktionsumfang (vertragelt)

- `POST /wp-json/wp-backup/v1/backups` – Backup starten (idempotent: laufendes Backup wird zurückgegeben)
- `GET  /wp-json/wp-backup/v1/backups` – Liste
- `GET  /wp-json/wp-backup/v1/backups/{id}` – Status (`pending|running|completed|failed`)
- `GET  /wp-json/wp-backup/v1/backups/{id}/download` – ZIP (DB-Export + uploads/plugins/themes)
- Auth: `Authorization: Bearer <key>`, Schlüssel wird nur als Hash gespeichert, per Admin-Seite erzeugen/rotieren/widerrufen
- Ablage außerhalb des Web-Roots (`wp-content/../wp-backup-api`, Fallback `wp-content/wp-backup-api`)
- Keine Fristlöschung auf WordPress; drei vollständige Stände pro Website auf der NAS,
  max. 1 paralleles Backup, SHA-256-Prüfsumme
- n8n-Workflow als importierbares JSON unter `n8n/`; produktiv ist zudem der
  paketbasierte Weg: systemd-Timer + `receive-packages.py` auf dem Backup-Host

## Struktur

```
wp-backup-api/     WordPress-Plugin
  wp-backup-api.php        Bootstrap, Aktivierung
  includes/class-wp-backup-api.php       Auth, Jobs, REST, Runner, Admin-UI
  includes/class-wp-backup-api-archiver.php  DB-Export, ZIP, Prüfsumme, Cleanup
  readme.txt
n8n/
  wp-backup-workflow.json  Importierbarer n8n-Sub-Workflow (pro Seite)
  wp-backup-master.json    Importierbarer n8n-Master-Workflow (Multi-Sites, Daten-Tabelle wp_sites)
  wp-backup-error-alarm.json Error-Workflow (Telegram-Meldung bei Fehlläufen)
  receive-packages.py      Paket-Empfänger (Transfer + Restore, produktiv)
  systemd/                   Wrapper + Timer-Units für die wöchentliche Ausführung
AGENTS.md           Diese Datei
README.md           Install + n8n-Setup
```

## Konventionen

- PHP ≥ 7.4, WordPress-Coding-Stans (angesichert), `Text Domain: wp-backup-api`
- UI-Strings **deutsch**, Code/Identifiern **englisch**
- REST-Namespace: `wp-backup/v1`
- Secrets: nur per Bearer-Header, nur als `wp_hash()`-Hash in der DB
- Keine externen Abhängigkeiten (kein Composer, kein npm im Plugin)
- Hooks: `wp_backup_api_*`

## Qualitätskriterien (Abnahme durch Master)

- `php -l` fehlerfrei für alle PHP-Dateien
- Auth ohne gültigen Schlüssel → 401 auf allen Endpunkten
- ZIP enthält `database.sql` + `uploads/`, `plugins/`, `themes/`
- n8n-Workflow importiert ohne Fehler und folgt: Start → Poll → Download → Speichern

## Review-Verlauf (Status)

- **2026-12-05: APPROVED** nach 20 Review-Runden (Master: GPT-6.2).
  Die Freigabe gilt für den geprüften Code; die Laufzeittests wurden
  lokal nicht ausgeführt.
- **Offen vor produktiver Aktivierung:** Staging-Checkliste in
  `README.md` (Punkte 1–10), insbesondere parallele Starts,
  Webzugriff auf Archive, HEAD/GET-Bytegenauigkeit, SQL-Restore,
  n8n-Lauf mit Prüfsummenvergleich, Heartbeat-/Commit-Edge-Fälle.
- Bewusste Grenzen: Multisite wird abgelehnt; `GET /backups` listet
  maximal 20 Einträge.
