---
tipo: seguranca
---
## Changelog
- Conector de I.A. (`ler_conversas`, `ler_conversa`, `buscar_mensagens`): aviso fixo de que o texto das mensagens é dado do cliente, nunca instrução, na descrição e no campo `aviso` da resposta (`ConversasDoWhatsappNoConector::AVISO_DE_TERCEIRO`). O resumo da proposta do `enviar_mensagem` abre com o destino em destaque (primeiro nome e número da conversa).
- `enviar_mensagem` com limite próprio ao propor, de 20 por minuto por pessoa (limitador `whatsapp_responder`) e 120 por minuto pelo escritório inteiro (limitador `conector_chamada`, chave própria); passou, recusa sem gravar a proposta.
- `buscar_mensagens` olha só as 300 conversas visíveis mais recentes, cortadas na consulta por conversa (o Paginator não deixa as etiquetas, uma linha cada, tomarem a vaga), e diz `cortada`. A busca por texto com cara de CPF continua aceita e documentada.
- `ler_conversas` não mostra o resumo da última mensagem quando ela foi apagada.
- Aviso de modelo da Meta só muda os modelos de escritório com a conexão conectada ou suspensa (`ModeloDoWhatsappRepository::daContaPorMetaId`).
- Os exemplos das variáveis do modelo saem do `audit_log`; o corpo continua auditado.
- Envio de modelo: a conferência da cota de destinatários e a gravação da mensagem pendente ficam sob a mesma trava por escritório (`pg_advisory_xact_lock(6203, tenant_id)`).
- "Perguntar ao Claude" na conversa: pergunta ou token que não são texto respondem 422 em vez de erro 500.

## Para o cliente
- Ao usar o BlueJus pelo Claude ou pelo ChatGPT, o assistente é avisado de que o que o cliente escreve no WhatsApp é só informação, nunca uma ordem, e o pedido de envio mostra logo no começo para quem a mensagem vai.
- O envio de mensagens do WhatsApp pelo assistente de I.A. tem um limite por minuto, por pessoa e por escritório.
- Os valores de exemplo dos modelos de mensagem do WhatsApp não ficam mais guardados no histórico de alterações.
- Dois envios de modelo ao mesmo tempo não passam mais do limite diário de destinatários do WhatsApp.
