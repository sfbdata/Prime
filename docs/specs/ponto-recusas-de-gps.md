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
