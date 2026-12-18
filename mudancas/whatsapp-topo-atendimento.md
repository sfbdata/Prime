---
tipo: novidade
---
## Changelog
- Topo da tela do WhatsApp com o número conectado: selos "Conectado · número", "Conta verificada" ou "Verificação pendente" e "Atendimento aberto" ou "Fora do horário", com dias e horas na dica (desenho 22, linhas 271 e 272).
- "Digitando" dos colegas na central: nova rota POST /whatsapp/central/conversas/{id}/digitando (204), aviso no máximo a cada 1,2 s enquanto a pessoa escreve; a marca vale 7 s (como no desenho) num cache por escritório, fora do banco. A lista e a conversa aberta trazem o campo `digitando` com o nome do colega.
- Na lista, ícone piscando e etiqueta "{nome} digitando…" no lugar da situação; no cabeçalho da conversa, "{nome} está digitando…" em verde.

## Para o cliente
- No topo da tela do WhatsApp aparecem o número conectado, se a conta já foi verificada pela Meta e se o atendimento está aberto agora ou fora do horário. Passe o mouse em cada um para ver os detalhes.
- Quando um colega está escrevendo numa conversa, você vê "fulano digitando…" na lista e no cabeçalho da conversa, para duas pessoas não responderem o mesmo cliente ao mesmo tempo.
