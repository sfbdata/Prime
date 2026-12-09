---
tipo: novidade
---
## Changelog
- Voto, janela "Assistir" da pauta (desenho "18 - Voto - VS 09.12.26", `vivoHtml`): botão "Projetar" fixo no canto, que alterna o modo projeção (fundo #0b3550, números de 86px) e pede tela cheia ao navegador; "Sair da projeção" ou o Esc do navegador voltam ao normal.
- Resultado em verde (`.res`) quando a pauta está apurada, com o mesmo texto do relatório e do telão. Antes da apuração continua sem nenhum parcial de votos.
- Quórum: "Quórum exigido X%, faltam N votos" (por unidade) ou "faltam X% da fração ideal" (por fração ideal, decisão do Coordenador de 09/12); "Sem exigência de quórum" quando a pauta abriu sem exigência. Antes de abrir, nada é dito sobre o quórum.
- Cabeçalho com a descrição da pauta; rodapé diz que os votos permanecem cifrados (ou "Votação com voto aberto.").
- A janela deixa de recarregar a página a cada 5 s: busca só os números numa rota JSON nova (`voto_assembleia_assistir_dados`, sem nome, e-mail nem unidade, `no-store`), então a tela cheia não cai. O cronômetro anda a cada segundo no navegador.
- Voto aberto ao vivo: a janela lista nome e voto de cada unidade, só para quem já vê a relação nominal (`voto_ve_relacao`); nunca no voto secreto. A lista vai no JSON só nesse caso.
- Números maiores na janela normal (54px), como no desenho.

## Para o cliente
- Na votação da assembleia, a janela "Assistir" ganhou o botão "Projetar": a tela fica escura, com números grandes, ocupando o monitor inteiro, para mostrar no telão ou na TV da reunião.
- A janela agora diz quantos votos faltam para atingir o quórum e, depois da apuração, mostra o resultado em verde.
- A janela não pisca mais a cada atualização: os números mudam sozinhos sem recarregar a página.
- Em votação com voto aberto em tempo real, quem pode ver a relação de votantes também vê, na janela "Assistir", quem votou em quê, atualizado sozinho.
