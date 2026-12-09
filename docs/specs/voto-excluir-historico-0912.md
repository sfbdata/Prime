# Voto: excluir o histórico da assembleia (bloco 5)

Risco **ALTO**: apaga dado de eleição e não tem volta. Desenho "18 - Voto - VS 09.12.26", bloco 5 (textos e CSS em
`bluejus-coordenacao/farlei-0912-l3-voto-diff.md`, seção "BLOCO 5"). Decisão do Samuel em 09/12/2026
(`bluejus-coordenacao/decisoes-0812.md`):

> Excluir histórico = assembleia inteira (encerrada, apurada ou cancelada); apaga cédulas, comprovantes, lista de
> aptos e resultado; fica a casca com "histórico excluído", autor e data (colunas `historico_excluido_em` e
> `historico_excluido_por_nome` em `assembleia`); trilha `audit_log` `voto_exclh` com selo de integridade.
> "Apagar votação" continua.

O "Apagar votação" (`ApagarAssembleiaUseCase`) não muda: ele some com a assembleia inteira. O Excluir histórico é
outra função, que deixa a casca e a trilha.

## 1. Quando pode

`Assembleia::exigirHistoricoExcluivel()` (entidade rica; a tela usa o espelho `AssembleiaNoPainel::podeExcluirHistorico()`):

- a assembleia está publicada e **não** é simulação (a simulação já tem "Reiniciar" e "Apagar simulação"; o menu
  segue a mesma regra do `podeApagar` do cartão, `not a.simulacao`);
- tem ao menos uma pauta não retirada, e **toda** pauta não retirada está `Encerrada` (apurada ou cancelada). Pauta
  `Aberta` com prazo vencido conta: o UseCase chama `PautaDaAssembleia::encerrarSePrazoVenceu()` em cada pauta,
  dentro da trava e antes do selo (como faz `ObterPainelDoVotoUseCase`), para o selo levar o `encerrada_em` real e o
  painel não mudar o estado da casca depois;
- o histórico ainda não foi excluído (`historico_excluido_em` nulo).

Fora disso: `OperacaoInvalida` com "O histórico só pode ser excluído com todas as votações encerradas." ou
"O histórico desta assembleia já foi excluído.". Arquivada ou não, tanto faz.

## 2. Quem pode

Mesma checagem do Apagar: `GuardaDaEquipeDoVoto::exigir()` no controller e nível **Editar** pela
`BarreiraDaEquipeListener` (rota com prefixo `voto_assembleia_`). O papel `Comissao` é o que dá Editar
(`PapelNaEquipe`); Auditoria, Fiscal e Conselho (Visualizar) recebem 403. Na tela, o item do menu só aparece com
`voto_edita(a.id)`, como o "Apagar votação".

## 3. O que apaga e o que fica

Ordem do desenho, mapeada às tabelas do schema `voto`:

| Desenho | Apaga |
|---|---|
| "as cédulas e a urna cifrada" | `assembleia_opcao` de todas as pautas (com os contadores `total_unidades`/`total_peso`), `assembleia_voto_nominal`, e zera `nulos_unidades`/`nulos_peso` da pauta |
| "os comprovantes dos eleitores" | `assembleia_participacao` (o código BJV é um HMAC dela e deixa de conferir) |
| "a lista de aptos e as ocorrências" | `assembleia_unidade` (nome, e-mail, telefone, CPF, token), `ocorrencia_da_unidade` (com as avaliações do conselho), `ocorrencia_da_votacao` |
| "o resultado apurado e a relação de votantes" | sai junto com as opções e as participações |

Arquivos: as fotos das candidaturas (`OpcaoDaPauta.foto`) saem do armazenamento **depois do COMMIT**, pelo mesmo
`FotosDasCandidaturas::descartar()` (`RemocaoAposTransacao`) do Apagar (skill `armazenamento-de-arquivos`).

**Canal com a mesa (bloco 3):** a tabela `voto.mensagem_da_mesa` entrou antes desta implementação. As mensagens
da assembleia (do morador e da equipe) são apagadas junto, filtradas por escritório e assembleia; a trilha leva só a
contagem `mensagens_da_mesa`, sem texto. Não entram no selo. A casca sai da lista de votações do canal. O envio da equipe trava a pauta e relê a
assembleia antes do INSERT: quem envia no meio da exclusão espera o COMMIT e é recusado ("Escolha a votação.").

Fica (a casca):

- a assembleia: título, datas, estado, entidade, CNPJ, links da sala e da gravação, edital (é a convocação, não
  dado da eleição), `hash_da_lista` e `lista_travada_em`, criação e arquivamento;
- as pautas: título, tipo, datas, quem abriu, encerrou, suspendeu, cancelou ou retirou;
- a equipe (`membro_da_equipe`);
- todo o `audit_log` anterior (decisões do conselho, relação de votantes) e o registro novo (seção 5).

Colunas novas em `voto.assembleia` (uma migration; número pedido ao Coordenador na implementação):

| coluna | regra |
|---|---|
| `historico_excluido_em` | `timestamp(0) NULL`, `datetime_immutable` |
| `historico_excluido_por_nome` | `varchar(180) NULL`, de `GuardaDaEquipeDoVoto::nomeDeQuemOpera()` |

Método rico `Assembleia::excluirHistorico(string $porNome, \DateTimeImmutable $em)` grava as duas e
`historicoExcluido(): bool` responde à tela.

## 4. Selo de integridade

O desenho fala em "cabeça da cadeia de blocos", que não existe no Voto de condomínio (só na cabine eletrônica, frente
futura). No lugar entra o **selo de integridade**: SHA-256 (hex, 64) do JSON canônico abaixo, montado **antes** de
apagar, dentro da trava:

```json
{
  "assembleia": {"id": 12, "codigo_publico": "...", "hash_da_lista": "..."},
  "pautas": [
    {"id": 40, "cancelada": false, "encerrada_em": "2026-12-01T18:00:00-03:00",
     "participacoes": 87, "nulos": {"unidades": 2, "peso": "2.000000"},
     "opcoes": [{"id": 90, "rotulo": "Sim", "unidades": 60, "peso": "61.200000"}],
     "codigos": ["BJV-...", "BJV-..."]}
  ]
}
```

- Pautas por `id` crescente; opções por `id`; `codigos` = os códigos BJV de cada participação (`ComprovanteDoVoto`),
  em ordem alfabética. Pauta retirada fica fora.
- JSON com `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES`, sem espaços, chaves na ordem acima; números de peso
  como texto com 6 casas, a escala do banco (`decimal(14,6)`; texto evita diferença de float e 6 casas não truncam).
- O código BJV é `ComprovanteDoVoto::codigo()`, HMAC de unidade, pauta e `registradaEm` com o `kernel.secret`:
  dá para calcular com o dado que existe, mas só antes de apagar. Depois da exclusão o selo não se reverifica: ele
  vale como registro do que existia no instante da exclusão, junto com os totais guardados na trilha (seção 5).
- Serviço puro `SeloDeIntegridadeDaAssembleia` (recebe a assembleia carregada, devolve `{json, selo}`), para o teste
  provar que o selo é reproduzível.

## 5. Trilha

Um `AuditLog` manual, no molde de `RegistrarAuditoriaDaRelacaoDeVotantesUseCase`:

- `action = 'voto_exclh'` (10 caracteres), `entityClass = Assembleia::class`, `entityId` = id da assembleia;
- autor como no molde: `actorUserId`, `actorEmail` e `tenantId` (setters do `AuditLog`), mais `route` e
  `ipAddress` se o molde os preencher; o nome de quem excluiu fica em `historico_excluido_por_nome`;
- `changes`: `selo`, e por pauta `id`, `participacoes`, `nulos` e `opcoes` (`id`, `rotulo`, `unidades`, `peso`),
  mais as contagens apagadas (`unidades`, `ocorrencias_da_unidade`, `ocorrencias_da_votacao`, `votos_nominais`,
  `fotos`);
- **nenhum dado de votante**: sem identificação de unidade, nome, e-mail, telefone, CPF, código BJV nem quem votou
  em quem. Os códigos entram só no hash.

O `update` automático da Assembleia (é `Auditavel`) também sai, com as duas colunas novas. Os `nulos_*` da pauta
(também `Auditavel`) são zerados por DBAL, para não gerar um `update` automático da pauta com os totais antigos fora
do `voto_exclh`; os totais já estão no `voto_exclh`.

## 6. Fluxo (`ExcluirHistoricoDaAssembleiaUseCase`)

1. Confere a confirmação: `trim()` + `mb_strtoupper()` igual a `EXCLUIR`; senão `OperacaoInvalida`
   "Escreva EXCLUIR para confirmar." e **nada** muda (antes de qualquer leitura ou trava).
2. `SerializacaoDaConfiguracao::executar()` com o lock da assembleia (o mesmo do Apagar).
3. Dentro dele, **uma** transação pelo `TransacaoDoVotoDoctrine::executar()` (a recusa de negócio faz rollback sem
   fechar o `EntityManager`, ao contrário de `wrapInTransaction`) para tudo o que segue (leitura do selo e DELETE na mesma transação):
   1. busca com posse do tenant (`AssembleiaNaoEncontradaException`) e trava as linhas das pautas com
      `PESSIMISTIC_WRITE` (`SELECT ... FOR UPDATE`), uma a uma em `id` crescente, como `ArquivarAssembleiaUseCase`
      e `ReiniciarSimulacao` (ordem fixa evita deadlock entre operações de várias pautas). Nenhuma trava de unidade
      antes das pautas;
   2. `encerrarSePrazoVenceu()` em cada pauta, depois `exigirHistoricoExcluivel()`;
   3. monta o selo e as contagens; colhe as chaves das fotos (`FotosDasCandidaturas::chavesDaPauta`);
   4. apaga por DBAL, filha antes da mãe: votos nominais, participações, ocorrências da votação e da unidade,
      opções, unidades; zera os `nulos_*`. **Todo** DELETE filtra por `tenant_id` e pela assembleia (DQL e DBAL
      ignoram o `TenantFilter`); `assembleia_participacao` e `assembleia_voto_nominal` não têm `assembleia_id` e
      filtram por `pauta_id IN (pautas desta assembleia e deste tenant)`, como
      `OpcaoDaPautaRepository::somarNosContadores`;
   5. `flush()` (grava o encerramento por prazo do passo 3.2 e o `audit_log` automático dele), depois
      `EntityManager::clear()` e recarga da assembleia (o `UnitOfWork` guarda coleções de pautas, opções e
      unidades que o DBAL apagou), `excluirHistorico()`, persiste o `AuditLog`, flush.
4. Depois do COMMIT: `fotos->descartar(chaves)`.

**Voto em trânsito.** Nenhuma mudança no voto. `RegistrarVotoUseCase` já trava a linha da pauta com
`PESSIMISTIC_WRITE` (`PautaDaAssembleiaRepository::buscarTravadaDaAssembleia`) antes de gravar a participação e somar
os contadores, e `EncerrarPautaUseCase`, `CancelarPautaUseCase` e `EncerrarPautaPorPrazoVencidoUseCase` usam a mesma
trava. Com o `FOR UPDATE` do passo 3.1, o voto ou termina antes (e entra no selo) ou espera e é recusado por
`aceitaVotoEm` com a pauta encerrada. O voto trava uma pauta só, então não forma ciclo com a exclusão.

**Comprovante pendente no Messenger.** O envio automático (`EnviarComprovanteDoVotoUseCase`) já é seguro: faz
`find` e sai se a participação não existe, o claim é um `UPDATE` de 0 linhas e `CedulaNaoEncontrada` devolve o
claim. Nada muda; entra um teste (seção 8).

Controller: rota `POST /voto/assembleias/{id}/excluir-historico`, nome `voto_assembleia_excluir_historico`, no
`CicloDaPautaController` com o helper `executar()` (CSRF `voto_assembleia_{id}`, aviso para `OperacaoInvalida`, 404
para não encontrada), volta para `voto_index` aba `ges`. Sucesso: flash
"Histórico de {nome} excluído. A trilha de auditoria guardou o registro."

## 7. Tela

**Menu** (`_assembleia_cartao.html.twig`, ao lado do "Apagar votação"): item vermelho `bi-trash3` "Excluir histórico
da assembleia", `{janela: '#janela-excluir-historico-'~a.id, destrutivo: true}`, só com `edita` e
`podeExcluirHistorico`.

**Janela** `_janela_excluir_historico.html.twig`, no padrão de `_janela_apagar.html.twig` (`.vModCiclo`,
`data-voto-janela-raiz`), com os valores do desenho: largura `min(580px,100%)`, cabeçalho `#a3232b` com `bi-trash3`
"Excluir histórico da assembleia" e "Fechar"; corpo padding 16px, gap 11px, 13.5px `#243845`, line-height 1.45; nome
da assembleia 16px bold `#0b3550`; "Isto apaga, sem possibilidade de recuperar:" e a lista de 4 itens; caixa azul
(`padding:11px 13px; background:#f1f7fb; border-left:4px solid #0a6fa0`):

> Permanece na trilha de auditoria o registro da exclusão, com autor, data e o selo de integridade, que é o que prova
> o que existiu. Gere a ata e o relatório antes, se ainda não gerou.

("cabeça da cadeia de blocos" vira "selo de integridade", decisão de 09/12.) Campo "Escreva EXCLUIR para
confirmar" (placeholder "EXCLUIR"), botões "Cancelar" e "Excluir definitivamente" (`bi-trash3`), este desabilitado até
o campo valer EXCLUIR (`trim().toUpperCase()`); tentar enviar sem isso mostra o toast vermelho
"Escreva EXCLUIR para confirmar.". Textos em `translations/voto` (pt_BR e en).

**A ata não é guardada** (é gerada na hora). Sem coluna nova nem bloqueio: vale o aviso do desenho ("Gere a ata e o
relatório antes"). O documento de auditoria da pauta (PR #1093) segue a mesma regra.

**Casca**: o cartão da assembleia mostra "Histórico excluído em {data} por {nome}" (selo cinza, convenção do sistema;
o desenho é omisso). Com o histórico excluído:

- **sem resultado na tela**: o cartão e as linhas das pautas da casca não mostram resultado, quórum, vencedor,
  aptos nem votantes (`LeituraDaAssembleia::resultado()` e `ApuracaoDaPauta` sobre pauta sem opções dariam
  "quórum não atingido" falso e zeros). O `DTO` do painel leva `historicoExcluido` e a tela troca o bloco do
  resultado pelo selo;
- `LeituraDaAssembleia::montar()` **continua** montando a casca (ela serve ao painel `voto_index`, a
  `ObterPainelDoVotoUseCase`, `ListarVotacoesParaVotarUseCase` e `ObterAssembleiaUseCase`): a checagem fica nas
  rotas e UseCases de leitura, não no montador;
- `ListarVotacoesParaVotarUseCase` deixa a casca de fora (aba Votar), e a aba Acompanhar também;
- **rotas que leem o dado apagado** respondem com o aviso "O histórico desta assembleia foi excluído.", por
  `Assembleia::exigirHistoricoPresente()` no UseCase ou controller de cada uma: Assistir (`voto_assembleia_assistir`,
  `_assistir_dados`), Unidades (`_unidades`, `_unidades_ao_vivo`, `_unidades_importar`, `_enviar`, `_reenviar`,
  `_novo_link`), Ocorrências, Avaliações, Telão (`_telao`, `_telao_dados`), Lembrete (`_lembrete`, `_lembrete_csv`),
  Relatório e Resumo (`_relatorio_pdf`, `_relatorio_imagem`), Divulgação (`_divulgacao`, `_divulgacao_arquivo`), Ata,
  Minuta (`_minuta`, `_pauta_minuta`), documento de auditoria (PR #1093) e o comprovante (`_cedula_comprovante_pdf`,
  `_cedula_comprovante_email`). A tabela completa está abaixo ("Rotas da casca");
- os itens desses caminhos somem do menu, junto com o próprio Excluir histórico;
- a conferência pública do código BJV responde como código não encontrado, sem dizer que houve exclusão;
- **gravações**: as recusas da tabela abaixo saem pelo método rico (`exigirHistoricoPresente()`), não só pela rota;
  Duplicar recusa porque copiaria pautas sem opções;
- **Rotas da casca** (nomes sem o prefixo `voto_assembleia_`). Regra: lê ou grava dado apagado, ou cria dado de
  eleição novo, recusa; mexe só no que a casca mantém, continua.

  | Recusa com o aviso | Continua |
  |---|---|
  | `assistir`, `assistir_dados`, `unidades`, `unidades_ao_vivo`, `ocorrencias`, `avaliacoes`, `telao`, `telao_dados`, `lembrete`, `lembrete_csv`, `relatorio_pdf`, `relatorio_imagem`, `divulgacao`, `divulgacao_arquivo`, `ata`, `minuta`, `pauta_minuta`, `conferir_publicacao`, `cedula*` (com `cedula_comprovante_pdf` e `_email`), `documento_auditoria`, canal com a mesa (mensagens e `cedula_mesa*` somem: 404) | `arquivar` (também no lote de arquivar votações), `desarquivar`, `sala_virtual`, link da gravação, `edital*`, `apagar`, `unidades_modelo`, `pauta_modelo` (modelos sem dado) |
  | `unidades_importar`, `unidades_enviar`, `unidade_reenviar`, `unidade_novo_link`, `unidade_editar`, `unidade_remover`, `unidade_ocorrencia`, `avaliacao_decidir`, `pautas`, `passo`, `pauta_prazo`, `pauta_devolver`, `pauta_mover`, `pauta_duplicar`, `foto_candidatura`, publicar, abrir, suspender, cancelar, retirar, Duplicar, `excluir_historico` (já excluído) | `excluir_rascunho`, `excluir_simulacao`, `lote_excluir`: recusam pela regra própria (a casca é publicada e não é simulação) |

  O portal público (`portal*`) trata a casca como assembleia não encontrada. Um functional percorre **todas** as
  rotas `voto_assembleia_*` com `{id}` contra uma casca e falha se alguma não estiver nesta tabela; a implementação
  confere cada nome com `debug:router` e completa a tabela pela regra;
- **Master**: `EstatisticasDasVotacoes` e `CsvDasEstatisticasDoVoto` contam a casca como assembleia, com a marca
  "histórico excluído", e a deixam fora das contas de aptos, votantes e participação (senão ela entra como votação
  com 0 aptos e puxa as médias).

## 8. Testes obrigatórios

Unit (`ExcluirHistoricoDaAssembleiaUseCaseTest`, `SeloDeIntegridadeDaAssembleiaTest`):

- pode com todas as pautas apuradas, com uma cancelada, com prazo vencido; recusa com pauta aberta, suspensa,
  aguardando, sem pauta, em rascunho e já excluída;
- confirmação errada ou vazia: nada some (contagens iguais antes e depois), sem `AuditLog`;
- selo reproduzível: o mesmo dado dá o mesmo selo duas vezes; mudar um total ou um código muda o selo; a ordem em
  que as participações entraram não muda;
- posse: assembleia de outro escritório é não encontrada;
- pauta aberta com prazo vencido: o UseCase a encerra e o selo leva o `encerrada_em`.

Functional (`ExcluirHistoricoTest`, no molde de `ApagarVotacaoTest`):

- caminho feliz: tabelas filhas vazias para a assembleia, assembleia e pautas presentes, colunas preenchidas, um
  `voto_exclh` com o selo e o autor (`actorUserId`, `actorEmail`); outra assembleia do mesmo escritório **e** uma de
  outro escritório intactas (os DELETE por DBAL não vazam);
- `changes` do `voto_exclh` sem nenhum dado pessoal (varrer por identificação, nome, e-mail, CPF e código BJV
  das unidades criadas);
- 403 para Visualizar (Auditoria, Fiscal, Conselho); CSRF inválido; outro escritório 404;
- menu: item com Editar e pautas encerradas, sem item com pauta aberta ou com Visualizar; janela com os textos do
  desenho;
- casca: cartão com "Histórico excluído", rotas de leitura com o aviso, conferência pública de um BJV antigo como não
  encontrado, "Apagar votação" ainda funciona e some com a casca;
- fotos das candidaturas removidas do armazenamento só depois do COMMIT;
- mensagem de comprovante pendente no Messenger, processada depois da exclusão: não envia e não estoura;
- voto em trânsito: um voto que trava a pauta antes da exclusão entra no selo; um que chega depois é recusado;
- recusa de negócio dentro da transação (pauta aberta, já excluído): o `EntityManager` continua aberto;
- Master: a casca aparece com a marca e fora das contas de participação, na tela e no CSV;
- simulação: sem o item no menu e recusa no UseCase.

Entra em `PurgarEscritorioUseCase`? Não: as colunas são da assembleia, que já é purgada.

## 9. Entrega

Um PR de implementação (migration, entidade, serviço do selo, UseCase, rota, janela, menu, casca e testes), com
revisão e re-revisão (ALTO). Depende só do número da migration.
