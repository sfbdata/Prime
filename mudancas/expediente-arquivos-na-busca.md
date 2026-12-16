---
tipo: novidade
---
## Changelog
- Expediente, Acervo geral: a busca mostra, depois das pastas, a seção "ARQUIVOS COM ESSE NOME" (desenho 03, VS 09.12.26), com os documentos das pastas pelo nome original. Rota `expediente_painel_arquivos`, `BuscarArquivosDoExpedienteUseCase` e `ArquivosPorNomeRepository`: 40 por vez com "Mostrar mais", total até "1000+", mínimo de 2 letras. A lista de pastas não espera por ela, e trocar de página ou de filtro não repete o pedido.
- A permissão entra na consulta: cadeado, acesso restrito, perfil, liberação por pasta, compartilhamento e abas ocultas (Documentos; Financeiro para o contrato de honorários). O teste de paridade compara a busca com a aba Documentos para cada perfil.
- Função DQL `NOME_DE_BUSCA` (`lower(unaccent(normalize(x, NFC)))`): acha também o nome com acento gravado separado da letra, como os arquivos vindos de Mac.
- Página da pasta: `?pex_doc=<id>` abre a aba Documentos na subpasta do arquivo, com ele selecionado. Sem migration.

## Para o cliente
- A busca do Expediente agora também encontra arquivos pelo nome. As pastas aparecem primeiro, como antes, e os arquivos vêm logo abaixo, em uma parte separada. Digite pelo menos 2 letras.
- Cada arquivo mostra a pasta em que está, o cliente, o tipo, o tamanho e a data. Clique nele para abrir a pasta com o arquivo já selecionado.
- Só aparecem os arquivos que você já pode ver dentro das pastas. Pasta com cadeado, lixeira e áreas ocultas para você ficam de fora.
