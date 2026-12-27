---
tipo: novidade
---
## Changelog
- WhatsApp, PR 2.6 (selo da auditoria, desenho 22 L273): botão `.waAud` no topo da tela, com `bi-shield-lock` e a dica do desenho. O rótulo é "Auditoria" para o usuário primário e "Uso monitorado" para o colaborador. O clique abre a janela "Auditoria e registro de uso" (`BJWhatsappRegistro.auditoria()`), ligado no próprio `registro.js`. Textos no catálogo `whatsapp.auditoria.botao.*` (pt_BR e en).

## Para o cliente
- No topo da central do WhatsApp aparece o selo "Auditoria" (para o usuário primário) ou "Uso monitorado" (para os demais). Ele abre o registro do que foi feito na central: o primário vê o da equipe inteira, e cada pessoa vê o próprio.
