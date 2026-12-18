---
tipo: interno
---
## Changelog
- WhatsApp pela API oficial, PR 2.1 (spec `docs/specs/whatsapp-api-oficial-1812.md`): webhook `/api/webhooks/whatsapp-meta` que confere a assinatura da Meta sobre o corpo bruto, responde 200 na hora e passa o aviso para a fila `whatsapp`; idempotência pelo id do aviso; recebimento de texto, mídia (foto, documento, áudio, vídeo, figurinha), contato, localização (latitude, longitude, nome e endereço), reação ligada à mensagem de origem pelo wamid e carimbos de entrega e leitura; download da mídia para o armazenamento por chave, com conferência do hash e do tipo pelo conteúdo; trilha com corrente de hash por escritório.
- Tabelas novas (migration `Version20261218120000`): contato, consentimento, conversa, atendimento, mensagem, anexo, evento recebido e trilha do WhatsApp, todas com escritório explícito e apagadas na purga do escritório.
- Fila `whatsapp` no worker (docker-compose de desenvolvimento e de produção) e limpeza diária dos ids de aviso com mais de 30 dias (`app:whatsapp:limpar-avisos`, 1h50).

## Para o cliente
- Preparação da central de WhatsApp: o sistema já sabe receber e guardar com segurança as mensagens, fotos, áudios, documentos, localizações e reações que chegarem pelo número oficial do escritório. A tela para ver e responder as conversas chega numa próxima versão.
