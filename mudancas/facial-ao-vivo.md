---
tipo: interno
---
## Changelog
- Facial do Ponto: o serviço `facial` ganha o `POST /pose` e o sistema ganha o `POST /ponto/facial/pose`, que respondem a pose do rosto num quadro para a câmera guiar a pessoa ao vivo. O desafio da prova de vida passa a valer 120 s. O nginx de produção deixa no máximo 2 consultas de pose ao mesmo tempo.
