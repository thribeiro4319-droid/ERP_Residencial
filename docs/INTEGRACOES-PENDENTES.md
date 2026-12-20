# Integrações que dependem de credenciais externas

O código de cada integração está pronto e coberto por testes automatizados com respostas no formato oficial. **Nenhuma delas foi validada contra o serviço real**, porque isso exige credenciais e acesso que só existem na VPS da família. Pela regra do projeto, cada uma só conta como concluída depois da validação abaixo.

| # | Integração | O que falta | Quem providencia | Como validar |
|---|---|---|---|---|
| 1 | **VPS e domínio** | Contratar a VPS (2 vCPU, 4 GB) e apontar o DNS | Família | `https://SEU_DOMINIO` abre a tela de login com cadeado |
| 2 | **WhatsApp (WAHA)** | Número dedicado com WhatsApp ativo e celular em mãos para o QR Code | Família | Menu WhatsApp mostra **WORKING**; mandar um XML de teste e receber a resposta ✅ |
| 3 | **e-CPF A1 de cada morador** | Arquivo .pfx e senha, importados **pela tela Certificados** | Cada morador | Certificados mostra titular, CPF e validade corretos |
| 4 | **SEFAZ NFeDistribuicaoDFe (homologação)** | Item 3 + VPS no ar | — | Situação da busca mostra `cStat 137` ou `138`, sem erro de certificado |
| 5 | **SEFAZ (produção)** | Item 4 validado | Administrador troca o ambiente | Notas reais do CPF aparecem com origem SEFAZ |
| 6 | **NFS-e Nacional (ADN)** | Item 3. Confirmar que o ADN aceita consulta pelo e-CPF do **tomador** pessoa física | — | Situação da busca NFS-e sem erro; NFS-e de serviços tomados aparecem |
| 7 | **Leitura de fotos e PDFs (Claude)** | Chave da API da Anthropic (console.anthropic.com), colada em Configurações | Família | Mandar a foto de um cupom sem QR Code legível e receber ✅ com o valor certo |
| 8 | **Meta Cloud API (alternativa)** | Só se um dia trocar o WAHA pela API oficial: app na Meta, número verificado, token e segredo | Opcional | — |

## Observações

- **Item 6**: a documentação oficial do ADN para consulta por contribuinte (`GET /contribuintes/DFe/{NSU}`) é voltada a quem emite ou toma serviço com CNPJ. Se o ADN recusar o e-CPF de pessoa física, o ERP registra o erro, espera e tenta de novo mais tarde sem afetar o resto. Nesse caso basta desligar a NFS-e em Configurações e mandar as NFS-e pelo WhatsApp (XML ou PDF).
- **Item 2**: o WAHA usa o WhatsApp Web por baixo, não a API oficial da Meta. Use um número dedicado ao ERP, como combinado.
- **Item 7**: sem a chave, XML, link de QR Code e fotos com QR Code legível continuam funcionando. Só a leitura por IA (fotos sem QR, PDFs) fica parada e o lançamento vai para **Para conferir**.
- Nenhuma senha, certificado ou chave deve ser enviada por chat, e-mail ou WhatsApp. Tudo é cadastrado direto nas telas do ERP ou no `.env` da VPS.
