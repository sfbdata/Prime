---
tipo: alteracao
---
## Changelog
- Facial do Ponto: o serviço `facial` ganha o `POST /pose` e o sistema ganha o `POST /ponto/facial/pose`, que respondem a pose do rosto num quadro para a câmera guiar a pessoa ao vivo. O desafio da prova de vida passa a valer 120 s. O nginx de produção deixa no máximo 2 consultas de pose ao mesmo tempo.
- Facial do Ponto: a câmera espera a pessoa acertar cada passo, a seta fica verde no movimento certo e o vídeo se ajusta ao rosto na oval. Sem a consulta da pose, vale a captura por tempo.

## Para o cliente
- No Ponto, a câmera do reconhecimento facial agora espera você: a seta fica verde quando o movimento está certo, a tela avisa o que corrigir e a imagem se ajusta sozinha ao seu rosto.
