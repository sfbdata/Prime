---
tipo: interno
---
## Changelog
- Testes: a fábrica de obrigações de cobrança sorteava o vencimento até "agora" e às vezes caía no próprio dia. Com 0 dia de atraso o sistema zera encargos e honorários, e os testes do "Receber" com honorário acrescido falhavam de vez em quando (132000 virava 120000). O vencimento sorteado agora é de no mínimo 1 dia atrás.
