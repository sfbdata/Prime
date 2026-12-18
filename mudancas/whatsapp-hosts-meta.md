---
tipo: seguranca
---
## Changelog
- WhatsApp (auditoria de segurança do PR 2.1): o download de mídia só manda o token do escritório para os hosts da Meta (`lookaside.fbsbx.com` e `graph.facebook.com`), por HTTPS na porta padrão, sem usuário na URL e sem seguir redirecionamento. Endereço fora da lista falha antes de qualquer pedido, com o host na mensagem da falha.
- O GET de verificação do webhook (`/api/webhooks/whatsapp-meta`) ganhou limite de 10 pedidos por minuto por IP (limitador `webhook_whatsapp_verificacao`, em `config/packages/whatsapp_webhook.yaml`): acima dele, 429 antes de conferir o token.

## Para o cliente
- Mais proteção no WhatsApp: a chave de acesso do escritório à Meta só é usada nos endereços da própria Meta, e o endereço que recebe as mensagens ficou mais resistente a tentativas de adivinhar a senha de cadastro.
