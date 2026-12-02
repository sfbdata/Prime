# Contribua: Pix Automático na assinatura de espaço (M12.1 + M11.2)

Pedido do Farlei (02/12/2026), frente aberta pelo Coordenador. Risco MÉDIO (dinheiro, sem identidade User/Tenant). Desenho:
`docs/design/contribua-v136-02-12-26/08 - Contribua -  VS 03.11.26.dc.html` (checkout: `coMeios`, `coPix`, `coPixIni`,
`coPixAg`) e `05 - Perfis 1.2 - VS 03.11.26.dc.html` (Financeiro > Pagamentos e atalhos, linha "Pix recorrente").
Base: `bluejus-coordenacao/investigacao-0212-site-ponto-pix.md` e a documentação do Asaas (links no fim).

Regra do Samuel (02/12): nada que existe sai. O cartão (Checkout RECURRENT do Asaas, `GatewayAsaas::iniciar`) fica
como está; o Pix é um segundo caminho ao lado dele.

## 1. O que o desenho pede

| Desenho | Onde |
|---|---|
| Rádio "Forma de pagamento": **Pix recorrente** ("Cobrança mensal por Pix", `bi-qr-code`) acima de **Cartão de crédito** ("Cobrança mensal no cartão", `bi-credit-card`); o Pix só aparece com a chave do Master ligada | `_checkout.html.twig`, `contribua-checkout.js` |
| Pix, passo 1: texto "Você autoriza uma única vez no aplicativo do seu banco e a mensalidade passa a ser debitada por Pix todo mês, sem cartão. Para parar, cancele em Meu Perfil ou no próprio banco." + campo **CPF/CNPJ DO PAGADOR** (11 ou 14 dígitos; erro "Informe o CPF ou CNPJ do pagador.") + botão "Autorizar Pix de R$ X/mês" | idem |
| Pix, passo 2: "Autorize no aplicativo do seu banco", botões **Já autorizei no banco** e **Voltar** | idem |
| Rodapé do Pix: "O Pix recorrente é autorizado no seu banco. O BlueJus não recebe senha nem dados da sua conta." | idem |
| Sucesso: o mesmo "Pagamento enviado" do cartão | idem |
| Master, "Compra de espaço": linha **Pix recorrente** com chave ("O usuário autoriza uma vez no banco e a mensalidade é debitada por Pix todo mês. Aparece acima do cartão."), acima da linha fixa "Cartão de crédito · Sempre ativo"; trocar grava na trilha ("Pagamento do espaço: Pix recorrente ativado/desativado") | `master/_financeiro.html.twig` |

## 2. Como o Asaas faz (jornada 4, "oferta automática em assinaturas")

1. `POST /v3/customers` com nome do escritório, e-mail de quem assina e o CPF/CNPJ informado (reaproveita o cliente
   de uma assinatura anterior do mesmo escritório com o mesmo documento).
2. `POST /v3/subscriptions` com `customer`, `billingType: PIX`, `value`, `cycle: MONTHLY`, `nextDueDate: hoje`,
   `externalReference` (a mesma `BJ<conta>-<plano>-<id>` do cartão), `pixAutomaticAuthorizationMode: OPTIONAL`.
   Se a resposta vier com `billingType` diferente de `PIX` (aconteceu no sandbox: virou BOLETO por falta de chave Pix),
   a assinatura é apagada na hora (`DELETE`) e o usuário vê "O Pix recorrente está indisponível no momento. Use o
   cartão." Nada é cobrado.
3. A primeira cobrança da assinatura traz o **QR composto** (paga a primeira mensalidade e autoriza o débito
   automático): `GET /v3/subscriptions/{id}/payments` e `GET /v3/payments/{id}/pixQrCode` (`payload`, `encodedImage`).
4. Confirmação pelo que já existe: `PAYMENT_RECEIVED/CONFIRMED` com `payment.subscription` → `reconsultar` → `Ativa`.
5. Eventos novos `PIX_AUTOMATIC_RECURRING_AUTHORIZATION_{CREATED,ACTIVATED,CANCELLED,EXPIRED,REFUSED}`: alvo é
   `authorization.subscriptionId`; gravam a situação da autorização. Os de instrução
   (`PIX_AUTOMATIC_RECURRING_PAYMENT_INSTRUCTION_*`) e o de elegibilidade só são registrados (idempotência pelo `id`).
6. Se a pessoa pagar sem autorizar, ou cancelar a autorização no banco, a assinatura continua e as próximas cobranças
   chegam como Pix comum (o Asaas manda por e-mail e repete a oferta de autorização). A situação da assinatura não muda.

Por que não a jornada 3 (`POST /v3/pix/automatic/authorizations` com `immediateQrCode`): no modo `SUBSCRIPTION` a
documentação não diz como ligar à assinatura, e no `MANUAL` o BlueJus teria de criar cada cobrança de 2 a 10 dias
úteis antes. A jornada 4 mantém a assinatura no Asaas, e toda a conciliação, a nota fiscal (`invoiceSettings`), o
cancelamento e a carência que o cartão já usa servem sem mudança.

## 3. Dados (precisa de colunas: decisão do Samuel)

Uma migration:

- `contribua_assinatura.forma_de_pagamento VARCHAR(10) DEFAULT 'cartao' NOT NULL` (`cartao`, `pix`). As existentes
  ficam `cartao`.
- `contribua_assinatura.autorizacao_pix VARCHAR(12) NULL` (`criada`, `ativa`, `cancelada`, `recusada`, `expirada`),
  nula no cartão. Serve para Meu Perfil e para o Master saberem se o débito é automático.
- `contribua_configuracao.pix_recorrente BOOLEAN DEFAULT false NOT NULL`: a chave do Master. O desenho nasce ligado;
  a proposta é nascer **desligada** até o gerente do Asaas habilitar o Pix Automático e a chave Pix estar cadastrada
  (sem isso a assinatura vira boleto). Ver Q1.

O QR não é guardado: é pedido ao Asaas quando a tela precisa (o `encodedImage` vale enquanto a cobrança está aberta).

## 4. PRs

1. **Gateway e dados**: migration, enum `FormaDePagamentoDoEspaco`, capacidade opcional `AssinaPorPix` (como
   `EmiteNotaFiscalDaAssinatura`) no `GatewayAsaas` e no `GatewayFalso`, leitura dos eventos `PIX_AUTOMATIC_*`,
   trava do `billingType`. Testes com `ApiAsaasFalsa` (o sandbox dá 403; nada de chamada real).
2. **Tela e Master**: rádio e passos do Pix no checkout (`IniciarAssinaturaUseCase` recebe a forma; resposta
   `modo: pix` com o QR), `GET /contribua/assinatura/{id}/pix` para reabrir o QR, chave "Pix recorrente" no Master
   com trilha, textos no catálogo (pt_BR e en), conferência ✓/✗.
3. **Depois da assinatura**: Meu Perfil e o Master mostram "Pix recorrente" e a situação da autorização; ampliação
   de GB numa assinatura por Pix (ver Q3); `mudancas/` com o efeito para o cliente.

O cartão não muda em nenhum dos três; a suíte do cartão (`GatewayAsaasTest`, `AssinaturaDeEspacoFluxoTest`) roda sem
alteração de expectativa.

## 5. Perguntas antes de codar (uma por vez ao Samuel)

- **Q1. Colunas**: as três da seção 3. E a chave do Pix nasce desligada (proposta) ou ligada (desenho)?
- **Q2. Desvio do desenho no passo 2**: o desenho diz "Enviamos o pedido de autorização" (aviso que chega sozinho no
  banco). O Asaas, por API, autoriza por **QR**: a tela precisa mostrar o QR e "Copiar código Pix", com o texto
  "Leia o QR no aplicativo do seu banco: você paga a primeira mensalidade e autoriza as próximas." "Já autorizei no
  banco" e "Voltar" ficam. Proposta: aceitar o desvio.
- **Q3. Ampliação de GB com Pix**: mudar o valor de uma assinatura com autorização ativa cancela a autorização no
  Asaas. Proposta: na ampliação, o valor sobe e a próxima cobrança chega com nova oferta de autorização; a pessoa é
  avisada no e-mail da ampliação. Alternativa: com Pix, a ampliação automática fica desligada.
- **Q4. Texto fixo da coluna esquerda** ("Cobrança mensal no cartão..."): com Pix escolhido, trocar "no cartão" por
  "por Pix". O desenho deixa fixo. Proposta: trocar.

## 6. Pendência do Samuel (fora do código)

Pedir ao gerente do Asaas a habilitação do Pix Automático na produção e cadastrar a chave Pix (CNPJ) na conta. Sem
isso a chave do Master fica desligada.

Documentação lida: docs.asaas.com/docs/pix-automatico, /docs/pix-automatico-implementacao,
/docs/oferta-automática-de-pix-automático-em-assinaturas-via-api, /docs/eventos-para-pix-automático,
/reference/criar-uma-autorizacao-pix-automatico, /reference/listar-autorizacoes-pix-automatico.
