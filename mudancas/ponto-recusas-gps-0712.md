---
tipo: novidade
---
## Changelog
- Ponto: as batidas recusadas por GPS no `POST /ponto/batida` passam a ser gravadas na tabela nova `ponto_batida_recusada` (migration `Version20261207190000`), com o escritório, a pessoa, a hora da chegada do pedido (`ocorrida_em`), o motivo (`fora_do_raio`, `gps_impreciso`, `sem_posicao`, `posicao_invalida`) e a precisão do GPS em metros (nula quando não veio número possível). Nenhuma coordenada, sede, distância, IP ou texto livre é gravado.
- A resposta da batida não muda (mesmo código, mesmo JSON, mesmos textos). A gravação é por DBAL, em transação própria (`RegistrarBatidaRecusadaUseCase` e `BatidaRecusadaRepository`); se falhar, a falha vai para o log e a pessoa recebe a recusa de sempre.
- As outras recusas da batida (permissão, CSRF, envio repetido, fila, intervalo, facial, motivo do trabalho externo) e o trabalho externo aceito não gravam. Nenhuma tela, rota ou texto novo.
- As linhas saem com a pessoa e com o escritório (FKs em cascata) e entram na ordem de deleção da purga do escritório.

## Para o cliente
- No Ponto, quando o sistema não aceita uma batida por causa da localização do celular (fora do raio da sede, GPS impreciso, localização ausente ou inválida), o BlueJus agora guarda o dia e a hora, o motivo e a precisão do GPS daquela tentativa. Isso ajuda a entender e reduzir os erros de localização. A tela e as mensagens continuam iguais, e nenhuma localização da pessoa é guardada nesse registro.
