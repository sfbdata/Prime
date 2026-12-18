---
tipo: novidade
---
## Changelog
- Código do dia ligado à central do WhatsApp: botão "Código do dia" no topo (F09) e escudo no cabeçalho da conversa (F54), os dois abrindo o modal de verificação de segurança.
- Selo no balão do cliente (F64): "Código confere com o de hoje", "Código venceu à meia-noite, peça o de hoje" ou "Código não confere, trate como golpe", conferido no dia em que a mensagem chegou.
- "Enviar nesta conversa" e "Enviar aviso ao cliente" no modal (F120): nova rota POST /whatsapp/central/conversas/{id}/seguranca; o texto é montado no servidor, a mensagem sai marcada como de segurança e a trilha registra qual foi.

## Para o cliente
- Na central do WhatsApp, o código de verificação do dia aparece no topo da tela. Clique nele (ou no escudo da conversa aberta) para conferir um código que o cliente recebeu.
- Quando o cliente escreve um código na conversa, a mensagem mostra na hora se ele confere com o de hoje, se venceu à meia-noite ou se não confere (sinal de golpe).
- Do mesmo modal, dá para mandar ao cliente a orientação pronta ou o aviso de segurança do escritório, direto na conversa aberta.
