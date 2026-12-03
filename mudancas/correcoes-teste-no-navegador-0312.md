---
tipo: correcao
---
## Changelog
- Painel do Master, seção Indicações: o `indicacoes.js` passa a carregar no bloco `javascripts` do `painel.html.twig`, depois do `bj-busca.js` (antes ele vinha no meio do corpo e quebrava com `window.BJBusca` indefinido). Teste novo em `CspDasPaginasDoMasterTest` garante a ordem.
- Mapas do Master (`mapa-brasil.js`, `mapa-mundo.js`): rótulo sem posição válida (centro NaN) deixa de ser desenhado, o que gerava `translate(NaN,NaN)` no console.
- Voto, urna de treino: a lista de opções ganha quebra de linha antes da frase de dica (`voto-cabine.js`).
- Escritório > Sedes: no celular (até 575px) o campo de busca do mapa ocupa a linha inteira, com a lista de sugestões logo abaixo e os botões embaixo; a lista passou para dentro da linha da busca.
- Pasta com cadeado: sem mudança. O desenho (02 EXPEDIENTES VS 31.10.26) também deixa o carimbo ATIVO sobre o cadeado.

## Para o cliente
- Na área do Master, a seção de Indicações volta a funcionar por completo (busca de quem indica, texto do convite e demais campos).
- Nos mapas do Master, deixam de aparecer rótulos soltos sem posição.
- Na urna de treino do Voto, a lista de números e nomes dos candidatos agora fica separada da instrução logo abaixo, e a leitura fica mais clara.
- Na tela de Sedes do escritório, no celular, o campo de busca do endereço usa a largura toda e os botões "Buscar" e de preenchimento manual ficam logo abaixo, sem cortar o texto digitado.
