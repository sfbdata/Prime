---
tipo: alteracao
---
## Changelog
- Expediente e Minhas Demandas, janela "Nova Pasta" (desenho 03 VS 09.12.26, dc 296-312 e 518; o desenho 15 tem os mesmos valores): a janela abre em `top:14vh` (centrada só na horizontal), o fundo é `rgba(15,32,43,.35)` (classe `exp-nova-aberta` no body, posta pelo `expediente-lista.js`), os campos ficam sem a sombra de foco e o placeholder em `#5b7383`, e o Salvar ganha `padding 0 20px` com hover só em `scale(1.03)`. O aviso flutuante da tela (`.exp-aviso`) passa a `padding 12px 16px`, fonte 14px, gap 10px e sombra `0 8px 24px rgba(15,32,43,.3)`. Fechar por clique fora e por Esc continua.

## Para o cliente
- A janela "Nova Pasta" ficou igual ao desenho novo: abre um pouco acima do meio da tela, com o fundo mais claro, e o botão Salvar só cresce de leve ao passar o mouse. Os avisos no canto da tela ficaram um pouco maiores e mais fáceis de ler.
