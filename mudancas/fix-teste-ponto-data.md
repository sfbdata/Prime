---
tipo: interno
---
## Changelog
- Testes: a trilha de eventos do Ponto usava o dia 1 do mês atual como base e lançava uma justificativa 2 dias depois. Nos dias 1 e 2 do mês essa data ficava no futuro, a tela recusava o lançamento e o teste falhava. A base agora é o dia 1 do mês anterior.
