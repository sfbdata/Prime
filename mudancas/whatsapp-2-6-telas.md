---
tipo: novidade
---
## Changelog
- WhatsApp, PR 2.6 (telas, desenho 22): janelas "Exportar conversa" (documento completo ou sem notas internas; gera o PDF com selo e código, abre para conferência e baixa), "Pacote com link seguro" (escolha de 1 a 50 arquivos da conversa, envio de uma única mensagem com o link) e "Auditoria e registro de uso" (meus registros e, só para o primário, a equipe, com as contagens por tipo).
- Módulo próprio (`registro.js`, `_registro.html.twig`, `whatsapp-registro.css`), aberto pelos globais `BJWhatsappRegistro.exportar(conversaId)`, `BJWhatsappRegistro.pacote(conversaId, anexos)` e `BJWhatsappRegistro.auditoria()`. Os itens de menu que abrem as janelas entram em PRs pequenos, junto com os menus da central (#1224, #1228, #1231).

## Para o cliente
- A central do WhatsApp ganha as janelas para exportar uma conversa em PDF com código de validação, mandar vários documentos ao cliente num único link seguro que vale 7 dias e ver o registro de uso da central (o primário vê também o da equipe).
- Os botões que abrem essas janelas aparecem nos menus da conversa nas próximas versões, conforme os menus chegarem à tela.
