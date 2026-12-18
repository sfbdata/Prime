---
tipo: novidade
---
## Changelog
- WhatsApp pela API oficial, PR 2.6 (spec `docs/specs/whatsapp-api-oficial-1812.md`, §4.5), só o servidor: exportar a conversa em PDF gerado no servidor, com cabeçalho do escritório, transcrição, selo com código `WA-<ano>-XXXXXXXX`, QR Code da validação e impressão SHA-256 do conteúdo; o PDF fica guardado por chave para baixar de novo; a exportação vira nota na conversa e registro na trilha.
- Validação pública sem login em `/validar/whatsapp` (pelo código ou pelo QR), com limite por endereço: mostra só o código, a data, o escritório e as impressões SHA-256 do arquivo e do conteúdo, nunca o contato nem as mensagens.
- Pacote com link seguro: um link de 7 dias para o contato baixar vários anexos num ZIP (`/pacote/whatsapp/<token>`), em que o link guarda só a impressão do token; a mensagem ao contato leva o link, enviada como uma única mensagem pela fila que já existe; contagem de downloads e cada download na trilha. No registro exportado (PDF e impressão do conteúdo), o link do pacote aparece como `/pacote/whatsapp/[link protegido]`, sem o token.
- Dados da janela "Auditoria e registro de uso" (`/whatsapp/auditoria`): os registros do próprio usuário ou da equipe (só o usuário primário), com as contagens por tipo e os 60 mais recentes, sem texto de mensagem.
- Tabelas novas (migration `Version20261218150000`): registro exportado e link de download do WhatsApp, apagadas na purga do escritório.

## Para o cliente
- Preparação da central de WhatsApp: o escritório vai poder exportar uma conversa em PDF com selo e código de validação, que qualquer pessoa confere no site do BlueJus sem ver as mensagens, e mandar vários documentos ao cliente num único link seguro, que vale por 7 dias e registra cada download. Também fica pronto o registro de uso da central. Os botões chegam junto com a tela da central, numa próxima versão.
