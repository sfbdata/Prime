---
tipo: novidade
---
## Changelog
- WhatsApp pela API oficial, PR 2.5c (spec `docs/specs/whatsapp-api-oficial-1812.md`, §5 e §9 O2): "Nova conversa" da central. `GET /whatsapp/central/nova-conversa/procurar?telefone=` (acha a conversa pelo telefone normalizado em E.164; conversa que a pessoa não vê responde só `existe`, sem o id) e `POST /whatsapp/central/nova-conversa` (nome, telefone, modelo e valores): cria o contato (ou reaproveita o que já existe sem conversa, sem trocar o nome dele), cria a conversa com quem iniciou como responsável, registra `conversa_iniciada` na trilha e, depois do commit, envia o modelo aprovado pelo envio existente (mesma guarda de envio). Conversa já existente devolve 409; recusa do envio mantém a conversa e devolve o id (422); corrida pelo mesmo telefone vira 409 pelo índice único.
- `public/js/whatsapp/nova-conversa.js` (`window.BJWhatsappNovaConversa.abrir` e evento `whatsapp:conversar`) e um listener de `whatsapp:abrir` no `central.js`. Sem migration.

## Para o cliente
- Na central de WhatsApp, agora dá para começar uma conversa nova informando o nome e o telefone da pessoa. Se já existe conversa com esse telefone, o sistema abre a que já existe. Se não existe, você escolhe um modelo de mensagem aprovado, o sistema cria a conversa em seu nome e envia a primeira mensagem.
