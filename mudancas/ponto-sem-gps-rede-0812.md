---
tipo: novidade
---
## Changelog
- Ponto: a batida sem GPS entra pela rede do escritório (spec `docs/specs/ponto-sem-gps-rede-do-escritorio.md` §4). Quando o `POST /ponto/batida` chega sem latitude ou sem longitude, a cerca vale, não veio da fila sem internet e o IP público do pedido (embaralhado) é rede conhecida de uma sede ativa do escritório (vista em 2 dias diferentes ou por 2 pessoas nos últimos 14 dias), a batida é gravada na sede da rede, sem coordenada, com a marca nova `registro_ponto.validada_pela_rede` (migration `Version20261208290000`).
- Fora disso, a resposta de hoje, sem mudança: 422 "Geolocalização é obrigatória para registrar o ponto." e a recusa `sem_posicao`. Com posição enviada, a regra da cerca segue igual (fora do raio, GPS impreciso e coordenada inválida continuam recusando). A falha na consulta da rede vai para o log, sem o IP, e vale como rede não conhecida.
- A batida aceita pela rede segue o fluxo normal (alerta de intervalo, facial, NSR, comprovante), responde com `data.sede` e `data.pelaRede`, ganha o evento "Batida aceita pela rede do escritório" na trilha (id da batida, id e nome da sede; sem rede e sem IP) e não ensina rede.
- Tela do Ponto: o toque sem posição, com internet, vai ao servidor sem coordenada; se a rede não for conhecida, a tela vermelha de hoje. Sem internet, ou no toque do trabalho externo, a tela vermelha de hoje, direto, e a batida sem posição nunca vai para a fila.
- Espelho: selo "Rede do escritório" no dia com batida aceita pela rede, ao lado do de home office. O cálculo da folha não muda. A marca vai também para a batida ajustada, o detalhe da trilha e o backup do escritório.
- Comprovante: a batida aceita pela rede traz "Rede do escritório" no local do registro (antes sairia "Geolocalização não exigida"). O formato do comprovante não muda.

## Para o cliente
- No Ponto, quando o computador não consegue informar a localização, a batida feita pela internet do escritório agora é aceita. O sistema reconhece a internet da sede pelas batidas anteriores feitas com a localização funcionando.
- No espelho do ponto, o dia com uma batida aceita assim mostra a etiqueta "Rede do escritório".
- O comprovante dessa batida mostra "Rede do escritório" como local do registro.
- Fora da internet do escritório, sem localização, a batida continua não sendo registrada, com a mesma mensagem de antes.
