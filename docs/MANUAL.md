# Manual de uso · ERP Residencial

## Entrar

1. Abra o endereço do ERP no navegador do computador ou do celular.
2. Digite e-mail e senha.
3. Digite o código de 6 dígitos do aplicativo autenticador.

Na primeira vez, o ERP mostra um QR Code para você cadastrar no aplicativo autenticador. Se ficar 30 minutos sem mexer, ele pede para entrar de novo.

## Lançar pelo WhatsApp

Mande para o **número do ERP**, do seu WhatsApp cadastrado:

| O que mandar | Exemplo |
|---|---|
| Foto do cupom | Foto nítida, com o QR Code aparecendo inteiro |
| Link do QR Code | Abra o QR Code com a câmera e compartilhe o link |
| XML da nota | O arquivo que a loja mandou por e-mail |
| PDF da nota ou do boleto pago | DANFE, comprovante de pagamento, recibo |
| Texto com a chave | Os 44 números da chave de acesso |

Em poucos segundos o ERP responde:

- ✅ **lançado**, com loja, valor, data, parcelas e categoria;
- ℹ️ **já estava lançado**: a mesma nota não entra duas vezes;
- ⚠️ **recebi, mas não consegui ler tudo**: o lançamento fica em **Para conferir** no painel.

Dica: para compra parcelada, escreva junto com a foto, por exemplo `3x no cartão`.

## Painel

- **Receitas, despesas e saldo** do mês. Use as setas para trocar o mês.
- **A pagar no mês**: parcelas e faturas que vencem no mês e ainda não foram pagas.
- **Para conferir**: lançamentos que precisam de um olhar seu (valor ou data não lidos).
- **Despesas por categoria** e **últimos lançamentos**.

## Lançamentos

- Clique em um lançamento para **editar** (valor, data, categoria, forma de pagamento, morador) ou ver o documento original.
- Ao **trocar a categoria**, o ERP aprende: a próxima compra daquele CNPJ já cai na categoria certa.
- **Cancelar** não apaga: o lançamento fica riscado e sai das contas. Notas canceladas pela loja na SEFAZ são canceladas sozinhas.
- **+ Novo** para lançar algo sem nota (ex.: salário, aluguel recebido, diarista).

## Cartões

Cadastre cada cartão com dia de fechamento e de vencimento. Compras parceladas viram uma parcela em cada fatura. Ao pagar a fatura, marque como paga na tela Cartões.

## Relatórios

Resumo do mês por categoria e por morador, comparativo dos últimos 6 meses e **exportar CSV** (abre no Excel ou Google Planilhas).

## Notas buscadas automaticamente

De hora em hora o ERP busca as **NF-e** emitidas para o CPF de cada morador que tem certificado e-CPF A1 importado, e as **NFS-e** (serviços) do Ambiente Nacional. Elas aparecem com origem **SEFAZ** ou **NFS-e**. Cupons de mercado e farmácia (NFC-e) não vêm por esse caminho: mande pelo WhatsApp.

## Para o administrador

| Tela | Para quê |
|---|---|
| Moradores | Cadastro, CPF, WhatsApp, autorização de busca fiscal, exportar dados (LGPD) |
| Usuários e acessos | Quem entra no ERP e quais moradores cada um vê ou edita |
| Certificados | Importar o e-CPF A1 de cada morador, ver validade e a situação da busca |
| WhatsApp | Conectar o número do ERP (QR Code), mensagens recebidas e respostas enviadas |
| Configurações | Ambiente fiscal, chaves das integrações, categorias, regras de classificação, retenção |
| Auditoria | Histórico de tudo que foi feito, com verificação de integridade |

**Nunca mande a senha nem o arquivo do certificado por WhatsApp, e-mail ou chat.** Importe só pela tela Certificados.
