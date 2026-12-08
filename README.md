# WP8BU – WP Backup API

WordPress-Plugin mit sicherer REST-API für remote gesteuerte Backups, gesteuert über einen
n8n-Workflow. Details und Rollenverteilung: [AGENTS.md](AGENTS.md).

[![Buy Me A Coffee](https://www.buymeacoffee.com/assets/img/custom_images/orange_img.png)](https://buymeacoffee.com/worklessit)

## Inhalt

| Pfad | Beschreibung |
|---|---|
| `wp-backup-api/` | WordPress-Plugin |
| `n8n/wp-backup-workflow.json` | Importierbarer n8n-Sub-Workflow (eine Seite) |
| `n8n/wp-backup-master.json` | Importierbarer n8n-Master-Workflow (Multi-Site, Daten-Tabelle `wp_sites`) |
| `n8n/wp-backup-error-alarm.json` | Error-Workflow: Telegram-Meldung bei fehlgeschlagenen Läufen |
| `AGENTS.md` | Projektanweisung (Master: ChatGPT, Slave: Qwen) |

## Plugin installieren

1. `wp-backup-api/` nach `wp-content/plugins/` kopieren und im WP-Admin aktivieren.
2. **Einstellungen → WP Backup API** öffnen und einen API-Schlüssel erzeugen.
   Der Klartext wird **nur einmal** in der Antwort der Erzeugungs-Aktion angezeigt;
   in der Datenbank liegt ausschließlich sein `wp_hash()`.

## API

| Methode | Endpunkt | Zweck |
|---|---|---|
| POST | `/wp-json/wp-backup/v1/backups` | Backup starten (idempotent) |
| GET | `/wp-json/wp-backup/v1/backups` | Backups listen (max. 20, neueste zuerst) |
| GET | `/wp-json/wp-backup/v1/backups/{id}` | Status (`pending`/`running`/`completed`/`failed`) |
| GET/HEAD | `/wp-json/wp-backup/v1/backups/{id}/download` | ZIP-Download |
| DELETE | `/wp-json/wp-backup/v1/backups/{id}` | Abgeschlossenes Backup löschen (Archiv + Job); läuft noch → 409 |

Alle Aufrufe erwarten `Authorization: Bearer <API-Schlüssel>` **und HTTPS**.
`is_ssl()` wartet Forwarding-Header nicht selbst – vorausgesetzt wird, dass
**nur der vertrauenswürdige Proxy** das Backend erreicht und er den eingehenden
`X-Forwarded-Proto`-Header überschreibt. PHP/WordPress muss den Status dann
setzen. Snippet in `wp-config.php` (vor jeder `is_ssl()`-Prüfung):

```php
// Hinter TLS-terminierendem Proxy: HTTPS fuer PHP herleiten und
// clientseitige Forwarding-Header ueberschreiben.
if ( isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) && 'https' === $_SERVER['HTTP_X_FORWARDED_PROTO'] ) {
	$_SERVER['HTTPS'] = 'on';
}
```

Alternativ auf Server-Ebene: Apache `SetEnv HTTPS on` bzw. nginx
`fastcgi_param HTTPS $https if_not_empty;` (bzw. `proxy_set_header` +
`fastcgi_param HTTPS on`).

Für lokale HTTP-Tests `WP_BACKUP_API_ALLOW_HTTP` in `wp-config.php` definieren.

- Der Download-Header `X-WP-Backup-Sha256` enthält die Prüfsumme – erst für
  **abgeschlossene** Backups verfügbar.
- `Cache-Control: private, no-store` auf dem Download.
- Der Status-Endpunkt liefert unter `backup.progress` die letzte gemeldete
  Phase (`preparing`, `database`, `uploads`, `plugins`, `themes`, `compressing`,
  `checksum`, `publishing`) und `last_heartbeat_at` als Unix-Zeit in Sekunden.
  n8n kann die Felder bei jedem Statusabruf auswerten. Ohne passenden
  Worker-Lock ist `progress` `null`; ältere Worker melden ggf. noch keine Phase.
  Bei blockierenden Schritten wie der ZIP-Kompression kann der Zeitstempel
  stehen bleiben, obwohl das Backup weiterläuft.

Beispiel:

```bash
curl -X POST https://example.com/wp-json/wp-backup/v1/backups \
  -H "Authorization: Bearer wbp_…"

curl https://example.com/wp-json/wp-backup/v1/backups/<id>/download \
  -H "Authorization: Bearer wbp_…" -o backup.zip
```

## Backups & Aufbewahrung

### Paketmodus (ab Plugin 1.5.0)

Der Modus `packages` ist optional; vorhandene ZIP-Clients funktionieren weiter.
Der Empfänger startet ihn mit `POST /backups` und `{"format":"packages"}`,
führt Schritte über `POST /backups/{id}/step` aus und lädt anschließend
die Dateien über `GET /backups/{id}/parts/{name}`. Erst
`POST /backups/{id}/confirm` mit `manifest_sha256` bestätigt die vollständige,
geprüfte NAS-Ablage. Paketdaten ohne Bestätigung unterliegen keiner automatischen
Fristlöschung.

Für einen ersten Lauf vom Linux-Host mit CIFS-Freigabe:

```sh
python3 n8n/receive-packages.py receive \
  --url https://example.com --site example-com --key-file ~/wp-backup-key \
  --mount /mnt/wordpress-backups --source //nas.example.com/wordpress-backups
```

Die Schlüsseldatei enthält nur den WordPress-API-Schlüssel. Der Empfänger prüft
die tatsächliche CIFS-Quelle, setzt abgebrochene Übertragungen fort, veröffentlicht
geprüfte Sätze unter einem eigenen Unterordner pro Backup und behält die drei
jüngsten vollständigen Stände pro Website. Die bisherigen n8n-JSON-Workflows
verwenden den ZIP-Modus.

Die Dateiteile lassen sich vor einem Test-Restore in einem **neuen** Verzeichnis
zusammensetzen:

```sh
python3 n8n/receive-packages.py restore /pfad/zum/backup /pfad/zur/neuen-ablage
```

Danach `database.sql` in einer Testdatenbank importieren und `uploads`,
`plugins` und `themes` in die passende WordPress-Testinstallation kopieren.
Die WordPress- und PHP-Version der Quell-Installation stehen im Manifest
(`wordpress_version`, `php_version`).

- Unter **Einstellungen → WP Backup API → Backups** können geplante und
  laufende Backups abgebrochen werden. Ein aktiver Worker der Version 1.3.0
  oder neuer stoppt am nächsten Prüfpunkt; bei freier Ausführungssperre wird
  der Job sofort beendet. Abbrüche erscheinen in der API als `failed`.

- Inhalt des ZIP: `database.sql` (Konsistenz-Snapshot, Zeichensatz der
  DB-Verbindung), `uploads/`, `plugins/`, `themes/` – die drei Verzeichnisse
  werden auch bei leerem Inhalt angelegt.
- **Speicherort:** bevorzugt `wp-content/../wp-backup-api` – bei Standard-
  Installationen damit **nachweislich außerhalb des Document-Roots**. Der
  Fallback `wp-content/wp-backup-api` liegt im Docroot und wird nur akzeptiert,
  wenn die **explizite Freigabe** `WP_BACKUP_API_STORAGE_FALLBACK_OK` in
  `wp-config.php` gesetzt ist – nach der nachgewiesenen Webserver-Sperre. Die
  `.htaccess` ist dabei nur Best-Effort-Guard und genügt allein nicht
  (nginx bzw. Apache mit `AllowOverride None` ignoriert sie); bei nginx
  zusätzlich absichern, z. B.:

  ```nginx
  location ^~ /wp-content/wp-backup-api/ { deny all; }
  ```

  Beide Verzeichnisse erhalten zusätzlich `.htaccess` + `index.php` als Guard.

- Download und Admin-Löschung sind auf reguläre Dateien im Archivverzeichnis
  begrenzt (kanonische Pfadprüfung).
- Backup-Dateien verfallen auf WordPress nicht nach einer Frist. n8n löscht
  Einzel-ZIPs nach geprüfter Ablage; bei Paket-Backups erfolgt dies über die
  Transferbestätigung. Auf der NAS bleiben drei vollständige Paket-Backups
  pro Website.
- Maximal 1 paralleles Backup; verwaiste Läufe werden nachgeplant oder auf
  `failed` gesetzt.
- **WP-Cron:** Der Start stößt einen Loopback auf `wp-cron.php` an. Hosts, auf
  denen der Loopback gesperrt ist, brauchen einen echten Cron-Eintrag
  (`wp-cron.php` mindestens pro Minute) – der Workflow pollt bis ~60 min.

## Automatisierung per systemd-Timer (produktiv im Einsatz)

Der Backup-Lauf läuft unabhängig von n8n auf dem Backup-Host (n8nbrain) als
**systemd-user-Timer** – einfache Abhängigkeiten, Journal-Log, `Persistent=true`
holt verpasste Läufe nach. Die Units und Vorlagen liegen unter `n8n/systemd/`:

| Datei | Zweck |
|---|---|
| `wp8bu-run-backups.sh` | Wrapper: arbeitet `sites.csv` sequenziell ab, meldet Fehler per Telegram (Erfolg bleibt stumm) |
| `wp8bu-backup.service` | oneshot-Dienst, führt den Wrapper aus (Timeout 4 h) |
| `wp8bu-backup.timer` | Montag 03:00 (+ zufällige Verzögerung bis 10 min), `Persistent=true` |
| `sites.csv.example` | eine Zeile pro Website: `site_name,url` |
| `config.sh.example` | `MOUNT` und `CIFS_SOURCE` des NAS-Ziels |

Einrichtung auf dem Host:

```sh
# Dateien ablegen
install -Dm700 wp8bu-run-backups.sh ~/.local/bin/wp8bu-run-backups.sh
install -Dm644 wp8bu-backup.service ~/.config/systemd/user/wp8bu-backup.service
install -Dm644 wp8bu-backup.timer  ~/.config/systemd/user/wp8bu-backup.timer
# Konfiguration (einmalig, echte Werte)
mkdir -m700 -p ~/.config/wp8bu
#  ~/.config/wp8bu/sites.csv   → puzzles-brilon-de,https://…
#  ~/.config/wp8bu/config.sh    → MOUNT=… + CIFS_SOURCE=…
#  ~/.config/wp8bu/chat_id      → Telegram-Chat-ID
#  ~/.wp8bu_key                 → Bearer-Schlüssel (WP Backup API)
#  ~/.config/jarvis-telegram/token
# Start
systemctl --user daemon-reload
systemctl --user enable --now wp8bu-backup.timer
```

Dauerhaft auch ohne angemeldete Sitzung: `sudo loginctl enable-linger <user>`.
Logs: `journalctl --user -u wp8bu-backup.service`. Jede Seite meldet Erfolg oder
Fehler per Telegram (gekürzt); der Fehlerfall enthält den letzten Ausgabenabschnitt.

**Wichtig bei CIFS-Automount:** Der Mount wird vom Kernel nach der Idle-Frist
(`timeout=300`) depaketiert. Der Empfänger löst das erneute Einhängen über einen
Verzeichnis-Read aus (`verify_mount`) und prüft danach zwingend die
CIFS-Quelle per `findmnt`, bevor Daten geschrieben oder bestätigt werden.

### Neue Website hinzufügen

1. **Auf der neuen Website:** Plugin **WP Backup API** installieren und
   aktivieren → *Einstellungen → WP Backup API* → **Schlüssel erzeugen** und
   anzeigen (der Schlüssel wird nur einmal angezeigt).
2. **Auf dem Backup-Host** den Schlüssel ablegen (Name = site_name):
   `~/.config/wp8bu/<site_name>.key` (chmod 600, nur der `wbp_…`-Schlüssel).
3. **In die Site-Liste eintragen** (`~/.config/wp8bu/sites.csv`, eine Zeile):
   `<site_name>,https://domain.de` – `site_name` nur Kleinbuchstaben,
   Ziffern, Bindestriche (wird NAS-Ordnername).
4. **Testen (optional):** `systemctl --user start wp8bu-backup.service` –
   danach erscheint unter `WP8BU/<site_name>/` der erste geprüfte Stand.

Ab dann läuft die Seite automatisch im Wochenplan mit; Fehler melden sich per
Telegram. Pro Website gelten unabhängig Retention (3 Stände) und eigene Sperre.

## n8n-Workflows einrichten (Multi-Site)

> **Hinweis:** Produktiv läuft der paketbasierte Weg über den systemd-Timer
> (vorheriger Abschnitt). Die n8n-Workflows nutzen den älteren ZIP-Modus und
> sind auf der Instance **archiviert** (Master und Sub). Der Telegram-Error-
> Workflow bleibt aktiv und kann beliebigen n8n-Workflows zugewiesen werden.

Es gibt zwei Workflows:

- **Master** (`n8n/wp-backup-master.json`): Zeitplan, lädt die aktiven Seiten aus
  der n8n-**Daten-Tabelle `wp_sites`** und ruft pro Seite sequenziell den Sub-Workflow auf.
- **Sub** (`n8n/wp-backup-workflow.json`): sichert eine einzelne Seite
  (Start → Poll → Download → SHA-256-Prüfung → Ablage unter `/data/backups/<site_name>/`).

Daten-Tabelle `wp_sites` mit drei Spalten anlegen: `site_name`
(nur Buchstaben/Zahlen/Bindestriche, wird Ordnername auf dem Speicherziel),
`base_url` (z. B. `https://example.com`), `enabled` (Boolean).
Eine Zeile pro Website – neue Seiten sind damit ohne neuen Workflow gesichert.

1. Beide JSON-Dateien importieren.
2. Im Master-Node **Backup pro Seite aufrufen** den importierten Sub-Workflow auswählen.
3. **Header-Auth-Credential** anlegen (Name: `Authorization`,
   Wert: `Bearer wbp_…`) und es in den drei HTTP-Nodes des Sub-Workflows zuordnen.
   Der Schlüssel kann für alle Seiten identisch sein; er wird in WordPress
   unter *Einstellungen → WP Backup API* erzeugt.
4. **Speicherziel:** Default ist `/data/backups/` – ein separates, freigegebenes
   und verschlüsselt eingebundetes Verzeichnis (Docker-Volume). Der Master legt
   pro Seite den Unterordner an. Für n8n 2.x muss der Pfad zusätzlich per
   `N8N_RESTRICT_FILE_ACCESS_TO` freigegeben werden:

   ```yaml
   services:
     n8n:
       image: docker.n8n.io/n8nio/n8n
       environment:
         - N8N_RESTRICT_FILE_ACCESS_TO=/data/backups
         - NODE_FUNCTION_ALLOW_BUILTIN=crypto
       volumes:
         - /mnt/verschluesselte-platte/backups:/data/backups
   ```

   Die Nodes **NAS-Ordner anlegen** (Master) und **Datei speichern** (Sub) bei
   Bedarf umbiegen.
5. Falls der Code-Node `require('crypto')` blockiert wird (auch beim externen
   Task-Runner), `NODE_FUNCTION_ALLOW_BUILTIN=crypto` setzen.
6. Optional: einen n8n-**Error-Workflow** zuordnen (greift nur, wenn er
   zugewiesen ist). Im Master blockiert ein fehlschlagendes Backup nicht die
   übrigen Seiten (Fehler-Ausgang beachten).
7. Master aktivieren. Default-Zeitplan: **wöchentlich Montag 03:00**.
8. Optional aber empfohlen: `n8n/wp-backup-error-alarm.json` importieren,
   Telegram-Credential + Chat-ID eintragen, aktivieren und in Master **und** Sub
   als Error-Workflow zuweisen – fehlgeschlagene Läufe melden sich dann per Telegram.

Ablauf: Backup starten → alle 30 s Status pollen (nur bei `pending`/`running`,
Frist ~60 min) → ZIP laden → **SHA-256 der empfangenen Bytes gegen den
Header prüfen** → unter `/data/backups/<site_name>/` speichern →
**NAS-Aufräumen (pro Seite die 3 neuesten ZIPs behalten)** →
**Original auf dem Website-Server per `DELETE` freigeben**.
`failed`, unbekannter Status oder Fristüberschreitung enden mit Fehlermeldung.

## First-Deploy-Checkliste (Staging)

Vor der produktiven Aktivierung auf Staging verifizieren:

1. **Parallele Starts und doppelte Runner:** zwei `POST /backups` direkt
   hintereinander – es entsteht genau ein Job; ein zweiter Cron-Callback
   für denselben Job ändert den Status nicht zurück.
2. **Webzugriff:** das Archiv-URL-Muster direkt im Browser aufrufen –
   403/404, nicht das Archiv.
3. **HEAD vs. GET:** `HEAD` liefert Header ohne Body; `GET` ist bytegenau
   (= Dateigröße laut `Content-Length`, SHA-256 gleich).
4. **SQL-Restore:** `database.sql` in eine leere Testdatenbank importieren
   (Zeichensatz wie im Dump-Header) und WordPress gegen diese DB starten.
5. **n8n-Lauf:** Workflow-Import, ein erfolgreicher Lauf mit Ablage unter
   `/data/backups/` – und ein bewusst fehlschlagender Prüfsummenvergleich
   endet mit Fehlermeldung.
6. **Heartbeat-Robustheit:** Runner-Lauf mit mehreren Heartbeats in derselben
   Sekunde (Lock-Erneuerung darf nicht als Ownership-Verlust abbrechen) und ein
   SQL-Export, der länger als das Heartbeat-Intervall läuft (Options-CAS auf
   getrennter Verbindung).
7. **Erster Start ohne vorhandene Job- und Lock-Optionen:** frische
   Installation – `POST /backups` liefert eine ID, die tatsächlich in der
   Option gespeichert ist und vom Runner verarbeitet wird (CAS-Insert-Pfad,
   `affected_rows`).
8. **Verbindungsabbruch beim Commit:** Commit der Veröffentlichung simuliert
   abbrechen lassen – der Runner prueft den gespeicherten Zustand auf frischer
   Verbindung, statt das Archiv blind zu verwerfen.
9. **Worker über die Lock-Frist hinaus:** Die Ausfuehrungssperre ist ein
   `flock`-Handle im Speicherverzeichnis – gebunden an die konkrete
   Prozessausführung, bis einschliesslich Veröffentlichung gehalten und bei
   Prozessabbruch vom OS freigegeben. Auf Staging **beide Fälle** prüfen:
   ein blockierter, noch laufender Worker bleibt exklusiv (auch über
   `RUNNING_GRACE` hinaus); ein abgebrochener Job mit weiterlebendem
   PHP-Prozess gibt den Lauf frei. Zusätzlich das **Fenster vor `running`**
   prüfen: zweiter Cron-Callback direkt nach Lock-Erwerb darf den frisch
   erworbenen Lock nicht übernehmen.
10. **Abgleich nach dem Lauf / zurückgerollter Commit:** den Abgleich
   direkt nach einem Runner-Lauf prüfen (er läuft erst nach Freigabe der
   Dateisperre) und einen zurückgerollten Commit **ohne nachfolgenden
   Start-POST** auflösen lassen – der Cleanup veröffentlicht den offenen
   Abschluss oder setzt den Job auf `failed` und gibt das Archiv zur
   bestätigten Löschung frei. Zusätzlich: eine zwischen Auflisten und
   Sperrerwerb geänderte Vormerkung beachten und einen zurückgerollten
   Commit mit **fehlendem ZIP** (`failed` statt `completed`). Zusätzlich:
   bestätigter Hashfehler mit **verweigerter Löschung** (Job steht auf
   `failed`, Vormerkung bleibt für Löschversuche) und ein vorübergehender
   Pfadauflösungsfehler bei **auflösbarem Elternverzeichnis**, aber
   unlesbarem Verzeichnisinhalt – Job, Archiv und Vormerkung bleiben in
   diesem Fall unverändert.

Bekannte Grenzen: Multisite-Installationen werden bisher abgelehnt
(Uploads-/Tabellenabgrenzung offen); `GET /backups` listet maximal 20 Einträge.
Voraussetzung: transaktionale Options-Tabelle (InnoDB) – die atomare
Veröffentlichung von Lock und Job-Store nutzt `START TRANSACTION` und
`SELECT … FOR UPDATE`. Die Ausfuehrungssperre (`flock` auf einer
gemeinschaftlichen Sperrdatei pro Website, mit Ausfuehrungs-Identität in
der Datei) verlangt bei mehreren Hosts denselben stabilen Pfad auf einem
Dateisystem mit hostübergreifend wirksamem `flock` (z. B. NFS mit korrektem
Locking); ohne prüfbare Sperre wird nichts übernommen. Die Sperr-Datei
liegt standardmäßig in `WP_CONTENT_DIR` und über
`WP_BACKUP_API_LOCK_PATH` (oder die Option `wp_backup_api_lock_path`) auf
einen stabilen, separat festgelegten Pfad – unabhängig vom
Archivverzeichnis.
