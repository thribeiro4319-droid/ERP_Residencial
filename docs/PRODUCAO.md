# Configuração de produção

## Componentes

| Serviço | Imagem | Função | Exposto na internet |
|---|---|---|---|
| `caddy` | caddy:2 | HTTPS automático (Let's Encrypt), redireciona HTTP → HTTPS | Sim (80/443) |
| `app` | erp-residencial (Dockerfile) | Telas e webhooks (Apache + PHP 8.3 com soap, gd, sodium, pdo_mysql) | Só via Caddy |
| `agendador` | erp-residencial | Fila do WhatsApp e confirmações (a cada minuto), busca fiscal (a cada hora), retenção, verificação da auditoria e aviso de certificados (diário, após 3h) | Não |
| `db` | mariadb:11.4 | Banco de dados | Não |
| `waha` | devlikeapro/waha | Sessão do WhatsApp do número do ERP | Não |

O webhook interno do WAHA (`/webhook/waha.php`) responde 404 para quem vem de fora: só é aceito pela rede do Docker e com assinatura HMAC-SHA512 válida.

## Segredos

| Segredo | Onde fica |
|---|---|
| Chave mestra do cofre | `segredos/chave_mestra` (Docker secret, permissão 600). Copiada na subida para `/run/erp` com leitura só do usuário do Apache. |
| Senhas do banco, chaves do WAHA | `.env` (permissão 600). As chaves do WAHA são copiadas para o cofre na subida. |
| Certificados A1 e suas senhas | Banco, criptografados com XChaCha20-Poly1305 (libsodium), cada um amarrado ao seu registro. |
| Chave da Anthropic e da Meta | Cofre (Configurações › Chaves e credenciais). Nunca aparecem de novo na tela. |
| Segredo da verificação em duas etapas | Banco, criptografado. |

Nada disso vai para o GitHub (`.gitignore`) nem para a imagem Docker (`.dockerignore`).

**Trocar a chave mestra** exige recifrar o cofre. Não troque sem necessidade. Se ela vazar: gere uma nova, reimporte os certificados e recadastre as chaves em Configurações.

## Homologação → produção (SEFAZ e NFS-e)

O ERP começa com `fiscal_ambiente = 2` (homologação). Nessa fase:

1. Importe o certificado de um morador e deixe a busca rodar por algumas horas (Certificados › Busca de notas fiscais mostra o último NSU e a situação).
2. A resposta esperada em homologação é `cStat 137` (nenhum documento) ou `138` (documentos encontrados). Erros de certificado ou de comunicação aparecem na coluna Situação e no registro (`docker compose logs agendador`).
3. Quando a comunicação estiver comprovada, vá em **Configurações** e troque o **Ambiente fiscal** para **Produção**. O NSU de produção é controlado separado do de homologação.
4. A **NFS-e Nacional** segue o mesmo ambiente: em homologação o ERP consulta a *produção restrita* do Ambiente Nacional (`adn.producaorestrita.nfse.gov.br`), em produção consulta `adn.nfse.gov.br`. Ela pode ser desligada em Configurações (opção NFS-e) se ainda não for usada.

A SEFAZ bloqueia por 1 hora quem consulta sem documentos novos (`cStat 137`) ou com consumo indevido (`656`). O ERP respeita essa espera sozinho e, a cada falha seguida, espera mais (5 minutos até 6 horas).

## Backup e restauração

`scripts/backup.sh` gera, por dia, o dump do banco e um pacote dos documentos originais, e mantém 30 dias.

Guarde fora da VPS: os backups, a **chave mestra** e o `.env`.

Restaurar numa VPS nova:

```sh
# depois dos passos 2 a 4 da instalação, com a MESMA chave mestra
gunzip -c banco_AAAA-MM-DD.sql.gz | docker compose exec -T db sh -c 'mariadb -uroot -p"$MARIADB_ROOT_PASSWORD" erp'
docker compose exec -T app tar -xzf - -C /var/www/erp < documentos_AAAA-MM-DD.tar.gz
docker compose exec app chown -R www-data:www-data storage
```

A sessão do WhatsApp não está no backup: basta conectar de novo pelo QR Code.

## Atualizar o ERP

```sh
cd /opt/erp
sh scripts/backup.sh /opt/backups
git pull
docker compose up -d --build
```

As migrations novas são aplicadas sozinhas na subida.

Depois de instalado e funcionando, **fixe a versão do WAHA** no `.env` (`WAHA_VERSAO`) para que uma atualização dele não mude o comportamento sem você saber.

## Retenção e LGPD

- Documentos fiscais originais são guardados sem alteração (somente leitura) por `retencao_anos` (padrão 5 anos, prazo fiscal) e depois apagados pelo agendador. Os lançamentos continuam.
- Moradores › **exportar dados** (LGPD) gera um arquivo com tudo que o ERP tem daquele morador.
- Toda ação relevante (login, alterações, importação de certificado, troca de chaves, exportação) entra na **Auditoria**, que é encadeada por hash. O agendador confere a cadeia todo dia.

## Monitoramento

```sh
docker compose ps
docker compose logs -f --tail=100 agendador
docker compose exec app sh -c 'tail -n 50 storage/logs/*.log'
```
