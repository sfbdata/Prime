---
tipo: interno
---
## Changelog
- WhatsApp pela API oficial, PR 3.1 (aba Envios), só o back-end (spec `docs/specs/whatsapp-api-oficial-1812.md`, §8 linha 3.1 e §10 B14, B15): envio em massa de um modelo aprovado para "Todos os contatos", só pelo usuário primário. Prévia com elegíveis, quem fica fora e por quê (descadastrado, bloqueado, sem número, conversa arquivada) e o limite de contatos novos da Meta; consentimento não tira ninguém (B14).
- Fila `whatsapp` com ritmo (um contato a cada 3 segundos, por `DelayStamp`), a guarda de envio conferida de novo para cada contato, espera de 15 minutos quando a cota de 24 horas da Meta está cheia e uma campanha por vez no escritório. Pausar, retomar e cancelar; agendar para uma data, respeitando o horário de atendimento do escritório. Envio de teste para o telefone de quem testa, no máximo 30 por hora.
- Importar contatos por planilha CSV (prévia antes de gravar; a coluna de consentimento só registra, com a planilha guardada como prova) e exportar contatos, elegíveis, excluídos e a planilha modelo.
- Tabelas novas `whatsapp_campanha` e `whatsapp_campanha_destino` (migration `Version20261218160000`), apagadas na purga do escritório. Rotas novas no `messenger.yaml` para as duas mensagens da fila.
- Backup do escritório: as campanhas entram em `dados/whatsapp.json` (chave `campanhas`, só no backup do primário), com o modelo, os valores das variáveis, o público, a situação, as datas e quantos contatos ficaram em cada situação. A fila contato a contato (`whatsapp_campanha_destino`) fica fora: as mensagens que saíram já vão em cada conversa.

## Para o cliente
- Preparação do envio em massa pelo WhatsApp: o sistema já sabe mandar uma mensagem aprovada pela Meta para todos os contatos, devagar e dentro do limite diário, deixando de fora quem pediu para sair, quem foi bloqueado e as conversas arquivadas. Também já importa e exporta a lista de contatos por planilha. A tela para usar isso chega numa próxima versão.
- Os envios em massa também entram no backup do escritório, com a mensagem usada e quantos contatos receberam.
