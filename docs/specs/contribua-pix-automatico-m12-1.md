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

1. `POST /v3/customers` com nome do escritório, e-mail de quem assina, o CPF/CNPJ informado e `externalReference`
   `BJ<conta>`. Reaproveita só o cliente do mesmo escritório com o mesmo documento (`GET /customers?cpfCnpj&
   externalReference`): o mesmo CPF pagando por dois escritórios não divide nome e e-mail.
   Antes de criar a assinatura, `GET /subscriptions?externalReference=<referência do pedido>`: uma assinatura Pix viva
   do mesmo pedido é reaproveitada (repetição depois de timeout não cria segunda cobrança).
2. `POST /v3/subscriptions` com `customer`, `billingType: PIX`, `value`, `cycle: MONTHLY`, `nextDueDate: hoje`,
   `externalReference` (a mesma `BJ<conta>-<plano>-<id>` do cartão), `pixAutomaticAuthorizationMode: OPTIONAL`.
   Se a resposta vier com `billingType` diferente de `PIX` (aconteceu no sandbox: virou BOLETO por falta de chave Pix),
   a assinatura é apagada na hora (`DELETE`; se o DELETE falhar, o id sobe em `assinaturaNaoApagada` para o PR 2
   registrar e avisar o Master) e o usuário vê "O Pix recorrente está indisponível no momento. Use o
   cartão." Nada é cobrado.
3. A primeira cobrança da assinatura traz o **QR composto** (paga a primeira mensalidade e autoriza o débito
   automático): `GET /v3/subscriptions/{id}/payments` e `GET /v3/payments/{id}/pixQrCode` (`payload`, `encodedImage`).
4. Confirmação pelo que já existe: `PAYMENT_RECEIVED/CONFIRMED` com `payment.subscription` → `reconsultar` → `Ativa`.
5. Eventos novos `PIX_AUTOMATIC_RECURRING_AUTHORIZATION_{CREATED,ACTIVATED,CANCELLED,EXPIRED,REFUSED}`: alvo é
   `authorization.subscriptionId`; gravam a situação da autorização. Os de instrução
   (`PIX_AUTOMATIC_RECURRING_PAYMENT_INSTRUCTION_*`) e o de elegibilidade são ignorados (respondem 200, nada a fazer).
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
- `contribua_configuracao.pix_recorrente BOOLEAN DEFAULT true NOT NULL`: a chave do Master, ligada como no desenho
  (Q1). A trava do `billingType` protege se a conta não estiver liberada.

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

## 5. Decisões

- **Q1. Colunas e padrão da chave** (Samuel, 02/12): as três colunas aprovadas; a chave do Pix recorrente nasce
  **ligada**, como no desenho. Migration `Version20261202160000`.
- **Q2. Passo 2 com QR** (Coordenador, 02/12): aceito. O desenho diz "Enviamos o pedido de autorização"; o Asaas, por
  API, só autoriza por QR. A tela mostra o QR e "Copiar código Pix", com o texto "Leia o QR no aplicativo do seu banco:
  você paga a primeira mensalidade e autoriza as próximas." "Já autorizei no banco" e "Voltar" ficam. ⚠ na conferência.
- **Q3. Ampliação de GB com Pix** (Coordenador, 02/12): aceito. O valor sobe (o Asaas cancela a autorização), a próxima
  cobrança chega com nova oferta de autorização e o e-mail da ampliação avisa.
- **Q4. Coluna esquerda** (Coordenador, 02/12): com Pix escolhido, "Cobrança mensal por Pix" no lugar de "no cartão".
- **Q5. Pix abandonado** (Coordenador, 02/12, para o PR 3): quem deixou um Pix aguardando sem pagamento e pede outro
  plano não fica preso no "em confirmação". O Pix aguardando é cancelado no Asaas (DELETE) e trocado pelo novo, só
  depois de o Asaas confirmar que não há pagamento. Se o DELETE falhar, o novo não é criado (nada de cobrança dupla) e
  a tela mostra uma mensagem clara. No PR 2 continua o comportamento do cartão (barra com "em confirmação").
  Feito no PR 3: se a leitura depois do DELETE falhar, o pedido antigo fica Aguardando e o novo é barrado.
- **Q3, como ficou** (PR 3): o Contribua não tem e-mail de ampliação; o aviso vai no corpo do aviso ao primário (sino e
  Central), só para assinatura por Pix.
- **Q6. Métrica de conversão** (Coordenador, 02/12): o clique "Já autorizei no banco" não conta conversão (não prova
  pagamento). Lacuna com nome: a compra por Pix ainda não entra no `BJMetricas.conv`.
- **Q7. Tempo limite do Pix** (Samuel, 03/12, a partir do checkout do Asaas "Tempo limite para conclusão do pagamento"):
  o Pix recorrente vale 60 minutos, contados de `criada_em` do pedido (`AssinaturaDeEspaco::pixVenceEm()`, único lugar do
  prazo; `PrazoDoPix` só acrescenta o relógio injetado; no instante exato já venceu). O servidor decide, a tela só mostra:
  o passo do QR traz a contagem mm:ss com os segundos que o POST e o GET do QR devolvem (`segundosRestantes`), então reabrir
  continua a contagem. Ao zerar, a tela chama `POST /contribua/assinatura/{id}/pix/encerrar` (CSRF, só do próprio
  escritório, 404 nos demais, mesma trava por escritório do iniciar). `EncerramentoDoPix` é a lógica da Q5 extraída (reconsulta
  aplicada, cancelamento só sem pagamento, leitura depois do DELETE) e serve ao abandonado e ao vencido; pago nunca é
  cancelado por prazo. Resposta: `encerrado` ("O tempo para pagar acabou. Nada foi cobrado." e "Gerar outro QR"), `pago`
  (estado de pagamento que já existe), `no_prazo` (a contagem segue) ou `indefinido` (gateway sem resposta: a tela não afirma
  nada e pergunta de novo). Quem fechou a tela: `ConciliarAssinaturasUseCase` encerra os vencidos por pedido, e a falha de
  um não para os outros (roda de hora em hora, então o encerramento sem tela aberta leva até 60 minutos depois do prazo).
  Autorização Ativa no banco nunca vence por prazo: é conferida no pedido local e de novo depois da reconsulta, antes de
  qualquer cancelamento; a resposta é `autorizado` e a tela para a contagem e mostra o pagamento em confirmação (sem
  "Nada foi cobrado" nem outro QR). Quem pede OUTRO plano ou o cartão segue a Q5 (cancela). A conciliação usa
  `pg_try_advisory_lock`: com a trava do escritório ocupada pula o pedido para a próxima rodada. Pedir de novo o mesmo
  plano depois do prazo, com autorização Ativa, volta o mesmo pedido (sem outra cobrança).
  Pedir de novo com Pix vencido encerra e cria outro; dentro do prazo reaproveita o QR. O cartão não muda. O desenho v136 é
  omisso sobre a contagem: usa os componentes e as cores do próprio checkout. Acessibilidade: o relógio é `role="timer"` sem
  leitura por segundo; só dois avisos educados (5 minutos e 1 minuto).

## 6. Pendência do Samuel (fora do código)

Na produção, `GET /v3/pix/automatic/authorizations` já responde 200 e a conta tem chave Pix aleatória desde 25/11
(Coordenador, 02/12). Falta só conferir, depois do deploy, uma assinatura real por Pix (a trava do `billingType` protege
se a conta ainda não estiver liberada).

Documentação lida: docs.asaas.com/docs/pix-automatico, /docs/pix-automatico-implementacao,
/docs/oferta-automática-de-pix-automático-em-assinaturas-via-api, /docs/eventos-para-pix-automático,
/reference/criar-uma-autorizacao-pix-automatico, /reference/listar-autorizacoes-pix-automatico.
