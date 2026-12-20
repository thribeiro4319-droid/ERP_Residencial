#!/bin/sh
set -e
# Ajusta permissões do volume, aplica migrations e copia chaves do WAHA para o cofre.
mkdir -p "$ERP_STORAGE/documentos" "$ERP_STORAGE/logs"
chown -R www-data:www-data "$ERP_STORAGE"
# O Docker monta o segredo só para o root; o Apache roda como www-data.
if [ -n "$ERP_CHAVE_MESTRA_ARQUIVO" ] && [ -f "$ERP_CHAVE_MESTRA_ARQUIVO" ]; then
    mkdir -p /run/erp && chmod 0711 /run/erp
    install -o www-data -g www-data -m 0400 "$ERP_CHAVE_MESTRA_ARQUIVO" /run/erp/chave_mestra
    export ERP_CHAVE_MESTRA_ARQUIVO=/run/erp/chave_mestra
fi
if [ "${ERP_PAPEL:-web}" = "web" ]; then
    php bin/migrar.php
    php bin/sincronizar-segredos.php
fi
exec "$@"
