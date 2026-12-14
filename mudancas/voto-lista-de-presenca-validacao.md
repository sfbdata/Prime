---
tipo: novidade
---
## Changelog
- Voto: a lista de presença leva no fim um código de validação (`BJL-...`) com QR. A página pública `/voto/validar/{codigo}` confere a assinatura (HMAC, sem tabela) e mostra entidade, assembleia, data, total de participantes, quando foi gerada e se era parcial; avisa se a lista mudou depois. Nunca nome, CPF nem voto. Limite de 20 consultas por minuto por IP e `noindex`.

## Para o cliente
- Voto: a lista de presença agora sai com um código e um QR Code no fim. Quem receber o documento aponta a câmera do celular e confere, sem precisar de conta, se a lista foi mesmo gerada pelo BlueJus, de qual assembleia é, quantas pessoas participaram e se houve mudança depois. A página não mostra o nome, o CPF nem o voto de ninguém.
