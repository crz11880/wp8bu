#!/usr/bin/env bash
# Laeuft WP-Backup-API-Paketbackups pro Seite aus der Site-Liste und
# meldet Erfolg/Fehler per Telegram (Jarvis-Bot).
#
# Ablage auf dem Host (n8nbrain):
#   ~/.config/wp8bu/sites.csv   site_name,url – eine Zeile pro Website
#   ~/.config/wp8bu/config.sh   MOUNT und CIFS_SOURCE
#   ~/.config/wp8bu/chat_id     Telegram-Chat-ID des Empfaengers
#   ~/.config/jarvis-telegram/token
#   ~/.wp8bu_key                WP-Backup-API-Bearer-Schluessel
#   ~/.local/bin/wp8bu-receive-packages   der EMPFAENGER (siehe ../receive-packages.py)

set -u

CONF="$HOME/.config/wp8bu"
RECEIVER="$HOME/.local/bin/wp8bu-receive-packages"
KEY_FILE="$HOME/.wp8bu_key"
TG_TOKEN_FILE="$HOME/.config/jarvis-telegram/token"

notify() {
	local text="$1" token chat
	[ -s "$TG_TOKEN_FILE" ] || return 0
	token=$(tr -d '[:space:]' < "$TG_TOKEN_FILE")
	chat=$(tr -d '[:space:]' < "$CONF/chat_id")
	[ -n "$token" ] && [ -n "$chat" ] || return 0
	curl -fsS --max-time 15 -X POST "https://api.telegram.org/bot${token}/sendMessage" \
		--data-urlencode "chat_id=${chat}" --data-urlencode "text=${text}" >/dev/null \
		|| logger -t wp8bu "Telegram-Versand fehlgeschlagen"
}

# shellcheck disable=SC1091
. "$CONF/config.sh" || { notify "wp8bu: Konfiguration fehlt: $CONF/config.sh"; exit 1; }

if [ ! -f "$CONF/sites.csv" ]; then
	notify "wp8bu: Site-Liste fehlt: $CONF/sites.csv"
	exit 1
fi

fail=0
while IFS=, read -r site url rest; do
	case "$site" in ''|'#'*) continue ;; esac
	site=$(echo "$site" | tr -d '[:space:]')
	url=$(echo "$url" | tr -d '[:space:]')
	out=$("$RECEIVER" receive \
		--url "$url" --site "$site" --key-file "$KEY_FILE" \
		--mount "$MOUNT" --source "$CIFS_SOURCE" 2>&1)
	rc=$?
	logger -t wp8bu "$site rc=$rc ${out:0:2000}"
	if [ "$rc" -ne 0 ]; then
		fail=1
		notify "⚠️ WP Backup $site fehlgeschlagen:
${out:0:800}"
	else
		notify "✅ WP Backup $site: ${out:0:200}"
	fi
done < "$CONF/sites.csv"

exit "$fail"
