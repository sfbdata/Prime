---
tipo: novidade
---
## Changelog
- WhatsApp, PR 2.5b, back-end dos modelos de mensagem: rotas JSON `whatsapp_modelos_listar`, `whatsapp_modelos_sincronizar`, `whatsapp_modelo_criar`, `whatsapp_modelo_editar`, `whatsapp_modelo_excluir` e `whatsapp_conversa_enviar_modelo`, com as mesmas travas da central (chave do Master, liberação do escritório, permissão do módulo e a regra B5 do Master) e o token CSRF `whatsapp_central` no corpo.
- A lista traz os rótulos em português (situação, categoria, idioma), a cor do selo e o motivo da rejeição; o colaborador recebe só os modelos aprovados e o primário recebe todos, com a gestão (sincronizar, criar, editar, excluir).
- Enviar um modelo numa conversa passa pela mesma regra de visibilidade do responder (conversa que a pessoa não vê não existe para ela) e pelo mesmo limite de envios seguidos; os valores das variáveis `{{1}}`, `{{2}}` vão no corpo do pedido.
- Editar um modelo que tem cabeçalho, rodapé ou botões agora é recusado com explicação, em vez de a Meta apagar esses blocos. Os exemplos das variáveis que a Meta devolve na sincronização passam a ser guardados, e a edição de um modelo vindo da Meta usa esses exemplos.

## Para o cliente
- Quando o WhatsApp do escritório estiver com a tela de modelos disponível, você poderá ver os modelos de mensagem aprovados pela Meta e usar um deles para retomar uma conversa depois das 24 horas, preenchendo os campos do texto. O primário do escritório também poderá criar, editar, excluir e atualizar a lista de modelos. Por enquanto esta etapa prepara o funcionamento por trás da tela, que chega em seguida.
- Um modelo que tem botões, cabeçalho ou rodapé não pode ser alterado pelo BlueJus, para a Meta não apagar esses itens. Nesse caso, a alteração é feita no WhatsApp Manager e a lista é atualizada pelo botão de sincronizar.
