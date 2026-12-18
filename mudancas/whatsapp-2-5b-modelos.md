---
tipo: novidade
---
## Changelog
- WhatsApp, PR 2.5b, tela dos modelos (desenho 22): botão "Usar modelo aprovado" no aviso de janela fechada, janela "Modelos aprovados" com um campo por variável e a prévia preenchida, e, só para o primário, "Gerenciar modelos" (sincronizar, novo modelo, editar, excluir com confirmação, selo da situação e motivo da rejeição). Globais `window.BJWhatsappModelos.escolher` e `window.BlueJusWhatsapp.modelos.abrir` para a "Nova conversa" (2.5c); nenhum dos dois envia.
- Enviar um modelo agora atualiza a lista da central: a conversa sobe, mostra o texto preenchido como última mensagem e deixa de aparecer como não respondida.
- WhatsApp, PR 2.5b, back-end dos modelos de mensagem: rotas JSON `whatsapp_modelos_listar`, `whatsapp_modelos_sincronizar`, `whatsapp_modelo_criar`, `whatsapp_modelo_editar`, `whatsapp_modelo_excluir` e `whatsapp_conversa_enviar_modelo`, com as mesmas travas da central (chave do Master, liberação do escritório, permissão do módulo e a regra B5 do Master) e o token CSRF `whatsapp_central` no corpo.
- A lista traz os rótulos em português (situação, categoria, idioma), a cor do selo e o motivo da rejeição; o colaborador recebe só os modelos aprovados e o primário recebe todos, com a gestão (sincronizar, criar, editar, excluir).
- Enviar um modelo numa conversa passa pela mesma regra de visibilidade do responder (conversa que a pessoa não vê não existe para ela) e pelo mesmo limite de envios seguidos; os valores das variáveis `{{1}}`, `{{2}}` vão no corpo do pedido.
- Editar um modelo que tem cabeçalho, rodapé ou botões agora é recusado com explicação, em vez de a Meta apagar esses blocos. Os exemplos das variáveis que a Meta devolve na sincronização passam a ser guardados, e a edição de um modelo vindo da Meta usa esses exemplos.

## Para o cliente
- Na central do WhatsApp, quando a conversa passou das 24 horas, o aviso amarelo ganha o botão "Usar modelo aprovado". Você escolhe um modelo aprovado pela Meta, preenche os campos do texto, confere a prévia e a mensagem vai ao cliente, retomando a conversa.
- O primário do escritório tem "Gerenciar modelos" na mesma janela: cria, edita, exclui e atualiza a lista de modelos com a Meta, e vê se cada um está aprovado, em análise ou rejeitado (com o motivo).
- A conversa em que você mandou um modelo sobe na lista e mostra o texto enviado.
- Um modelo que tem botões, cabeçalho ou rodapé não pode ser alterado pelo BlueJus, para a Meta não apagar esses itens. Nesse caso, a alteração é feita no WhatsApp Manager e a lista é atualizada pelo botão de sincronizar.
