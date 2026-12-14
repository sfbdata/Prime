# Verificação em duas etapas (TOTP)

Risco ALTO (identidade do usuário). Pedido do Farlei em 11/12/2026 (M11 do segundo lote), aprovado pelo
Samuel: biblioteca `spomky-labs/otphp`, 4 colunas no `user`, **opcional por usuário**.
Substitui a proposta `docs/specs/login-2fa-totp.md`, que previa tabelas próprias e política obrigatória.

Origem do código: o Med (`med-bluejus`, `app/src/Acesso/DoisFatores`, `DoisFatoresController`,
`ExigirSegundaEtapa`). O núcleo é portado. A forma de segurar a entrada muda (ver "Entrada").

Desenho: "10 - Login - VS 11.12.26" (janela do código) e `bj-2fa.js` + `bj-config.js` (seção
SEGURANÇA DA ENTRADA das Configurações e janela de ativação), no artefato do Claude Design.

## O que o usuário vê

1. **Configurações** (janela do menu do perfil), seção SEGURANÇA DA ENTRADA entre CONTA e ACESSO GUIADO:
   desativada ("a entrada pede somente a senha") ou ativada "em dd/mm/aaaa", com a quantidade de códigos
   de recuperação restantes e os botões Ativar, Desativar e Gerar novos códigos.
2. **Ativar**, em três passos na mesma janela: chave (nome da conta "BlueJus: e-mail", chave em blocos de
   quatro, copiar a chave, copiar o endereço `otpauth://`), conferência do código e os 8 códigos de
   recuperação (copiar, baixar `codigos-de-recuperacao-bluejus.txt`), exibidos uma vez só.
3. **Desativar** e **Gerar novos códigos** pedem o código do aplicativo ou um de recuperação, na mesma janela
   da entrada, como no desenho (senha vazada não desliga a proteção; quem perdeu o celular troca de aparelho
   sozinho). Os códigos novos invalidam os antigos.
4. **Entrada**: senha certa e verificação ativa abrem a janela "Verificação em duas etapas" na própria tela
   de login, com o contador de quanto falta para o código trocar e o atalho "Não estou com o celular: usar
   código de recuperação". Código de recuperação usado não vale de novo. Cancelar não entra.

## Núcleo (portado do Med)

- TOTP RFC 6238: SHA-1, 6 dígitos, passo de 30 s, segredo de 20 bytes em base32. Aceita o passo anterior,
  o atual e o seguinte. Vale o passo mais novo que bater, e só se for maior que o último usado
  (anti-reuso). Comparação com `hash_equals`. Testado contra os 5 vetores do RFC.
- Emissor no `otpauth://`: `BlueJus`.
- Segredo cifrado no banco com o `CifradorDeSegredo` (sodium, chave `SYNC_CRYPTO_KEY`, já conferida em
  produção pelo `ConferenteDeSegredos`). Sem chave, nada ativa (falha fechada). O segredo nunca volta ao
  navegador depois da ativação.
- Códigos de recuperação: 8, formato `XXXX-XXXX` (base32 de 5 bytes). Guardados só como resumo
  HMAC-SHA256 com chave do servidor e o id do usuário no contexto (40 bits por código: resumo sem chave
  cairia por força bruta se o banco vazasse). Comparação sem diferença de maiúsculas, hífen e espaços.

## Dados

Migration `Version20261211170000`, 4 colunas em `"user"` (nomes iguais aos do Med):

| Coluna | Tipo | Para quê |
|---|---|---|
| `dois_fatores_segredo` | TEXT NULL | segredo cifrado; preenchido com `ativado_em` nulo = ativação em curso |
| `dois_fatores_ativado_em` | TIMESTAMP(0) NULL | quando ativou; não nulo + segredo = verificação ativa |
| `dois_fatores_ultimo_passo` | BIGINT NULL | último passo aceito (anti-reuso) |
| `codigos_de_recuperacao` | JSON NOT NULL DEFAULT '[]' | resumos dos códigos ainda válidos |

O `User` é `Auditavel`: segredo, último passo e resumos não entram na trilha de auditoria (só "ativou",
"desativou", "gerou códigos", "usou código de recuperação", "zerado pelo suporte").

## Entrada: a sessão só nasce depois do código

O Med autentica com a senha e bloqueia cada pedido até o código (listener de REQUEST com lista de rotas
liberadas). No BlueJus isso é frágil: há polling (sino, ponto, Central, métricas), listeners de termo e de
escritório, `/oauth/authorize` do conector e telas que não passam pelo véu. Por isso aqui **quem tem a
verificação ativa não fica autenticado** até acertar o código:

1. Um listener de `CheckPassportEvent` (firewall `main`, depois do `CheckCredentialsListener`) vê que o
   usuário tem a verificação ativa. Ele guarda na sessão a pendência (`id` do usuário, início, se marcou
   "Manter conectado", qual autenticador) e lança `SegundaEtapaPendente` (uma `AuthenticationException`).
2. Um listener de `LoginFailureEvent` responde a essa exceção com o redirecionamento ao `/login`, onde a
   janela do código abre. Nada mais acontece: nenhum token, nenhum cookie, nenhum e-mail de acesso novo.
3. `POST /login/segunda-etapa` (CSRF próprio) confere o código ou o de recuperação contra a pendência. Certo:
   apaga a pendência e chama `Security::login($user, UserAuthenticator::class, 'main', [RememberMeBadge
   ligado se a pessoa marcou])`. Daí segue o caminho de hoje: `LoginSuccessEvent` uma vez só, véu,
   escolha do escritório e `target_path` (inclusive o `/oauth/authorize`).
4. `POST /login/segunda-etapa/cancelar` apaga a pendência e volta ao login com o aviso do desenho:
   "Entrada cancelada: a verificação em duas etapas está ativa nesta conta."
5. A pendência vale 10 minutos. Vencida, volta a pedir a senha.

O `Security::login` não dispara `CheckPassportEvent`, então o passo 3 não cai de novo no passo 1.

### Tentativas

Limitador próprio `dois_fatores_por_usuario` (janela deslizante, 5 em 15 min, por usuário), em arquivo
próprio em `config/packages/` (não no `framework.yaml`). Só o código recusado consome; o certo não conta.
Ao estourar: a pendência é apagada e o login mostra quantos minutos faltam. O código de recuperação passa
pelo mesmo limitador. Ao concluir, o contador do login por senha daquele e-mail é zerado.

O monitor de login do Master não registra a pendência como falha de senha.

## Casos pedidos pelo Coordenador

- **Manter conectado**: o cookie só é criado depois do código (o `RememberMeBadge` vai no
  `Security::login`). Voltar pelo cookie não pede o código: o cookie é a prova de que a pessoa passou pelas
  duas etapas naquele aparelho. Por isso ativar a verificação apaga as séries de "Manter conectado" do
  usuário (`EncerrarManterConectadoDoUsuario`); desativar e zerar também.
  Um login que leu o usuário antes da ativação poderia gravar a série depois desse DELETE. Por isso a
  assinatura do cookie (`signature_properties`) é `User::getAssinaturaDoManterConectado`: a senha e, com a
  verificação ativa, o instante da ativação. Sem a verificação o valor é igual ao padrão do Symfony, e os
  cookies que já existiam continuam valendo.
- **Google e Facebook**: o mesmo listener vale para os três autenticadores (`UserAuthenticator`,
  `GoogleAuthenticator`, `FacebookAuthenticator`), senão o login social seria um atalho. Hoje o botão do
  Google fica escondido sem credencial e nada muda nisso. Se a entrada pelo Google precisar ligar o
  `google_sub`, a ligação acontece na conclusão do código, guardada na pendência. Cadastro novo pelo Google e
  convite do Trabalho Externo entram por `Security::login` com conta nova, que não tem verificação.
- **Ponto e facial**: o ponto exige a sessão do `main`; a verificação acontece no login e nada muda no
  ponto. O facial confere a pessoa já logada, não é forma de entrar. Não há totem nem PIN.
- **Master entrando como cliente**: não existe troca de usuário (`switch_user`). O Master entra com a
  própria conta, e a verificação dele vale como a de qualquer usuário. A política `dois` do Master
  (master/prim/todos/opc) continua sem efeito nesta frente: a verificação é opcional para todos.
- **Troca de senha**: não mexe na verificação. A troca já derruba os cookies de "Manter conectado" (a
  assinatura usa a senha). "Esqueci a senha" termina no `/login` sem entrar, então a verificação continua
  pedida depois.
- **Zerar pelo console** (quem perdeu o aparelho e os códigos): `app:auth:zerar-duas-etapas <email>`, no
  padrão do `DefinirMasterMedCommand`, com `--confirmar` para gravar (sem ele, só mostra o que faria).
  Desliga a verificação, apaga as séries de "Manter conectado" e manda o aviso por e-mail. Quem roda em
  produção é o Samuel.

## Sessões ao ativar ou desativar

Ativar, desativar ou zerar derruba as outras sessões abertas do usuário (o mesmo corte do "Sair de todos os
aparelhos") e os cookies de "Manter conectado". A sessão de quem fez a mudança continua.

A sessão guarda a ativação que o login viu. Se o banco diz outra, a sessão cai, mesmo aberta depois do corte:
é o login que leu o usuário antes da ativação e não passou pelo código.

## Aviso por e-mail

Como no Med, o dono da conta recebe "Aviso de segurança do BlueJus" ao ativar, desativar, gerar códigos
novos, usar um código de recuperação (com quantos restam) e ao ser zerado pelo suporte. Usa o envio de
e-mail transacional que o sistema já tem.

## Rotas

| Rota | Quem | O que faz |
|---|---|---|
| `POST /login/segunda-etapa` | pendência na sessão | confere e entra |
| `POST /login/segunda-etapa/cancelar` | pendência na sessão | desiste |
| `POST /perfil/seguranca/duas-etapas/ativacao` | logado | gera segredo pendente; devolve chave, endereço e nome da conta (JSON) |
| `POST /perfil/seguranca/duas-etapas/ativacao/confirmar` | logado | confere o primeiro código, ativa, devolve os 8 códigos |
| `POST /perfil/seguranca/duas-etapas/desativar` | logado | pede o código atual ou um de recuperação |
| `POST /perfil/seguranca/duas-etapas/codigos` | logado | pede o código atual ou um de recuperação; devolve 8 códigos novos |

Todas com CSRF. Rotas de perfil respondem JSON para a janela de Configurações. Passo fora de ordem (mudou em outra
aba, ou a resposta anterior se perdeu) responde 409 com `estado`, e o cartão passa a mostrar o que vale no servidor.

## Entregas

1. **PR1 servidor**: biblioteca, migration, entidade, TOTP, cifra, códigos, casos de uso, listeners da
   entrada, rotas, limitador, comando, e-mail, testes. Sem tela: ninguém consegue ativar ainda.
2. **PR2 janela no login**: a janela do código do desenho, com contador e troca para código de recuperação.
3. **PR3 Configurações**: seção SEGURANÇA DA ENTRADA e a janela de ativação em três passos.

## Testes

- Unit: vetores do RFC 6238, janela de ±1 passo e recusa de ±2, anti-reuso, código curto ou com espaço,
  tamanho do segredo, cifra e resumo dos códigos.
- Functional: senha sem verificação entra como hoje; com verificação, a senha não autentica (rota
  protegida e XHR seguem barrados) e o código completa; o mesmo código não entra duas vezes; recuperação vale
  uma vez; 5 erros apagam a pendência; o código certo não gasta tentativa; pendência vencida; cancelar;
  "Manter conectado" só cria cookie depois do código; ativar apaga as séries antigas; desativar e gerar
  códigos exigem o código; comando do console; nada do segredo na auditoria.
