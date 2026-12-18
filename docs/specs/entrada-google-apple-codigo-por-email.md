# Entrada com Google, Apple e código por e-mail

Risco **ALTO** (identidade do usuário). Pedido do Farlei em 17/12/2026 (M1). Próxima versão depois da v3.43.0.
Este documento é só o plano: não há código nem migration.

Desenho: "10 - Login - VS 16.12.26" (Claude Design). Base no sistema: `docs/specs/duas-etapas.md`,
`app/src/Auth/` e a entrada com Google do PR #366.

## Resumo

1. **Google**: já está no ar em produção (28 das 55 contas ligadas em 17/12). Falta só a aparência do desenho novo.
2. **Código por e-mail**: é a **segunda forma da verificação em duas etapas**, ao lado do aplicativo. Não é
   entrada sem senha. O texto do Farlei: "falta a segunda opção, o código enviado por e-mail, que atende quem
   não quer instalar aplicativo [...] com a pessoa escolhendo entre as duas formas, e com os códigos de
   recuperação valendo para ambas".
3. **Apple**: não existe nada no sistema. Exige conta paga (US$ 99 por ano) e tem uma dúvida que pode impedir o
   uso: ver "O risco da Apple".

A verificação em duas etapas continua valendo para as três portas (senha, Google, Apple).

## Inventário: desenho contra o que existe

| # | Item do desenho | Hoje | O que fazer |
|---|---|---|---|
| 1 | Botão "Entrar com o Google" sob o Entrar | Existe, escondido sem credencial (`googleDisponivel`) | Manter a regra, trocar a aparência |
| 2 | Aparência: 44px, borda `#d6dde3`, raio 6px, fundo `#fff`, texto `#1f2d36` 14px negrito, gap 8px; hover `#f5f8fa` e borda `#b7c3cc` | `.lg-google`: 46px, borda `#dadce0`, 15px/600, `#3c4043`, hover `#f8f9fa` | Usar os valores do desenho |
| 3 | Divisor "ou" 12.5px `#7b93a2`, linhas `#e0e8ee`, gap 10px | `.lg-ou`: 13px `#6c757d`, linhas `#dee2e6` | Usar os valores do desenho |
| 4 | Botão "Entrar com a Apple", mesmo peso, 9px abaixo do Google | Não existe | Criar, escondido sem credencial |
| 5 | Ícone do Google em SVG de 18px | Existe | Conferir contra o material oficial do Google |
| 6 | Ícone da Apple `bi-apple`, 17px, `#111` | Não existe | Trocar pela arte oficial: a Apple proíbe logotipo próprio, e o Farlei pediu a arte oficial |
| 7 | Entrar é o único botão azul | Igual | Nada |
| 8 | Janela do segundo passo diz "Conta do Google conferida. Falta o código do seu aplicativo autenticador." (e o mesmo para Apple) | Mostra "Mais um passo para confirmar que é você." quando a entrada não foi por senha | Levar o nome do provedor até a tela |
| 9 | Cancelar o segundo passo não entra | Igual | Nada |
| 10 | "Manter conectado" vale também para Google e Apple (30 dias) | A pendência já guarda a escolha | Conferir com teste no Google; incluir a Apple |
| 11 | Link "Cookies" no rodapé | Existe | Nada |
| 12 | "Criar conta" com Google e Facebook, **sem** Apple | Google e Facebook existem | Pergunta 7 |
| 13 | Tela do código por e-mail | **O desenho não mostra** | Pergunta 2 |
| 14 | Escolha entre aplicativo e e-mail em Configurações | **O desenho não mostra** | Pergunta 2 |

O desenho cita o arquivo `bj-2fa.js`, que não veio na pasta. Nada que já existe sai da tela (Facebook em "Criar
conta", selo de segurança, recuperação de senha).

## Parte 1: Google

- Sem mudança na segurança: `GoogleLoginApi` (state, PKCE, nonce), `IdTokenDoGoogle`, `ContaDoGoogle` e
  `LigarContaAoGoogleUseCase` ficam como estão.
- Muda a aparência (itens 2, 3 e 5) e o texto do segundo passo (item 8). `PendenciaDaSegundaEtapa::paraATela`
  passa a devolver o provedor (`senha`, `google` ou `apple`), nunca o e-mail nem o identificador.
- A credencial já está em produção: a página de login pública mostra o botão. Nada a gravar.
- Como o botão está em uso, o PR 1 muda o que o cliente já vê: os testes de hoje da entrada com Google continuam
  valendo sem alteração.

## Parte 2: código por e-mail como segunda etapa

### O que a pessoa vê

1. **Configurações, SEGURANÇA DA ENTRADA**: ao ativar, escolhe "Aplicativo autenticador (mais seguro)" ou
   "Código por e-mail".
2. **Ativar por e-mail**: o sistema envia um código ao e-mail da conta, a pessoa digita e recebe os 8 códigos de
   recuperação. Sem provar que recebe o e-mail, não ativa.
3. **Entrada**: senha, Google ou Apple conferidos, o código vai para o e-mail e a janela abre com o endereço
   mascarado (`f•••@gmail.com`), o campo de 6 dígitos, "Reenviar código" e o atalho do código de recuperação.
4. **Desativar, trocar de forma ou gerar novos códigos** pede um código da forma atual ou um de recuperação,
   como hoje. Trocar de forma encerra as outras sessões abertas, como a ativação já faz.

### Regras do código

| Regra | Valor |
|---|---|
| Formato | 6 dígitos, gerados com `random_int` |
| Guarda | Só o resumo HMAC-SHA256 (id do usuário + código), na sessão, junto da pendência |
| Validade | 10 minutos, a mesma da pendência; a entrada antiga não renova o prazo |
| Uso | Uma vez; some ao acertar, cancelar ou vencer |
| Reenvio | Depois de 60 segundos; o código novo anula o anterior; até 3 envios por entrada |
| Erros | Limitador atual `dois_fatores_por_usuario`: 5 erros em 15 minutos, por usuário |
| Envios por usuário | 5 por hora e 10 por dia, em limitador próprio |
| Falha no envio | A janela avisa e oferece reenviar ou usar um código de recuperação |

O limite de envio é por usuário, e não só por sessão, porque abrir nova entrada começa outra pendência. Ele só
pode ser gasto por quem já acertou a senha ou a conta do provedor.

### Mensagem igual para conta que não existe

O código só sai **depois** da senha certa ou do provedor conferido. Por isso:

- e-mail sem conta, senha errada e conta bloqueada continuam com a mensagem de erro de hoje;
- nenhuma tela diz "enviamos um código" antes de a senha conferir;
- a falha de envio pode ser dita às claras, porque a pessoa já provou a senha.

Se a intenção fosse **entrar sem senha**, só com o código, a resposta teria de ser sempre "Se houver conta com
este e-mail, o código chega em instantes", com o mesmo tempo de resposta e limite por IP. Não foi pedido e não
está neste plano (pergunta 1).

### Cota da Hostinger

- Cada entrada gasta um e-mail, mais os reenvios. "Manter conectado" não pede o código de novo por 30 dias.
- Sai da reserva de 800 por 24 horas que o `CotaDeEnvio` guarda para e-mails do sistema. Campanha não ocupa essa
  reserva. A mesma reserva atende recuperação de senha, convites e avisos.
- O limite da caixa é 3.000 por 24 horas, e o sistema para em 2.400.
- **Medido em produção em 17/12/2026** (30 dias, só contagens):

  | Medida | Valor |
  |---|---|
  | Pessoas que entraram por dia (`master_acesso_diario`) | média 8,4; máximo 16 |
  | Pessoas diferentes em 30 dias | 27 |
  | E-mails do sistema por dia (`comercial_envio`, origem `sistema`) | média 25; máximo 317 |
  | Contas com as duas etapas ativas | 0 |

  Pior caso: as 16 pessoas do dia mais cheio, todas na forma e-mail e gastando os 3 envios, são 48 e-mails. Somados
  aos 317 do dia de maior envio, dão 365, menos da metade da reserva de 800. **A cota comporta.** A tabela conta
  cada pessoa uma vez por dia: quem entra várias vezes no dia gasta mais, até o limite de 10 envios por usuário
  (16 x 10 = 160, total 477, ainda dentro da reserva).
- Cuidado: com a cota ou o provedor de e-mail fora do ar, quem usa esta forma só entra com código de recuperação.

### Limite desta proteção

Quem controla a caixa de e-mail consegue recuperar a senha **e** receber o código. O e-mail protege contra senha
vazada, não contra caixa invadida. Por isso o aplicativo aparece como "mais seguro" e a recomendação é exigir o
aplicativo no Master (pergunta 6).

### O que muda no código existente

- `User::temDoisFatores()` hoje exige o segredo do aplicativo. Passa a valer: ativada **e** (forma e-mail **ou**
  segredo presente). É usada na entrada, na assinatura da sessão e no encerramento das outras sessões: cada uso
  ganha teste.
- `ConferenciaDoCodigo` confere pela forma da conta. Conta no aplicativo nunca aceita código de e-mail, e o
  contrário também não.
- `app:auth:zerar-duas-etapas` limpa também a forma.
- A espera de 30 segundos do contador TOTP não aparece na forma e-mail.

## Parte 3: Apple

### O que a Apple exige

| Exigência | Detalhe |
|---|---|
| Apple Developer Program | US$ 99 por ano (o valor varia por região) |
| Conta de empresa | Número D-U-N-S, empresa constituída, quem possa assinar por ela, e-mail no domínio e site público |
| Conta de pessoa física | Conta Apple com duas etapas, maioridade e nome legal |
| Cadastros no painel | App ID com Sign in with Apple, Services ID, domínio e endereço de retorno, chave `.p8` |
| Endereço de retorno | HTTPS com domínio; não aceita `localhost`, IP nem HTTP |
| E-mail oculto | Cadastrar o domínio de envio no Private Email Relay, com SPF e DKIM certos |

Fontes: [inscrição](https://developer.apple.com/programs/enroll/),
[configuração para a web](https://developer.apple.com/help/account/configure-app-capabilities/configure-sign-in-with-apple-for-the-web),
[e-mail oculto](https://developer.apple.com/help/account/configure-app-capabilities/configure-private-email-relay-service).

### O risco da Apple

A documentação "Configuring your environment for Sign in with Apple" diz: "For users to authenticate with your web
service, you must have an existing app in the App Store that uses Sign in with Apple." Em português: seria preciso
ter **um aplicativo publicado na App Store**, e o BlueJus não tem. A página de configuração para a web não
menciona essa exigência. **Confirmar com o suporte da Apple antes de pagar.**

### Como funcionaria

1. Segredos em produção: `APPLE_LOGIN_SERVICES_ID`, `APPLE_LOGIN_TEAM_ID`, `APPLE_LOGIN_KEY_ID` e
   `APPLE_LOGIN_PRIVATE_KEY`, conferidos pelo `ConferenteDeSegredos`. Sem eles, o botão não aparece.
2. O `client_secret` é um JWT ES256 gerado a cada pedido, com vida curta. A Apple aceita até 6 meses, mas gerar na
   hora evita segredo que vence. Não há biblioteca de JWT no projeto: assinar com a extensão `openssl`, em
   classe pequena e testada.
3. Ao pedir nome ou e-mail, a Apple devolve a resposta por **POST vindo do site dela**, e o cookie de sessão
   (`SameSite=Lax`) não acompanha. O POST guarda o resultado no servidor por poucos minutos, sob chave
   aleatória de uso único, e redireciona para um GET do BlueJus. O GET já tem a sessão e só ali `state` e `nonce`
   são conferidos. **Não afrouxar o cookie de sessão.**
4. O código da Apple vale 5 minutos e uma vez. Conferir `iss`, `aud`, `exp`, `nonce` e `sub` do token.
5. Nome e e-mail só vêm na primeira autorização: se o cadastro for interrompido, o `sub` e os dados já recebidos
   ficam na sessão pelos mesmos 15 minutos do cadastro com Google.
6. As rotas novas entram nas mesmas listas do Google (`TermoAceiteListener`, `TenantContextValidatorListener`,
   `EntradaDoConvidadoListener`), com limitador próprio.

### De quem é a conta

Ordem de busca, sem exceção:

1. `apple_sub` já ligado: é a conta.
2. E-mail **não oculto** igual ao de uma conta: pede uma prova, a senha ou um código enviado àquele e-mail, e só
   então liga. A posse da conta Apple, sozinha, não toma conta existente.
3. E-mail oculto: nunca combina com conta existente. A tela oferece "Já tenho conta" (entra com a senha e liga) ou
   "Criar conta".

O e-mail oculto é aceito como e-mail da conta. Consequência: convite enviado ao e-mail real da pessoa não a
encontra, e nossos e-mails só chegam com o domínio cadastrado no Private Email Relay.

Os avisos da Apple (`consent-revoked`, `account-deleted`) são opcionais. Se implementados, só desligam a Apple da
conta: **nunca** apagam a conta do BlueJus.

### A confirmar na implementação

Não achei em fonte oficial: o formato dos campos `email_verified` e `is_private_email`, o domínio usado no e-mail
oculto, o limite de envio dele e o suporte a PKCE. Não programar em cima de suposição.

## Testes obrigatórios

- Google e Apple com as duas etapas ativas não entram sem o código; o texto cita o provedor certo.
- Código por e-mail: certo, errado, vencido, reusado, anterior ao reenvio e de outro usuário.
- Limites de erro, de reenvio e de envio por usuário; abrir nova entrada não zera o limite.
- Conta no aplicativo recusa código de e-mail; código de recuperação vale nas duas formas.
- Quem já usa o aplicativo continua entrando depois da migration, sem ação nenhuma.
- E-mail sem conta e senha errada: mesma resposta de hoje e nenhum e-mail enviado.
- Apple: `state` ou `nonce` errados, chave de uso único repetida, token de outro `aud`, e-mail igual sem prova e
  e-mail oculto.
- Arranjo: os dois botões são filhos diretos da coluna sob o "ou"; sem credencial, nem botão nem "ou".

A Apple não pode ser testada no computador, por exigir HTTPS com domínio. Os testes simulam as respostas dela, e a
conferência na tela é em produção ou num domínio de teste.

## Ordem de entrega

1. **PR 1**: aparência dos botões e texto do provedor no segundo passo. Sem migration. Pode ir sozinho.
2. **PR 2**: código por e-mail como segunda forma. Uma migration.
3. **PR 3**: Apple. Uma migration. Só começa com a dúvida da App Store respondida e a credencial criada.

O Farlei também pediu para atualizar o manual do usuário (pergunta 9). O texto de acesso e segurança acompanha
cada PR.

## Colunas necessárias

Nenhuma tabela nova. Nenhuma migration criada agora.

| Tabela | Coluna | Tipo | Para quê | PR |
|---|---|---|---|---|
| `user` | `dois_fatores_metodo` | `VARCHAR(12) NOT NULL DEFAULT 'aplicativo'` | Forma escolhida: `aplicativo` ou `email`. O padrão mantém quem já ativou | 2 |
| `user` | `apple_sub` | `VARCHAR(255) NULL`, único | Identificador da pessoa na Apple, como o `google_sub` | 3 |

O código por e-mail não precisa de tabela: fica na sessão, só como resumo, e vence em 10 minutos.

## Perguntas para o Samuel

1. **O código por e-mail é só a segunda etapa, e não entrada sem senha?** Recomendo: sim, é o que o Farlei
   escreveu.
2. **O desenho não mostra a janela do código por e-mail nem a escolha em Configurações. Como fazer?** Recomendo:
   usar a janela das duas etapas que já existe, com os mesmos valores, e pedir ao Farlei o desenho só se ele
   quiser algo diferente.
3. **A Apple exige aplicativo na App Store para usar na web?** Recomendo: perguntar ao suporte da Apple antes de
   pagar. Se exigir, a Apple sai deste lote e fica anotada.
4. **No nome de quem fica a conta da Apple?** Recomendo: da empresa, porque a chave é do sistema e não de uma
   pessoa. Precisa do D-U-N-S.
5. **Aceitar o e-mail oculto da Apple, e pedir prova antes de ligar a Apple a uma conta que já existe?**
   Recomendo: sim para os dois.
6. **No Master, só o aplicativo autenticador?** Recomendo: sim, porque o Master alcança todos os escritórios.
7. **Pôr o botão da Apple em "Criar conta"?** O desenho mostra só Google e Facebook. Recomendo: não pôr agora.
   Quem clicar em "Entrar com a Apple" sem ter conta é levado ao cadastro.
8. **O visual novo do Google pode sair antes do resto?** O botão já está no ar. Falta
   só o visual novo. Recomendo: sim, publicar o PR 1 sem esperar os outros.
9. **Onde fica o manual do usuário que o Farlei citou?** Recomendo: enviar o arquivo ou o link antes do PR 1, para
   o texto sair junto.

## Decisões do Samuel (18/12/2026)

- Aprovadas as recomendações 1 a 7 das perguntas acima:
  1. o código por e-mail é só a segunda etapa, nunca entrada sem senha;
  2. usa a janela das duas etapas que já existe, com os mesmos valores;
  3. perguntar ao suporte da Apple antes de pagar; se exigir aplicativo na App Store, a Apple sai do lote;
  4. a conta da Apple fica no nome da empresa (precisa do D-U-N-S);
  5. o e-mail oculto da Apple é aceito, com prova antes de ligar a uma conta existente;
  6. no Master, só o aplicativo;
  7. sem Apple em "Criar conta".
- Aprovada a coluna `user.dois_fatores_metodo`, `VARCHAR(12) NOT NULL DEFAULT 'aplicativo'`.
- A cota de e-mail foi medida e comporta (seção "Cota da Hostinger").
- Fora do PR 2: a Apple (PR 3) e o manual (pergunta 9).

## Como o PR 2 ficou

- Migration `Version20261218100000`: só a coluna `dois_fatores_metodo`. Quem já usa o aplicativo fica com o padrão e
  continua entrando sem fazer nada.
- `FormaDaSegundaEtapa` (`aplicativo` ou `email`) na entidade `User`. `temDoisFatores()` vale com a data de ativação e
  (forma e-mail ou segredo do aplicativo). Desligar e `app:auth:zerar-duas-etapas` voltam a forma para `aplicativo`.
- `CodigoPorEmail`: gera o código com `random_int`, guarda na sessão só o resumo HMAC-SHA256, com a chave derivada
  (HKDF) da `SYNC_CRYPTO_KEY` e rótulo próprio. O resumo leva o id do usuário e a finalidade: `entrada`, `ativacao`
  ou `confirmacao` (desativar e gerar códigos novos).
  - Vale até o fim da pendência na entrada e 10 minutos nas Configurações.
  - Some ao acertar. O reenvio anula o anterior.
  - Reenvio só depois de 60 s. Na entrada, até 3 envios por pendência.
  - Limitadores por usuário: `dois_fatores_envio_por_hora` (5) e `dois_fatores_envio_por_dia` (10).
- Erros de código: o limitador de sempre, `dois_fatores_por_usuario`. O código de recuperação vale nas duas formas.
- Entrada: com a senha ou o Google conferidos, o `SegundaEtapaNaEntradaListener` envia o código. A janela mostra o
  e-mail mascarado e o botão "Reenviar código", sem o contador do aplicativo. Rota nova:
  `POST /login/segunda-etapa/reenviar`. Se o envio falhar, a janela avisa e oferece reenviar ou o código de
  recuperação.
- Configurações: "Ativar" pergunta a forma (o Master não vê a escolha e o servidor recusa o e-mail para ele).
  Rotas novas:
  - `POST /perfil/seguranca/duas-etapas/email/enviar`, com `finalidade` `ativacao` ou `confirmacao`;
  - `POST /perfil/seguranca/duas-etapas/email/confirmar`.
- Trocar de forma é desativar e ativar de novo: os dois passos já pedem o código e encerram as outras sessões.
- Nova entrada anula o código da entrada anterior, mesmo quando o envio novo é recusado pelo limite.
- Para quem usa o e-mail, os textos dos códigos de recuperação falam do código do e-mail, não do celular.

### Casos aceitos neste PR (revisão de 18/12)

- **Master promovido depois de ativar por e-mail.** O servidor recusa o e-mail para o Master na ativação, e nenhuma
  tela deixa o Master escolher a forma. Quem recebe o papel de Master já usando o e-mail continua entrando pelo e-mail
  até desativar e ativar de novo com o aplicativo. Recusar o e-mail na entrada deixaria essa pessoa sem acesso
  (só o código de recuperação). Se o papel passar a ser dado pela tela, conferir a forma nesse momento.
- **Dois "Reenviar" ao mesmo tempo.** Sem trava de sessão, os dois pedidos podem passar pela espera de 60 s e pelo
  limite de 3 por entrada. Os limitadores por usuário (5 por hora, 10 por dia) seguram o total.
- **Envio que falha na entrada.** A janela abre com o texto de envio e, acima, o aviso da falha com o caminho do
  reenvio e do código de recuperação.
