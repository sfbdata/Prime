# Master Med: perfil fixo e casca do painel (frente 33, M3.1 e M3.2)

Risco **ALTO** (identidade User, papel global). Aberta em 07/12/2026. Base `origin/master`.

## 1. Fontes

- Pedido do Farlei (07/12/2026, M3): "considere que o BlueJus será o Master do MED". O Med BlueJus é um
  **sistema diferente** do BlueJus, do mesmo grupo. O painel do Master Med fica dentro do BlueJus para o
  Farlei centralizar o controle. Nenhuma conta de médico é criada no BlueJus.
- Desenhos (cópias em `docs/design/master-med-07-12-26/`):
  - `05 - Perfis 1.2 - VS 03.11.26.dc.html`: lista de perfis, grupos e linha "Master do Sistema Med BlueJus"
    (linhas 27-30, 72-79, 760, 1239, 1260, 1274-1275).
  - `21 - Master MED - VS 07.12.26.html`: painel "Master do Sistema Med BlueJus" (PR 2).
- Decisões do Coordenador (07/12): papel **novo e separado** (menor privilégio); o Master Med vê só o Med; o
  Master do BlueJus vê os dois. Casca antes dos dados, sem dado de demonstração. Sem migration nesta frente.

## 2. Decisões

| # | Decisão |
|---|---|
| MM1 | Papel global novo `ROLE_MASTER_MED`, gravado em `User.roles` (coluna JSON que já existe; **sem migration**). O nome mora em `RegraDosMasters::PAPEL_MASTER_MED`. |
| MM2 | `ROLE_MASTER_MED` **não é** `ROLE_SUPER_ADMIN`: não entra em `role_hierarchy`, não ganha bypass no `PermissionChecker`, não abre `/master` nem nenhuma tela do Master do BlueJus, não conta como Master em `ehMaster()`, na lista "Masters do sistema", nos avisos ao Master nem na conta do Master. |
| MM3 | Quem administra o Med: `RegraDosMasters::podeAdministrarOMed(User)` = tem `ROLE_SUPER_ADMIN` **ou** `ROLE_MASTER_MED`. É a única regra de acesso ao painel `/master/med` (PR 2) e fica num lugar só. |
| MM4 | Conceder e tirar o papel: comando `app:master-med:definir <email> [--remover]`, rodado pelo dono (mesmo padrão do `app:master:definir`). O desenho não tem tela de concessão ("Concedido pelo Master do Sistema BlueJus"); a tela fica para quando o desenho trouxer. O comando só mexe em `ROLE_MASTER_MED`, nunca nos outros papéis. A troca de `roles` já é auditada pelo `AuditLogSubscriber`. |
| MM5 | Lista de perfis: a linha "Master do Sistema Med BlueJus" e o grupo "Masters da plataforma" só chegam ao HTML de quem é Master. O Master do BlueJus recebe as duas linhas; quem só tem `ROLE_MASTER_MED` recebe só a linha do Med. Quem não é nenhum dos dois não recebe nada do grupo. |
| MM6 | A linha do Med abre a central do Med em **outra aba** (desenho: `window.open(alvo, '_blank', 'noopener')`), no clique da linha e no lápis. Destino: rota `master_med_painel` (`/master/med`). |

## 3. PR 1: papel e linha fixa (desenho 05)

### 3.1 Tela (lista "Perfis do Escritório")

Tudo sob `.pf-page`, com classes `pf-`, valores do CSS do desenho.

- **Cabeçalho de grupo** (desenho L72), uma faixa antes da primeira linha de cada grupo:
  `display:flex; align-items:center; gap:9px; padding:15px 20px 13px; background:#f7f9fb; border-top:1px solid
  #e3eaef; border-bottom:1px solid #dde5ea; font-size:11.5px; font-weight:bold; letter-spacing:1.2px`.
  `margin-top: 0` na primeira faixa da tabela, `14px` nas seguintes. O subtítulo é
  `font-weight:normal; letter-spacing:0; color:#5b7383; text-transform:none`.
  - Masters: ícone `bi-stars`, cor `#7a3e8f`, texto "MASTERS DA PLATAFORMA", subtítulo
    " administram os produtos, não entram nas contas".
  - Escritório: ícone `bi-people`, cor `#0a6fa0`, texto "USUÁRIO BLUEJUS", subtítulo
    " perfis do escritório, dentro da conta". Aparece para todos (no desenho é o cabeçalho da primeira linha
    de quem não é Master).
- **Símbolo do produto** antes do nome, só nas linhas de Master (desenho L27-30, L74): `span.simb` 22x22 com o
  SVG do desenho; `dir` (balança, `#0a6fa0`, title "BlueJus") e `med` (bastão, `#0b6b5e`, title "Med BlueJus").
  O nome e o símbolo ficam num flex com `gap:7px`.
- **Linha Master do BlueJus** (já existe): nome "Master do Sistema BlueJus", selo "MASTER BLUEJUS"
  (`bi-stars`, `#7a3e8f` sobre `#f3e9f7`), "Acesso total" + "sistema". O resto fica como está.
- **Linha Master do Med** (nova), logo depois da do BlueJus:
  - nome "Master do Sistema Med BlueJus", selo FIXO;
  - descrição "Mesmos poderes, aplicados ao Med BlueJus: contas dos médicos, sites publicados, chamados e
    patrocínio. Abre a central do Med.";
  - selo "MASTER MED" (`bi-heart-pulse`, `#0b6b5e` sobre `#e3f4f0`);
  - "Acesso total" + "Med BlueJus", barra em 100%;
  - usuários: quantos têm `ROLE_MASTER_MED`;
  - ações: só o lápis (sem lixeira); linha e lápis abrem `master_med_painel` em outra aba (`rel="noopener"`).
- **Hover das linhas de Master** (desenho L25-26): fundo `#efe3f7` e `box-shadow: inset 4px 0 0 #7a3e8f`. O texto
  e os selos guardam as próprias cores (o `#4b2259` da L26 vale só para `[data-hv]`, que as células da lista não têm).
- **"Ver como"** (só para o Master do BlueJus, como hoje): a prévia "Primário" esconde as linhas de Master
  **e** a faixa "Masters da plataforma"; os chips trocam os números.
- **Chips**: a visão Master soma as linhas de Master que o ator recebe (perfis, usuários e fixos).

### 3.1b Aba Permissões do `/master` (desenho 05, L1253 e L1260)

- Lista "Masters do sistema": depois do e-mail e da OAB, os produtos que o Master administra. Todo Master do
  BlueJus abre também a central do Med (MM3), então o texto é " · BlueJus e Med BlueJus".
- "Atribuições por papel": o primeiro cartão passa a "MASTER BLUEJUS" ("administra a plataforma jurídica: ...") e
  entra o cartão "MASTER MED" (`bi-heart-pulse`, `#0b6b5e` sobre `#e3f4f0`) logo depois, com os textos do desenho.
- O desenho **não** mostra escolha de produto ao promover Master (L627, L1235, L1417). Essa escolha fica fora
  desta frente, como pergunta ao Samuel.

### 3.2 Servidor

- `RegraDosMasters`: `PAPEL_MASTER_MED`, `ehMasterMed(User)`, `podeAdministrarOMed(User)`.
- `TenantRoleController::index`: monta as linhas de Master conforme MM5.
- `/master/med` (`master_med_painel`, GET): controller próprio em `App\Master\Controller`, guardado por
  `podeAdministrarOMed` (403 para os demais, login para anônimo). No PR 1 entrega só a moldura; as 17 abas
  são do PR 2. O Master Med sem `ROLE_SUPER_ADMIN` precisa chegar à rota sem que os listeners globais o barrem
  e sem ganhar nada além dela.
- Comando `app:master-med:definir` (MM4): recusa e-mail inexistente e conta inativa; idempotente.

### 3.3 Testes

- Unit de `RegraDosMasters`: `ehMasterMed`, `podeAdministrarOMed`, e `ehMaster()` falso para quem só tem
  `ROLE_MASTER_MED`.
- Functional da lista: Master do BlueJus recebe as duas linhas e a faixa (arranjo por filho direto); Master Med
  só a do Med; usuário comum (primário do escritório) não recebe nada do grupo e recebe a faixa "USUÁRIO
  BLUEJUS"; a linha do Med abre `/master/med` com `target="_blank"`.
- Functional de acesso: `/master/med` 200 para Master e Master Med, 403 para usuário comum; `/master` 403 para
  quem só tem `ROLE_MASTER_MED`; Master Med não ganha bypass de permissão (uma rota protegida por permissão
  continua recusando).
- Comando: concede, remove, recusa inexistente, não mexe em outros papéis.

## 4. PR 2: casca do painel (desenho 21)

Rota `master_med_painel`, entrada pela linha do perfil e por um link no painel `/master`. As 17 abas do
desenho, o aviso "só metadados" e os estados vazios; nenhum dado de demonstração do protótipo vai à tela, e
nada é gravado em `localStorage` como dado do sistema. Inventário e conferência no próprio PR.

- **Menu de cima**: sem item do Master Med. O item "MASTER MED" (desenho 21, L149; Coordenador, 07/12) **saiu em
  08/12/2026, a pedido do dono** (M5.1: "Pode tirar esse Master Med do canto superior"). A central abre pelo botão do
  Painel do Master e pela linha do Master Med em Perfis. A função Twig `pode_administrar_o_med()` continua registrada,
  sem uso em template.
- **Barra azul** (desenho 21, L135-139; Coordenador, 07/12): o título é "Master do Sistema Med BlueJus" ("Master MED"
  em tela estreita). O papel sob o nome é "MASTER · MED BLUEJUS" dentro da central; fora dela, quem só é Master Med
  leva "MASTER · MED BLUEJUS" antes do papel no escritório, e o Master do BlueJus continua como era.
- **Sem escritório** (Coordenador, 07/12): o Master Med é sempre usuário de uma conta (regra M5 do Perfis 1.2), e
  `/master/med` recebe do listener global o mesmo tratamento de qualquer rota; nenhuma exceção é aberta.
- **Ações que dependem de dado** (Nova conta, Exportar CSV, Relatório, salvar configurações, novas campanhas, avisos
  e patrocínios): aparecem desativadas, com a dica "Disponível quando o Med BlueJus enviar os dados.". Nenhuma finge
  gravar.
- **Configurações globais**: os campos vêm sem valor marcado, para não afirmar o que ainda não foi definido; a opção
  "Modelo de fábrica (site da Dra. Geovanna)" e a dica com o domínio ficam para quando houver dado.
- **Sites publicados**: a linha de baixo diz "no domínio do Med BlueJus" enquanto o domínio é pergunta aberta
  (`master-med.md` §12.7).

## 4b. Limite conhecido

O Master Med chega a `/master/med` com um escritório na sessão. Sem nenhum escritório, o
`TenantContextValidatorListener` o manda à seleção de escritório, como qualquer usuário que não é
`ROLE_SUPER_ADMIN`. Abrir essa passagem para outro papel é decisão de arquitetura e não entrou.

## 4c. PR 3: escolha do produto ao promover Master (aprovado pelo Samuel em 07/12)

O desenho 05 não mostra a escolha (L627, L1235, L1417); é criação aprovada. Mesmo bloco "Masters do sistema" da
aba Permissões do `/master`, mesmas guardas e auditoria da spec `perfis-1.2-masters.md` (M3, M5, M7).

| # | Decisão |
|---|---|
| P1 | No rodapé "Promover a Master", um select **"Produto"** com "BlueJus" (padrão) e "Med BlueJus", ao lado do select do usuário, no mesmo componente e com os mesmos valores de CSS do select que já existe. Sem escolha enviada, vale "BlueJus": o POST antigo continua fazendo o que fazia. |
| P2 | Produto "BlueJus": nada muda (dá `ROLE_SUPER_ADMIN`, Master secundário). |
| P3 | Produto "Med BlueJus": dá **só** `ROLE_MASTER_MED`. Nunca dá `ROLE_SUPER_ADMIN`. Guardas iguais às de hoje: só o Master primário promove; o alvo existe, tem conta ativa e vínculo ATIVO com o escritório em que o primário está. Recusas próprias: o alvo já é Master Med; o alvo já é Master do BlueJus (já administra o Med). Valor de produto desconhecido é recusado, nunca tratado como "BlueJus". |
| P4 | A lista "Masters do sistema" passa a mostrar também quem só é Master Med, depois dos Masters do BlueJus: avatar e selo "MASTER MED" nas cores do Med (`#0b6b5e` sobre `#e3f4f0`, as do desenho 05 L1239), sufixo " · Med BlueJus", e a lixeira só para o Master primário. A contagem "N Master(s)" soma essas linhas. |
| P5 | Remover o Master Med: mesma rota de remover, com o produto no POST. Tira **só** `ROLE_MASTER_MED`. Só o Master primário remove. Sem produto, a rota faz o que fazia (tira `ROLE_SUPER_ADMIN`) e recusa quem não é Master do BlueJus. Quem tem os dois papéis aparece como Master do BlueJus; remover o Master dele deixa o Master Med, que então aparece na lista como tal. |
| P6 | Candidatos: com "BlueJus", a lista de hoje. Com "Med BlueJus", saem também os que já são Master Med. A tela filtra no navegador pelos dados que o servidor manda; o servidor recusa de qualquer jeito (P3). |
| P7 | Confirmações (mesmo modal interno), textos novos no tom dos atuais. Promover: título "Promover a Master Med", texto `"X" passará a administrar o Med BlueJus (contas dos médicos, sites publicados, chamados e patrocínio), como Master Med. Ele não recebe os poderes do sistema BlueJus.`, botão "Confirmar promoção". Remover: título "Remover Master Med", texto `"X" deixa de ser Master Med e perde o acesso à central do Med. A remoção fica registrada na auditoria.`, botão "Remover Master Med". Flashes: `"X" agora é Master Med.` e `"X" deixou de ser Master Med.` |
| P8 | Auditoria: a troca de `roles` grava sem escritório (`EscopoDeAuditoriaDePlataforma`), como hoje. O comando `app:master-med:definir` continua como reserva. |

Testes: unit dos dois UseCases (cada recusa de P3 e P5, caminho feliz, papéis que não mudam); functional (primário
promove e remove no Med; secundário recebe recusa; usuário comum 403; CSRF inválido; produto desconhecido recusado;
POST sem produto igual a antes; a linha do Master Med e o select no HTML do primário e não no do secundário;
auditoria sem escritório; quem foi promovido ao Med abre `/master/med` e recebe 403 no `/master`).

## 5. Fora desta frente

Contrato de entrada dos dados do Med, modelo de dados e migration (M3.3 a M3.5, dependem do Samuel), abas com
dado real (M3.6 a M3.9), tela para conceder o papel.
