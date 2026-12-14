---
tipo: novidade
---
## Changelog
- Voto: lista de presença da assembleia em Word e PDF (`POST /voto/assembleias/{id}/lista-de-presenca/{docx|pdf}`), com unidade, nome, CPF opcional e espaço para assinar, só de quem participou de votação que vale. Acesso de comissão, auditoria e Gestor Master; cada emissão vai para o `audit_log`.

## Para o cliente
- Voto: agora dá para baixar a lista de presença da assembleia, em Word ou em PDF, para juntar aos documentos que vão ao cartório. Ela traz o nome do condomínio, a data, o horário e quem participou, com a unidade, o nome, o CPF (se você quiser) e o espaço para assinar. O botão "Lista de presença" fica na Gestão eleitoral e no menu de três pontos da aba Acompanhar.
