---
tipo: novidade
---
## Changelog
- Acesso guiado, nível 2 "Simulação de atendimento" (desenho bj-guia-v3.js de 09/12/26): 16 cenas numeradas e o "Fim do treinamento", com a cliente fictícia Maria Alves de Souza, em `public/js/acesso-guiado-cenas.js` (pontos de extensão do `BJGuia`).
- Cena 1 pergunta o tratamento (Dr., Dra., Só pelo nome) e grava em `trat`.
- Balão com dica (lâmpada verde), aviso "Este comando não está nesta tela" e botão "Abrir esta tela", que só aparece quando o menu oferece a tela (permissão, plano, módulo ligado) e a pessoa não está nela.
- Mapa de telas no `data-guia-links`: cálculo, ponto, painel e Service Desk somados aos que já existiam.
- Textos em pt_BR e en no catálogo `menu.usuario.guia.cena`.

## Para o cliente
- A Simulação de atendimento do Acesso guiado está pronta: você acompanha um caso do primeiro contato ao recebimento, passando por cada ferramenta do sistema.
- Logo no começo, o guia pergunta como prefere ser chamado (Dr., Dra. ou só pelo nome).
- Em cada cena há uma dica prática e, quando a ferramenta está em outra tela, o botão Abrir esta tela leva até ela e o guia continua de onde parou.
