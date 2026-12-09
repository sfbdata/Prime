---
tipo: novidade
---
## Changelog
- Ponto: conferência do local depois da batida aceita pela rede do escritório (spec `docs/specs/ponto-sem-gps-rede-do-escritorio.md` §5). Rota nova `POST /ponto/batida/{id}/conferencia` (`ponto_batida_conferencia`), com CSRF e o módulo do ponto: recebe latitude, longitude e precisão, avalia na cerca das sedes ativas e grava `conferido` (dentro do raio) ou `divergente` (fora) na tabela nova `ponto_conferencia_de_local` (migration `Version20261208320000`). GPS impreciso responde `incerta` e não grava.
- Só a batida da própria pessoa, do mesmo escritório e aceita pela rede; até 10 minutos depois da hora da batida (422 depois disso); uma conferência por batida (409 na segunda, inclusive em dois pedidos ao mesmo tempo); batida de outra pessoa ou de outro escritório responde 404. A conferência não muda a batida, o NSR, o comprovante nem o cálculo da folha.
- Trilha: eventos novos "Local da batida conferido" e "Local da batida divergente", com a batida, o resultado, a sede e a distância (sem IP e sem a rede). Backup do escritório leva o resultado (sem a coordenada); a purga do escritório apaga as conferências.
- A resposta de sucesso do `POST /ponto/batida` passa a trazer `data.id` na batida aceita pela rede (as outras respostas seguem iguais). Tela do Ponto: depois da batida aceita pela rede, lê o GPS por até 10 minutos e manda a leitura sozinha, no máximo 3 envios, sem aviso e sem fila sem internet.
- Espelho: selo "Local divergente" (ícone de localização) no dia com batida de conferência divergente, ao lado do selo "Rede do escritório". O resultado vem na mesma consulta das batidas, sem uma consulta por linha.

## Para o cliente
- No Ponto, depois de uma batida aceita pela internet do escritório, o sistema confere sozinho, nos 10 minutos seguintes, se a localização do aparelho estava na sede. Quem bate o ponto não vê nenhuma tela nova.
- Quando a localização lida fica fora da área da sede, o dia mostra a etiqueta "Local divergente" no espelho do ponto, para o gestor olhar. A batida continua valendo, com as mesmas horas no espelho.
- O histórico do ponto registra o resultado dessa conferência.
