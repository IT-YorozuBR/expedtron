#!/bin/bash
# Gera uma copia CONSISTENTE do ValidacaoPN.db para o in0112 buscar.
# Roda NO PROXMOX (172.16.190.143), via cron, a cada 15 min.
#
# O in0112 e Windows e nao aceita SSH, entao ele PUXA o arquivo
# (puxar_banco_proxmox.ps1). Este script so prepara o arquivo:
#   - copia via VACUUM INTO dentro do container (backup_db.php), sem parar o
#     sistema e sem copiar o arquivo no meio de uma escrita;
#   - grava em arquivo temporario e renomeia (o in0112 nunca baixa um
#     arquivo pela metade).

set -euo pipefail

# ======================= AJUSTE AQUI =======================
PROJ="/root/expedtron"          # pasta do docker-compose.yml
CONTAINER="expedtron"
# ===========================================================

LOG="/var/log/sync_db_proxmox.log"
LOCK="/tmp/sync_db_proxmox.lock"
SYNC_DIR_HOST="$PROJ/data/sync"
SYNC_DIR_CONT="/var/www/data/sync"
ARQ="ValidacaoPN_sync.db"

log() { echo "[$(date '+%Y-%m-%d %H:%M:%S')] $*" >> "$LOG"; }

exec 9>"$LOCK"
flock -n 9 || { log "Ja existe uma execucao em andamento, pulando."; exit 0; }

trap 'log "ERRO na linha $LINENO (codigo $?)"' ERR

mkdir -p "$SYNC_DIR_HOST"
docker exec "$CONTAINER" mkdir -p "$SYNC_DIR_CONT"

# gera em .tmp e renomeia
docker exec "$CONTAINER" php /var/www/html/backup_db.php "$SYNC_DIR_CONT/$ARQ.tmp" > /dev/null

TAM=$(stat -c %s "$SYNC_DIR_HOST/$ARQ.tmp")
if [ "$TAM" -lt 1000000 ]; then
    log "ERRO: copia gerada muito pequena ($TAM bytes), abortando."
    rm -f "$SYNC_DIR_HOST/$ARQ.tmp"
    exit 1
fi

mv -f "$SYNC_DIR_HOST/$ARQ.tmp" "$SYNC_DIR_HOST/$ARQ"
chmod 644 "$SYNC_DIR_HOST/$ARQ"

log "OK - copia pronta para o in0112: $SYNC_DIR_HOST/$ARQ ($TAM bytes)"
