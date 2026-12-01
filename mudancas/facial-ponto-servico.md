---
tipo: interno
---
## Changelog
- Serviço `facial` do Ponto (M19.1, PR 1): contêiner Python novo em `facial-ponto/` (OpenCV 4.14 com os modelos YuNet e SFace do opencv_zoo, baixados no build com sha256 conferido), com `GET /saude` e `POST /analisar` (token Bearer, de 6 a 12 quadros JPEG de até 60 KB, prova de vida com giro do rosto para o lado sorteado e vetor de 128 números). Não grava nada.
- Compose: serviço `facial` no profile `facial` (desligado por padrão), só na rede interna nova `facial_net`, sem porta, raiz só de leitura, sem capabilities e com teto de 768m e 1 CPU em produção; php e worker entram na `facial_net` com `PONTO_FACIAL_URL` e `PONTO_FACIAL_TOKEN`.
- PHP: `App\Ponto\Facial\MotorFacial` com `HttpMotorFacial` (cliente `ponto_facial.client`, 5 s, sem redirecionamento; falha vira "indisponível", nunca exceção) e `MotorFacialNaoConfigurado`. O `app:conferir-segredos` passa a conferir o `PONTO_FACIAL_TOKEN` (vazio é só aviso).
- Workflow "Serviço facial do Ponto" (pytest no alvo teste) e roteiro `docs/runbooks/facial-ponto-em-producao.md`.

## Para o cliente
- Começamos a preparar o registro do ponto com reconhecimento facial feito pelo próprio BlueJus, sem empresa de fora: a imagem do rosto é conferida dentro do nosso servidor e não fica guardada. A opção ainda não aparece nas telas; ela chega nas próximas versões.
