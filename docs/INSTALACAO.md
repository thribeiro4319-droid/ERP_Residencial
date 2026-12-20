# Instalação na VPS

Tempo estimado: 30 minutos. Tudo roda em Docker: o ERP (Apache + PHP 8.3), o banco (MariaDB 11.4), o WAHA (WhatsApp), o agendador e o Caddy (HTTPS automático).

## 1. O que contratar

- **VPS Linux** (Ubuntu 24.04 ou Debian 12/13), **2 vCPU, 4 GB de RAM, 40 GB de disco** no mínimo. O WAHA abre um navegador por baixo e é quem mais consome memória.
- **Um domínio ou subdomínio** (ex.: `erp.familiaribeiro.com.br`) com um registro **A** apontando para o IP da VPS.
- Portas **80 e 443** liberadas no firewall do provedor.

## 2. Preparar o servidor

```sh
# como root na VPS
curl -fsSL https://get.docker.com | sh
apt-get install -y git
git clone https://github.com/thribeiro4319-droid/ERP_Residencial.git /opt/erp
cd /opt/erp
```

O repositório é privado: o `git clone` vai pedir usuário e um token do GitHub (Settings › Developer settings › Personal access tokens, com permissão de leitura no repositório).

## 3. Configurar

```sh
cp .env.example .env
chmod 600 .env
nano .env
```

Preencha:

| Variável | Como gerar |
|---|---|
| `DOMINIO` | o domínio do passo 1 |
| `DB_SENHA`, `DB_SENHA_ROOT` | `openssl rand -base64 24` (uma para cada) |
| `WAHA_API_KEY`, `WAHA_HOOK_HMAC_KEY` | `openssl rand -hex 32` (uma para cada) |

Crie a **chave mestra** do cofre (ela criptografa certificados, senhas e chaves de API):

```sh
mkdir -p segredos && chmod 700 segredos
docker run --rm -v "$PWD":/app -w /app php:8.3-cli php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;' > segredos/chave_mestra
chmod 600 segredos/chave_mestra
```

> **Guarde uma cópia da chave mestra fora da VPS** (gerenciador de senhas da família, por exemplo). Sem ela, os certificados e as chaves guardadas não podem ser lidos, nem a partir de um backup.

## 4. Subir

```sh
docker compose up -d --build
docker compose ps          # todos "running"; app e db "healthy"
```

Na primeira subida o ERP cria as tabelas sozinho e copia as chaves do WAHA para o cofre.

## 5. Criar o administrador

```sh
docker compose exec app php bin/criar-admin.php
```

Informe nome, e-mail, CPF, WhatsApp (com DDD) e uma senha de no mínimo 10 caracteres com letras e números.

Abra `https://SEU_DOMINIO`, entre com o e-mail e a senha e **cadastre a verificação em duas etapas** escaneando o QR Code com o Google Authenticator, Microsoft Authenticator ou Authy.

## 6. Conectar o número do WhatsApp

1. Tenha em mãos o celular com o **número dedicado ao ERP** (com WhatsApp ou WhatsApp Business instalado).
2. No ERP: menu **WhatsApp** › **Conectar / gerar QR Code**.
3. No celular: WhatsApp › **Aparelhos conectados** › **Conectar aparelho**, e aponte para o QR Code da tela.
4. A situação muda para **WORKING**. Pronto.

O WAHA não fica exposto na internet: só o ERP fala com ele, pela rede interna do Docker.

## 7. Cadastrar a família

1. **Moradores**: cadastre cada pessoa com CPF e WhatsApp. Só números cadastrados aqui são aceitos pelo ERP.
2. **Usuários** (em Moradores › Usuários e acessos): crie o acesso de quem vai usar o painel e marque quais moradores cada um pode ver ou editar.
3. **Certificados**: importe o e-CPF A1 (.pfx) de cada morador que quer a busca automática de notas. A senha é digitada só nessa tela e fica criptografada.
4. **Configurações**: cole a chave da API da Anthropic (para ler fotos e PDFs) e revise as opções.

## 8. Backup automático

```sh
crontab -e
# adicione:
30 2 * * * cd /opt/erp && sh scripts/backup.sh /opt/backups >> /var/log/erp-backup.log 2>&1
```

Copie `/opt/backups` para fora da VPS periodicamente (veja [PRODUCAO.md](PRODUCAO.md)).

## Problemas comuns

| Sintoma | O que fazer |
|---|---|
| Site não abre / erro de certificado HTTPS | Confira se o DNS do domínio já aponta para a VPS e se as portas 80/443 estão abertas. Veja `docker compose logs caddy`. |
| Sessão do WhatsApp em `FAILED` | Clique em Conectar de novo. Veja `docker compose logs waha`. |
| Mensagem enviada e nada acontece | O número de quem mandou precisa estar cadastrado em Moradores. Veja o menu WhatsApp › Mensagens recebidas. |
| "Chave mestra não configurada" | O arquivo `segredos/chave_mestra` não existe ou está vazio. |
