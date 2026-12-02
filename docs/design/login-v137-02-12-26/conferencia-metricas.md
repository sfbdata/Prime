# Seção "Métricas e cookies" do Painel do Master (PR C, Login v137): conferência

Fonte: `05 - Perfis 1.2 - VS 03.11.26.dc.html`, seção `metr` (recorte em `metricas-secao-extraida.html`, lógica em
`metricas-logica-extraida.js.txt`, função `metrVals`). Tela: `app/templates/master/_metricas.html.twig`,
`app/public/js/master/metricas.js`, `app/public/css/master-metricas.css`. Conferido item a item contra o código em 02/12/2026.

| # | Item | Desenho | Tela | ✓/✗ |
|---|---|---|---|---|
| 1 | Botão da seção | `metr`, ícone `bi-bar-chart-line`, depois de "Central de Notificações" | `data-sec-externa="metr"`, mesmo ícone e posição (`EXTERNAS.metr` no painel.js) | ✓ |
| 2 | Linha do topo | fundo branco, borda `#dfe7ed`, raio 4, sombra `0 2px 10px rgba(18,36,47,.04)`, `padding:10px 14px`, ícone `#0a6fa0` 17px, texto 13px `#4a6373` | `.mt-barra`, mesmos valores | ✓ |
| 3 | Seletor de período | 7/14/30/90, 34px, borda `#7b93a2`, 13.5px | `.mt-sel`, 14 de padrão | ✓ |
| 4 | Botão de demonstração | "Ver com dados de demonstração" / "Voltar aos dados reais", `aria-pressed`, borda `#c9d6df`, texto `#0a6fa0` 13px negrito | `.mt-btn`, troca de rótulo e `aria-pressed` | ✓ |
| 5 | Aviso dos dados de demonstração | amarelo `#fdf6e3`, borda `#ecd9a0`, texto `#6b4e00`, ícone `bi-info-circle` | `.mt-aviso`, mesmo texto | ✓ |
| 6 | Cinco KPIs | grade `minmax(170px,1fr)`, rótulo 11px `letter-spacing:1.2px`, valor 24px, nota 12.5px; fórmulas e textos de `metrVals` | `.mt-kpis`, fórmulas de `metrVals` no metricas.js | ✓ |
| 7 | ACEITE DE COOKIES | percentual de quem aceitou sobre as escolhas guardadas no navegador | percentual sobre os registros do servidor (cada escolha é um registro, não uma pessoa) | ⚠ declarado na spec §3: o servidor conta registros |
| 8 | Gráfico "Acessos por dia" | 150px, `gap:3px`, barra `#0a6fa0`, fim de semana `#9cc3da`, dica por barra, datas de início e fim | `.mt-barras`, `.mt-col-v.is-fds`, `title` por barra, `.mt-eixo` | ✓ |
| 9 | Grade dos três cartões | `repeat(auto-fit, minmax(320px, 1fr))`, `gap:12px` | `.mt-grade`, mesmos valores (sem acréscimo) | ✓ |
| 10 | Uso por módulo | até 12 linhas, rótulo 150px, trilho 8px `#eef2f5`, preenchimento `#0a6fa0`, número 54px; vazio "Sem acessos contados no período." | `.mt-lin-mod`, `.mt-lin-trilho`, `.mt-lin-n`, mesmo vazio | ✓ |
| 11 | Nomes dos módulos | lista do protótipo (inclui "Minhas Metas") | lista fixa do servidor pelas rotas reais (`ModuloDaTela`): "Tarefas" no lugar de "Minhas Metas", raiz `/` conta como "Painel", desconhecido "Outra" | ⚠ o sistema não tem rota "Minhas Metas"; os nomes seguem as rotas que existem |
| 12 | Conversões | lista com número; vazio "Nenhuma conversão no período." | igual | ✓ |
| 13 | ORIGEM DAS VISITAS (MARKETING) | subtítulo 11px `letter-spacing:1.1px`; vazio "Sem origem registrada. Só é contada com o consentimento de marketing e quando o link traz a campanha." | igual | ✓ |
| 14 | Origem: guarda | `localStorage` do navegador | servidor, por dia; no máximo 50 origens diferentes por dia, as seguintes somam em "outras" | ⚠ a contagem mora no servidor (spec §2); o teto impede que a rota pública encha o cartão |
| 15 | Consentimento de cookies | 6 linhas (aceitou, recusou, personalizou e as 3 categorias) | 6 linhas, mesmos rótulos, totais do servidor | ✓ |
| 16 | Catálogo: cabeçalho | ícone `bi-shield-check`, título 15px, nota 12.5px, botão "Ver como o usuário escolhe" com `bi-sliders` | igual; o botão abre `BJCookies.preferencias()` | ✓ |
| 17 | Catálogo: tabela | 6 colunas `minmax(0,1.5fr) 190px minmax(0,2fr) 190px 150px 110px`, cabeçalho 36px `#f7f9fb`, linha 44px, nome monoespaçado 12px, rola com `min-width:900px` | `.mt-tab-cab`, `.mt-tab-lin`, `.mt-rolar`, mesmos valores | ✓ |
| 18 | Catálogo: conteúdo e situação | itens do protótipo; situação variável | itens reais do sistema (catálogo do `cookies.js`, PR #1013); situação sempre "Em uso" | ⚠ conteúdo real no lugar do exemplo; todo item do catálogo está em uso hoje |
| 19 | Hover e foco | não desenhados | `.mt-btn:hover` borda `#0a6fa0`; `:focus-visible` com contorno 2px `#0a6fa0` | ⚠ acréscimo de acessibilidade no teclado, sem mudar a aparência parada |
| 20 | Erro ao carregar | não desenhado | aviso vermelho `.mt-aviso-erro` com `role="alert"` quando `/master/dados/metricas` falha | ⚠ omissão do desenho com consequência: sem ele, a falha pareceria "zero acessos" |
| 21 | Dados de demonstração | gerados só no navegador | igual (nada vai ao servidor) | ✓ |
| 22 | Textos | português, sem travessão | todos no catálogo (pt_BR e en), sem texto fixo no JS, sem travessão | ✓ |

Sem ✗. Os ⚠ estão na descrição do PR.
