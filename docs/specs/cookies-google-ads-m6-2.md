# Painel de cookies e conversão do Google Ads (M6.2)

Pedido do Farlei de 01/12, decisões (h) e (h2) do Samuel (bluejus-coordenacao/decisoes-farlei-0112.md). Risco BAIXO
(não toca identidade, ponto nem permissão). Sem desenho próprio: componentes e valores do Guia visual v30
(`docs/design/guia-visual-v30/`, já em `public/css/bj-padrao.css`). Sem migration.

## 1. O que existe hoje

- A política (cap. 10, `templates/legal/_politica_privacidade_texto.html.twig:219-231`) promete "painel próprio
  disponibilizado no primeiro acesso e acessível permanentemente no rodapé da plataforma", com 4 categorias:
  estritamente necessários (sem consentimento), desempenho, funcionalidade e publicidade (com consentimento,
  revogável). **O painel não existe.**
- Nenhum script de terceiros (gtag, GTM, pixel): só a sessão e o `localStorage` do tema.
- CSP só nas rotas `master_*` (`CabecalhosDeSegurancaDoMaster`) e em 4 telas pontuais. Login, cadastro, vagas e
  área logada não têm CSP. Nonce disponível por `csp_nonce()`.
- O cadastro vindo das vagas não deixa rastro: os botões da página `/vagas-juridicas` vão para `/cadastro` puro e
  o `GET /cadastro` guarda só `produto` e `convenio` na sessão.

## 2. Painel de cookies

- **Quando aparece**: no primeiro acesso, em toda página que tem o painel (abaixo), enquanto não houver escolha
  gravada. Faixa fixa no rodapé da janela, sem bloquear a tela, com "Aceitar todos", "Recusar não essenciais"
  (mesmo peso visual do aceitar) e "Personalizar".
- **Personalizar**: as 4 categorias da política, com os textos da tabela do cap. 10. Estritamente necessários
  aparece ligado e travado; as outras 3 com chave liga/desliga, desligadas de início. Botão "Salvar escolhas".
- **Onde grava**: cookie de primeira parte `bj_cookies` (ele mesmo estritamente necessário), `path=/`,
  `SameSite=Lax`, `Secure` em HTTPS, validade de 12 meses. Valor: versão, as 3 categorias e a data
  (`1.d0.f0.p1.20261201`). Versão nova da política (troca do número) pede a escolha de novo. Sem tabela nova.
- **Reabrir**: link "Cookies" fixo. Rodapé do login/cadastro (`#lgLinks`), rodapé da página de vagas e fim da
  política de privacidade. Área logada e páginas anônimas do `base.html.twig` não têm rodapé: ver pergunta P1.
- **Páginas com o painel**: `base.html.twig` (logado e anônimo), `security/login.html.twig` (login e cadastro),
  `trabalho_externo/vagas_publicas.html.twig` e `security/entrando.html.twig`. As páginas soltas de validação
  (cálculo, ponto, assinatura, voto, comercial, descadastro) não usam cookie não essencial e ficam sem.
- Componente: partial `templates/cookies/_painel.html.twig` + `public/css/cookies.css` (prefixo `.bjck-`, valores
  do Guia visual: raio 4px, botão 32px 13px/600, primário `#0f6fc4`, secundário `#e8f2fa`/`#0b5f86`, painel com a
  sombra do `.bjp-painel`) + `public/js/cookies.js` (`window.BJCookies {abrir, ler}`). Textos no catálogo
  (`cookies.*`, pt_BR e en), sem travessão.

## 3. Google Ads em Consent Mode v2 avançado

- **Configuração**: duas chaves novas em Configurações globais do Master (`configuracao_global`, catálogo
  `CatalogoDeConfiguracoes`, grupo "Google Ads"): `google_ads.id` (formato `AW-` + dígitos) e `google_ads.rotulo`
  (letras, números, `_` e `-`, até 64). **ID vazio = nenhuma tag em lugar nenhum.** Rótulo vazio = tag sem
  conversão.
- **Onde a tag carrega**: só nas páginas públicas do funil: vagas (`/vagas-juridicas`), login/cadastro e o véu
  `entrando`. Nunca na área logada nem no `/master` (dado de cliente; e a CSP do Master bloquearia).
- **Ordem** (modo avançado, decisão h2): antes do `gtag.js`, `gtag('consent','default',{ad_storage, ad_user_data,
  ad_personalization, analytics_storage: 'denied', wait_for_update: 500})`; se `bj_cookies` já existe, o
  `consent default` já sai com a escolha gravada. Depois `gtag('js')` e `gtag('config', ID)`. No aceite ou na
  mudança pelo painel: `gtag('consent','update', ...)`. Mapeamento: publicidade -> `ad_storage`, `ad_user_data`,
  `ad_personalization`; desempenho -> `analytics_storage`. Funcionalidade não muda nada no Google.
- Scripts com `nonce="{{ csp_nonce() }}"`. Nenhuma CSP nova (as páginas do funil não têm CSP hoje).

## 4. Conversão: cadastro concluído vindo das vagas

- Os botões de cadastro da página de vagas passam a levar `?origem=link&vagas=<token do link ou "geral">`.
- `GET /cadastro` guarda na sessão `cadastro_origem = vagas` quando recebe `origem=link` e `vagas`.
- **Momento da conversão** (ver P2): quando o cadastro é criado e a resposta volta ok, no mesmo navegador do
  clique no anúncio (cadastro por e-mail: `POST /cadastro/criar`; Google e Facebook: resposta com `destino`).
  O servidor devolve `conversao: {id, rotulo}` só se a sessão tem a origem vagas e o Master configurou ID e
  rótulo; consome a marca (uma conversão por cadastro). O JS chama `gtag('event','conversion',{send_to:
  'AW-…/rótulo'})` com `event_callback` e limite de 1 s antes de seguir.

## 5. Testes

- Unit: normalização das chaves do Google Ads no catálogo (formato do ID e do rótulo, vazio aceito).
- Functional: painel presente no login, nas vagas, no base anônimo e no logado; link "Cookies" nos rodapés;
  tag ausente sem ID e presente com ID (com `consent default` antes do `gtag.js`), nunca na área logada nem no
  Master; botões das vagas com `origem=link&vagas=`; `/cadastro` guarda a origem; `criar` devolve `conversao` só
  com origem vagas e ID+rótulo, e só uma vez.
- `SemTextoFixoNosExtraidos` com `cookies.js`; Configurações globais com os 2 campos novos.

## Perguntas ao Coordenador

- **P1**: a área logada não tem rodapé. Proposta: item "Cookies" no menu do perfil, logo depois de "Política de
  Privacidade", abrindo o painel. É criação fora de desenho.
- **P2**: conversão no "cadastro criado" (mesmo navegador do anúncio, antes de confirmar o e-mail) em vez da tela
  de e-mail confirmado (que muitas vezes abre em outro aparelho, sem o clique do anúncio). Recomendo o "criado".
