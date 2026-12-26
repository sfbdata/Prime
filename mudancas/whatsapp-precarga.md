---
tipo: novidade
---
## Changelog
- WhatsApp, pré-carregamento da caixa (spec whatsapp-api-oficial-1812, A10; desenho 22, C33):
  - `public/js/whatsapp/precarga.js`, incluído em toda página de quem tem o WhatsApp no menu por `layout/_globais/whatsapp_precarga.html.twig` (as mesmas três travas do menu lateral). Na entrada do sistema faz uma consulta à lista de conversas (a mesma que a central pede a cada 5 segundos, sem gravar nada no servidor), e de novo só quando a última tentativa passou de 30 minutos; a tentativa é gravada antes da consulta, então várias abas não repetem e uma recusa (o Master fora do escritório recebe 403) não volta a cada página. Define o `window.BJWA` do desenho (`preload`, `quando`).
  - No navegador fica só a hora, a origem, a contagem e de quem é (escritório:usuário), nunca conversa nem contato; outra pessoa no mesmo navegador não herda a hora.
  - Topo do módulo (F07, L271 e L1219): "Caixa carregada na entrada do sistema · atualizada às HH:MM", com a dica do desenho. A central remarca a hora a cada lista carregada.
  - Splash (C33, L1203 e L1204): com a caixa carregada há menos de 1 hora, a variante rápida (some em 0,9 s) e o texto "Conversas já carregadas na entrada do sistema"; senão, a lenta de sempre.
- Sem migration e sem rota nova.

## Para o cliente
- Ao entrar no sistema, a caixa do WhatsApp já fica carregada. Quem abre a central logo depois vê as conversas mais rápido, e o topo mostra a hora da última atualização.
