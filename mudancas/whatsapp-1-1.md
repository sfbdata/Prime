---
tipo: interno
---
## Changelog
- Domínio `App\Whatsapp` (frente WhatsApp pela API oficial da Meta, PR 1.1 da spec `whatsapp-api-oficial-1812`): tabelas `whatsapp_conexao` e `whatsapp_configuracao`, migration Version20261218110000.
- Três travas antes da tela: chave `whatsapp` do Master (nasce desligada), liberação por escritório na aba WhatsApp do Master e a permissão `modules.whatsapp.view`. Só usuário primário conecta o número.
- Tela Conectar WhatsApp com o aceite das quatro declarações. O aceite fica registrado com a versão do escritório (`VersaoDoAceiteDoWhatsapp`) e a conexão passa a "Conectando"; a ligação real com a Meta vem no PR 1.2.
- `CofreDoWhatsapp` cifra o token da Meta (XChaCha20-Poly1305, chave `WHATSAPP_CRYPTO_KEY`, conferida pelo `app:conferir-segredos`). `ClienteDaMeta` com interface, cliente HTTP da Graph API e falso para os testes.
- Aba WhatsApp no topo, item no menu lateral e as tabelas novas na purga do escritório.

## Para o cliente
- Primeiro passo da central de WhatsApp do BlueJus, ligada ao WhatsApp oficial do escritório. Por enquanto ela fica desligada para todos e ninguém vê mudança. Quando for liberada para o seu escritório, a aba WhatsApp aparece no topo.
