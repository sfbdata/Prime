---
tipo: novidade
---
## Changelog
- WhatsApp, PR 2.6 (menus, desenho 22): item "Exportar conversa" (`bi-download`) no menu dos três pontinhos (keb L1480) e no botão direito da conversa (cvMenuItens L1437, com a dica do desenho). Chama `BJWhatsappRegistro.exportar(id)`; ao concluir, recarrega a conversa e a lista para mostrar a nota do registro. O item some se o módulo do registro não carregar.

## Para o cliente
- Na central do WhatsApp, "Exportar conversa" aparece nos três pontinhos da conversa aberta e no menu do botão direito sobre uma conversa da lista. Ele abre a janela que gera o documento com selo e código de validação, e a conversa mostra a nota do registro assim que o documento fica pronto.
