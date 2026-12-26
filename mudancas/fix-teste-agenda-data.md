---
tipo: interno
---
## Changelog
- O teste da sincronia das datas com o Google (SincronizacaoDeDatasComGoogleTest) passa a usar um "agora" fixo no meio do ano. Com o relógio real, entre 25/12 e 24/01 a janela da sincronia (30 dias antes a 365 depois) tem dois Natais e o teste, que procura um só, falhava. O código da sincronia não mudou.

## Para o cliente
- A sincronia da Agenda com o Google continua igual: os feriados, recessos e aniversários da equipe seguem indo para a agenda do Google do mesmo jeito. Esta mudança só conserta uma conferência automática interna do sistema.
