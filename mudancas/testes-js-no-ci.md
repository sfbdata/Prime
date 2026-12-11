---
tipo: interno
---
## Changelog
- CI: o job "Lints e testes unitários" (qualidade.yml) passa a rodar `node --test tests/js/*.test.cjs`. Os testes voto-nulo e voto-pautas voltaram a passar: o DOM falso deles ganhou insertBefore, firstChild, childNodes, o campo tipo da pauta e o querySelectorAll que filtra pelo seletor.
