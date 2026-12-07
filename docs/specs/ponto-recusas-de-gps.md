# Ponto: gravar as batidas recusadas por GPS (frente 38, M4 fase 3)

Risco **ALTO** (ponto eletrônico). Aberta em 07/12/2026. Base `origin/master`. PR separado dos outros dois da frente
(`ponto-gps-melhor-leitura.md` e `ponto-cerca-gps-incerto.md`).

## 1. Fontes

- Pedido do Farlei (07/12/2026, M4): muitas mensagens de erro do GPS. Hoje a recusa não deixa rastro: não há como
  medir quantas são, de que tipo, nem com que precisão.
- **Decisão do Samuel (07/12/2026)**: gravar as batidas recusadas por GPS, com **dia e hora, motivo e precisão**.
  Nada aparece na tela. Tabela nova aprovada; migration `Version20261207190000`.
- A sede QNF 03 fica como está (decisão do dono de 11/09/2026).

## 2. O que é gravado

Tabela `ponto_batida_recusada`, entidade `App\Ponto\Entity\BatidaRecusada`:

| Coluna | Tipo | Observação |
|---|---|---|
| `id` | integer, PK | |
| `tenant_id` | FK escritório, obrigatória | `ON DELETE CASCADE` |
| `user_id` | FK usuário, obrigatória | `ON DELETE CASCADE` |
| `ocorrida_em` | timestamp, obrigatória | a chegada do pedido ao servidor |
| `motivo` | texto curto, obrigatório | enum `MotivoDaRecusaDeGps` |
| `precisao_gps` | numérico, opcional | em metros; nulo quando não veio ou não é número possível |

Índice por (`tenant_id`, `ocorrida_em`). **Nenhuma coordenada, sede, distância ou texto livre é gravado**: só o que
foi aprovado, mais a pessoa e o escritório (sem eles a linha não diz nada e não pode ser apagada com a conta).

Motivos (`MotivoDaRecusaDeGps`), um por recusa de GPS que o `POST /ponto/batida` já devolve:

| Motivo | Recusa de hoje |
|---|---|
| `fora_do_raio` | 403, cerca FORA |
| `gps_impreciso` | 422, cerca INCERTA |
| `sem_posicao` | 422, latitude ou longitude ausente (`geo_obrigatoria`) |
| `posicao_invalida` | 422, coordenada que não é número ou fora da faixa, precisão inválida |

## 3. Regras

- **R1** Só as quatro recusas acima gravam. As outras recusas da batida (permissão, CSRF, envio repetido, fila,
  intervalo, facial, motivo do trabalho externo) não gravam.
- **R2** A recusa fora do raio que vira batida de trabalho externo válida não é recusa: não grava. A tentativa
  anterior, que foi recusada, grava.
- **R3** A gravação **nunca muda a resposta**: mesmo código, mesmo JSON, mesmos textos. Se a gravação falhar, a
  falha vai para o log e a pessoa recebe a recusa de sempre.
- **R4** A linha é gravada em transação própria, curta, sem tocar na batida (que não existe). Passa por um UseCase
  (`RegistrarBatidaRecusadaUseCase`) com Input DTO; o controller só chama.
- **R5** Multi-tenant: a linha leva o escritório da sessão; toda consulta do repositório filtra por escritório.
- **R6** Nenhuma tela, rota, texto ou aviso novo. A consulta fica para a produção (leitura) e para uma fase futura.
- **R7** Exclusão de conta e de escritório: as linhas saem junto (cascade), e a tabela entra nos inventários que o
  projeto mantém para isso (testes de arquitetura de dados pessoais, exclusão LGPD, exportação), seguindo o que
  esses testes exigirem de uma tabela nova com `user_id`.
- **R8** A batida recusada só no aparelho (botão bloqueado pela tela, sem pedido ao servidor) não é gravada: limite
  conhecido desta fase.
- **R9** Precisão: gravada quando o pedido traz um número finito maior que zero, com duas casas; senão nulo.

## 4. Testes

- Unit do UseCase e da entidade (motivo obrigatório, precisão opcional).
- Functional do controller: cada um dos quatro motivos grava uma linha com o motivo, a hora e a precisão certos, e a
  resposta é idêntica à de hoje; batida aceita não grava; trabalho externo válido não grava; outra recusa (por
  exemplo CSRF ou tipo inválido) não grava; falha na gravação não muda a resposta.
- Repositório: filtro por escritório.
- Migration: só a tabela nova (skill `criar-migration`: fotografar a divergência antes, tirar o que for de outra
  frente).

## 5. Fora desta fase

Tela ou relatório das recusas; prazo de retenção das linhas (pergunta ao Samuel); distância e sede na linha (não
aprovadas); recusas que acontecem só no aparelho.

## 10. Segunda entrega (decisões de 07/12/2026, PR seguinte ao #1070)

Decisões do Samuel, pelo Coordenador: guardar as recusas por **12 meses**, com limpeza agendada; motivo próprio
para o escritório sem sede válida; limite de frequência. Sem tabela, sem coluna, sem migration e sem mudança na tela
nem na resposta ao aparelho.

### 10.1 Limpeza de 12 meses
- **G1** Uma tarefa agendada apaga de `ponto_batida_recusada` as linhas com `ocorrida_em` anterior a
  `agora - 12 meses` (`BatidaRecusada::GUARDA_EM_MESES = 12`), de todos os escritórios, numa instrução só
  (`DELETE ... WHERE ocorrida_em < :corte`), sem carregar entidade.
- **G2** A linha com exatamente 12 meses fica; só sai a anterior ao corte.
- **G3** Roda uma vez por dia pelo agendador que o sistema já tem (`App\Shared\Scheduler\AgendaDeTarefas`), do jeito
  que as outras limpezas diárias estão registradas ali (mesmo padrão de comando, de nome e de teste da agenda).
- **G4** Devolve e registra no log quantas linhas apagou. Rodar duas vezes seguidas não falha (a segunda apaga 0).
- **G5** A limpeza é global de propósito (não há leitura por escritório): é a exceção consciente ao filtro por tenant,
  dita no docblock do método do repository.

### 10.2 Motivo `sem_sede`
- **S1** `MotivoDaRecusaDeGps::SemSede = 'sem_sede'`: a recusa FORA em que a cerca não achou nenhuma sede válida
  (`PosicaoNaCerca::$sede === null`). Com sede (mesmo longe) continua `fora_do_raio`; INCERTA continua
  `gps_impreciso`.
- **S2** A coluna `motivo` é texto: não há migration. As linhas já gravadas ficam como estão.
- **S3** A resposta ao aparelho (403 e o texto "O registro exige estar dentro do raio de uma sede do escritório.")
  não muda.

### 10.3 Limite de frequência
- **F1** O limite é sobre a **gravação da recusa**, nunca sobre a batida: a rota `POST /ponto/batida` não passa a
  recusar nem a atrasar ninguém por frequência (risco ALTO: uma batida legítima não pode ser barrada por isso).
- **F2** Limitador `ponto_batida_recusada`, janela deslizante, **30 gravações a cada 10 minutos por pessoa**
  (chave: id do usuário). Em arquivo próprio de configuração, no padrão dos outros limitadores.
- **F3** Acima do limite, a recusa responde exatamente igual e **não grava** a linha. Não há erro, log de erro nem
  resposta diferente.
- **F4** O limite é consumido só quando há recusa de GPS (os 6 pontos de hoje), nunca na batida aceita.
- **F5** Falha do limitador (cache fora) não derruba a recusa: vale a regra R de "a gravação nunca muda a resposta";
  na dúvida, não grava.

### 10.4 Testes
- Unit: o corte de 12 meses (borda G2), `SemSede` em `daSituacaoDaCerca` (ou método que o substitua, mantendo os
  casos de hoje), o use case não gravando acima do limite.
- Integração: a limpeza apaga só o que passou de 12 meses e devolve a contagem; a agenda tem a tarefa.
- Functional: escritório sem sede grava `sem_sede`; a 31ª recusa em 10 minutos responde igual e não grava; a
  batida aceita depois disso entra normalmente.

### 10.5 Estado da entrega (pausa de 07/12/2026, fim do expediente)

Worktree `ponto-recusas-limpeza-0712`, commit local `502a8ffe3` (sem push). **Nenhum teste rodou ainda, nem o
`scripts/qa.sh`: nada abaixo está validado.**

Escrito:
- Limpeza: tarefa `app:ponto:limpar-recusas` no agendador (todo dia, 1h30), UseCase, DELETE em DQL,
  `GUARDA_EM_MESES = 12`, nome da tarefa em `translations/moldura` (pt_BR e en).
- `sem_sede`: caso `SemSede` no enum e `daPosicaoNaCerca` no lugar da chamada do controller. Uma asserção
  existente mudou (`BatidaRecusadaTest::testValoresDosMotivos` espera 5 motivos).
- Limite: `config/packages/ponto_recusas.yaml` (30 a cada 10 minutos), consumido no
  `RegistrarBatidaRecusadaUseCase`.

Falta:
1. Rodar os testes escritos (unit, integração, agenda, `NomeDaTarefaAgendadaTest`) e corrigir o que cair.
2. Functional do escritório sem sede (`sem_sede`).
3. Functional da 31ª recusa: o cache de teste zera a cada requisição, então trocar o serviço
   `limiter.ponto_batida_recusada` por um em memória, como o `AlterarSenhaPerfilTest`; mais um teste de
   integração com o limitador real.
4. `mudancas/ponto-recusas-limpeza-0712.md` e `python3 scripts/mudancas.py validar`.
5. `scripts/qa.sh`, revisão (`feature-review-agent`, risco ALTO), suíte, push e PR.

Próximo comando, de dentro da worktree:
`../../../scripts/frente-testar.sh ponto-recusas-limpeza-0712 tests/Ponto`
