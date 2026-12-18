---
tipo: novidade
---
## Changelog
- WhatsApp pela API oficial, PR 2.2 (spec `docs/specs/whatsapp-api-oficial-1812.md`, §5): central de atendimento na tela `/whatsapp` com o número conectado, no desenho "22 - WhatsApp - VS 17.12.26": abas Atendimento e Conexão, KPIs, lista de conversas com filtros, busca em conversas, mensagens e anexos, conversa aberta, resposta dentro da janela de 24 horas e nota interna; a lista se atualiza a cada 5 segundos.
- Rotas JSON em `/whatsapp/central` (listar, abrir, marcar lida, responder, nota, anexo). A resposta vai pela fila `whatsapp` (`EnviarMensagemDoWhatsapp`), passa pela guarda de envio e, se a Meta recusar depois das novas tentativas, a mensagem fica como falha (`EnvioDesistidoListener`).
- Quem responde primeiro assume o atendimento (registrado na trilha). Resposta e nota na conversa de outro responsável são recusadas (403), exceto para o gestor principal, cuja resposta deixa uma nota automática na conversa.
- Visibilidade da B4 em todas as rotas; guarda da B5: o Master da plataforma sem vínculo ativo de membro recebe 403 em toda rota de conversa, mensagem e anexo.
- Regra dos filtros "Em atendimento" e "Aguardando" num lugar só (`FiltrosDaCentral::passa`), reaproveitada pelos KPIs e pelos contadores.
- Exibição de áudio (duração lida pelo navegador), localização, figurinha e reação na conversa.

## Para o cliente
- Central de atendimento do WhatsApp: com o número oficial conectado, a equipe vê as conversas do escritório, procura por nome, telefone, texto ou anexo, responde o cliente pela tela e deixa notas internas que o cliente não vê. Quem responde primeiro passa a conduzir o atendimento, para o cliente não receber duas respostas.
