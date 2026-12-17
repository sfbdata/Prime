# Voto: Central de controle da assembleia, com Iniciar e Encerrar (D8)

Risco **ALTO**: muda quando a mesa pode abrir votação e quem conta como presente.
Origem: desenho 18 do Farlei de 16/12/2026 (seção 16-B da especificação dele). Escrita em 17/12/2026.

**Situação: rascunho.** P2, P3, P7 e as cinco colunas estão aprovadas pelo Coordenador. P1, P4, P5 e P6 estão
**aguardando Samuel** (seção 11). Nada se implementa antes dessas respostas e da publicação da v3.43.0 com o #1197.

O inventário do desenho, item a item e com as medidas, está em `bluejus-coordenacao/inventario-1712-voto-central-controle.md`.

## 1. O pedido

Uma tela só para a mesa conduzir a assembleia: a ordem do dia à esquerda, a votação atual no meio e o credenciamento à
direita. Ela também inicia e encerra a assembleia, com o nome de quem fez e a hora.

## 2. Como é hoje

- O telão projeta e também conduz: abrir, liberar várias, suspender, retomar, encerrar, encerrar todas.
- A assembleia não tem início nem fim próprios. Ela "começa" quando a primeira pauta abre e "acaba" quando a última
  encerra, o prazo dela vence ou a assembleia é arquivada (`Assembleia::acabou()`).
- A presença é gravada sozinha, pelo primeiro gesto na cédula depois da primeira pauta aberta (`voto-presenca-1612.md`).
- A mesa não lança presença à mão.

## 3. Entregas

| Entrega | Conteúdo | Depende de |
|---|---|---|
| A | Iniciar e Encerrar assembleia: colunas, regras, trilha e testes | #1197 e v3.43.0 no ar; P1 |
| B | A tela da Central e "Encerrar e liberar a próxima" | A; P6; entra junto com a D10 |
| C | Credenciamento pela mesa | A; P4 e P5 |

A D10 (celular com a tela de espera e "Assembleia encerrada") tem spec própria. A B não entra sem ela: a Central diz que
os celulares mostram a espera e o encerramento, e hoje eles não mostram.

## 4. Dados (`Version20261216150000`, reservada para a entrega A)

| Tabela | Coluna | Tipo |
|---|---|---|
| `voto.assembleia` | `iniciada_em` | `TIMESTAMP(0)`, nula |
| `voto.assembleia` | `iniciada_por_nome` | `VARCHAR(180)`, nula |
| `voto.assembleia` | `encerrada_em` | `TIMESTAMP(0)`, nula |
| `voto.assembleia` | `encerrada_por_nome` | `VARCHAR(180)`, nula |
| `voto.assembleia_unidade` | `presente_por_nome` | `VARCHAR(180)`, nula |

- A migration só acrescenta colunas nulas. Não preenche as assembleias antigas: a situação delas é calculada (seção 5).
- `presente_por_nome` vazio quer dizer que a própria pessoa registrou a presença. Preenchido, foi a mesa.

| Ação | Início e fim | `presente_por_nome` |
|---|---|---|
| Reiniciar a simulação | apaga | apaga |
| Duplicar a assembleia | nasce vazio | nasce vazio |
| Gerar novo link, em andamento | fica | **fica, com a presença** (seção 8) |
| Excluir o histórico | fica na casca | sai com a unidade |

## 5. Situação da assembleia

Só existe para assembleia publicada. É calculada em um lugar só, na entidade:

| Situação | Quando |
|---|---|
| Não iniciada | sem `iniciada_em` e nenhuma pauta da ordem do dia já foi aberta |
| Em andamento | tem `iniciada_em` ou alguma pauta já foi aberta, e ainda não acabou |
| Encerrada | `acabou()` |

`acabou()` passa a ser verdadeiro também com `encerrada_em` preenchida. Com as colunas vazias, o resultado é **idêntico**
ao de hoje.

O texto da barra usa as colunas. Sem elas (assembleia antiga, ou que terminou sozinha):

- início: a hora e o nome de quem abriu a primeira pauta, que já estão gravados nela;
- fim: "Encerrada em {hora}", sem nome, com a hora da última pauta encerrada (P3).

## 6. Regras de Iniciar e Encerrar (entrega A)

### 6.1 Iniciar

1. Só assembleia publicada, não arquivada, com histórico e não iniciada. A segunda vez recusa: "A assembleia já foi
   iniciada."
2. Grava a hora e o nome de quem iniciou. Não abre pauta, não trava a lista e não grava presença.
3. **P1, aguardando Samuel.** Pela recomendação, abrir a primeira pauta por qualquer caminho (Central, telão, Gestão,
   horário programado) inicia a assembleia sozinha e grava o mesmo nome e a mesma hora da abertura.

### 6.2 Encerrar

1. Só com a assembleia em andamento. Antes, encerra as pautas de prazo vencido, como o arquivamento já faz.
2. Com pauta aberta ou suspensa, recusa: "Encerre a votação aberta antes de encerrar a assembleia."
3. Pauta ainda aguardando não impede (P2). A confirmação diz quantas ficam sem votação, inclusive as programadas.
4. Depois de encerrada, abrir, liberar em lote, abrir por horário programado e devolver pauta retirada recusam: "A
   assembleia foi encerrada."
5. Não há "reabrir": o desenho não tem. A confirmação avisa que nenhuma matéria pode mais ser liberada.

### 6.3 O que passa a respeitar o encerramento

| Onde | Mudança |
|---|---|
| Presença, abertura do link, ocorrência, correção de contato, inclusão de participante, novo link | Nenhuma: já usam `acabou()` |
| `ordemDoDiaEncerrada()` (excluir histórico) | Encerrada com pauta aguardando também conta como terminada |
| `exigirApagavel()` | Pauta programada que não vai mais abrir deixa de impedir |
| `podeAlterarEdital()` | Encerrada trava o edital, mesmo sem nenhuma pauta votada |
| `GerarListaDePresencaUseCase` | O "PARCIAL" olha só o estado das pautas. Encerrada com pauta aguardando precisa sair como final |
| `aProgramar()` e `deveAbrirPorProgramacaoEm()` | Encerrada não entra |
| Ata e minuta | A pauta que não foi votada sai como hoje sai a que aguarda. Conferir o texto na implementação |

Não mudam: voto, sigilo, cédula gravada, quórum, contagem, selo de integridade e os códigos BJV e BJA.

### 6.4 Travas

- Iniciar e Encerrar travam todas as pautas em id crescente (`pautasNaOrdemDaTrava()`), como o arquivamento.
- **Reler a assembleia depois da trava.** `buscarTravadaDaAssembleia()` relê só a pauta. Sem reler a assembleia, uma
  abertura que esperou o encerramento terminar não veria `encerrada_em` e abriria a pauta numa assembleia encerrada.
  Vale para abrir (os três caminhos), devolver, iniciar e encerrar.
- Duas aberturas ao mesmo tempo, de pautas diferentes, não travam a mesma pauta. O início fica com a primeira gravada:
  grava só se ainda estiver vazio no banco.

### 6.5 Trilha

`Assembleia` já é auditada: início e fim entram na trilha com responsável, data e hora, sem código novo.

## 7. A tela (entrega B)

- Rota própria, `GET /voto/assembleias/{id}/central` (`voto_assembleia_central`), no molde do telão. Rascunho,
  arquivada ou sem pauta na ordem do dia: 404.
- **Quem abre (P7):** quem edita a assembleia. A `BarreiraDaEquipeListener` deixa o nível Visualizar passar em GET, então
  a action confere o nível e responde 403. Quem só visualiza continua com o telão.
- Componentes, medidas e cores do desenho, com classes `.vCc*` próprias. Até 1100px, uma coluna.
- Entrada: "Central de controle da assembleia", ao lado de "Conduzir no telão".
- As janelas de abrir, liberar várias, suspender e encerrar são as que já existem. As rotas da mesa voltam hoje ao telão
  ou à Gestão: passam a aceitar a Central como origem, por valor fixo e nunca por endereço vindo do formulário.
- **O telão não perde nenhum botão.**

### 7.1 Números e atualização

- Consulta a cada 5 segundos, como o telão. Sem biblioteca nova.
- Os dados do telão não mudam. A Central tem rota própria de dados (`voto_assembleia_central_dados`).
- "Cadastrados", "Habilitados", "Já votaram" e "Ainda não votaram" são contagens da pauta em foco.
- "Credenciados" só vai para quem pode ver a relação de votantes (`podeVerRelacao()`). Para os demais, o cartão não vem
  nem no HTML nem no JSON.
- A contagem de "Credenciados" nasce num método só, `PresentesDaAssembleia::totais()`: unidades presentes e peso presente,
  só das aptas, com presença registrada ou voto em pauta que vale, sobre os aptos da assembleia inteira. A D9 só lê.
- Nenhum resultado parcial. O resultado aparece só com a pauta encerrada.

### 7.2 Encerrar e liberar a próxima

1. Aparece com votação aberta e outra aguardando a mesa depois dela na ordem do dia. A programada não entra.
2. A próxima abre com a mesma convocação e sem prazo.
3. O pedido leva os dois ids que a mesa viu na confirmação. Se algum mudou de estado, a recusa diz qual.
4. Cada pauta tem a própria transação, como na liberação em lote. Se encerrar falhar, a próxima não abre. Se a próxima
   for recusada, a atual continua encerrada e o aviso diz o motivo.
5. Se a D9 trouxer o quórum de instalação, a conferência fica no `AbrirPautaUseCase` e vale também aqui. Abaixo do
   quórum a próxima é recusada (caso do item 4), e o aviso manda liberar pela janela de abrir.

### 7.3 Textos que mudam em relação ao desenho

| Desenho | Tela | Motivo |
|---|---|---|
| "A apuração é feita pelos guardiões." | sai | o sistema apura ao encerrar e não tem guardiões |
| "Encerrada, aguardando apuração" | não aparece | pelo mesmo motivo |
| "Escolha a Comissão em Atuando como" | não aparece | é da demonstração |
| "Voto identificado" | "Voto aberto" | nome que o sistema já usa |
| "Sem lista de aptos importada" | não aparece | sem unidade apta a assembleia não publica |

- **P6, aguardando Samuel:** o que abre em "Simular celular".

## 8. Credenciamento pela mesa (entrega C)

Tudo aqui espera P4 e P5. Pela recomendação:

1. A mesa credencia a unidade apta, da publicação até o fim da assembleia. O gesto na cédula continua valendo só depois
   da primeira pauta aberta (P4).
2. Credenciar grava `presente_em` e `presente_por_nome` com UPDATE condicional, só se ainda não há presença.
3. "Desfazer" vale só para a presença lançada pela mesa, e nunca para quem já votou (P5). Nos outros casos o botão não
   aparece e o servidor recusa.
4. **Novo link não apaga a presença lançada pela mesa.** Ela foi conferida na entrada e não depende do link. O
   `apagarPresenca()` passa a olhar `presente_por_nome`.
5. Credenciar usa a mesma ordem de travas da presença: pautas, depois a unidade.
6. A lista e a busca são do servidor, até 40 linhas, com nome, unidade, bloco e situação. Sem CPF, e-mail, telefone nem
   hora da presença.
7. A coluna inteira é só para quem pode ver a relação de votantes: "Credenciado" inclui quem votou.
8. A trilha registra que houve credenciamento pela mesa e por quem, **sem dizer de qual unidade**. É a regra da spec da
   presença: a trilha sobrevive à exclusão do histórico.

A lista de presença e a ata não distinguem quem foi credenciado pela mesa. O quórum continua sobre quem votou.

## 9. Rotas novas

| Rota | Método | Entrega |
|---|---|---|
| `voto_assembleia_iniciar` | POST | A |
| `voto_assembleia_encerrar` | POST | A |
| `voto_assembleia_central` | GET | B |
| `voto_assembleia_central_dados` | GET | B |
| `voto_assembleia_pauta_avancar` | POST | B |
| `voto_assembleia_credenciamento` | GET | C |
| `voto_assembleia_credenciar` | POST | C |
| `voto_assembleia_credenciar_desfazer` | POST | C |

Todas passam pela guarda do módulo e pela barreira da equipe, e os POSTs levam o token da assembleia. Todas entram em
`ROTAS_QUE_RECUSAM` da `BarreiraDoHistoricoExcluidoListener`. Pauta ou unidade de outra assembleia dá 404.

## 10. Testes

**Entrega A**

1. Iniciar: só publicada, só uma vez, com nome e hora; simulação reiniciada volta a "Não iniciada".
2. Encerrar: recusa com pauta aberta e com suspensa; encerra antes a de prazo vencido; aceita com pauta aguardando.
3. Depois de encerrada: abrir, lote, programação e devolver recusam.
4. Abertura que espera o encerramento terminar recusa, com duas conexões de verdade.
5. Assembleia antiga, sem as colunas: situação, presença, lista, ata e ocorrência iguais às de hoje.
6. Lista de presença de assembleia encerrada com pauta aguardando sai como final.
7. P1, pelos quatro caminhos de abertura, conforme a resposta.

**Entrega B**

8. 403 para quem só visualiza, 404 para outro escritório, sem botão da mesa no HTML de quem não opera.
9. "Credenciados" fora do HTML e do JSON de quem não vê a relação. Nenhum parcial no JSON.
10. Encerrar e liberar a próxima: caminho feliz, próxima recusada, atual já encerrada por outra pessoa, programada fora.
11. Arranjo por filho direto: `.vCcG > .vCcBox`, três colunas. O telão continua com todos os botões.

**Entrega C**

12. Credenciar e desfazer conforme P4 e P5; unidade não apta recusa; quem votou não se desfaz.
13. Novo link mantém a presença da mesa e apaga a do gesto.
14. A trilha não diz qual unidade foi credenciada.

Já existem e vão reclamar do que faltar: `CascaDoHistoricoExcluidoTest`, `BarreiraDaEquipeRotasArquiteturaTest` e
`OrdemDaTravaDasPautasTest`.

## 11. Decisões

**Aprovadas pelo Coordenador em 17/12/2026**

- **P2.** Encerrar com pauta aguardando é permitido, e a confirmação diz quantas ficam sem votação.
- **P3.** Todas as pautas encerradas sem ninguém clicar em Encerrar: a assembleia conta como terminada, como hoje, e
  aparece "Encerrada" sem nome.
- **P7.** Abre a Central quem edita a assembleia.
- As cinco colunas da seção 4 e o número da migration.

**Aguardando Samuel**

| | Pergunta | Desenho | Recomendação |
|---|---|---|---|
| P1 | Sem clicar em Iniciar, dá para abrir pauta? | Não | Sim: a primeira pauta aberta inicia a assembleia sozinha. Bloquear pararia as pautas programadas e as assembleias já publicadas |
| P4 | A mesa pode credenciar antes da primeira pauta? | Sim | Sim, só a mesa. Muda a decisão de 16/12, em que presença só conta depois da primeira pauta |
| P5 | "Desfazer" vale para qual presença? | Qualquer uma | Só a lançada pela mesa, e nunca a de quem já votou |
| P6 | O que "Simular celular" abre? | O portal de verdade | O portal de verdade, com o nome "Ver no celular", porque ali o voto vale |

## 12. Fora desta spec

- "Presentes: N de M aptos" e abrir abaixo do quórum de instalação (D9). Depende de regra jurídica.
- A tela única do celular (D10).
- Guardiões e apuração separada do encerramento.
- Reabrir assembleia encerrada.

## 13. O que olhar na tela, na entrega

Três colunas no computador e uma no celular; a faixa de confirmação das cinco ações; o relógio e os números andando sem
recarregar; a Central e o telão abertos ao mesmo tempo; a urna do celular na espera e no fim.
