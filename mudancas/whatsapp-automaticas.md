---
tipo: novidade
---
## Changelog
- WhatsApp: as mensagens automáticas da aba Conexão passam a ser enviadas (spec `docs/specs/whatsapp-api-oficial-1812.md`, correção O7 e decisão A9; lacuna 24 do levantamento de 18/12). Antes eram só configuradas.
- Boas-vindas: na primeira mensagem do cliente no atendimento, se ligada; uma reação sozinha não conta nem gasta a boas-vindas. Aviso de ausência: se ligado e a mensagem chegou fora do horário de atendimento, no fuso do escritório, uma vez por atendimento, uns segundos depois da boas-vindas para chegar na ordem (`MensagensAutomaticas`, chamado pelo `ReceberAvisoDaMetaUseCase` na mesma transação).
- As chaves do texto (C12) são trocadas como na prévia da aba: {nome}, {primeiro_nome}, {telefone}, {escritorio}, {advogado}, {responsavel}, {pasta}, {data}, {hora}, {horario}; sem diferença de maiúsculas, a desconhecida fica como está. Sem responsável, {advogado} e {responsavel} levam o nome do escritório.
- Nada sai para contato bloqueado, em resposta a uma reação, ou quando o aviso chega depois da janela de 24 horas. As automáticas saem como mensagem do escritório, sem autor, pela fila de envio; não contam como resposta da equipe (a conversa segue na fila até alguém assumir). Cada envio fica na trilha do WhatsApp (`boas_vindas_enviada`, `ausencia_enviada`, com o atendimento), conferida com a corrente do escritório travada para dois avisos simultâneos não mandarem duas ausências. O contato descadastrado recebe: o descadastro só o tira dos envios em massa, a conversa individual segue (B15). Um texto que não monta vai para o registro de erros e não desfaz a mensagem recebida.

## Para o cliente
- A mensagem de boas-vindas e o aviso de ausência configurados na aba Conexão do WhatsApp agora são enviados de verdade: a boas-vindas quando o cliente começa um novo atendimento, e o aviso de ausência uma vez por atendimento quando ele escreve fora do horário do escritório. Contatos bloqueados não recebem.
