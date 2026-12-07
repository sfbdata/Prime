# Ponto: a batida com GPS incerto é aceita (frente 38, M4 fase 2)

Risco **ALTO** (ponto eletrônico, regra da cerca). Aberta em 07/12/2026. Base `origin/master`. PR separado do da
melhor leitura (`docs/specs/ponto-gps-melhor-leitura.md`).

## 1. Fontes e a decisão que esta spec reabre

- Pedido do Farlei (07/12/2026, M4): muitas mensagens de erro do GPS com a pessoa dentro do raio.
- Produção, 30 dias: precisão p50 de 17,5 m e p90 de 106 m; 24% das batidas com precisão acima de 50 m.
- **Decisão do Samuel (07/12/2026)**: a batida com GPS incerto (o círculo da precisão encosta no raio: distância
  menos precisão menor ou igual ao raio) é **aceita normalmente, sem aviso**. Só recusa quando há certeza de estar
  fora (distância menos precisão maior que o raio).
- **Teto de precisão: 100 m** (decisão do Samuel, 07/12/2026; a primeira proposta era 250 m). Passa quem está a até
  o raio mais 100 m. Acima do teto vale o fluxo de hoje.
- **Decisão do Coordenador (07/12/2026)**: um evento
  "aceita pela margem", com a precisão, na trilha que já existe. Sem coluna, sem tabela e sem tela.
- **Esta spec reabre a decisão do dono de 11/09/2026** ("a cerca continua bloqueando", registrada em
  `docs/specs/ponto-batida-nao-se-perde-no-navegador.md`, seção "Decisão do dono em 11/09/2026", e a regra da E12 em
  `docs/specs/ponto-desenho-0811.md`, "com a precisão até 50 m"). A cerca continua bloqueando quem está com certeza
  fora; o que muda é o teto da margem, de 50 m para 100 m.

## 2. A regra (`CercaDoPonto::classificar`)

`TETO_DA_PRECISAO_METROS` passa de 50 para **100**. O resto da regra fica igual:

| Situação | Condição | Resposta |
|---|---|---|
| DENTRO | distância <= raio (qualquer precisão), **ou** distância - precisão <= raio com precisão <= 100 m | grava |
| INCERTA | nenhuma sede DENTRO, alguma com distância - precisão <= raio e precisão > 100 m | 422 "GPS impreciso", como hoje |
| FORA | o resto (distância - precisão > raio em todas, sem sede válida) | 403 "fora do raio", como hoje |

- Bordas: precisão de exatamente 100 m aceita; 100,01 m com o centro fora é INCERTA. Distância menos precisão igual
  ao raio aceita.
- A sede gravada na batida continua sendo a mais próxima entre as aceitas.
- Os textos e os códigos das recusas (FORA e INCERTA), o trabalho externo fora do raio e a tela não mudam. A tela
  já deixa tentar quando a posição é indeterminada (`PontoBatida.avaliarPosicao`), e o aviso "GPS impreciso (N m).
  O sistema ainda validará..." continua como está.

## 3. Evento "aceita pela margem"

- `PosicaoNaCerca::aceitaPelaMargem()`: verdadeiro quando a situação é DENTRO e **nenhuma** sede tem a distância
  até o raio (a batida só entrou por causa da precisão). Com várias sedes, quem está com certeza dentro de uma delas
  não gera o evento, mesmo que a sede gravada (a mais próxima entre as aceitas, regra que não muda) seja outra. Vale para qualquer precisão até o teto, inclusive as
  de até 50 m que já entravam: assim a trilha mede o quanto a margem é usada.
- Quando a batida é **gravada** e `aceitaPelaMargem()` é verdadeiro, o controller registra na trilha existente
  (`TrilhaDoPonto::registrar`), na mesma transação da batida, uma ação própria com o detalhe: id da batida, sede,
  distância, raio e precisão (metros, arredondados). Batida de trabalho externo, home office ou com a geolocalização
  desligada não gera o evento.
- A ação aparece na auditoria do Ponto como as outras (rótulo no catálogo, pt_BR e en), sem tela nova. Nada muda na
  resposta ao aparelho.

## 4. Testes

- `CercaDoPontoTest`: os casos do teto antigo passam a valer no teto novo (51 m a 100 m com o círculo encostando:
  DENTRO; acima de 100 m: INCERTA; certeza de fora: FORA em qualquer precisão), as bordas da seção 2, várias sedes.
  Os casos que afirmavam INCERTA entre 50 m e 100 m mudam de expectativa, por ser a regra nova.
- Unit de `PosicaoNaCerca::aceitaPelaMargem()`.
- Functional do controller: batida com precisão de 97 m e o centro a até 97 m além do raio grava (200), com a sede,
  e deixa uma linha "aceita pela margem" na trilha; dentro do raio não deixa linha; precisão de 300 m com o centro
  fora continua 422 com o mesmo texto; certeza de fora continua 403 com o mesmo texto.
- `e2e/tests/ponto-batida-cerca.spec.js` e os testes do JS que citam o teto: ajustar só o valor que mudou.

## 5. Fora desta fase

Raio de 100 m e a coordenada da sede QNF 03; gravar as recusas; batida sem posição na fila.
