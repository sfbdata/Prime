---
tipo: correcao
---
## Changelog
- Importar pastas em lote (Expediente): um arquivo solto na pasta escolhida (uma planilha, um leia-me) fazia `nivelDoCliente` tratar a pasta inteira como de um cliente só, e todos os clientes viravam uma pasta. Agora o arquivo solto só decide isso quando abaixo não há duas ou mais pastas com nome de cliente (`pareceCliente`: fora divisória, pasta interna, matéria e peça). O seletor "Cada pasta nova vem de:" continua para trocar.
- Documentos da pasta: soltar pastas do computador mantém a árvore. Cada pasta solta vira uma pasta dos Documentos, com as subpastas (rota `pasta_secao_criar`, até 10 níveis contando a aberta), e cada arquivo sobe para a pasta dele. Pasta solta com o nome de uma que já existe ganha "(2)"; lixo de sistema e pasta oculta ficam de fora; pasta que o servidor recusa manda os arquivos para a de cima, com aviso. Só arquivos soltos: o envio de sempre.
- Testes: `tests/js/importar-lote-nivel.test.cjs` (3 casos novos) e `tests/js/pasta-soltar-pastas.test.cjs`.

## Para o cliente
- Ao importar várias pastas de clientes de uma vez, cada cliente volta a ganhar a própria pasta, mesmo quando a pasta escolhida tem algum arquivo solto, como uma planilha.
- Na aba Documentos de uma pasta, ao arrastar várias pastas do computador, cada uma vira uma pasta própria, com as subpastas e os arquivos no lugar certo, em vez de tudo cair junto numa pasta só.
