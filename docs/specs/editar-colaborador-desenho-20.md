# Editar colaborador pelo desenho 20 (pedido M8.2)

Pedido do Farlei (lote de 01/12/2026, M8): "ao clicar em editar tem atualizações necessárias para ser implementadas".
Desenho: `20 - Colaboradores - VS 30.11.26.html` (artefato `claude.ai/code/artifact/3c9fe618...`, cópia local em
`.claude/worktrees/convidar-amigos/docs/design/redesign-01-12-26/project/`), parte de edição do `<script>` (ABAS,
`corpo(c)`, `.cab`, `.tabs`, `.sc`, `.rod`) e do `<style>`.

Tela de hoje: rota `app_tenant_user_edit_role` (`TenantController::editUserRole`, `src/Controller/`, pasta legada),
`templates/tenant/edit_user_role.html.twig` e os parciais das abas de ponto. A lista (M8.1, #985) já está no ar.

**Risco:** MÉDIO (perfil, senha, hierarquia, remoção) e ALTO nas abas de ponto (jornada, home office, batidas,
justificativas, horas pagas). Regra das 3 (09/11): fiel ao desenho, função do sistema não sai, extra só se necessário.

## 1. O que muda, aba por aba

### Moldura da página
| Desenho | Hoje | Proposta |
|---|---|---|
| Botão "← Colaboradores" no topo | h1 com o nome | Entra o botão; o h1 sai (o nome vai para o cabeçalho) |
| `.cab`: avatar 56px com iniciais, nome 22px, "e-mail · código X", selo do perfil, selo "Ativo" | não tem | Entra. O lápis "Alterar nome" (modal de hoje, `app_tenant_user_edit_name`) vai para o lado do nome |
| Abas `.tabs` (borda inferior 3px azul na ativa) | abas Bootstrap com `?tab=` | Componente do desenho; continua o `?tab=` e o selo de justificativas pendentes |
| Rodapé `.rod`: Remover do escritório, Voltar, Salvar (um Salvar para tudo) | Salvar por aba, rodapé só no Perfil | **Decisão D1** |
| Mensagem verde `#ok` | flash do sistema | Flash do sistema (o `base.html.twig` já mostra) |

### Perfil e Senha
Campos iguais (código, perfil, cargo, lotação, admissão, controladoria, senha). Muda só o componente: seção VÍNCULO
(`.st2`), grade `.g2`, `label.f` com dica, controladoria como chave `.sw`. Fica do sistema: aviso de perfil restrito,
regras de hierarquia e de primário, lotação com vigência, controladoria só para primário/Master.

### Dados Pessoais
Campos iguais (`UserProfile`: nome completo, CPF, nascimento, CTPS, série). Entra a nota do desenho "Dados pessoais
ficam visíveis só para o usuário primário e para quem tem o perfil de RH" **só se for a regra real**; se não for, a
nota diz a regra de hoje (conferir na implementação quem enxerga a aba).

### Acessos Específicos
Tabela no componente `.tb`; botão "Retirar" no lugar da lixeira; vazio com o texto do desenho. Ficam do sistema as
colunas TIPO, PERMISSÕES e CONCEDIDO POR. "Conceder acesso a um item" (campo livre) **não entra**: o acesso precisa de
tipo e id do item, e hoje só nasce de pedido aprovado. Fica como pendente nomeado (decisão D5).

### Jornada Personalizada, Home Office, Batidas, Justificativas, Horas pagas (ALTO)
Só a pele muda: `.sc`, `.st2`, `.g2`, `label.f`, chaves `.sw`, dias `.dias` (botões Seg..Dom), tabelas `.tb`, vazios
`.vz`. **Nenhuma regra de ponto muda.** Tudo o que o sistema tem e o desenho não mostra fica: versões da jornada com
"vale a partir de", vários blocos, alertas, histórico e Limpar; datas avulsas e remover configuração do home office;
a folha real com competência, exportar, banco de horas, aceite e ajuste de batida; justificativa com tipo, anexo,
análise e lote; horas pagas com competência, ±horas, motivo, autor, editar e excluir.
- Batidas: o desenho mostra uma amostra fixa. Fica a folha real. O link "Abrir no Ponto Eletrônico" entra se
  `/ponto/equipe` abrir a folha da pessoa; se não abrir, fica fora.
- Os textos de vazio e as notas do desenho entram ("Nenhuma justificativa registrada para esta pessoa.",
  "Horas pagas saem do banco de horas...").

### Desligado: "Ver" e "Reativar" (precisa de decisão)
No desenho, o desligado abre a mesma tela, tudo desabilitado (opacidade .6), com o aviso "Colaborador desligado.
Motivo: ... Não acessa mais o sistema. O histórico abaixo continua guardado" e o rodapé "Reativar colaborador" e
"Voltar". Hoje a edição dá 404 sem vínculo ativo, a remoção apaga o vínculo (código, cargo, lotação, admissão,
controladoria, acessos, home office) e não guarda motivo em texto (só `Removido|Saiu`). Decisões D2 a D4.

## 2. Decisões para o Samuel

- **D1. Salvar.** O desenho tem um Salvar para todas as abas; hoje cada aba grava por conta própria (rotas e regras
  diferentes, várias por AJAX). Recomendo: manter o salvar por aba, cada aba com o rodapé `.rod` do desenho
  (Remover do escritório só na aba Perfil, como hoje). Salvar tudo junto gravaria abas que a pessoa não quis mexer e
  junta regras de ponto (ALTO) com as de perfil.
- **D2. Motivo da saída em texto.** O desenho pede "Motivo" livre ao desligar e mostra o motivo depois. Precisa de
  uma coluna em `saida_da_equipe` (migration). Recomendo: sim, coluna `motivo_texto` (até 200 caracteres, opcional),
  com a confirmação dentro da página como no desenho; o "substituto" de hoje continua no mesmo passo.
- **D3. Reativar.** Não existe hoje; a volta é por convite novo, com o aceite da pessoa. Recomendo: "Reativar
  colaborador" manda um convite novo para o e-mail dela (mesmo caminho do reconvite, com aceite), e o texto avisa que
  ela volta sem os acessos de antes. Reativar direto (sem aceite) mexe em identidade User/Tenant (ALTO).
- **D4. O que o "Ver" do desligado mostra.** Os dados do vínculo foram apagados; o ponto (batidas, justificativas,
  horas pagas) continua. Recomendo: cabeçalho com código e perfil do rastro da remoção, aviso do desenho, e só as
  abas Batidas, Justificativas e Horas pagas, em leitura. Dados Pessoais de quem saiu fica fora (LGPD: o escritório
  não precisa mais deles para o ponto guardado).
- **D5. Conceder acesso pela tela.** Recomendo deixar fora agora (sem lastro: precisa escolher tipo e item);
  continua pelo pedido de acesso.

## 3. Entregas

Pela regra de 09/11 (redesign parcial não publica pela metade), as etapas ficam numa branch e vão num PR no fim:
1. Moldura, cabeçalho, abas, Perfil, Dados, Acessos (MÉDIO).
2. Abas de ponto, só a pele (ALTO: implementador em Opus, re-revisão antes de seguir).
3. Desligado: Ver, motivo, reativar (depois das decisões D2 a D4; D2 tem migration, número pedido ao Coordenador).

## 4. Testes
- Arranjo por filho direto: `.cab` com avatar, nome, e-mail · código, selos; `.tabs > button` na ordem do desenho;
  `.rod` com os botões certos por aba.
- O que saiu continua fora: h1 antigo, abas Bootstrap, lixeira dos acessos.
- Regras que não podem mudar: os testes existentes de perfil, hierarquia, jornada, home office, ajuste de batida,
  justificativas e horas pagas passam sem alteração de asserção de regra (só de seletor).
- Desligado (etapa 3): GET do desligado em leitura, sem formulário; outro escritório dá 404; reativar manda convite.

## 5. Fora
- Título "Colaboradores" na barra da moldura (`base.html.twig`): depois do trabalho da sessão 16.
- Conceder acesso a cliente ou processo pela tela (D5 cobre só pasta).

## 6. Decisões do Samuel (01/12/2026)

- **D1** salvar por aba: aprovado (cada aba com o rodapé `.rod`; "Remover do escritório" só no Perfil).
- **D2** coluna `motivo_texto` em `saida_da_equipe`: aprovado; a migration espera a vez (número pelo Coordenador).
- **D3** "Reativar colaborador" = convite novo, com o aceite da pessoa: aprovado.
- **D4** substituído: **como o desenho.** O "Ver" do desligado mostra **todas** as abas do desenho, desabilitadas,
  com o aviso. Mostra o que o sistema ainda tem; o que a saída apagou (código, cargo, lotação, admissão,
  controladoria, acessos, home office, jornada) aparece vazio. A remoção não muda.
- **D5** substituído: **"Conceder acesso" entra**, só para pasta (abaixo).

## 7. Conceder acesso a uma pasta pela aba Acessos (D5, risco MÉDIO)

Desenho: campo "Conceder acesso a um item" + botão "Conceder" abaixo da tabela. O sistema concede acesso item a
item hoje só ao aprovar um pedido (`AccessRequestController::approve`). A tela passa a conceder **pasta**, com as
mesmas regras da aprovação:

- **Quem:** quem abre a edição (`admin.users.manage` no escritório da URL, ou Master) **e** pode aprovar pedidos de
  acesso (`admin.access_requests.approve`), a mesma permissão da aprovação. Sem ela, o bloco não aparece e o POST
  dá 403.
- **Para quem:** a pessoa com vínculo ativo no escritório da URL (senão 404).
- **Qual pasta:** busca por número, cliente ou ação (`PastaRepository::buscarParaVinculo`, a mesma das telas de
  vínculo): só do escritório, sem pasta excluída, e só as que quem concede enxerga (cadeado de quem busca, para a
  busca não revelar pasta fechada). No POST a pasta é conferida de novo: de outro escritório ou excluída dá 404.
- **O quê:** Ver, Editar, Excluir (Ver marcado de início; pelo menos um, como na aprovação). O desenho não mostra as
  permissões; elas entram porque o acesso item a item não existe sem elas (extra necessário).
- **Gravação:** acha ou cria o `ResourceAccess` da pessoa para a pasta (mesmo par usuário + item da aprovação),
  grava as permissões e `grantedBy`; a auditoria é a do próprio `ResourceAccess` (`Auditavel`), a mesma da aprovação.
  Pedido pendente da pessoa para a mesma pasta continua pendente (quem decide é a tela de pedidos).
- **Camadas:** `ConcederAcessoAPastaUseCase` (Tenant/UseCase), controller novo em `Tenant/Controller`
  (`GET .../acessos/pastas?q=` em JSON e `POST .../acessos/conceder`, CSRF por pessoa), volta para `?tab=acessos`
  com aviso.
- **Testes:** unit do UseCase; functional: concede e aparece na tabela; sem `admin.access_requests.approve` dá 403;
  pasta de outro escritório dá 404; pessoa de outro escritório dá 404; nenhuma permissão marcada recusa; busca não
  devolve pasta de outro escritório.

## 8. Etapa 3: o desligado (D2, D3, D4)

- **D2, motivo.** Migration `Version20261201170000` (número dado pelo Coordenador): `saida_da_equipe.motivo_texto`
  VARCHAR(200), anulável, aditiva. A confirmação "Desligar" ganha o campo "Motivo" (`label.f.conf-motivo`, placeholder
  do desenho); `RemoverColaboradorInput::motivoTexto` chega à `SaidaDaEquipe`, que apara o texto, guarda vazio como
  nulo e corta em 200. A consulta dos desligados devolve o motivo.
- **D4, "Ver".** Rota `app_tenant_user_desligado` (GET, `ColaboradorDesligadoController`). Quem vê: Master ou quem tem
  `admin.users.manage` no escritório da URL (403 antes de carregar o alvo); o alvo precisa ser desligado DESTE
  escritório (saída registrada e nenhum vínculo ativo), senão 404. Usa o mesmo template da edição com `desligado`:
  avatar `#8ea2b0`, selo `.et-off` `#62798a` "Desligado em dd/mm/aaaa", aviso `.info` do desenho com o motivo ("não
  informado" sem motivo), as 8 abas, campos desabilitados com opacidade .6, sem lápis do nome, sem Salvar, sem
  Remover, sem Conceder. O que a saída apagou chega vazio (perfil, código, cargo, lotação, admissão, controladoria,
  acessos, jornada, home office; as duas últimas sem o carregamento por JS). Continua: dados pessoais da conta (sem
  criar perfil), batidas (com a troca de competência, sem correção e sem exportar), justificativas e horas pagas,
  dentro de `fieldset disabled`. Código e perfil do cabeçalho vêm do rastro da remoção, como na lista.
- **Lista.** A linha do desligado ganha `data-href` e o botão "Ver" (`bi-eye`) do desenho.
- **D3, Reativar.** Botão "Reativar colaborador" no rodapé do Perfil (como o "Remover" do ativo, D1), para quem tem
  também `admin.users.invite`. Abre a confirmação na página (mesmo componente `.conf`, em tom neutro) com o perfil a
  dar (vem marcado o de antes, quando ele ainda existe), e posta em `app_tenant_user_reativar`: CSRF, limite do
  `convite_criar` e `CriarConviteEscritorioUseCase` com o tenant da URL (vaga, hierarquia, primários, e-mail
  confirmado). A pessoa segue desligada até aceitar e volta sem os acessos de antes. Extra fora do desenho (necessário
  para o convite): a escolha do perfil.
- **Refatoração sem mudar regra.** O ponto da ficha (competências, folha, horas pagas, saldo, jornada, justificativas,
  lançamentos, desconsideradas, aceite) saiu de `TenantController::editUserRole` para `Tenant\Service\FolhaDoPontoNaFicha`,
  usado pela edição e pelo "Ver".
- **Testes.** `ColaboradorDesligadoControllerTest` (motivo gravado e mostrado, Ver, 404 de ativo e de outro escritório,
  403 de fora e sem gestão, reativar e suas recusas), `SaidaDaEquipeMotivoTest`, `ColaboradoresTelaTest` (Ver na lista).
