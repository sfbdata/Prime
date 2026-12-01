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
- Conceder acesso pela tela (D5).
