# ERP Residencial · Família Ribeiro

Sistema para controlar as receitas e despesas da casa, com lançamento automático pelo WhatsApp e busca das notas fiscais na SEFAZ e no Ambiente Nacional da NFS-e.

## O que ele faz

- **Moradores e usuários**: cada morador tem seus lançamentos. Um usuário só vê os moradores para os quais recebeu permissão (ver ou editar). Administrador vê tudo.
- **Acesso seguro**: senha forte, verificação em duas etapas (aplicativo autenticador) obrigatória, bloqueio após 5 erros, sessão expira em 30 minutos parados.
- **WhatsApp (WAHA)**: o morador manda XML, PDF, foto (JPG/PNG), link do QR Code ou comprovante para o número do ERP. O sistema lê, confere, classifica, lança e **responde no WhatsApp** com o que foi lançado.
- **Leitura**: XML é lido de forma exata. Link/QR Code da NFC-e consulta a página pública da SEFAZ. Foto e PDF são lidos com IA (Claude) quando o QR Code não basta.
- **Classificação automática** por CNPJ, por regras e por palavras-chave. Quando você corrige a categoria, ele aprende para a próxima vez.
- **Sem duplicidade**: a mesma nota (chave de acesso), o mesmo arquivo, ou a mesma compra (morador + data + valor + emitente) nunca entra duas vezes.
- **Certificados e-CPF A1** de cada morador, guardados criptografados, com aviso no WhatsApp 30, 15, 7 e 1 dia antes de vencer.
- **NF-e (SEFAZ, NFeDistribuicaoDFe)** e **NFS-e (Ambiente Nacional)**: busca de hora em hora, com controle de NSU separado por CPF e por serviço. Cancelamentos recebidos cancelam o lançamento.
- **Cartões, parcelas e pagamentos**: compra parcelada vira uma parcela por fatura, respeitando o dia de fechamento.
- **Painel e relatórios**: mês a mês, por categoria, comparativo de 6 meses e exportação CSV.
- **Auditoria** encadeada por hash (qualquer alteração no histórico é detectada), **LGPD** (exportação dos dados do morador) e **retenção** configurável dos documentos.

## Documentação

| Documento | Para quê |
|---|---|
| [docs/INSTALACAO.md](docs/INSTALACAO.md) | Subir o ERP numa VPS com Docker, passo a passo |
| [docs/PRODUCAO.md](docs/PRODUCAO.md) | Configuração de produção, backup, atualização, chave mestra, homologação → produção |
| [docs/MANUAL.md](docs/MANUAL.md) | Manual de uso para a família |
| [docs/TESTES.md](docs/TESTES.md) | Relatório de testes: o que foi testado e como |
| [docs/INTEGRACOES-PENDENTES.md](docs/INTEGRACOES-PENDENTES.md) | O que depende de credenciais externas para ser validado de verdade |

## Limites importantes

- A SEFAZ só distribui **NF-e modelo 55**, e só as do **CPF do próprio certificado**. Cada morador que quiser a busca automática precisa do seu e-CPF A1.
- **Cupons de mercado e farmácia (NFC-e, modelo 65)** não são distribuídos pela SEFAZ: entram pelo WhatsApp.
- O ERP começa em **homologação** (ambiente de teste da SEFAZ). Só troque para produção depois de validar, conforme [docs/PRODUCAO.md](docs/PRODUCAO.md).

## Estrutura

```
bin/          migrar, criar-admin, gerar-chave, agendador, sincronizar-segredos
database/     migrations SQL
docker/       Apache, PHP, OpenSSL, Caddy e entrypoint
public/       única pasta exposta: telas, webhooks, CSS/JS e logo
src/          Core, Auth, Cadastro, Documentos, Financeiro, Fiscal, WhatsApp, Web
tests/        Unit e Integracao (PHPUnit) com fixtures
scripts/      backup.sh
```

## Desenvolvimento

```sh
composer install
cp .env.example .env            # ajuste ERP_DB_DSN etc. para o seu MySQL local
vendor/bin/phpunit              # usa o banco erp_teste (veja phpunit.xml)
```
