#!/usr/bin/env python3
"""Transfer a WP Backup API package set to a verified CIFS mount."""

import argparse
import base64
from datetime import datetime, timezone
import fcntl
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import time
from urllib.error import HTTPError, URLError
from urllib.parse import urlsplit
from urllib.request import HTTPRedirectHandler, Request, build_opener


JOB_ID = re.compile(r"[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}")
PART_NAME = re.compile(r"part-[0-9]{6}\.bin")
CHECKSUM = re.compile(r"[0-9a-f]{64}")
BACKUP_DIR = re.compile(r"\d{8}T\d{6}Z_" + JOB_ID.pattern)
DATABASE_CHUNK_SIZE = 4 * 1024 * 1024


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


class WordPress:
    def __init__(self, base_url, key_file):
        parsed = urlsplit(base_url)
        if parsed.scheme != "https" or not parsed.hostname or parsed.username or parsed.password or parsed.query or parsed.fragment:
            raise ValueError("Eine HTTPS-Basis-URL ohne Anmeldedaten ist erforderlich.")
        self.api = base_url.rstrip("/") + "/wp-json/wp-backup/v1/backups"
        token = key_file.read_text(encoding="ascii").strip()
        if not re.fullmatch(r"wbp_[A-Za-z0-9]+", token):
            raise ValueError("Die Schlüsseldatei enthält keinen gültigen WP-Backup-Schlüssel.")
        self.headers = {
            "Authorization": f"Bearer {token}",
            # Fallback für Hosts/Proxys, die den Authorization-Header entfernen
            # (z. B. WorldSpace): derselbe Schlüssel im X-WP8BU-Key-Header.
            "X-WP8BU-Key": token,
        }
        self.opener = build_opener(NoRedirect())

    def request(self, path="", data=None, timeout=60):
        request = Request(self.api + path, headers=self.headers)
        if data is not None:
            request.data = json.dumps(data).encode("utf-8")
            request.add_header("Content-Type", "application/json")
        return self.opener.open(request, timeout=timeout)

    def send(self, path, data, timeout=60):
        with self.request(path, data, timeout) as response:
            return json.load(response)


def verify_mount(mount, source):
    try:
        # Verzeichnis-Inhalt lesen: löst bei abgelaufener systemd-Automount-
        # Frist (timeout) das erneute Einhängen aus; ein bloßes stat() auf
        # den Mountpoint selbst tut das nicht.
        os.listdir(mount)
    except OSError as error:
        raise RuntimeError(f"NAS-Mountpoint nicht zugänglich: {error}") from error
    output = subprocess.run(
        ["findmnt", "-rn", "-t", "cifs", "-o", "SOURCE", "--mountpoint", str(mount)],
        check=True, capture_output=True, text=True,
    )
    if output.stdout.strip() != source:
        raise RuntimeError("Das konfigurierte NAS-Ziel ist nicht eingehängt.")


def ensure_directory(path):
    path.mkdir(mode=0o700, exist_ok=True)
    if path.is_symlink() or not path.is_dir():
        raise RuntimeError(f"Kein reguläres Backup-Verzeichnis: {path.name}")


def digest(path):
    checksum = hashlib.sha256()
    with path.open("rb") as stream:
        for chunk in iter(lambda: stream.read(1024 * 1024), b""):
            checksum.update(chunk)
    return checksum.hexdigest()


def matches(path, item):
    return (
        not path.is_symlink() and path.is_file()
        and (item.get("bytes") is None or path.stat().st_size == item["bytes"])
        and digest(path) == item["sha256"]
    )


def copy_decoded(remote, local):
    """Schreibt den Base64-kodierten Antwortstrom dekodiert (4-Byte-Blöcke)."""
    acc = b""
    while True:
        chunk = remote.read(262144)
        if not chunk:
            break
        acc += chunk
        usable = len(acc) - (len(acc) % 4)
        if usable:
            local.write(base64.b64decode(acc[:usable]))
            acc = acc[usable:]
    if acc:
        local.write(base64.b64decode(acc))


def copy_database_chunk(remote, local, item, offset):
    length = min(DATABASE_CHUNK_SIZE, item["bytes"] - offset)
    if (remote.headers.get("X-WP-Backup-Offset") != str(offset)
            or remote.headers.get("X-WP-Backup-Sha256", "").lower() != item["sha256"]):
        raise RuntimeError(f"Datenbankteil bei Byte {offset} passt nicht zum Manifest.")
    data = remote.read(length + 1)
    if len(data) != length or hashlib.sha256(data).hexdigest() != remote.headers.get("X-WP-Backup-Chunk-Sha256"):
        raise RuntimeError(f"Größe oder Prüfsumme des Datenbankteils bei Byte {offset} stimmt nicht.")
    local.write(data)


def transfer(wp, job_id, directory, item, check_mount):
    check_mount()
    path = directory / item["name"]
    if matches(path, item):
        return
    temp = directory / (item["name"] + ".incoming")
    temp.unlink(missing_ok=True)
    endpoint = f"/{job_id}/parts/{item['name']}?encoding=base64"
    split_database = item["name"] == "database.sql" and item["bytes"] > DATABASE_CHUNK_SIZE
    try:
        with temp.open("xb") as local:
            with wp.request(endpoint + ("&db_offset=0" if split_database else ""), timeout=120) as remote:
                chunked = split_database and remote.headers.get("X-WP-Backup-Offset") is not None
                if chunked:
                    copy_database_chunk(remote, local, item, 0)
                else:
                    if remote.headers.get("X-WP-Backup-Sha256", "").lower() != item["sha256"]:
                        raise RuntimeError(f"Download-Header für {item['name']} stimmt nicht mit dem Manifest überein.")
                    encoded = remote.headers.get("X-WP-Backup-Transfer", "").lower() == "base64"
                    advertised_length = remote.headers.get("Content-Length")
                    if not encoded and item.get("bytes") is not None and advertised_length is not None and advertised_length != str(item["bytes"]):
                        raise RuntimeError(f"Download-Größe für {item['name']} stimmt nicht überein.")
                    if encoded:
                        copy_decoded(remote, local)
                    else:
                        shutil.copyfileobj(remote, local, length=1024 * 1024)
            if chunked:
                for offset in range(DATABASE_CHUNK_SIZE, item["bytes"], DATABASE_CHUNK_SIZE):
                    check_mount()
                    with wp.request(f"{endpoint}&db_offset={offset}", timeout=120) as remote:
                        copy_database_chunk(remote, local, item, offset)
            local.flush()
            os.fsync(local.fileno())
        check_mount()
        if not matches(temp, item):
            raise RuntimeError(f"Beim Zurücklesen von {item['name']} stimmt die Prüfsumme nicht.")
        os.replace(temp, path)
    finally:
        check_mount()
        temp.unlink(missing_ok=True)


def manifest_files(document):
    if document.get("format") != "wp-backup-api/parts-v1":
        raise ValueError("Unbekanntes Backup-Manifest.")
    database = document["database"]
    parts = document["parts"]
    if database["name"] != "database.sql" or not parts:
        raise ValueError("Das Manifest enthält keinen vollständigen Paketsatz.")

    for number, item in enumerate(parts, 1):
        name = item["name"]
        if not PART_NAME.fullmatch(name) or name != f"part-{number:06d}.bin":
            raise ValueError("Das Manifest enthält eine ungültige Paketnummer.")

    for item in [database, *parts]:
        if type(item["bytes"]) is not int or item["bytes"] < 0 or not CHECKSUM.fullmatch(item["sha256"]):
            raise ValueError("Ungültige Bytezahl oder Prüfsumme im Manifest.")
        yield item


def prepare_job(wp, deadline):
    job = wp.send("", {"format": "packages"})["backup"]
    job_id = job["id"]
    if not JOB_ID.fullmatch(job_id) or job["format"] != "packages":
        raise RuntimeError("WordPress hat keinen Paketjob zurückgegeben.")

    while job["status"] in ("pending", "running"):
        remaining = deadline - time.monotonic()
        if remaining <= 0:
            raise TimeoutError("Zeitbudget für Paketbau abgelaufen. Fertige Teile bleiben auf WordPress.")
        try:
            job = wp.send(f"/{job_id}/step", {}, timeout=min(600, remaining))["backup"]
        except HTTPError as error:
            if error.code not in (502, 503, 504):
                raise
            time.sleep(min(5, remaining))
        except (URLError, TimeoutError):
            time.sleep(min(5, remaining))

    if job["status"] != "completed" or not CHECKSUM.fullmatch(job["checksum"]):
        raise RuntimeError(f"Backup {job_id} wurde nicht abgeschlossen: {job['status']}")
    return job


def receive(wp, site, check_mount, timeout):
    job = prepare_job(wp, time.monotonic() + timeout)
    job_id = job["id"]
    stamp = datetime.fromtimestamp(job["created_at"], timezone.utc).strftime("%Y%m%dT%H%M%SZ")
    ready = site / f"{stamp}_{job_id}"
    staging = site / f".incoming-{job_id}"
    manifest_item = {"name": "manifest.json", "sha256": job["checksum"]}
    check_mount()

    if ready.exists() or ready.is_symlink():
        if ready.is_symlink() or not ready.is_dir() or not matches(ready / "manifest.json", manifest_item):
            raise RuntimeError("Der vorhandene Backup-Ordner passt nicht zum Job.")
        directory = ready
    else:
        ensure_directory(staging)
        transfer(wp, job_id, staging, manifest_item, check_mount)
        directory = staging

    document = json.loads((directory / "manifest.json").read_text(encoding="utf-8"))
    for item in manifest_files(document):
        if directory == ready:
            check_mount()
            if not matches(directory / item["name"], item):
                raise RuntimeError(f"Bereits abgelegter Satz enthält ein beschädigtes Teil: {item['name']}")
        else:
            transfer(wp, job_id, staging, item, check_mount)

    check_mount()
    if directory == staging:
        staging.rename(ready)
    dir_fd = os.open(site, os.O_RDONLY | os.O_DIRECTORY)
    try:
        os.fsync(dir_fd)
    finally:
        os.close(dir_fd)

    check_mount()
    if not wp.send(f"/{job_id}/confirm", {"manifest_sha256": job["checksum"]}).get("confirmed"):
        raise RuntimeError("WordPress hat die Transferbestätigung nicht angenommen.")

    return ready


def prune(site, check_mount, newest):
    check_mount()
    complete = sorted(
        (path for path in site.iterdir()
         if BACKUP_DIR.fullmatch(path.name) and not path.is_symlink() and path.is_dir()
         and not (path / "manifest.json").is_symlink() and (path / "manifest.json").is_file()),
        reverse=True,
    )
    if newest not in complete[:3]:
        raise RuntimeError("Backup-Zeitstempel außerhalb der Aufbewahrung; keine alten Stände entfernt.")
    for path in complete[3:]:
        check_mount()
        shutil.rmtree(path)


def restore(backup, destination):
    """Reassemble verified files into a new directory without touching WordPress."""
    manifest = backup / "manifest.json"
    if manifest.is_symlink() or not manifest.is_file():
        raise ValueError("Kein reguläres Manifest gefunden.")
    document = json.loads(manifest.read_text(encoding="utf-8"))
    print(
        "Manifest-Versionen: WordPress {}, PHP {}".format(
            document.get("wordpress_version") or "unbekannt",
            document.get("php_version") or "unbekannt",
        )
    )
    items = list(manifest_files(document))
    for item in items:
        if not matches(backup / item["name"], item):
            raise RuntimeError(f"Backup-Teil ist beschädigt: {item['name']}")

    destination.mkdir(mode=0o700)
    shutil.copyfile(backup / "database.sql", destination / "database.sql")
    for root in ("uploads", "plugins", "themes"):
        (destination / root).mkdir()
    sizes = {}
    for item in document["parts"]:
        with (backup / item["name"]).open("rb") as part:
            for entry in item["entries"]:
                components = entry["path"].split("/")
                if (len(components) < 2 or components[0] not in ("uploads", "plugins", "themes")
                        or any(name in ("", ".", "..") or "\\" in name or "\x00" in name for name in components)):
                    raise ValueError("Ungültiger Zielpfad im Manifest.")
                target = destination.joinpath(*components)
                if entry["type"] == "directory":
                    target.mkdir(parents=True, exist_ok=True)
                    continue
                if entry["type"] != "file":
                    raise ValueError("Unbekannter Eintragstyp im Manifest.")

                offset, size, start, length = (
                    entry[name] for name in ("file_offset", "file_size", "part_offset", "bytes")
                )
                previous = sizes.get(target)
                if (any(type(value) is not int or value < 0 for value in (offset, size, start, length))
                        or start + length > item["bytes"] or offset + length > size
                        or (previous is None and offset != 0)
                        or (previous is not None and (previous != (size, offset) or offset == size))):
                    raise ValueError("Dateiabschnitte im Manifest sind unvollständig oder überlappen sich.")
                sizes[target] = (size, offset + length)
                target.parent.mkdir(parents=True, exist_ok=True)
                part.seek(start)
                with target.open("ab" if offset else "xb") as output:
                    remaining = length
                    while remaining:
                        chunk = part.read(min(remaining, 1024 * 1024))
                        if not chunk:
                            raise ValueError("Paket endet mitten in einem Dateiabschnitt.")
                        output.write(chunk)
                        remaining -= len(chunk)

    if any(size != count for size, count in sizes.values()):
        raise ValueError("Mindestens eine Datei fehlt teilweise im Backup.")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    commands = parser.add_subparsers(dest="command", required=True)
    transfer_parser = commands.add_parser("receive", help="Paketbackup erstellen und auf die NAS übertragen")
    transfer_parser.add_argument("--url", required=True)
    transfer_parser.add_argument("--site", required=True)
    transfer_parser.add_argument("--key-file", type=Path, required=True)
    transfer_parser.add_argument("--mount", type=Path, required=True)
    transfer_parser.add_argument("--source", required=True, help="Erwartete CIFS-Quelle laut findmnt")
    transfer_parser.add_argument("--timeout", type=int, default=3600, help="Zeitbudget für den Paketbau in Sekunden")
    restore_parser = commands.add_parser("restore", help="Paketdateien in einem neuen Ordner zusammensetzen")
    restore_parser.add_argument("backup", type=Path)
    restore_parser.add_argument("destination", type=Path)
    args = parser.parse_args()
    if args.command == "restore":
        restore(args.backup, args.destination)
        print(f"Geprüfte Dateien wiederhergestellt: {args.destination}")
        return

    if not re.fullmatch(r"[a-z0-9][a-z0-9-]{0,62}", args.site) or args.timeout <= 0:
        parser.error("Ungültiger Website-Ordner oder Timeout.")

    mount = args.mount.resolve(strict=True)  # Einhängen erfolgt via verify_mount

    def check_mount():
        verify_mount(mount, args.source)

    check_mount()
    site = mount / args.site
    ensure_directory(site)
    wp = WordPress(args.url, args.key_file)
    lock_fd = os.open(site / ".wp8bu-transfer.lock", os.O_CREAT | os.O_NOFOLLOW | os.O_WRONLY, 0o600)
    with os.fdopen(lock_fd, "wb") as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        newest = receive(wp, site, check_mount, args.timeout)
        prune(site, check_mount, newest)
    print(f"Geprüftes Backup gespeichert: {newest.name}")


if __name__ == "__main__":
    main()
