---
tipo: alteracao
---
## Changelog
- Expediente (desenho 03 VS 09.12.26, M1.5): conferência do CSS contra o desenho. Cabeçalho já em 61px; nome e papel
  do usuário no topo com as fontes do desenho (14px e 9,5px); `@media (max-width: 900px)` e `gap: 2px` da coluna NUP
  já batiam e ganharam teste; bloco da I.A. em `top: calc(50% + 104px)` (era 124px).
- Menu de botão direito da linha: `max-height: calc(100vh - 16px)` com rolagem e botão fechar (24x24, `aria-label`
  "Fechar"/"Close" no catálogo `expediente.js.lista.menu.fechar`). Menus do marcador e das colunas e o editor de nome
  rápido seguem sem o botão, como no desenho.

## Para o cliente
- O menu que abre com o botão direito numa pasta agora tem um X para fechar, e rola quando a janela é baixa.
- O nome e o papel no canto superior ficaram um pouco menores, como no desenho novo.
- A animação da inteligência artificial na lista ficou um pouco mais perto do centro da tela.
