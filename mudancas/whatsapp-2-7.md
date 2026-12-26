---
tipo: alteracao
---
## Changelog
- WhatsApp pela API oficial, PR 2.7 ("Perguntar ao Claude", spec `docs/specs/whatsapp-api-oficial-1812.md`, §8 linha 2.7 e §10 B12), só o back-end: rota `POST /whatsapp/central/conversas/{id}/ia` (`whatsapp_central_ia_perguntar`), resposta na hora (sem fila), uma pergunta por vez por pessoa (a que ficou presa mais de 5 minutos vira falha e libera). O botão entra depois da tela da central (2.2).
- Guardas, na ordem: chave `whatsapp` ligada, escritório liberado pelo Master, módulo `whatsapp`, nunca o Master (B5), a conversa no alcance da pessoa (B4), sem segredo de justiça na pasta ligada, a disponibilidade da IA e o aceite na versão nova.
- Para a IA vão só as 40 mensagens mais recentes (texto do contato e do escritório, até 600 caracteres cada) e o primeiro nome do contato. Notas internas, mensagens apagadas, conteúdo de anexo (só o tipo e a legenda), telefone e documentos não vão. Texto neutralizado, CPF e CNPJ mascarados, blocos `<contato>` e `<conversa_whatsapp>` novos no `NeutralizadorDeConteudo`.
- Análise nova do tipo `pergunta_whatsapp` (particular, como o chat da Central): guarda só hash e contagens do contexto, e a resposta. A trilha da conversa ganha "ia_consultada" com o id da análise, gravada junto com a análise, antes do provedor (fica também quando ele falha).
- Aceite da IA na versão 3 (`VersaoDoAceiteDaIa::ComConversasDoWhatsapp`): a tela da IA cita as conversas do WhatsApp no aviso de envio e pede para renovar o aceite a quem está na versão 2. Até renovar, o resto da IA segue igual e só o WhatsApp fica de fora. Sem migration.

## Para o cliente
- Preparação do "Perguntar ao Claude" no WhatsApp: a IA vai poder responder perguntas sobre a conversa aberta, lendo só as mensagens recentes e o primeiro nome do contato, nunca as notas internas nem os anexos. O botão chega numa próxima versão.
- Na tela da IA, o aviso do que é enviado passou a citar as conversas do WhatsApp. Quem já aceitou antes vê um pedido para salvar de novo e renovar o aceite; até lá, a IA continua funcionando em todo o resto.
