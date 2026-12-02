# Conferência: Contribua versão 136 (pedido do Farlei M11, 02/12/2026)

Desenho: artefato `claude.ai/code/artifact/3c9fe618...`, arquivos `08 - Contribua -  VS 03.11.26.dc.html`,
`05 - Perfis 1.2 - VS 03.11.26.dc.html` e `bj-plano.js` (cópias nesta pasta). Só o que a versão 136 mudou no espaço;
o resto da página segue a conferência de `docs/design/contribua-16-11-26/`.

| # | Item | Desenho | Tela | ✓/✗ |
|---|---|---|---|---|
| 1 | Prazo da liberação | `libAte = em + horas*3600000` para `master` e `auto` | `LiberacaoDasOpcoesDeEspaco::origem/visiveisAte`, horas da configuração | ✓ |
| 2 | Marca dos 97% | `marcaAuto` só sem registro; depois do prazo não volta | `liberarOpcoes(Auto)` só sem registro | ✓ |
| 3 | Recolher depois da compra | `revogar` (por `fechado`) quando o checkout conclui | `recolherOpcoes` quando passa a valer plano pago (`PlanoVigenteDoEscritorio`) | ⚠ no servidor, quando o pagamento confirma (Pix e boleto confirmam depois do checkout) |
| 4 | Texto do prazo na página | " Ficam visíveis até {dt}; depois disso, basta solicitar de novo." com `toLocaleString` pt-BR | idem, `d/m/Y, H:i` em Brasília | ✓ |
| 5 | Plano pago e pacotes | pacotes só com `liberado()` | `pacotesVisiveis = opcoesLiberadas` | ✓ |
| 6 | Pedido com liberação automática | pedido `liberado`, por "Liberação automática", sem `fila` de e-mail | pedido nasce Liberado sem `decidido_por`, sem aviso ao Master, sem e-mail | ✓ |
| 7 | Modal "Opções liberadas" | ✓ verde, título, texto com `{horas}`, botão "Ver opções" | etapa `liberado` no modal global, com os valores do modal existente | ✓ |
| 8 | Caixa "Compra de espaço" | ícone `bi-wallet2`, título 15px, subtítulo 12.5px `#5b7383` | `fin-caixa` + `fin-cabeca` do Financeiro (mesmos valores) | ✓ |
| 9 | Chave "Liberar as opções de compra automaticamente" | `sw()` 34x18, estado Ativado/Desativado, `bi-lightning-charge` | `fin-chave` (componente do desenho já usado em "Blocos da tela Contribuição") | ✓ |
| 10 | Padrão da chave | `cfg().autoLib` nasce `false` | nasce LIGADA | ⚠ decisão do dono (02/12, via Coordenador) |
| 11 | Pix recorrente | linha com chave | fora | ⚠ frente própria M12.1 (Coordenador) |
| 12 | Cartão de crédito | linha fixa, desabilitada, "Sempre ativo" | idem | ✓ |
| 13 | Campo "Tempo de exibição das opções de compra" | `number` min 1, 84x36, borda `#7b93a2`, raio 4px, "horas" 13px `#34505f` | idem; máximo 720 no servidor | ✓ (720 é convenção: o desenho é omisso) |
| 14 | Valor inválido nas horas | `v > 0 ? v : 24` | o servidor recusa e a tela volta ao valor gravado, com o aviso da caixa | ⚠ convenção do sistema (não grava 24 calado) |
| 15 | Auditoria | "Espaço: liberação automática ativada/desativada", "opções de compra visíveis por N horas" | Trilha pela entidade auditável (`ConfiguracaoDoEspaco`), escopo de plataforma | ✓ |
| 16 | Ordem na sub-aba | caixa acima dos atalhos | idem | ✓ |
