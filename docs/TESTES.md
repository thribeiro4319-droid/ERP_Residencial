# Relatório de testes

Data: 20/12/2026 · PHP 8.3 · MariaDB · PHPUnit 12.5

## Resumo

| Tipo | Resultado |
|---|---|
| Testes automatizados (PHPUnit) | **51 testes, 236 verificações, todos passando** |
| Telas no navegador (Chromium) | Login, cadastro da verificação em duas etapas, painel, lançamentos, edição, relatórios, cartões, moradores, usuários, certificados, WhatsApp, configurações, auditoria e perfil: todas abrem sem erro e sem erro no console. Painel conferido também em tela de celular. |
| Pilha Docker completa | Banco, ERP, **WAHA real**, agendador e Caddy (HTTPS) no ar juntos; detalhes abaixo |
| Serviços externos reais (SEFAZ, ADN, WhatsApp, Anthropic) | **Não testados**: dependem de credenciais. Veja [INTEGRACOES-PENDENTES.md](INTEGRACOES-PENDENTES.md) |

Rodar: `vendor/bin/phpunit --testdox` (usa um banco separado `erp_teste`, que é apagado e recriado a cada execução).

## O que os testes automatizados cobrem

Os testes de integração rodam contra um banco MariaDB de verdade, com as migrations reais. Onde há um serviço externo, ele é substituído por um **dublê de teste identificado como tal no código**, que devolve respostas no formato dos documentos oficiais (XML da NF-e, retornos `cStat` da SEFAZ, JSON do ADN, webhook do WAHA). Nenhum dublê é usado fora dos testes.

### Fluxo ponta a ponta pelo WhatsApp
WhatsApp → recebimento → leitura (XML/QR/IA) → validação → classificação → lançamento → painel → confirmação no WhatsApp.

- XML enviado pelo WhatsApp do início ao fim, incluindo a resposta ✅ na fila de saída e o envio ao WAHA
- A mesma nota enviada duas vezes: não duplica e responde ℹ️
- Foto do cupom lida por IA
- Link do QR Code consultando a página da NFC-e (só sites da Fazenda)
- Número não cadastrado e assinatura HMAC inválida são recusados
- Grupos e mensagens enviadas pelo próprio número são ignorados
- Número oculto (`@lid`) convertido para o telefone
- Recuperação de falhas: erro no processamento e no envio da resposta voltam para a fila com espera crescente
- Legenda da foto (`3x no cartão`, `pix`) define parcelas e forma de pagamento
- Conexão da sessão do WAHA com webhook assinado e QR Code
- Meta Cloud API como provedor alternativo

### Fiscal
- Certificado guardado criptografado; recusado com senha errada ou CPF de outro morador
- NF-e: sincronização por NSU, resumo + XML completo, cancelamento por evento, espera de 1 hora (`137`/`656`)
- Falha de conexão guarda a posição do NSU e agenda nova tentativa
- NSU independente por morador e por serviço
- NFS-e Nacional: despesa (tomador), receita (prestador), cancelamento e erro do servidor com nova tentativa

### Financeiro
- Sem duplicidade por chave, por arquivo e por compra sem chave
- Resumo da SEFAZ completado depois pela foto
- Classificação por palavra, por concessionária (sem falso positivo) e aprendizado com a correção
- Parcelas no cartão respeitando o fechamento da fatura
- Resumo mensal e comparativo
- Retenção apaga só documentos vencidos

### Segurança
- Cofre criptografa e detecta adulteração
- Senha fraca recusada
- Login com verificação em duas etapas, código não reutilizável e bloqueio após erros
- Sem acesso cruzado entre moradores sem autorização
- Auditoria encadeada detecta adulteração

## Teste da pilha Docker

Feito com `docker compose up` e o `docker-compose.yml` do projeto:

| Verificação | Resultado |
|---|---|
| Migrations aplicadas na subida e chaves do WAHA copiadas para o cofre | OK |
| `https://localhost` pelo Caddy: login abre; HTTP redireciona para HTTPS | OK |
| `/webhook/waha.php` acessado de fora | 404 (bloqueado), como esperado |
| Webhook interno com assinatura HMAC válida | 200, mensagem processada |
| Webhook interno com assinatura inválida | 401 |
| Resposta ao morador enviada para o WAHA real | O WAHA respondeu e, sem sessão conectada, o envio ficou na fila com nova tentativa agendada, como esperado |
| Botão **Conectar** na tela WhatsApp | Sessão criada no WAHA real com o webhook `http://app/webhook/waha.php`, evento `message` e chave HMAC |
| WAHA sem a chave da API | 401 |
| QR Code do WhatsApp | **Não testado**: o ambiente de teste não tem acesso a web.whatsapp.com. Na VPS ele aparece na tela WhatsApp. |

Limitação deste teste: o ambiente usado não tinha acesso aos repositórios de pacotes do Debian, então a imagem foi montada com uma variação do Dockerfile sem as extensões `gd` (leitura de QR Code em foto) e `zip`. O `Dockerfile` do projeto instala todas; a primeira montagem na VPS é o teste final dele.

## O que ainda precisa ser comprovado na VPS

Veja [INTEGRACOES-PENDENTES.md](INTEGRACOES-PENDENTES.md): WhatsApp com QR Code e mensagem real, SEFAZ em homologação e depois produção, NFS-e Nacional e leitura por IA com a chave da Anthropic.
