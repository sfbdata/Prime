---
tipo: seguranca
---
## Changelog
- WhatsApp, modelos de mensagem: limite de 10 pedidos por minuto por escritório nas rotas de gestão (sincronizar, criar, editar, excluir), com 429 e texto simples acima dele (`config/packages/whatsapp_modelos.yaml`, limiter `whatsapp_modelos`). Achado B1 da auditoria de 18/12: sincronizar chamava a Meta até 60 vezes por clique, sem trava. O colaborador continua recebendo 403 antes, sem gastar o limite.

## Para o cliente
- Na gestão dos modelos de mensagem do WhatsApp, cliques repetidos em sincronizar, criar, editar ou excluir passam a ter um limite por minuto. Isso protege a cota de chamadas do escritório na Meta, para não atrapalhar o envio das mensagens. Se o limite for atingido, a tela pede para aguardar um instante.
