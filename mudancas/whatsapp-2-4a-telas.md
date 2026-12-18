---
tipo: novidade
---
## Changelog
- WhatsApp pela API oficial, telas do PR 2.4a (desenho `docs/design/whatsapp-17-12-26/22 - WhatsApp - VS 17.12.26.dc.html`, F62 a F93) na central (`central.js`, `whatsapp-central.css`, `_central.html.twig`), sobre as rotas do back-end do 2.4a.
- "Salvar no sistema" no cartão de contato recebido (F63): cria o cliente com nome, celular e WhatsApp do cartão (telefone normalizado; sem DDD é recusado; `SalvarContatoRecebidoUseCase`, rota `POST /whatsapp/central/mensagens/{id}/salvar-contato`), exige a permissão "Criar e editar cliente" e a conversa ao alcance de quem atende; grava a nota "Contato salvo no sistema: NOME, TELEFONE." e o registro na trilha. "Conversar" abre a conversa com o mesmo telefone ou avisa o painel do contato (evento `whatsapp:conversar`).
- Menu do botão direito na mensagem (F69): Responder, Baixar, Selecionar mensagens, Copiar texto, Destacar em amarelo, Marcar como importante, "Apagar aqui, para a equipe" (com confirmação), Encaminhar e Registrar na pasta (pelo painel do contato). Não há "Apagar no celular do contato".
- Encaminhar no balão (F66), estrela de importante e destaque amarelo (F67), modo seleção com barra de Encaminhar, Copiar e Cancelar (F70), painel de emoji com busca, abas e usados (F72).
- Menu "+" (F73) com Anexar documento ou foto, Enviar um contato e Enviar vários arquivos, e as janelas do desenho (F90, F91, F92 opção em fila, F93). Os arquivos sobem um por pedido, em fila no navegador; o limite mostrado e conferido vem da constante do servidor (60 MB hoje, o desenho diz 100 MB e volta a dizer quando o servidor subir).
- Janela de arquivo do painel do contato (F86, PR 2.4b): o clique no anexo do balão a abre, e o botão "Apagar" dela vem da central (`BJWhatsappMensagens.botaoApagarArquivo`).
- O Esc fecha a janela aberta antes de limpar a seleção (o desenho limpava a seleção antes).

## Para o cliente
- Na central do WhatsApp aparecem os botões para enviar documentos e fotos (um a um ou vários em fila), enviar o contato de outra pessoa, encaminhar mensagens, marcar como importante, destacar em amarelo, responder citando a mensagem, copiar e apagar mensagens só para a equipe, pelo botão direito sobre a mensagem. Também há um painel de emojis. O contato recebido em cartão pode ser salvo como cliente com um clique em "Salvar no sistema".
