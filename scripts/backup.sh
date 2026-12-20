#!/bin/sh
# Backup diário do ERP: banco + documentos fiscais originais.
# Uso (na pasta do projeto): sh scripts/backup.sh /caminho/dos/backups
# Agende no cron da VPS:  30 2 * * * cd /opt/erp && sh scripts/backup.sh /opt/backups >> /var/log/erp-backup.log 2>&1
set -eu
DESTINO="${1:-./backups}"
DATA="$(date +%Y-%m-%d_%H%M)"
mkdir -p "$DESTINO"
chmod 700 "$DESTINO"
. ./.env
docker compose exec -T db mariadb-dump -uroot -p"$DB_SENHA_ROOT" --single-transaction --routines "${DB_NOME:-erp}" | gzip > "$DESTINO/banco_$DATA.sql.gz"
docker compose exec -T app tar -czf - -C /var/www/erp storage/documentos > "$DESTINO/documentos_$DATA.tar.gz"
# Mantém 30 dias
find "$DESTINO" -name 'banco_*.sql.gz' -mtime +30 -delete
find "$DESTINO" -name 'documentos_*.tar.gz' -mtime +30 -delete
echo "$DATA backup concluído em $DESTINO"
