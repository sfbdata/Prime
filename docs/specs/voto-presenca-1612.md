# Voto: presença registrada sozinha, separada do voto (M4, ponto 3)

Risco **ALTO**: muda o que a ata e a lista de presença afirmam e grava dado novo sobre o eleitor.
Pedido do Farlei em 16/12/2026. Situação: **aprovada** pelo Coordenador em 16/12/2026, com as seis
decisões da seção 12 como recomendadas. Limite do robô (6.3) aceito.

## 1. O pedido e as regras dadas

O Farlei quer que, ao clicar no link do e-mail, a presença seja registrada sozinha, separada do voto: alguém pode estar
presente sem votar em todas as pautas.

Direção do Coordenador:

1. São dois fatos: "Abriu o link" e "Presente".
2. Robô de e-mail abre link sozinho e não pode virar presente.
3. "Presente" sai sem clique extra: no primeiro gesto na página ou no voto.
4. Só vale com a assembleia publicada.
5. Ata e lista mostram "Presentes" e "Votaram em cada pauta", separados. Quem votou é presente.
6. O selo e o sigilo do voto não mudam. A lista final já emitida não muda.

## 2. Como é hoje

- Presença é igual a voto: `PresentesDaAssembleia` usa `listarQueVotaram()`.
- Abrir `/votar/{token}` não grava nada. Entrar pelo código da assembleia também não.
- A validação do código BJL refaz a lista e compara com o resumo. Se a regra de "quem é presente" mudasse para
  assembleia antiga, a conferência diria que a lista mudou.

## 3. Os dois fatos

| | Abriu o link | Presente |
|---|---|---|
| O que prova | o convite chegou e o endereço foi aberto | alguém usou a cédula durante a assembleia, ou a unidade votou |
| O que não prova | que uma pessoa leu: pode ter sido o antivírus do e-mail | que a pessoa votou |
| Como nasce | GET da cédula | POST no primeiro gesto, ou o voto |
| Quando vale | assembleia publicada e não terminada | da primeira abertura de pauta até a assembleia terminar |
| Vai para ata ou lista | nunca | sim |

**Presente = tem `presente_em` OU votou em pauta que vale** (nem retirada nem cancelada, a regra de hoje). O voto não
grava `presente_em`: a união é feita na leitura. Com isso:

- `RegistrarVotoUseCase` não muda, e nenhuma gravação nova fica ao lado do voto;
- voto sem JavaScript e voto lançado pela mesa contam como presença;
- assembleia antiga não precisa de preenchimento: sem `presente_em`, a lista dela é a mesma de hoje.

## 4. Antes da abertura não conta

Recomendação: abrir e mexer na página antes da primeira pauta abrir grava só "Abriu o link".

- O link sai dias antes. Quem o abre na véspera para olhar não esteve na assembleia.
- A assembleia não guarda data e hora marcadas, então o sistema não distingue "véspera" de "dez minutos antes".
- Quem já está com a página aberta não perde nada: a cédula em espera se recarrega a cada 30 segundos, e o primeiro gesto
  depois da abertura registra a presença.
- Também afasta o robô, que costuma abrir o link na chegada do e-mail.

Custo: quem só acompanhou o debate antes da primeira abertura e saiu não aparece como presente.

A janela **abre** com a primeira pauta não retirada que tem `abertaEm` e **fecha** quando `Assembleia::acabou()` é
verdadeiro (todas encerradas, prazo vencido ou assembleia arquivada). Entre uma pauta e outra continua valendo.

## 5. Dados (`Version20261216140000`, depois da `Version20261216130000` da bluejus-45)

| Tabela | Coluna | Tipo |
|---|---|---|
| `voto.assembleia_unidade` | `link_aberto_em` | timestamp, nula |
| | `presente_em` | timestamp, nula |

- Cada coluna guarda só a **primeira** vez. Não existe "último acesso": a cédula se recarrega sozinha, então ele mediria
  a página, não a pessoa.
- Não se grava IP, aparelho nem navegador.
- **Por que não uma tabela:** é um fato por unidade, sem histórico. Na própria linha ele já sai com a exclusão do
  histórico, com a exclusão do escritório e com o apagar da votação, sem código novo.
- Só acrescenta colunas nulas: não reescreve a tabela, e a versão anterior do sistema funciona com o banco novo.
- A cédula roda no papel `bluejus` (`PapelDoContainer`), com o usuário de sempre. O papel `voto_acesso` tem permissão por
  tabela e também alcança coluna nova.
- As duas colunas ficam fora da leitura da produção pelo MCP, que hoje não mostra quem votou.

## 6. Como grava

### 6.1 "Abriu o link"

No GET da cédula, depois de montar a página:

```sql
UPDATE voto.assembleia_unidade SET link_aberto_em = :agora
 WHERE id = :id AND tenant_id = :tenant AND token_hash = :hash AND link_aberto_em IS NULL
```

- Não grava em `HEAD`, em pré-carregamento (`Sec-Purpose: prefetch`), em link inválido, em rascunho nem com a
  assembleia terminada.
- Se a gravação falhar, a cédula abre do mesmo jeito e o erro vai para o log, sem o token.

### 6.2 "Presente"

Rota nova `POST /votar/{token}/presenca` (`voto_assembleia_cedula_presenca`) e `RegistrarPresencaUseCase`:

1. Confere o CSRF da cédula, como no voto. Sem ele, 403. Um token inventado para aqui, porque só a cédula aberta gera o
   CSRF, e a resposta é igual para token que existe e que não existe.
2. Localiza a unidade pelo `UnidadeDoLink`. Sem unidade, 404, com o mesmo limite de link inválido.
3. Abre a `TransacaoDoVoto` e lê as pautas da assembleia com `FOR SHARE`, em ordem crescente de id.
4. Confere a janela da seção 4 com o estado travado.
5. Faz o UPDATE condicional de `presente_em`, com as mesmas condições do 6.1. A primeira hora vale; repetir não muda nada.

Responde `{registrada: true|false, em: "19:05"}`. Fora da janela é `false`, sem erro na tela.

**Por que travar as pautas:** sem isso, a presença poderia confirmar logo depois do encerramento da última pauta e de
uma lista final já emitida. A ordem é a do voto (pauta, depois unidade) e a da inclusão de participante (pautas por id),
então não cria espera cruzada. `FOR SHARE` não faz uma presença esperar a outra; ela só espera o voto em curso naquela
pauta.

Arquivar, reiniciar a simulação e encerrar por prazo vencido travavam as pautas na ordem da tela, que a mesa pode mudar.
Com a presença travando por id, os dois lados se bloqueariam. Os três passam a usar `Assembleia::pautasNaOrdemDaTrava()`.

**Limite:** `voto_cedula_presenca`, 10 por minuto, com o token como chave. Por IP não serve: no salão todos usam o mesmo
wi-fi.

### 6.3 O gesto na página

Arquivo novo `public/js/voto-presenca.js`. Só age se o servidor puser na página o atributo da presença, o que acontece
com a janela aberta, a unidade apta e ainda não presente.

- Vale: toque, clique, tecla, roda do mouse e arrastar a tela, com `event.isTrusted`.
- Não vale: movimento do mouse, foco, `load` e o evento `scroll`, que o navegador dispara sozinho ao restaurar a página.
- Envia uma vez e para de ouvir. Se a rede falhar, tenta de novo no próximo gesto, no máximo 5 vezes.
- Nunca atrasa nem impede o voto: a cabine não espera a resposta.

**O que sobra de risco:** um robô que execute JavaScript, guarde a sessão e simule toque real, com a assembleia aberta,
seria contado. Não há como excluir isso sem um clique de confirmação, que o pedido dispensa.

### 6.4 Quem não conta

- **Equipe conferindo o link:** pessoa logada com vínculo no escritório da assembleia, ou o Master, não grava nenhum dos
  dois fatos. Se ela também for eleitora, o voto a torna presente. Fora do login o sistema não tem como saber.
  No terminal presencial a conta logada é de quem ligou o aparelho, e quem usa a cédula é o participante: ali conta.
- **Unidade não apta:** grava "Abriu o link", não grava presença. O art. 1.335, III, do Código Civil exige estar quite
  para participar e votar. Se o conselho a tornar apta, o próximo gesto registra. O contrário
  não acontece: a aptidão trava na primeira abertura, e a unidade incluída depois dela é
  sempre apta, então quem tem presença não deixa de ser apto.

### 6.5 Portal, código e terminal

Nada muda neles. Quem entra pelo código cai na mesma cédula: o GET grava "Abriu o link" e o primeiro gesto grava a
presença. No terminal presencial, a rota nova entra na trava que impede voltar à cédula do participante anterior.

## 7. Quando os fatos são apagados

| Ação | `link_aberto_em` | `presente_em` |
|---|---|---|
| Gerar novo link, com a assembleia em andamento | apaga | apaga |
| Gerar novo link, com a assembleia terminada | apaga | **fica** |
| Corrigir ou editar o e-mail | apaga | fica |
| Reiniciar a simulação | apaga | apaga |
| Duplicar a assembleia | nasce vazio | nasce vazio |
| Excluir o histórico, apagar a votação, excluir o escritório | sai com a unidade | sai com a unidade |

- **Novo link** costuma ser pedido porque o antigo foi parar com a pessoa errada. A presença por ele não é confiável, e
  quem está presente volta a ser no primeiro gesto pelo link novo. Quem votou continua presente. O botão
  não tem janela de confirmação: quando havia presença, o aviso de sucesso diz que ela foi apagada.
- **E-mail trocado:** a abertura provava a chegada ao endereço antigo. O link é o mesmo, então a presença fica.
- O apagar usa a ordem de travas do 6.2 e um UPDATE depois da semente nova, como `zerarMarcaDoEnvio()` já faz. Gravação
  atrasada do link antigo não pega, porque exige o `token_hash` vigente. Assembleia arquivada no mesmo instante fica como
  terminou: o apagar confere isso no banco.

## 8. Lista de presença

`PresentesDaAssembleia::listar()` passa a usar `listarPresentes()`, com a união da seção 3. Formato, ordem e colunas da
tabela não mudam, e ela segue sem hora.

Quando a assembleia tem ao menos uma `presente_em`:

- depois da tabela entra "Votaram em cada pauta": o título de cada pauta que vale e "38 de 45 presentes votaram", só
  números. O denominador são os presentes que a pauta aceita (`PautaDaAssembleia::aceitaUnidade()`:
  bloco da pauta e unidade que já estava na lista). Sem pauta que valha, o bloco não sai;
- os textos dizem "a partir do registro eletrônico de presença e de votação";
- esses números entram no resumo do código BJL, para ninguém alterá-los no papel sem a conferência acusar.

Sem nenhuma `presente_em`, documento, textos e resumo são **idênticos** aos de hoje.

**Por que a lista final já emitida não muda:**

- assembleia terminada antes desta entrega não tem `presente_em` e não passa a ter, porque a janela está fechada. A
  lista dela, os códigos BJL e a conferência continuam iguais, sem versão nova de código;
- assembleia que terminar depois congela no encerramento da última pauta. Nem a presença nem o novo link mudam a lista;
- a lista **parcial** pode mudar, como já muda hoje a cada voto, e já sai marcada como parcial.
- única exceção, que já existe hoje: se a mesa devolver à ordem do dia uma pauta retirada, a assembleia volta a estar em
  andamento, e a lista emitida antes passa a ser a de um momento anterior.

A recusa "Ninguém votou ainda" vira "Ninguém está presente ainda: a lista de presença sai depois da primeira presença."
Quem pode emitir não muda.

## 9. Ata e minuta

Seção "Presentes", antes das deliberações, só quando houver `presente_em`:

- **para todos, e na minuta:** "Presentes: 45 de 60 unidades aptas" e, por pauta, quantas votaram;
- **na ata, para quem pode ver a relação de votantes** (`podeVerRelacao()`): nome e unidade em ordem alfabética, sem hora,
  depois que a assembleia termina. A emissão grava a trilha que já existe para a relação.

A relação por pauta continua como está. Com a seção "Inclusões depois da abertura", da bluejus-45, a ordem é: Presentes,
deliberações, Inclusões, ocorrências.

**O quórum e o resultado não mudam.** Eles continuam calculados sobre quem **votou** em cada pauta, inclusive a base
"Presentes" do critério. A ata diz: "O quórum e a base 'Presentes' de cada pauta consideram as unidades que votaram
nela." Sem essa frase, "45 presentes" ao lado de "maioria dos presentes" sobre 38 pareceria erro.

## 10. Telas

**Cédula.** Uma linha no cartão da unidade, com `role="status"`:

- janela aberta e sem presença: "Ao usar esta página, sua presença na assembleia é registrada.";
- depois: "Presença registrada às 19:05.", também para quem só votou, sem a hora.

O desenho 18 não tem essa linha. Ela existe porque o registro é automático e a pessoa precisa saber dele.

**Unidades e links.** Na linha da unidade, ao lado da situação do e-mail:

- "Abriu o link em 16/12 às 18:50", com a dica "O convite chegou e o link foi aberto. Pode ter sido o antivírus do
  e-mail.";
- "Presente", sem hora e só para quem pode ver a relação de votantes. Ele inclui quem votou, e a hora exata diria quando
  a pessoa votou. Para os demais, o selo não aparece.

No topo, "Abriram o link: 52 · Presentes: 45", com o segundo número sob a mesma permissão. Não há painel novo.

**Divisão com as outras sessões.** A situação por e-mail é da branch `voto-situacao-do-email`. Os selos desta entrega vão
em partial próprio, e em `unidades.html.twig` entra só o `include`, combinado antes com a bluejus-f8.

## 11. Sigilo, selo e LGPD

- Nenhuma gravação nova liga a unidade à opção. `presente_em` nunca aparece para a equipe com hora.
- `SeloDeIntegridadeDaAssembleia`, códigos BJV e BJA, contadores e hash da lista não são tocados.
- Os dados ficam o mesmo tempo que a lista de votantes e saem com a exclusão do histórico.
- A presença não grava `audit_log`: a trilha guardaria quem esteve presente depois de o histórico ser excluído.
- Para os advogados, no pacote jurídico: presença por gesto como prova de comparecimento e a unidade não apta fora da
  lista.

## 12. Decisões do Coordenador

Todas aprovadas em 16/12/2026.

1. As duas colunas da seção 5, sem tabela nova.
2. Presença só a partir da primeira pauta aberta (seção 4).
3. Unidade não apta não vira presente (6.4).
4. Gerar novo link apaga a presença por gesto (seção 7).
5. Quórum e base "Presentes" continuam sobre quem votou (seção 9).
6. A linha na cédula, que o desenho não tem (seção 10).

## 13. Testes

1. GET grava "Abriu o link" uma vez e não grava presença, nem repetido 20 vezes. `HEAD` e pré-carregamento não gravam.
2. Falha na gravação do GET: a cédula responde 200.
3. Presença: antes da abertura, em rascunho e depois do fim não grava; com pauta aberta, suspensa e entre pautas, grava.
4. Sem CSRF, 403. Token inválido, 404. Acima do limite, 429. Segundo POST mantém a primeira hora.
5. Voto sem POST de presença conta como presente. Presença sem voto não entra em participação, quórum nem resultado.
6. **Lista antiga:** código BJL final emitido antes da migration continua válido e "sem mudança". Documento e resumo de
   assembleia sem `presente_em` são idênticos aos de hoje.
7. **Lista final nova:** depois do fim, POST de presença e novo link não mudam a lista nem a conferência.
8. Corrida no banco: presença contra encerramento da última pauta, e presença contra voto da mesma unidade, sem
   presença tardia e sem espera cruzada. Com as pautas fora da ordem dos ids, presença contra arquivar, reiniciar a
   simulação e encerrar por prazo.
9. Cada linha da tabela da seção 7, com gravação atrasada do link antigo.
10. Pessoa da equipe logada e Master não gravam; pessoa logada de outro escritório grava.
11. Unidade não apta: abre o link, não vira presente; depois da decisão do conselho, vira.
12. Terminal: o POST com o token do participante anterior é barrado.
13. Ata e minuta: nomes só com `podeVerRelacao()`, sem hora para ninguém; sem `presente_em`, a ata é a de hoje.
14. Unidades: quem não vê a relação não recebe "Presente" nem no HTML.
15. Selo, BJV e BJA idênticos com e sem presença.
16. A rota nova nas listas da cédula: `CedulaSemTenantFilterListener`, `TerminalDaAssembleiaListener`,
    `BarreiraDaEquipeListener`, `TermoAceiteListener`, `TenantContextValidatorListener` e o teste de arquitetura.
17. Migration para cima e para baixo, com unidade já gravada.

O gesto na página é conferido pelo Samuel na tela: rolar no celular, tecla no computador, e abrir sem tocar, que não pode
registrar.

## 14. Fora desta entrega

- Saída da assembleia e tempo de permanência.
- Presença lançada à mão pela mesa, para quem foi ao salão e não usou o sistema.
- Quarta cor, "presente e não votou", no painel ao vivo das unidades.
- Presença na base do quórum.

## 15. Ordem e entrega

Um PR, em rascunho até a `Version20261216130000` entrar. Combinar com a bluejus-45 a entidade `UnidadeDaAssembleia`
(`reiniciarAcesso()`) e a ordem das seções da ata. Os PRs #1184 e #1185 entram antes. Risco ALTO: revisão, correção e
nova revisão antes do PR.
