#!/usr/bin/env bash
#
# Tägliches Produktions-Backup für AT-Book (per Cron aufrufen).
#
#   - PostgreSQL-Dump (pg_dump -Fc) aus dem pgsql-Container
#   - Archiv der hochgeladenen Dateien (storage/app: Belege, OCR, Exporte)
#   - Prüft den Dump mit pg_restore --list, bevor alte Backups gelöscht werden
#   - Löscht Backups, die älter als RETENTION_DAYS Tage sind (Standard: 3)
#
# Konfiguration über Umgebungsvariablen (alle optional):
#   BACKUP_DIR       Zielordner              (Standard: $HOME/backups/at-book)
#   RETENTION_DAYS   Aufbewahrung in Tagen   (Standard: 3)
#   COMPOSE_FILE     Compose-Datei           (Standard: compose.production.yaml)
#   BACKUP_STORAGE   1 = storage/app sichern (Standard: 1)
#
# Wiederherstellen (überschreibt die Datenbank!):
#   docker compose -f compose.production.yaml exec -T pgsql \
#     sh -c 'pg_restore -U "$POSTGRES_USER" -d "$POSTGRES_DB" --clean --if-exists' < DATEI.dump

set -euo pipefail

# Cron startet mit minimalem PATH.
export PATH="/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin:$PATH"

PROJECT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
BACKUP_DIR="${BACKUP_DIR:-$HOME/backups/at-book}"
RETENTION_DAYS="${RETENTION_DAYS:-3}"
COMPOSE_FILE="${COMPOSE_FILE:-compose.production.yaml}"
BACKUP_STORAGE="${BACKUP_STORAGE:-1}"

if ! [[ "$RETENTION_DAYS" =~ ^[1-9][0-9]*$ ]]; then
    echo "RETENTION_DAYS muss eine positive ganze Zahl sein." >&2
    exit 1
fi

log() { echo "[$(date '+%F %T')] $*"; }

cd "$PROJECT_DIR"
mkdir -p "$BACKUP_DIR"
chmod 700 "$BACKUP_DIR"
umask 077

# Kein paralleler Lauf (z.B. manueller Start während des Cron-Laufs).
exec 9>"$BACKUP_DIR/.backup.lock"
if ! flock -n 9; then
    log "Ein anderes Backup läuft bereits - Abbruch."
    exit 1
fi

STAMP="$(date +%F-%H%M)"
DB_FILE="$BACKUP_DIR/at-book-db-$STAMP.dump"
STORAGE_FILE="$BACKUP_DIR/at-book-storage-$STAMP.tar.gz"
TMP_FILE="$DB_FILE.partial"
trap 'rm -f "$TMP_FILE" "$STORAGE_FILE.partial"' EXIT

compose() { docker compose -f "$COMPOSE_FILE" "$@"; }

log "Datenbank-Dump startet ($COMPOSE_FILE)"
compose exec -T pgsql sh -c 'pg_dump -U "$POSTGRES_USER" -d "$POSTGRES_DB" -Fc' > "$TMP_FILE"

# Dump prüfen: lesbar und mit Tabellendaten - erst dann gilt er als gültig.
# (grep -c statt -q: -q bricht früh ab, pg_restore bekäme SIGPIPE und pipefail
# würde einen gültigen Dump als Fehler werten.)
TABLES="$(compose exec -T pgsql pg_restore --list < "$TMP_FILE" | grep -c "TABLE DATA" || true)"
if [ "${TABLES:-0}" -eq 0 ]; then
    log "FEHLER: Dump ist leer oder nicht lesbar - alte Backups bleiben erhalten."
    exit 1
fi
mv "$TMP_FILE" "$DB_FILE"
log "Dump OK: $DB_FILE ($(du -h "$DB_FILE" | cut -f1), $TABLES Tabellen)"

if [ "$BACKUP_STORAGE" = "1" ] && [ -d storage/app ]; then
    # App-eigene Backup-ZIPs (Export/Upload) nicht erneut sichern - sie sind aus
    # DB + Dateien reproduzierbar und würden das Archiv täglich aufblähen.
    tar -czf "$STORAGE_FILE.partial" -C "$PROJECT_DIR" \
        --exclude='storage/app/public/backups' \
        --exclude='storage/app/public/backup_uploads' \
        storage/app
    mv "$STORAGE_FILE.partial" "$STORAGE_FILE"
    log "Dateien OK: $STORAGE_FILE ($(du -h "$STORAGE_FILE" | cut -f1))"
fi

# Erst nach erfolgreichem Backup aufräumen: alles älter als RETENTION_DAYS Tage.
# -mtime +N trifft Dateien, die mindestens N+1 volle Tage alt sind; mit
# RETENTION_DAYS=3 bleiben die Backups der letzten 3 Tage erhalten.
DELETED="$(find "$BACKUP_DIR" -maxdepth 1 -type f \
    \( -name 'at-book-db-*.dump' -o -name 'at-book-storage-*.tar.gz' \) \
    -mtime +"$((RETENTION_DAYS - 1))" -print -delete)"
if [ -n "$DELETED" ]; then
    log "Gelöscht (älter als $RETENTION_DAYS Tage):"
    echo "$DELETED" | sed 's/^/    /'
fi

log "Backup abgeschlossen. Vorhandene Backups:"
ls -1t "$BACKUP_DIR" | grep -E '^at-book-(db|storage)-' | sed 's/^/    /'
