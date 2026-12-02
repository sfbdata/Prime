# Conferência ✓/✗: Pix recorrente no checkout e chave do Master (PR 2 do M12.1)

Desenho: `08 - Contribua -  VS 03.11.26.dc.html` (checkout, coMeios/coPixIni/coPixAg) e `05 - Perfis 1.2` (chave
`pixRec` do Master). Tela: `app/templates/contribua/_checkout.html.twig`, `app/public/css/contribua-checkout.css`,
`app/public/js/contribua-checkout.js`, `app/templates/master/_financeiro.html.twig`. Conferência por subagente
somente leitura, valores do CSS do desenho contra o CSS da tela. Spec: `docs/specs/contribua-pix-automatico-m12-1.md`.

| # | Item | Desenho | Tela | ✓/✗ |
|---|---|---|---|---|
| 1 | Grupo de rádios | `role=radiogroup`, "Forma de pagamento", coluna, gap 6px | `.co-meios`, idem | ✓ |
| 2 | Ordem | Pix, depois cartão | idem | ✓ |
| 3 | Escolhido ao abrir | cartão | cartão (`aria-checked`, `abrir()`) | ✓ |
| 4 | Rádio: caixa | min-h 40, padding 6/12, borda 1px, raio 4, 13.5 bold | `.co-meio-op` idem | ✓ |
| 5 | Rádio: cores | on #f2f8fc/#0a6fa0; off #fff/#d3dde4/#34505f | idem | ✓ |
| 6 | Bolinha | 14x14; on 4px #0a6fa0; off 1.5px #9fb0bb | `.co-meio-bola` idem | ✓ |
| 7 | Ícones | `bi-qr-code`, `bi-credit-card` | idem | ✓ |
| 8 | Rótulos | "Pix recorrente"/"Cobrança mensal por Pix"; "Cartão de crédito"/"Cobrança mensal no cartão" | idem | ✓ |
| 9 | Descrição | 11.5px #5b7383, nowrap, ellipsis | idem | ✓ |
| 10 | Passo 1, aviso azul | #f2f8fc, borda #cfe3f0, raio 4, 13px; texto "Você autoriza uma única vez…" | idem | ✓ |
| 11 | Passo 1, campo | "CPF/CNPJ DO PAGADOR", input h40, placeholder "do titular da conta", numérico | idem | ✓ |
| 12 | Passo 1 some no passo 2 | `pix && !coPixAg` | `passo !== 1` esconde | ✓ |
| 13 | Passo 2, caixa | borda 1px dashed #b9c8d2, raio 4, padding 16/12 | `.co-pix-ag` idem | ✓ |
| 14 | Passo 2, ícone `bi-phone` | existe | QR no lugar | ⚠ aprovado (Q2) |
| 15 | Passo 2, título | "Autorize no aplicativo do seu banco", 14.5 bold | idem | ✓ |
| 16 | Passo 2, texto | "Enviamos o pedido de autorização…" | "Leia o QR no aplicativo do seu banco: você paga a primeira mensalidade de R$ X e autoriza as próximas." | ⚠ aprovado (Q2) |
| 17 | QR 176x176 e "Copiar código Pix" | não existem | estilo do "Voltar" do desenho | ⚠ aprovado (Q2) |
| 18 | Botões do passo 2 | flex, gap 8, centro, mt 10 | idem | ✓ |
| 19 | "Já autorizei no banco" | h36, #1e7b45, branco, 13.5 bold | idem | ✓ |
| 20 | "Voltar" | h36, borda #c9d6df, #fff, #34505f | idem | ✓ |
| 21 | Frase "Demonstração de tela…" | existe | ausente (é do protótipo) | ⚠ aprovado (Q2) |
| 22 | Botão principal | h44, raio 3, #1e7b45, hover #196a3b, `bi-lock-fill` | idem | ✓ |
| 23 | Texto do botão | "Autorizar Pix de R$ X/mês" / "Assinar por R$ X/mês" | idem | ✓ |
| 24 | Botão no passo 2 | escondido | escondido | ✓ |
| 25 | Botão processando | "Abrindo a página segura…" | "Processando com segurança…" (texto de antes desta frente, mantido: não desfazer) | ⚠ convenção do sistema |
| 26 | Erro de CPF/CNPJ | "Informe o CPF ou CNPJ do pagador." (11 ou 14 dígitos) | idem | ✓ |
| 27 | Caixa de erro | 13px #a3232b, `bi-exclamation-circle` | idem | ✓ |
| 28 | Selos do cartão | PCI DSS, Criptografia TLS, 3-D Secure, só no cartão | idem, `data-co-so="cartao"` | ✓ |
| 29 | Selos no Pix | não aparecem | escondidos | ✓ |
| 30 | Nota base | "Pagamento para BlueJus Gestão e Tecnologia LTDA · CNPJ …" | idem | ✓ |
| 31 | Nota do cartão | "Os dados do cartão vão direto para o gateway…" | idem, só no cartão | ✓ |
| 32 | Nota do Pix | "O Pix recorrente é autorizado no seu banco. O BlueJus não recebe senha nem dados da sua conta." | idem, só no Pix | ✓ |
| 33 | Texto do modo hospedado | "Você digita o cartão na página segura do {gw}…" | idem, só no cartão | ✓ |
| 34 | Coluna esquerda | "Cobrança mensal no cartão…" fixo | "no cartão" ou "por Pix" | ⚠ aprovado (Q4) |
| 35 | Resto da coluna esquerda | `bi-arrow-repeat`, 11.5 #7a8e9b | sem mudança | ✓ |
| 36 | "Pagamento enviado" | `bi-check2`, "Assinatura registrada…", "Concluir" | idem | ✓ |
| 37 | Sem a chave do Master | só o cartão fixo | `.co-meio` fixa | ✓ |
| 38 | Trocar de meio | limpa erro e passo 2 | `escolherMeio` volta ao passo 1 e limpa o erro | ✓ |
| 39 | Master: chave | "Pix recorrente", `bi-qr-code`, descrição do desenho, nasce ligada | idem | ✓ |
| 40 | Master: ordem | Liberar automaticamente, Pix recorrente, Cartão | idem | ✓ |
| 41 | Master: trilha | "Pagamento do espaço: Pix recorrente ativado/desativado" | idem (`RotuloDeAuditoriaDoEspaco`); com outra mudança junto, o detalhe cita o Pix | ✓ |
| 42 | Travessão | nenhum | nenhum | ✓ |

✗ sem aprovação: nenhum.

Lacunas com nome: a compra por Pix não conta no `BJMetricas.conv` (Q6); os rádios andam por Tab, não por setas (o
desenho também não tem). O Pix abandonado que prendia o escritório em "em confirmação" foi resolvido no PR 3 (Q5).

PR 3 (Meu Perfil e Master): os desenhos `05 - Perfis 1.2` e `07 - Meu Perfil` não mostram a assinatura de espaço nem a
lista de pedidos do Master; a linha "Pix recorrente" e o texto da autorização seguem o bloco existente (`mp-card`,
`co-pedido`), sem componente nem CSS novo. Sem desvio do desenho.
