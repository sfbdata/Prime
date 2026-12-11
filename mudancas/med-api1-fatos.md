---
tipo: novidade
---
## Changelog
- Master Med, API 1 (spec `docs/specs/master-med.md` 7.0, 7.1 e 8): nova rota `POST /api/med/v1/fatos`, no firewall próprio `med_api` (sem sessão, sem cookie). O Med manda um fato por mensagem, assinado com HMAC-SHA256 (4 cabeçalhos `X-Bluejus-*`, janela de 5 minutos, `hash_equals`, vetor de teste da spec conferido). Segredo só por variável de ambiente: `MED_FATOS_CHAVE_ID`, `MED_FATOS_SEGREDO` e o par `_2` para a troca; vazias, a rota responde 401 a tudo.
- Anti-repetição pelo identificador da mensagem (`med_fato_recebido`): a mesma mensagem duas vezes responde "repetido" e grava uma vez. 401 nunca grava o identificador.
- Lista fechada por tipo de fato: chave a mais, a menos, de formato errado ou da lista de proibidos (paciente, clínico, acesso, visitante) recusa a mensagem inteira com 422. O recibo e o registro de segurança (canal `audit`) guardam o código e o nome do campo, nunca o valor nem o corpo.
- Espelho: `conta.*`, `usuario.*`, `consumo.do_mes` e `ordem.*` atualizam as tabelas `med_*` do P1; fato mais velho que o gravado é descartado. Chamado, orçamento, artigo, indicação e visitas são validados e registrados, sem espelho até as abas deles.
- Limites de 600 pedidos por minuto por endereço e por chave (429 com `Retry-After`), corpo até 64 KB (413), `Cache-Control: no-store` em toda resposta de `/api/med/`.
- Sem migration. Variáveis novas documentadas em `.env`, `.env.test` e `.env.prod.example`.

## Para o cliente
- O BlueJus já sabe receber, com segurança, os avisos do Med BlueJus (conta criada, usuário, consumo do mês, resposta a um pedido do Master). Cada aviso chega assinado, e qualquer aviso que traga dado de paciente ou dado fora da lista combinada é recusado inteiro. Esses avisos vão alimentar o painel do Master Med, que mostra o estado vazio até o Med ser ligado.
