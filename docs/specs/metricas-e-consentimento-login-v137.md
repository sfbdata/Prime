# Métricas agregadas e registro do consentimento de cookies (Login v137, PR C)

Pedido do Farlei (M13/M14, 02/12/2026), tabelas aprovadas pelo Samuel em 02/12. Desenho: `docs/design/login-v137-02-12-26/`
(`bj-metricas.js`, `bj-cookies.js`, `05 - Perfis 1.2 - VS 03.11.26.dc.html` seção `metr`; recortes em
`metricas-secao-extraida.html` e `metricas-logica-extraida.js.txt`, função `metrVals`). Risco BAIXO (sem identidade
User/Tenant nem permissão nova; só leitura do Master).

Regra do Samuel (02/12): nada que já existe sai. O aviso e a janela de cookies do PR #1013 ficam como estão; só ganham o envio
ao servidor.

## 1. O que o desenho pede e onde mora

| Desenho | Sistema |
|---|---|
| `bj-metricas.js` soma por dia em `localStorage` (`a` acessos, `t` telas, `e` erros, `c` conversões, `o` origem) | `public/js/metricas.js` manda cada contagem ao servidor; tabela `metrica_dia` (o próprio desenho: "dia, tipo, chave, total") |
| Acessos, telas e conversões só com o consentimento "analitico"; origem só com "marketing"; erros sempre | o mesmo, com as categorias do sistema: analitico = `desempenho`, marketing = `publicidade` (cookie `bj_cookies`) |
| `bj-cookies-stats` (aceitou, recusou, personalizou, cat-*) | tabela `consentimento_cookies`: o "registro do consentimento (usuário ou visitante, versão, data, escolhas)" do comentário do `bj-cookies.js` |
| Seção "Métricas e cookies" do Painel do Master (`metr`, ícone `bi-bar-chart-line`, depois de "Central de Notificações") | parcial `templates/master/_metricas.html.twig` em `data-sec-externa="metr"`, JS `public/js/master/metricas.js`, CSS próprio com prefixo `mt-` |

## 2. Dados

`metrica_dia`: `id`, `dia DATE`, `tipo VARCHAR(10)` (`acesso`, `tela`, `erro`, `conversao`, `origem`), `chave VARCHAR(60)
DEFAULT ''`, `total INT`. Único `(dia, tipo, chave)`. Soma por `INSERT ... ON CONFLICT (dia, tipo, chave) DO UPDATE SET
total = metrica_dia.total + 1`. Sem pessoa, sem IP, sem escritório. Dia em America/Sao_Paulo.

`consentimento_cookies`: `id`, `usuario_id` (nulo para visitante; FK com `ON DELETE SET NULL`), `versao SMALLINT` (sempre a
vigente do servidor, hoje 1; a que o navegador manda é ignorada), `escolha VARCHAR(12)` (`aceitou`, `recusou`, `personalizou`), `funcionalidade`, `desempenho`,
`publicidade` (BOOLEAN), `registrado_em TIMESTAMP`. Sem IP nem navegador.

Uma migration só, número dado pelo Coordenador (fila atrás de `Version20261202100000` e `Version20261202110000`).

## 3. Rotas

- `POST /metricas` (pública, também sem login): corpo JSON `{tipo, chave}` (aceita `text/plain`, do `sendBeacon`). Responde
  204. Limite por IP (rate limiter `metricas_publicas`, janela deslizante, 120 por minuto; acima, 429 sem gravar).
  Validação no servidor: `tipo` da lista; `tela` vem como caminho (`/pasta/12`) e o servidor traduz o primeiro trecho no
  nome do módulo (lista fixa no PHP, desconhecido = "Outra"); `conversao` só da lista `Pedido de espaço`, `Assinatura de
  espaço`, `Conta criada`; `origem` só `[a-z0-9_-]{1,24}`, no máximo 50 origens diferentes por dia
  (a partir daí, uma nova soma em "outras"); `acesso` e `erro` sem chave; caminho `/` conta como "Painel". Corpo acima de
  2 KB nem é lido. Fora disso, 204 sem gravar
  (quem manda lixo não aprende nada).
- `POST /cookies/consentimento` (pública): `{escolha, funcionalidade, desempenho, publicidade}`; grava com o usuário da
  sessão, se houver. Limite por IP (20 por minuto). 204.
- `GET /master/dados/metricas?dias=7|14|30|90` (`ROLE_SUPER_ADMIN`): a série por dia do período (acessos e erros), as somas de
  telas, conversões e origens do período, e os totais do consentimento (todos os registros, como o `bj-cookies-stats`).

## 4. Tela do Master (fiel ao desenho, componentes do desenho)

Linha do topo (texto, seletor de período 7/14/30/90 com 14 de padrão, botão "Ver com dados de demonstração" /
"Voltar aos dados reais" com o aviso amarelo), 5 KPIs (ACESSOS, TELAS ABERTAS, ERROS DE TELA, CONVERSÕES, ACEITE DE
COOKIES, com as fórmulas e textos de `metrVals`), gráfico "Acessos por dia" (barra de fim de semana `#9cc3da`, dica por
barra), três cartões (Uso por módulo, até 12; Conversões + ORIGEM DAS VISITAS (MARKETING); Consentimento de cookies, 6
linhas) e o "Catálogo de cookies e armazenamento" (6 colunas, rola na horizontal) montado do catálogo do sistema
(`cookies.js`: categorias e itens do PR #1013), com "Ver como o usuário escolhe" abrindo `BJCookies.preferencias()`.
Situação de todo item do sistema: "Em uso". Dados de demonstração: gerados só no navegador, como no desenho.

Todo texto no catálogo (pt_BR e en), sem texto fixo no JS. Sem travessão.

## 5. Conversões

`BJMetricas.conv(nome)` e `[data-conv]`, como no desenho: "Pedido de espaço" quando o pedido de mais espaço é enviado,
"Assinatura de espaço" quando o checkout conclui, "Conta criada" quando o cadastro termina.
