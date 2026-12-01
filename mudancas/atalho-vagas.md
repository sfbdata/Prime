---
tipo: novidade
---
## Changelog
- Atalho `/vagas` (pedido M5.3): responde 301 para `/vagas-juridicas`, levando a query string (`/vagas?p=esc` abre em "Quero contratar"). Rota `trabalho_externo_vagas_atalho` em `AtalhoDasVagasController`, liberada sem login no `security.yaml` (`^/vagas/?$`). O nginx de produção já manda o `/vagas` para o PHP; nada muda lá.
- O atalho não entra no sitemap: o endereço indexado continua sendo `/vagas-juridicas`.

## Para o cliente
- A página de vagas jurídicas ganhou um endereço curto para divulgar: bluejus.com.br/vagas. Quem abre o atalho cai direto na página de vagas.
