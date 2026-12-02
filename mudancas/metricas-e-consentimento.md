---
tipo: novidade
---
## Changelog
- Métricas agregadas (desenho 10 Login v137, `bj-metricas.js`): `public/js/metricas.js` conta acessos, telas por módulo, conversões (Pedido de espaço, Assinatura de espaço, Conta criada) e a origem da visita, e manda ao servidor (`POST /metricas`, pública, com limite por IP). Acessos, telas e conversões só com o consentimento de desempenho; a origem só com o de publicidade; erros de tela sempre. Tabela `metrica_dia` (dia, tipo, chave, total), sem pessoa, IP ou navegador.
- Registro do consentimento de cookies no servidor (`POST /cookies/consentimento`, pública, com limite por IP): tabela `consentimento_cookies` com a escolha (aceitou, recusou, personalizou), as três categorias, a versão, a data e o usuário logado (nulo para visitante). O aviso e a janela de cookies não mudaram; só passaram a mandar a escolha.
- Painel do Master: seção nova "Métricas e cookies" (desenho 05 Perfis 1.2, `metr`), com período de 7 a 90 dias, cinco indicadores, gráfico de acessos por dia, uso por módulo, conversões e origem, consentimento de cookies e o catálogo de cookies e armazenamento; dados de demonstração só no navegador. Leitura por `GET /master/dados/metricas`, só do Master.
- Migration com as duas tabelas novas.

## Para o cliente
- O BlueJus passa a contar, por dia e sem identificar ninguém, quantos acessos e telas foram usados e quantos erros de tela aconteceram, para a equipe ver o que mais se usa e o que precisa de conserto. Acessos e uso só são contados de quem aceitou os cookies de desempenho; a origem da visita (campanha), só de quem aceitou os de publicidade.
- Quando você aceita, recusa ou personaliza os cookies, essa escolha fica registrada no BlueJus com a data, como prova do seu consentimento. O aviso de cookies continua com a mesma aparência.
