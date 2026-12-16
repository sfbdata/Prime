---
tipo: interno
---
## Changelog
- CI: o `postgres:15` dos testes passa a vir de `mirror.gcr.io/library` (espelho do Docker Hub) e o gitleaks de `ghcr.io/gitleaks/gitleaks`, com o mesmo digest fixado. Em 16/12/2026 o runner do GitHub passou a receber `incorrect username or password` do Docker Hub e nenhum check rodava.

## Para o cliente
- Os testes automáticos que conferem cada melhoria antes de ela chegar ao sistema agora dependem de menos serviços de fora e ficam menos sujeitos a parar.
