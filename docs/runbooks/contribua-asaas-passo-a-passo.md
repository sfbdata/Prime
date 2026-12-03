# Asaas: o que o dono faz no painel (Contribua, C3a)

Para: o dono do BlueJus. São três tarefas no site do Asaas: a conta de testes (sandbox), a nota fiscal e o
aviso de pagamento (webhook). Nenhuma delas pede código. Quando terminar, mande para a sessão do Contribua
só o que está marcado com **➜ Enviar**, pelo canal seguro que vocês já usam para segredos (nunca no chat do
GitHub nem no WhatsApp).

> Os nomes dos menus vêm da documentação e da Central de Ajuda do Asaas (outubro de 2026). Se algum botão
> estiver com outro nome na sua tela, procure o mais parecido no mesmo menu e me avise para eu corrigir aqui.

## 1. Conta de testes (sandbox) e chave de API

1. Abra **https://sandbox.asaas.com** no computador (não no aplicativo do celular).
2. Clique em **Criar conta** e faça o cadastro normal. A conta de testes é separada da conta real:
   precisa criar mesmo que já tenha conta no Asaas.
3. Entre com o usuário **administrador** (só ele vê o menu de integrações).
4. Clique no **ícone do usuário**, no canto superior direito, e depois em **Integrações**.
5. Clique em **Chave de API** e depois em **Gerar nova chave de API**.
6. A chave aparece **uma vez só**. Copie na hora.
   **➜ Enviar:** a chave de API do sandbox.

## 2. Nota fiscal de serviço (NFS-e) automática

É o que permite a garantia "Nota fiscal enviada por e-mail todo mês" da tela. Faça primeiro no sandbox
(para testarmos) e, depois, repita na conta real.

1. No menu lateral, clique em **Notas Fiscais**.
2. Clique em **Configurações**.
3. Preencha as **informações fiscais** da empresa que emite a nota. Desde 01/11/2026 toda empresa do
   Simples Nacional emite pelo **Portal Nacional da NFS-e** (no lugar do emissor da prefeitura do DF).
   Tenha em mãos, com o contador:
   - a **inscrição municipal** da BlueJus Gestão e Tecnologia LTDA (Brasília/DF) e o **regime tributário**
     (Simples Nacional);
   - a **credencial de acesso**, em **Notas Fiscais > Configurações > Dados de Acesso**, de um destes dois
     tipos: o **certificado digital e-CNPJ A1** (arquivo `.pfx` ou `.p12`, com a senha; é o que o Asaas
     recomenda) ou o **CNPJ e a senha do Portal Nacional**. O login gov.br por CPF **não serve**.
4. Em **Notas Fiscais > Configurações > Serviços**, cadastre o serviço da assinatura, com os valores já
   decididos:
   - serviço **01.05.01** (licenciamento ou cessão de direito de uso de programa de computação);
   - **NBS 1.1103.22.00** e **código nacional 010501** (6 dígitos, sem pontos);
   - **retenções zeradas** (ISS, PIS, COFINS, CSLL, INSS e IR) e regime **Simples Nacional**;
   - marque este serviço como **padrão**.
5. **➜ Enviar:** o sistema usa estas variáveis para ligar a nota automática em cada assinatura:

   | Variável | Valor decidido |
   |---|---|
   | `CONTRIBUA_ASAAS_NFSE_CODIGO_SERVICO` | `01.05.01` (com pontos) |
   | `CONTRIBUA_ASAAS_NFSE_DESCRICAO_SERVICO` | descrição do serviço, como cadastrada |
   | `CONTRIBUA_ASAAS_NFSE_NBS` | `1.1103.22.00` (vai em `taxes.nbsCode`; vazia, não vai) |
   | `CONTRIBUA_ASAAS_NFSE_CODIGO_NACIONAL` | `010501` (vai em `taxes.federalServiceTaxCode`; vazia, não vai) |
   | `CONTRIBUA_ASAAS_NFSE_ISS` | alíquota de ISS (ver ponto a confirmar abaixo) |
   | `CONTRIBUA_ASAAS_NFSE_PIS`, `_COFINS`, `_CSLL`, `_INSS`, `_IR` | `0` |

   **Pontos a confirmar:**
   - **Complemento municipal do DF:** o município pode exigir o código com complemento
     (`01.05.01.xxx`). Se o Asaas recusar `01.05.01`, pedir o complemento ao contador.
   - **Alíquota de ISS no Simples:** a contabilidade informou 2%. Confirmar se esse é o valor a informar
     na nota do Simples.
   - **Zero em PIS, COFINS e CSLL:** a documentação do Asaas diz que esses campos "não são permitidos para
     optantes do Simples", sem dizer se `0` é aceito. O sistema continua enviando `0` nesses campos (e em
     INSS e IR). Só o teste real no sandbox resolve: se o Asaas recusar, é preciso tirá-los do corpo.
   - **NBS e código nacional:** sem `_NBS` e `_CODIGO_NACIONAL` no ambiente, nada quebra, mas a nota sai sem
     esses dois códigos. Preencha as duas antes de ligar a nota automática.

## 3. Aviso de pagamento (webhook)

É por aqui que o Asaas avisa o BlueJus que um escritório pagou, e o espaço é liberado na hora.

1. Clique no **ícone do usuário** > **Integrações** > **Webhooks**.
2. Clique em **Criar Webhook** e preencha:
   - **Nome:** `BlueJus Contribua`
   - **URL:** `https://bluejus.com.br/api/webhooks/asaas` (no sandbox, eu passo a URL de testes antes)
   - **E-mail:** o seu, para receber aviso se o envio falhar
   - **Versão da API:** a mais recente oferecida (v3)
   - **Token de autenticação:** deixe o Asaas gerar, ou cole um texto longo e aleatório (de 32 a 255
     caracteres, sem espaços)
   - **Fila de sincronização:** ativada · **Status:** ativado · **Tipo de envio:** sequencial
3. Na lista de **eventos**, marque só estes 18 (são os que o `GatewayAsaas` trata, mais os 2 da nota):
   - **Checkouts:** `CHECKOUT_PAID`, `CHECKOUT_CANCELED`, `CHECKOUT_EXPIRED`
   - **Assinaturas:** `SUBSCRIPTION_CREATED`, `SUBSCRIPTION_UPDATED`, `SUBSCRIPTION_INACTIVATED`, `SUBSCRIPTION_DELETED`
   - **Cobranças:** `PAYMENT_CONFIRMED`, `PAYMENT_RECEIVED`, `PAYMENT_OVERDUE`, `PAYMENT_REFUNDED`,
     `PAYMENT_CREDIT_CARD_CAPTURE_REFUSED`, `PAYMENT_DELETED`, `PAYMENT_RESTORED`,
     `PAYMENT_CHARGEBACK_REQUESTED`, `PAYMENT_REFUND_IN_PROGRESS`
   - **Notas fiscais:** `INVOICE_AUTHORIZED`, `INVOICE_ERROR`

   Nos outros grupos (Transferências, Pague contas, Antecipações e os demais), não marque nada.
   Não mande print desta tela: o token aparece nela.
4. Clique em **Salvar**. O token aparece **uma vez só**.
   **➜ Enviar:** o token de autenticação do webhook.

## 4. Depois do teste, a conta real

Repita os itens 1 a 3 em **https://www.asaas.com** (conta real), com a URL de produção do item 3. A
chave de API e o token da conta real são **segredos de produção**: vão direto para o servidor, pela
pessoa que faz o deploy, e nunca para o repositório.

## Fontes

- Chaves de API: https://docs.asaas.com/docs/chaves-de-api · Sandbox: https://docs.asaas.com/docs/sandbox
- Notas fiscais: https://central.ajuda.asaas.com/hc/pt-br/articles/32088045850779-Como-emitir-notas-fiscais ·
  https://docs.asaas.com/docs/faq-de-notas-fiscais
- Webhooks pelo painel: https://docs.asaas.com/docs/criar-novo-webhook-pela-aplicacao-web
