---
tipo: correcao
---
## Changelog
- WhatsApp: a boas-vindas e o aviso de ausência saem no máximo uma vez de cada tipo por contato a cada 24 horas, além de uma por atendimento (auditoria de 18/12, M2). Antes, cada atendimento novo repetia as duas: com um robô do outro lado, o Finalizar virava laço.
- A trilha é conferida primeiro sem trava; a trava da corrente do escritório (`pg_advisory_xact_lock`) só é tomada quando a automática vai sair, e a boas-vindas só chega à trilha na primeira mensagem do atendimento (auditoria de 18/12, B9: o webhook não fica em fila atrás da trava a cada mensagem). `EventoDaTrilhaDoWhatsappRepository::enviouAutomatica` substitui o `registrouNoAtendimento`.

## Para o cliente
- A mensagem de boas-vindas e o aviso de ausência não se repetem mais para o mesmo contato: cada um vai no máximo uma vez a cada 24 horas corridas, mesmo que o atendimento seja finalizado e reaberto.
