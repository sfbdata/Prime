# Proteção das abas na troca de conta

Risco ALTO (identidade). Corrige um risco que já existe hoje: sair e entrar com outra conta numa aba, com outras abas
ainda abertas. O BlueJus continua com uma conta por vez no navegador; manter várias abertas foi estudado e o Samuel
decidiu não fazer (14/12/2026).

## O problema

O navegador tem uma sessão só. Se a pessoa entra com a conta 2 numa aba, as abas que ficaram abertas na conta 1
continuam na tela, com os dados da conta 1, mas passam a enviar como conta 2.

- Os tokens por sessão (`ajax` e os de cada ação) seguram parte disso.
- O token `submit` dos formulários do Symfony não segura: é "stateless" (`config/packages/csrf.yaml`) e vale pela
  origem do pedido. O formulário da conta 1 é aceito e gravado em nome da conta 2.

## A regra

A página diz de qual conta é. Todo envio dela leva essa informação, e o servidor recusa quando a conta da sessão é
outra.

| Envio | Como leva a conta |
|---|---|
| `fetch` e `XMLHttpRequest` da mesma origem, POST, PUT, PATCH e DELETE | cabeçalho `X-Conta-Da-Pagina` |
| formulário nativo POST da mesma origem (botão, `requestSubmit()` e `submit()`) | campo `_conta_da_pagina` |

`ContaDaPaginaListener` (kernel.request, prioridade 6: depois do firewall e da expiração, antes do filtro de escritório):

| Situação | Resposta |
|---|---|
| Sem a conta da página (aba de antes da publicação, rota que não usa o layout) | passa |
| Conta igual à da sessão | passa, e o campo sai do corpo antes do controller |
| Sem usuário na sessão | passa (o login e o 401 de sempre decidem) |
| Rota pública (`PUBLIC_ACCESS`), `_stateless`, ou método de leitura | passa |
| Conta diferente | 409, sem chegar ao controller |
| Conta diferente que ainda não aceitou os Termos ou não escolheu o escritório | vai para essas telas, como sempre: elas respondem antes, e também nada é gravado |

A recusa, por tipo de pedido (`PedidoDeNavegacao`):
- navegação: página 409 "Você trocou de conta", com o botão para o início;
- pedido de dados: 409 em JSON (a mensagem em `erro`, `mensagem`, `message` e `error`, e `codigo: conta_trocada`) e o cabeçalho `X-Conta-Trocada: 1`. O script
  da página vê o cabeçalho e mostra a faixa com o botão "Recarregar". A faixa não cobre a tela: a pessoa ainda copia o
  que escreveu.

## Onde o script entra

`_partials/_conta_da_pagina.html.twig`, só com usuário logado, nos layouts das telas de dentro que gravam:
`base.html.twig`, `layout_peticionar.html.twig`, `chat_ia/pagina.html.twig`, `termo/aceite.html.twig` (senão a conta 2
aceitaria os Termos pela tela da conta 1), `recurso/_layout_simples.html.twig` (autorização do conector de I.A.) e
`voto/assembleia/telao.html.twig`. Os mapas do Master ficam sem o parcial: lá o token é da sessão e já recusa.

Três telas tratavam todo 409 como coisa delas e ganharam a exceção do `conta_trocada`: o cartão de proposta do Chat I.A.
(dizia "Cancelado" e apagava os campos), os modelos do checklist da pasta (perguntava se queria substituir) e a correção
de pagamento no financeiro da pasta (recarregava a tela sozinha). Essas exceções não têm teste automático.

## Fila do Ponto sem internet

Nada muda. A fila já trata 409 como "retida": a batida fica guardada e volta a ser enviada quando a página for da
pessoa certa. O 409 desta regra cai no mesmo caminho.

## Fora

- Leitura (GET) na aba antiga: mostra dado da conta 2 na moldura da conta 1, mas não grava.
- Troca de escritório na mesma conta em outra aba: outro assunto, não coberto aqui.
- Aviso quando a conta 2 ainda não escolheu o escritório: o pedido de dados segue o redirecionamento e a tela não vê o 409.
  Nada é gravado; é o comportamento de antes.
- Rascunho guardado no navegador pela campanha do Comercial (Master): a chave não separa contas. Já era assim.
- `sendBeacon` das métricas: contagem agregada, sem autor.
- Páginas públicas, login, cadastro, convite e as APIs sem sessão.
- Sair (`/logout`) numa aba antiga: o firewall responde antes; sai a conta que está ativa.

O número da conta na página não é segredo nem autoriza nada: só recusa. Quem o altera só consegue recusar ou deixar
passar o próprio envio, com as permissões que já tem.
