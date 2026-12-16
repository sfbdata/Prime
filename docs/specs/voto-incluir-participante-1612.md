# Voto: incluir participante com a assembleia iniciada (M4, ponto 2)

Risco **ALTO**: muda quem vota e o denominador do quórum com a votação em andamento.
Pedido do Farlei em 16/12/2026. Situação: **aprovada pelo Coordenador em 16/12/2026**, com os acréscimos das seções 4, 5 e 8.

## 1. Regras já decididas

1. Só a Administração do escritório inclui.
2. O motivo é obrigatório.
3. A inclusão vale só nas pautas ainda não encerradas. O quórum das encerradas não muda.
4. Os votos dados ficam intactos.
5. A lista original e o hash dela ficam como estão.
6. Cada inclusão é uma versão nova da lista, com a hora na ata.
7. Fração e aptidão de quem já está na lista continuam travadas depois da abertura.

Esta entrega só **inclui**. Não remove, não edita e não troca unidade.

## 2. O problema

- `Assembleia::podeAlterarUnidades()` fica falso quando a 1ª pauta abre, e a importação para em
  `exigirUnidadesAlteraveis()`. Não existe caminho para incluir depois disso.
- O denominador é calculado na hora (`UnidadeDaAssembleiaRepository::totaisAptos()`); a pauta não guarda foto dele.
  Incluir uma unidade sem mais nada mudaria o quórum e o percentual de pauta **já encerrada**.

## 3. Como a versão funciona

A lista travada na abertura é a versão 1. Cada inclusão cria a versão seguinte (2, 3...), com **uma** unidade.

- `assembleia_unidade.versao_da_lista`: a versão em que a unidade entrou. 1 para todas as que já existem.
- `assembleia_pauta.versao_da_lista`: a última versão que vale na pauta. Nula enquanto nada foi incluído depois do
  encerramento dela, e nula quer dizer "vale a lista inteira".

**Regra única:** a unidade conta na pauta se `pauta.versao_da_lista` é nula ou `unidade.versao_da_lista <=
pauta.versao_da_lista`.

Quem preenche a coluna da pauta é a **inclusão**, não o encerramento. Com todas as pautas travadas, ela grava a versão
atual em cada pauta encerrada que ainda está nula e só depois cria a versão nova. Assim:

- os caminhos que encerram pauta (mesa, prazo, agendador, cédula, cancelamento) não mudam;
- pauta encerrada antes desta entrega fica protegida na primeira inclusão, sem preencher dado antigo;
- não se compara hora com hora. `encerrada_em` tem precisão de segundo e, no prazo vencido, guarda a hora do prazo.

Exemplo: 40 aptas. A pauta 1 encerra com 30 votos. Entra a unidade 41. A pauta 1 recebe versão 1 e segue 30 de 40. A
pauta 2, aberta, passa a contar 41.

## 4. Dados (`Version20261216130000`, depois da `Version20261216120000` do PR #1177)

| Tabela | Coluna | Tipo |
|---|---|---|
| `voto.assembleia_unidade` | `versao_da_lista` | integer, NOT NULL, padrão 1 |
| | `incluida_em` | timestamp, nula |
| | `incluida_por_nome` | varchar(180), nula |
| | `inclusao_motivo` | varchar(500), nula |
| | `inclusao_hash` | char(64), nula |
| `voto.assembleia_pauta` | `versao_da_lista` | integer, nula |

- Sem tabela nova: uma inclusão é uma unidade, então os dados dela ficam na própria linha.
- Índice único parcial em (`assembleia_id`, `versao_da_lista`) onde `versao_da_lista > 1`: duas inclusões nunca dividem
  a mesma versão. É SQL cru na migration, porque o Doctrine não o representa no mapeamento.
- `inclusao_hash` é `Assembleia::hashDasUnidades()` da lista inteira logo depois da inclusão. Reflete também a aptidão
  que o conselho tenha mudado até ali. `hash_da_lista` e `lista_travada_em` não são tocados.
- **Usuário do banco do Voto:** o papel `voto_acesso` (do `voto_app`) recebe permissão por tabela, pelos
  `ALTER DEFAULT PRIVILEGES` da `Version20261109160000`. Não há GRANT por coluna, então coluna nova já nasce legível e
  gravável. Um teste abre a cédula de uma unidade incluída, e vota, com `SET ROLE voto_acesso`.
- Só acrescenta colunas: a versão anterior do sistema continua funcionando com o banco novo.

## 5. O que a inclusão faz

`IncluirParticipanteUseCase`, no molde de `CorrigirContatoDaUnidadeUseCase`:

1. Confere `AcessoAAssembleia::ehAdministracao()`. Senão, 403.
2. Entra na `SerializacaoDaConfiguracao` da assembleia e abre a `TransacaoDoVoto`.
3. Trava **todas** as pautas em ordem crescente de id (a mesma ordem da exclusão do histórico).
4. Encerra as de prazo vencido (`encerrarSePrazoVenceu()`).
5. Confere as condições da seção 6, já com o estado travado.
6. Lê a maior versão da lista no banco e grava essa versão nas pautas encerradas com a coluna nula.
7. Cria a unidade com a versão seguinte, semente e link próprios (`TokenDaUnidade`), hora, autor, motivo e hash.
8. Grava a trilha `voto_inclu` no `audit_log`: ids, versão e hash. Sem nome, contato nem texto do motivo, como em
   `voto_corri`.

**Corrida com o voto:** o voto trava a pauta e depois a unidade. A inclusão trava só pautas e insere linha nova, então
espera o voto em curso e não cria espera cruzada. **Corrida com o encerramento:** quem chega primeiro na trava da pauta
decide. Se a mesa encerrou antes, a pauta fica com a versão antiga. Se a inclusão entrou antes, a unidade conta nela.

**Duas pessoas ao mesmo tempo:** a segunda espera a trava da configuração e recebe a versão seguinte; as duas entram. Se
for a mesma unidade, a segunda lê "Esta unidade já está na lista.". Se algo escapar e o banco recusar pelo índice único,
a transação inteira volta e a tela mostra "Outra pessoa incluiu um participante agora. Confira a lista e tente de novo.",
nunca erro 500.

**"Suspensa" é pauta não encerrada:** a unidade nova conta nela e vota depois da retomada.

## 6. Quando é recusada

| Condição | Resultado |
|---|---|
| Assembleia de outro escritório | 404 |
| Pessoa que não é da Administração | 403 |
| Lista ainda não travada | "A votação ainda não começou: inclua pela lista." (o caminho de hoje) |
| Assembleia arquivada ou com todas as pautas encerradas | "A assembleia já terminou: não é possível incluir participante." |
| Histórico excluído | a recusa que já existe (`BarreiraDoHistoricoExcluidoListener`, rota nova na lista) |
| Motivo com menos de 5 ou mais de 500 caracteres | "Informe o motivo da inclusão, com 5 a 500 caracteres." |
| Unidade e bloco repetidos na assembleia | "Esta unidade já está na lista." |
| Situação que não permite votar | "Só é possível incluir participante apto a votar." |
| Peso por fração, sem fração válida | a mensagem que a lista já usa |
| CPF ou e-mail inválido | recusa; aqui não existe a marca "Corrigir" |
| Portal em modo CPF e CPF vazio | "Informe o CPF: nesta assembleia o acesso é por nome e CPF." |

A última linha existe porque `portalPedeCpf()` exige CPF em **todas** as aptas: uma inclusão sem CPF tiraria o acesso
por nome e CPF de todos os outros.

Se a soma das frações passar do total depois da inclusão, a tela avisa e não bloqueia, como na conferência de hoje.

## 7. Onde a regra da seção 3 passa a valer

Um método só, `PautaDaAssembleia::aceitaUnidade(UnidadeDaAssembleia)`, junta o filtro de bloco que existe
(`aceitaBloco()`) e a versão. `totaisAptos()` ganha o limite de versão em SQL, com a mesma regra.

| Lugar | Muda |
|---|---|
| `LeituraDaAssembleia` (painel, resultados, telão, ata, estatísticas) | denominador por pauta com a versão dela |
| `MontarCedulaUseCase`, `ObterParticipacaoDaPautaUseCase` | denominador e pautas visíveis; a chave do cache em memória passa a ser grupos mais versão |
| `RegistrarVotoUseCase` | `aceitaUnidade()` no lugar de `aceitaBloco()` (segunda barreira: pauta encerrada já não recebe voto) |
| `MontarPainelDeUnidadesUseCase`, `GerarDocumentoDeAuditoriaUseCase`, `ObterAtaDaAssembleiaUseCase` | a unidade não aparece como "não votou" na pauta que não é dela |
| `MontarCanalDoEleitorUseCase`, `EnviarMensagemAMesaPeloLinkUseCase`, `MontarFormularioDaOcorrenciaUseCase`, `RegistrarOcorrenciaDaVotacaoUseCase` | só as pautas da unidade |
| `IdentificacaoDaUnidade` (painel e relação da ata) | o bloco só aparece se a identificação repetia na lista que valia para a pauta |
| `ArquivarAssembleiaUseCase`, `EncerrarPautaPorPrazoVencidoUseCase` e `ReiniciarSimulacaoDaAssembleiaUseCase` | travam as pautas em id crescente (`Assembleia::pautasNaOrdemDaTrava()`), a mesma ordem da inclusão, para não haver impasse |
| `Assembleia::reiniciarSimulacao()` | volta tudo para a versão 1: limpa as colunas novas das unidades e das pautas |
| `DuplicarAssembleiaUseCase` | nada: a cópia nasce com todas na versão 1 |
| `ListarQuemNaoVotouUseCase`, `PresentesDaAssembleia`, envio de links | nada: só olham pauta não encerrada, quem votou ou quem falta receber |

**Documentos já emitidos.** O documento de auditoria de pauta encerrada não muda: a lista dele é filtrada pela versão
antes de montar o código BJA. A lista de presença **parcial** pode mudar num caso: se a unidade incluída repete a
identificação de outra em bloco diferente, o bloco passa a aparecer em todas, e a validação do papel antigo dirá que a
lista mudou. Isso já acontece hoje a cada voto novo depois de uma lista parcial. A lista final não é afetada, porque só
existe com todas as pautas encerradas, quando a inclusão é recusada.

Um teste de arquitetura proíbe `aceitaBloco(` fora de `PautaDaAssembleia`, para um leitor novo não esquecer a versão.

## 8. Tela, ata e selo

**Unidades.** Botão "Incluir participante", visível só para a Administração (`voto_gere_equipe()`), com a lista travada
e a assembleia em andamento. Abre um formulário com os campos da lista e o motivo. Antes de gravar, a confirmação diz:

- "Vai votar em:" com as pautas que a unidade alcança, considerados os grupos, e "Não vota em:" com as encerradas;
- "O total de aptos dessas votações aumenta. A inclusão e o motivo vão constar na ata e não podem ser desfeitos.";
- "Não escreva dado pessoal no motivo."

Depois de gravar, a tela lembra de enviar o link. O envio é o que já existe: a unidade nova entra como pendente. A linha
dela mostra "Incluída em 16/12 às 10:32 (versão 2)". O hash original continua no lugar, seguido da lista de versões.

**Envio a todos em andamento.** A unidade incluída no meio da rodada não entra nela: fica pendente até o próximo "Enviar
links por e-mail" ou o envio individual. A contagem "Enviando 40 de 107" também não muda, nem se o link dela for enviado
à parte: o andamento só olha as unidades que já estavam na lista quando a rodada foi pedida.

O formulário vai em partial próprio. Em `unidades.html.twig` entra só o `include`, combinado antes com a bluejus-f8.

**Ata e minuta.** Seção "Inclusões depois da abertura", só quando houver: versão, data e hora, quem incluiu, unidade e
motivo. Unidade e motivo aparecem só para quem pode ver a relação de votantes; para os demais sai apenas a quantidade e
as horas. É a regra que as ocorrências já seguem. Os hashes ficam na tela de unidades, porque a ata não os mostra hoje.

**Selo de integridade.** O JSON ganha a chave `inclusoes` (versão, hora e hash) só quando houver inclusão. Assembleia sem
inclusão gera exatamente o mesmo selo de hoje.

**Excluir histórico.** Os dados da inclusão saem junto com as unidades. A trilha `voto_inclu` fica, sem dado pessoal.

## 9. Testes

1. **Quórum da encerrada:** encerra a pauta 1, inclui, e aptos, percentual e resultado dela são idênticos aos de antes.
2. Encerrada por prazo vencido que ninguém tinha lido: a inclusão a encerra e ela não conta a unidade nova.
3. Pauta aberta, suspensa e aguardando contam a unidade, que vota nelas.
4. Duas inclusões com um encerramento no meio: cada pauta fica com a versão certa.
5. Votos, contadores, códigos de comprovante e links de quem já estava não mudam.
6. `hash_da_lista`, `lista_travada_em` e o selo de assembleia sem inclusão não mudam.
7. Cada linha da seção 6, e nada gravado na recusa.
8. 403 para comissão, auditoria, fiscal e conselho; 404 para outro escritório.
9. Pauta com grupos: a unidade de outro bloco não entra no denominador.
10. Portal em modo CPF continua nesse modo depois da inclusão.
11. Cédula, painel, auditoria e ata não mostram a unidade na pauta encerrada.
12. Simulação reiniciada volta à versão 1, e a próxima abertura trava a lista inteira.
13. Banco: o índice único parcial recusa duas unidades na mesma versão.
14. O código BJA de pauta encerrada é o mesmo antes e depois de incluir unidade com identificação repetida em outro bloco.
15. O papel `voto_acesso` lê e grava as colunas novas. A cédula inteira não roda com ele, porque não lê `voto.liberacao`.
16. Inclusão no meio de uma rodada de envio: total e contagem da rodada iguais, e a unidade pendente.
17. Violação do índice único vira mensagem, com nada gravado.

## 10. Fora desta entrega

- Desfazer uma inclusão errada. Recomendação: registrar ocorrência, que também vai para a ata.
- Incluir vários de uma vez por planilha.
- Remover, ou mudar fração, aptidão, bloco e identificação depois da abertura.

## 11. Confirmado pelo Coordenador em 16/12/2026

1. As seis colunas da seção 4 e o índice.
2. Só incluir participante já apto.
3. A unidade nova não vê as pautas encerradas na cédula.
4. Desfazer e planilha ficam fora.

O PR fica em rascunho até o #1177 entrar, por causa da ordem das migrations. Risco ALTO: revisão, correção e nova revisão
antes do PR.
