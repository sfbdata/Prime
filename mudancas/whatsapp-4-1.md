---
tipo: interno
---
## Changelog
- WhatsApp pela API oficial, PR 4.1 (Conformidade, spec `docs/specs/whatsapp-api-oficial-1812.md`): o worker passa a ler os avisos da conta que a Meta manda pelo mesmo webhook. Limite de envio (`phone_number_quality_update` e `business_capability_update`, nível ou número; sem teto = -1) grava na conexão e, no aviso do número, a qualidade é lida na Meta. Conta travada ou apagada (`account_update`) suspende a conexão (trava o envio; o recebimento de mensagens e mídia continua); reativada volta a conectada; pela regra da M1 (`aplicarAvisoDaMeta`), o aviso da conta mais velho que o último aplicado (pela hora do aviso, `entry.time`) é descartado e só fica na trilha, para uma trava atrasada não derrubar a reativação; restrição e violação só vão para a trilha. Cada aviso grava uma vez por escritório (o reenvio da Meta não repete a trilha). Situação, qualidade e categoria dos modelos vão para a trilha (a tabela dos modelos é do PR 2.5).
- Backup do escritório: coletor do WhatsApp (`dados/whatsapp.json` e uma pasta por conversa com as mensagens e os anexos). O primário leva tudo, mais a conexão e a configuração; os demais levam as conversas sem responsável, as deles e as das pastas que veem. Mensagem ou anexo apagado não leva o conteúdo nem o nome do arquivo. Nunca entram o token nem os ids da Meta; a trilha e os ids dos avisos ficam fora, com o motivo escrito no coletor.
- Teste de arquitetura: toda tabela `whatsapp_*` precisa estar no backup ou fora dele com motivo.
- Sem migration.

## Para o cliente
- Preparação da central de WhatsApp: o sistema passa a acompanhar o que a Meta informa sobre o número do escritório (limite de envios por dia, qualidade e bloqueios da conta) e o backup do escritório passa a incluir as conversas, os contatos e os arquivos do WhatsApp.
