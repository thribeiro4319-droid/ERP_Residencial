# ERP Residencial · Família Ribeiro

Sistema simples para controlar os custos da casa.

- **Painel mensal** com total, gastos por categoria e lista de lançamentos.
- **WhatsApp**: mande para o número do sistema a foto do cupom, o PDF/XML da nota, o link do QR Code ou a chave de acesso. O lançamento é criado sozinho.
- **SEFAZ**: de hora em hora, o sistema busca com o certificado **e-CPF A1** as NF-e emitidas contra o seu CPF e lança as novas.
- Tudo que não deu para ler por completo aparece como **"conferir"** no painel.

> A SEFAZ só distribui **NF-e (modelo 55)**: compras online, lojas e serviços que emitem nota com CPF.
> **Cupons de mercado e farmácia (NFC-e, modelo 65)** não vêm por esse serviço. Eles entram pelo WhatsApp.

## Como cada envio é lido

| O que você manda | Como o sistema lê |
|---|---|
| XML da nota | Leitura exata do arquivo (itens, valor, emitente) |
| Link do QR Code ou texto com o link | Consulta a página pública da NFC-e na SEFAZ do estado |
| Foto do cupom | 1º tenta o QR Code; se faltar algo, lê a foto com IA (Claude) |
| PDF da nota (DANFE) | Leitura com IA (Claude) |
| Só a chave de 44 dígitos | NF-e: consulta na SEFAZ com o certificado; NFC-e: fica para conferir |

Notas repetidas (mesma chave de acesso) não são lançadas duas vezes: o segundo envio só completa os dados que faltavam.

## Estrutura

```
config/        config.example.php (copie para config.php no servidor)
cron/          sefaz.php (busca de notas) e fila.php (reprocessa WhatsApp)
public/        única pasta acessível pela web: painel e webhook.php
sql/           schema.sql (estrutura do banco)
src/           código do sistema
storage/       arquivos recebidos, logs e o certificado (fora da web)
```

## Instalação no cPanel

1. **PHP**: em *Select PHP Version*, escolha PHP 8.1 ou mais novo e ative as extensões `soap`, `curl`, `openssl`, `gd`, `pdo_mysql`, `dom`, `zlib`.
2. **Banco**: em *MySQL Databases*, crie um banco e um usuário com todas as permissões. No *phpMyAdmin*, importe `sql/schema.sql`.
3. **Código**: em *Git Version Control*, clone `https://github.com/thribeiro4319-droid/ERP_Residencial.git` para `/home/SEU_USUARIO/erp` (fora de `public_html`).
4. **Dependências**: no *Terminal* do cPanel:
   ```
   cd ~/erp && composer install --no-dev
   ```
5. **Domínio**: em *Domains*, crie um subdomínio (ex.: `erp.seudominio.com.br`) com a raiz em `/home/SEU_USUARIO/erp/public`. Ative o SSL (*SSL/TLS Status* → AutoSSL). A Meta exige HTTPS.
6. **Configuração**: copie `config/config.example.php` para `config/config.php` pelo *Gerenciador de Arquivos* e preencha. Para gerar a senha de acesso ao painel:
   ```
   php -r "echo password_hash('SUA_SENHA', PASSWORD_DEFAULT);"
   ```
7. **Certificado A1**: envie o arquivo `.pfx` pelo *Gerenciador de Arquivos* para `~/erp/storage/certificado/certificado.pfx` e coloque a senha em `config.php`, campo `certificado_senha`. **Não mande o certificado nem a senha por chat ou e-mail.**
8. **Cron Jobs** (menu *Cron Jobs*):
   ```
   0 * * * *     php /home/SEU_USUARIO/erp/cron/sefaz.php
   */10 * * * *  php /home/SEU_USUARIO/erp/cron/fila.php
   ```
   A SEFAZ bloqueia por 1 hora quem consulta demais; o sistema já respeita esse limite.

## WhatsApp Cloud API (Meta)

1. Use um **número exclusivo** (chip novo ou fixo). Ele **não pode** estar ativo no aplicativo do WhatsApp.
2. Em [developers.facebook.com](https://developers.facebook.com), crie um app do tipo *Business* e adicione o produto **WhatsApp**. Cadastre e verifique o número.
3. Em *WhatsApp → Configuração → Webhook*:
   - URL de callback: `https://erp.seudominio.com.br/webhook.php`
   - Token de verificação: o mesmo texto de `verify_token` no `config.php`
   - Assine o campo **messages**.
4. Gere um **token permanente** (Configurações do negócio → Usuários do sistema) com a permissão `whatsapp_business_messaging` e coloque em `access_token`. A *Chave secreta do app* (Configurações → Básico) vai em `app_secret`.
5. Em `remetentes_permitidos`, coloque os números da família (ex.: `5511999999999`). Mensagens de outros números são ignoradas.

Receber mensagens na Cloud API é gratuito. O sistema não envia nenhuma mensagem.

## Leitura por IA (opcional)

Para ler fotos sem QR Code legível e PDFs, crie uma chave em [console.anthropic.com](https://console.anthropic.com) e coloque em `ia.anthropic_api_key`. Sem a chave, esses envios entram como "conferir" e você completa no painel.

## Problemas comuns

- **"Certificado A1: não configurado"** no painel: confira o caminho do `.pfx`, a senha e o CPF em `config.php`. Veja `storage/logs/sefaz.log`.
- **Erro ao abrir o certificado** em servidores com OpenSSL 3: certificados antigos usam criptografia "legacy". No *Terminal* do cPanel, converta (o comando pede a senha, digite no terminal):
  ```
  cd ~/erp/storage/certificado
  openssl pkcs12 -legacy -in certificado.pfx -nodes -out tmp.pem
  openssl pkcs12 -export -in tmp.pem -out certificado.pfx && rm tmp.pem
  ```
- **Mensagens não chegam**: veja a página *WhatsApp* do painel e `storage/logs/whatsapp.log`. Confira se o webhook está com o campo `messages` assinado.
