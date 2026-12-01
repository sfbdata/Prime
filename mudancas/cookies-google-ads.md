---
tipo: novidade
---
## Changelog
- Painel de cookies que a política de privacidade (cap. 10) já prometia: faixa no primeiro acesso com "Aceitar todos", "Recusar não essenciais" e "Personalizar" (as 4 categorias da política). A escolha fica no cookie `bj_cookies` (12 meses). Link "Cookies" fixo no rodapé do login e da página de vagas, no fim da política e no menu do perfil (a área logada não tem rodapé).
- Tag do Google Ads em Consent Mode v2 avançado (decisão do Samuel de 01/12): carrega negada (sem cookie) e passa a liberada quando a pessoa aceita no painel. Só nas páginas públicas do funil (vagas, entrada e cadastro, véu de entrada); nunca na área logada nem no Master.
- Conversão: os botões da página de vagas levam `origem=link&vagas=`; o cadastro criado vindo de lá envia uma conversão ao Google Ads (uma por cadastro), por e-mail, Google ou Facebook.
- Configurações globais do Master ganham o grupo "Google Ads" (ID da conversão e rótulo). Vazio = nenhuma tag. Sem migration.

## Para o cliente
- Ao entrar no BlueJus pela primeira vez aparece um aviso de cookies. Você pode aceitar, recusar os que não são essenciais ou escolher por categoria, e mudar de ideia quando quiser pelo link "Cookies" (no menu do seu perfil ou no rodapé das páginas públicas).
- Quem recusa os cookies não essenciais continua usando todas as funções do BlueJus normalmente; só deixa de ajudar a medir os anúncios.
