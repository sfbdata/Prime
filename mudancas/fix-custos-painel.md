---
tipo: correcao
---
## Changelog
- Painel do Master, seção "Custos e infraestrutura": voltou a carregar. Desde a primeira sincronização dos vínculos de convênio (25/11), a conta sem vínculo chega ao painel com o convênio vazio, e a apuração da receita recusava esse vazio com erro 500 (`ApuracaoDeCustos::convenioEmCentavos`), deixando o Mês e as tabelas em branco com o aviso "Não foi possível carregar os custos". Agora a conta sem convênio entra na receita só com o preço do plano.

## Para o cliente
- No Painel do Master, a área de custos da plataforma voltou a abrir normalmente, com o mês, os totais e as tabelas.
