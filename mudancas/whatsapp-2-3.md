---
tipo: novidade
---
## Changelog
- WhatsApp pela API oficial, PR 2.3 (spec `docs/specs/whatsapp-api-oficial-1812.md`, §4.3, §5, B4, B5 e B9): rotas JSON do atendimento em `AtendimentoDoWhatsappController` (fixar, lida e não lida, assumir, deixar sem responsável, transferir, finalizar e reabrir com o mesmo protocolo, arquivar, etiquetas da conversa, marcar todas como lidas, etiquetas, respostas rápidas e a equipe do "Transferir atendimento"). Toda ação confere a visibilidade da conversa (B4), recusa o Master da plataforma sem vínculo (B5) e grava na trilha do WhatsApp sem texto de mensagem. Só a parte de servidor: a tela da central usa estas rotas quando chegar.
- Tabelas novas (migration `Version20261218130000`): etiqueta (nome único no escritório sem diferença de maiúscula, por índice funcional), ponte conversa e etiqueta, e resposta rápida (atalho único no escritório), todas apagadas na purga do escritório. Os escritórios que já têm configuração do WhatsApp ganham as cinco respostas rápidas padrão do desenho; os liberados depois ganham na liberação.

## Para o cliente
- Central de WhatsApp: quando ela for liberada para o escritório, a equipe vai poder assumir uma conversa, passar para um colega, deixar sem responsável, finalizar e reabrir o atendimento mantendo o mesmo número de protocolo, fixar no topo, arquivar, marcar como lida ou não lida e marcar todas como lidas de uma vez.
- Etiquetas: qualquer pessoa da equipe cria etiquetas e marca as conversas com elas, para organizar a lista.
- Respostas rápidas: o escritório começa com cinco respostas prontas (pedido de documentos, confirmação de recebimento, atualização do processo, agendamento de reunião e boas-vindas). Todos usam; só o usuário primário cria, edita e exclui.
- Cada uma dessas ações fica registrada na auditoria do WhatsApp, com quem fez e quando, sem copiar o texto das mensagens.
