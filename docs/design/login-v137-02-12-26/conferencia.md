# Desenho 10 Login, versão 137 (02/12/2026): conferência

Fonte: artefato 3c9fe618 (`project/10 - Login - VS 25.10.26.dc.html`). Diferença para a versão já implementada
(`docs/design/redesign-25-10-26/`): só os scripts `bj-cookies.js` e `bj-metricas.js`. O resto da tela é igual.

| # | Item | Desenho | Tela | ✓/✗ |
|---|---|---|---|---|
| 1 | Aviso: posição e caixa | fixo, 16px da esquerda e de baixo, `min(340px, 100vw - 32px)`, fundo branco .97, borda `#dbe4ea`, raio 4, sombra `0 6px 20px rgba(18,36,47,.10)`, 11px 13px | idem (`.bjck`) | ✓ |
| 2 | Aviso: texto | "**Cookies.** Usamos só os necessários para o sistema funcionar. Os demais dependem da sua escolha." 12px `#34505f` | idem | ✓ |
| 3 | Aviso: "×" | 20px, `#7b93a2`, título "Decidir depois", adia na sessão do navegador | idem (`bj-cookies-depois` no sessionStorage) | ✓ |
| 4 | Aviso: botões | Aceitar e Recusar 28px, borda `#c9d6df`, `#0a6fa0` negrito 12px; Personalizar sublinhado `#5b7383` | idem | ✓ |
| 5 | Aviso: entrada e saída | fade + 6px, .25s; some em 220ms | idem | ✓ |
| 6 | Momento no login | ao digitar a senha, 350ms depois | idem (`data-modo="senha"`) | ✓ |
| 7 | Momento nas telas do sistema | 1200ms depois do primeiro clique | idem (`sistema`, padrão do base) | ✓ |
| 8 | Momento nas páginas públicas | 1500ms depois de abrir | idem (`publico`, vagas) | ✓ |
| 9 | Janela: fundo, caixa, cabeçalho azul `#0a6fa0`, "×" 30px | valores do bj-cookies.js | idem (`.bjck-ov`, `.bjck-janela`, `.bjck-cab`) | ✓ |
| 10 | Janela: texto de abertura | "... Dá para mudar quando quiser, em Configurações. Última escolha em dd/mm/aaaa, hh:mm." | "... pelo link Cookies. Última escolha em dd/mm/aaaa." | ⚠ o sistema não tem cookies em Configurações (fica no link/menu "Cookies"); o cookie guarda só a data |
| 11 | Janela: categorias com chave 36x20 | Essenciais (sempre ativos), Funcionalidade e preferências, Analíticos e de desempenho, Marketing e publicidade | idem, com as chaves da política (`necessarios`, `funcionalidade`, `desempenho`, `publicidade`) | ✓ |
| 12 | Janela: "Ver o que é guardado (N)" | catálogo do protótipo (chaves do localStorage do desenho) | catálogo real do sistema: PHPSESSID, REMEMBERME, bj_cookies, preferências de tela, Google Ads; desempenho vazio com "Nada é guardado nesta categoria hoje." | ⚠ conteúdo real no lugar do exemplo |
| 12b | Janela: texto de Marketing | "nos sites comerciais do BlueJus" | "nas páginas públicas do BlueJus" | ⚠ a etiqueta do Google Ads fica nas páginas públicas (vagas e entrada), não num site comercial |
| 13 | Janela: rodapé | Só os essenciais, Aceitar todos (34px), Salvar escolha (azul, 13px) | idem | ✓ |
| 14 | Janela: clique fora fecha | sim | sim (e Esc também, convenção) | ✓ |
| 14b | Tela "entrando" (véu depois do login) | não aparece no desenho | modo sistema: o aviso só vem com clique, e o véu troca de tela em 2,1 s | ✓ convenção |
| 15 | Sai: faixa larga antiga com "Aceitar todos / Recusar não essenciais" e linha de regime | não existe no desenho | removida | ✓ |

## Fica de fora deste PR (com nome)

- `bj-metricas.js`: contagem agregada de acessos, telas, erros e conversões. No sistema real o desenho pede uma
  tabela `metrica_dia` e leitura no Painel do Master. Tabela nova: proposta ao Coordenador antes.
- Registro do consentimento no servidor (usuário ou visitante, versão, data, escolhas), citado no comentário do
  `bj-cookies.js`. Tabela nova: proposta ao Coordenador antes.
- As telas do sistema ainda gravam preferências (tema, colunas, ordem) no armazenamento local sem consultar
  `BJCookies.permite('funcionalidade')`. Já era assim antes deste PR.
