---
tipo: alteracao
---
## Changelog
- Painel do Master, Blog: cada artigo da lista ganha um botão antes do "Editar" (pedido de 01/12, M10.3). Artigo no ar mostra "Voltar para rascunho" e tira o artigo do ar (fica "Despublicado", como já acontecia pelo editor). Rascunho, agendado ou despublicado mostra "Publicar". Se o artigo não passa nas regras de publicação, os motivos aparecem na caixa de mensagem da lista. As outras ações da linha continuam.
- Painel do Master, Planos e armazenamento: "Ajustar" agora edita o preço por mês e o espaço dentro do próprio cartão, com "Salvar", "Cancelar", "Restaurar padrão" (preenche os valores de fábrica do plano; grava só no Salvar) e a nota "Vale para novas assinaturas e renovações.". O link "Mais opções (nome, usuários, descrição, ativo)" abre a janela de edição completa, que continua existindo.
- O Plano Free continua sem preço: o pedido de cobrar no Free é recusado pelo servidor e o motivo aparece no cartão.
- `GET /master/dados/planos` passa a trazer o padrão de fábrica de cada plano (`padraoCotaGb`, `padraoPrecoCentavos`).

## Para o cliente
- No painel do Master ficou mais rápido publicar ou tirar do ar um artigo do blog, direto na lista, e ajustar o preço e o espaço de um plano no próprio cartão. Os escritórios veem os mesmos planos e o mesmo blog: essas telas são só do Master.
