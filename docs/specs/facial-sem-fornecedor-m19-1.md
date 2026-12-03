# Reconhecimento facial no Ponto, sem fornecedor (M19.1)

Pedido do Farlei de 01/12 (M19, print da janela "Cadastro facial"). Decisão (l) do Samuel de 01/12
(`bluejus-coordenacao/decisoes-farlei-0112.md`) e estudo `bluejus-coordenacao/facial-sem-fornecedor-0112.md`.
Substitui o "gancho do fornecedor" da E18 (`docs/specs/ponto-desenho-0811.md`, seção 5) pelo motor próprio.

**Risco ALTO** (ponto eletrônico e dado pessoal sensível). Implementação em Opus, revisão e re-revisão a cada PR.
Desenho: `16 - Ponto Eletronico - VS 08.11.26` (janela "Cadastro facial", tela cheia da câmera, "Uso da facial",
"Guardar foto", "Excluir meu cadastro"). Decisões já tomadas no Ponto: P15, P76, P77, P78, D4, D5, D10.

## 1. O que existe hoje

- Nada do motor. `DadosDoComprovante::METODO_FACIAL` existe, mas a batida grava sempre `METODO_SISTEMA`
  (`app/src/Ponto/DTO/DadosDoComprovante.php:72`); o comprovante já escreve "Reconhecimento facial" quando for o caso.
- `registro_ponto` não tem coluna de método. Não há chave `ponto-facial`, nem `faceModo`, nem `fotoMeses`.
- Modelo de serviço Python em rede interna: `validador-pdf/` (Dockerfile com estágios `teste` e `producao`, usuário
  sem privilégio, `/saude`, pytest no workflow `.github/workflows/validador-pdf.yml`).
- Modelo de cifra: `AssinaturaEletronica/Service/CofreDaSelfie.php` (XChaCha20-Poly1305, chave de 64 hex por env,
  conferida pelo `ConferenteDeSegredos`).
- Modelo de cliente HTTP interno com "não configurado": `HttpValidadorDeCadeia` (URL e token por env).
- Desligamento: `Tenant/UseCase/RemoverColaboradorDoEscritorioUseCase` (`revogarAcessos()`). Purga do escritório:
  `PurgarEscritorioUseCase::ORDEM_DELECAO`.

## 2. Como funciona (visão geral)

1. O navegador abre a câmera (já é assim no desenho) e pede ao servidor um **desafio**: o lado para virar o rosto, sorteado
   (esquerda ou direita, ver P3), válido por 120 s e de uso único, guardado na sessão.
2. A tela cheia mostra os passos ("Posicione o rosto na área de marcação", "Vire o rosto devagar para a esquerda" (ou direita),
   "Volte a olhar para a câmera"). Desde 03/12/2026 cada passo espera a pessoa: o servidor diz a pose de cada quadro, a
   seta e a borda ficam verdes no movimento certo e o vídeo se ajusta ao rosto na oval. Sem a consulta da pose, os passos
   correm por tempo (3 s, 5 s e 4 s; os 3,8 s do desenho não davam tempo de ler e virar). A tela captura de 10 a 12 quadros JPEG pequenos (320 px de largura) ao longo deles.
3. Os quadros vão junto com a batida (`POST /ponto/batida`, campo `facial`). O PHP repassa ao serviço `facial` na
   rede interna e **descarta os quadros** (o BlueJus não guarda nada; ver "Captura guiada ao vivo").
4. O serviço confere a prova de vida contra o desafio do servidor e devolve o vetor do rosto (128 números do SFace).
5. O PHP decifra o template guardado e compara (similaridade de cosseno). Passou: a batida grava `metodo = facial`.
   No cadastro (primeira vez), o vetor vira o template, cifrado.

O serviço não guarda nada e não sai para a internet. Os pesos dos modelos entram na imagem no build, com sha256
conferido.

## 3. O serviço `facial` (PR 1)

- Pasta `facial-ponto/` no padrão do `validador-pdf/`: Python 3.12 slim fixado por sha, `opencv-python-headless` e
  `numpy` com versão fixa, YuNet (`face_detection_yunet_2023mar.onnx`, MIT) e SFace
  (`face_recognition_sface_2021dec.onnx`, Apache 2.0) do opencv_zoo, baixados no build com sha256. Sem InsightFace,
  DeepFace nem MiniFASNet.
- Servidor HTTP da biblioteca padrão (como o validador), usuário 10001, raiz só leitura, `cap_drop: ALL`,
  `no-new-privileges`, **sem porta publicada** e só na rede nova `facial_net` (`internal: true`), junto do `php`.
  Teto: `mem_limit: 768m`, `cpus: 1`.
- `GET /saude`. `POST /analisar` com `Authorization: Bearer <PONTO_FACIAL_TOKEN>`:
  - entrada: `{"desafio": "esquerda", "quadros": ["<jpeg base64>", ...]}` (de 6 a 12 quadros, até 60 KB
    cada; acima disso, 413);
  - saída: `{"ok": true, "vetor": [128 floats normalizados], "vida": {"passou": true}}` ou
    `{"ok": false, "motivo": "sem_rosto" | "mais_de_um_rosto" | "rosto_pequeno" | "desafio_nao_cumprido" |
    "quadros_iguais" | "rostos_diferentes"}`.
- Regras da prova de vida (todas no servidor):
  - exatamente 1 rosto por quadro, com confiança mínima e tamanho mínimo;
  - o primeiro e o último trecho de frente;
  - no meio, o giro para o lado do desafio (ângulo estimado pelos 5 pontos do YuNet: olhos, nariz e boca);
  - os quadros não podem ser iguais entre si (foto parada);
  - todos os quadros do mesmo rosto (similaridade mínima entre eles).
  Trecho de frente = pelo menos 2 quadros seguidos no começo e 2 no fim; os virados (pelo menos 2) só entre eles.
  A **identidade vem só dos quadros de frente**: a âncora é o primeiro, e todos os de frente são comparados entre si
  com o limiar de mesma pessoa (0,363). O giro prova vida, não identidade: os virados só precisam de 0,30 com a
  âncora (o giro baixa a similaridade). Risco aceito até a medição do PR 5: uma pessoa parecida (0,30 a 0,36) poderia
  fazer só o giro. O vetor devolvido é a média dos quadros de frente já conferidos, normalizada.
- Limite declarado (vai nos textos do Master e no RIPD): confere quem bateu, mas não resiste a vídeo de boa
  qualidade, máscara, deepfake ou câmera virtual.
- `POST /pose` (desde 03/12/2026): a pose de um quadro só, para a tela guiar a pessoa; protocolo em "Captura guiada ao
  vivo".
- PHP: interface `MotorFacial` (`analisar(desafio, quadros): ResultadoFacial`), com 3 implementações:
  `HttpMotorFacial` (envs `PONTO_FACIAL_URL`, `PONTO_FACIAL_TOKEN`), `MotorFacialNaoConfigurado` (sem URL, a
  facial some da tela) e um dublê de teste.
- Testes: pytest com imagens sintéticas e fotos livres de licença (prova de vida aceita e recusa cada motivo); unit
  PHP do cliente (timeout de 5 s, erro de rede vira "indisponível", nunca batida perdida). Workflow
  `facial-ponto.yml` igual ao do validador (arquivo quente: aviso antes).

## 4. Dados, aceite e exclusão (PR 2, migration `Version20261201200000`)

O que precisa de banco (**a aprovar pelo Samuel**, decisão técnica), enxugado em 01/12:

| O quê | Campos | Por quê |
|---|---|---|
| Tabela nova `ponto_cadastro_facial` | id, tenant_id, user_id (único por escritório), situacao (`autorizado`/`recusado`), template_cifrado (bytea, nulo na recusa), versao_chave, versao_modelo, versao_texto_aceite, decidido_em, ip, navegador, tentativas, falhas, falhas_seguidas | Aceite e recusa por escritório (o controlador do dado é o escritório); template sem foto. Os 3 contadores medem a falha por pessoa antes de ligar (viés, PR 5) e contam as "3 falhas seguidas" (P2), sem tabela de tentativas |
| Linha em `recurso_estado` | `ponto-facial`, `ativo = false` (INSERT, sem esquema) | A camada Global nasce desligada no Master até a medição (precedente da Assinatura) |

Uma migration só, `Version20261201200000`. **Sem coluna nova** para o resto:

- **Método da batida:** vai no detalhe do evento `BatidaRegistrada` da trilha (`metodo: facial`, JSON que já existe;
  a trilha mostra " · facial") e nos dados assinados do comprovante (`DadosDoComprovante::METODO_FACIAL` já existe;
  `daBatida()` passa a receber o método). Batida sem comprovante (função desligada) fica com o método na trilha.
- **"Uso da facial", "Guardar foto" e "Guardar fotos por":** no JSON `chaves` do `ConfiguracaoDoPonto`, como o M16.
  `ponto-facial-obrigatoria` (bool, nasce desligada = "Opcional"), `ponto-facial-foto` (bool, nasce desligada) e
  `ponto-facial-foto-meses` (6, 12 ou 24; padrão 12). O mapa passa a aceitar esse único inteiro, com leitura própria.
- **Foto da batida** (opção do escritório, P1): chave de arquivo derivada da batida em `ChavesDePonto::fotoFacial()`,
  numa pasta por mês, para a purga apagar por prazo sem coluna.

- **Cifra:** `CofreDoTemplateFacial`, igual ao `CofreDaSelfie`: XChaCha20-Poly1305, dados associados =
  cabeçalho + escritório + pessoa (um template copiado para outra linha não abre), chave nova `PONTO_FACIAL_CHAVE`
  (64 hex) no `ConferenteDeSegredos`. Sem a chave, a facial fica indisponível e nada quebra.
- **Aceite:** a janela "Cadastro facial" grava a autorização com a versão do texto, IP e navegador. "Não autorizo"
  grava a recusa: a pessoa bate pelos outros meios, sem penalidade (P77), e o botão facial some para ela.
- **Exclusão:**
  1. "Excluir meu cadastro", com confirmação (D4): apaga a linha (template junto), na hora.
  2. Desligamento do escritório (`RemoverColaboradorDoEscritorioUseCase`): apaga o cadastro dela naquele escritório.
  3. Purga do escritório: as 2 tabelas entram na `ORDEM_DELECAO`.
  As batidas ficam (são registro de ponto), só com `metodo = facial`.
- **Trilha do Ponto:** "Facial autorizada", "Facial não autorizada" e "Cadastro facial excluído" (os eventos que o
  desenho registra), no mesmo COMMIT. Sem dado biométrico no detalhe.
- **Configuração:** as 3 opções mudam só no `audit_log` (D5).

## 5. Tela (PR 3)

Tudo com os componentes e valores do desenho 16 (inventário pela skill `desenho-fiel` no começo do PR):

- Cartão de bater ponto: botão "Registrar com reconhecimento facial" (contorno azul) quando a facial vale e é
  opcional. Na obrigatória, o botão principal vira "Bater Ponto com facial: Entrada" com o ícone de rosto (P15).
- Primeira vez: a janela "Cadastro facial", com os 2 parágrafos do desenho, a caixa "Li e autorizo o uso do
  reconhecimento facial para o registro do meu ponto." e os botões "Não autorizo", "Cancelar" e "Continuar". Sem a
  caixa marcada: "É preciso marcar a autorização para continuar."
- Tela cheia da câmera: oval 3:4 com borda que fica verde no fim, linha de varredura, título do passo, texto "A
  imagem é usada somente para confirmar a sua identidade." e "Cancelar". Sem câmera: explica e oferece a batida
  normal (nunca trava sem saída).
- **O cadastro é a primeira passagem pela câmera depois do aceite**, como no desenho: a captura cria o template e a
  batida segue registrada.
- Configurações do Ponto (quem gere): "Uso da facial", "Guardar foto de cada batida facial", "Guardar fotos por",
  desabilitados quando o Master desliga a facial. Linha de situação da própria pessoa ("Cadastro facial ativo desde
  dd/mm/aaaa.", "Sem cadastro facial.", "Você não autorizou a facial.") e "Excluir meu cadastro".
- Erro de rosto: "Rosto não reconhecido" e "Procure um lugar bem iluminado, retire boné ou óculos escuros e tente
  de novo."
- JS novo `public/js/ponto-facial.js` (textos pelo catálogo, sem texto fixo; `node --check`).

## 6. Batida com conferência (PR 4)

- `POST /ponto/facial/desafio` (CSRF AJAX): devolve `{id, lado}`; guarda na sessão com validade de 120 s (eram 90 s até
  03/12/2026, ver "Captura guiada ao vivo").
- `POST /ponto/facial/pose` (CSRF AJAX): a pose do rosto num quadro, para guiar a pessoa (mesma seção).
- `POST /ponto/batida` aceita `facial: {desafio, quadros}`. Ordem: consome o desafio (uso único; vencido ou de
  outra sessão = recusa), chama o motor, compara com o template, soma os contadores do cadastro e só então segue o fluxo de hoje
  (cerca, alertas, NSR, comprovante, trilha) com `metodo = facial`.
- Limiar padrão: cosseno de 0,363 (o valor do opencv_zoo para o SFace), ajustável no Master no PR 5.
- Limite de tentativas: 5 por pessoa a cada 10 minutos (`RateLimiter`), para não usar o motor como oráculo.
- **Batida normal sempre vale** (ver P2): motor fora do ar, sem câmera, sem cadastro ou recusa, a batida segue pelo
  sistema.
- Comprovante, folha e trilha: "Reconhecimento facial" e " · facial" (o código já tem os rótulos).

## 7. Auditoria, limiares e textos (PR 5)

- Master: o limiar de similaridade e o número de quadros em Configurações globais; um quadro com a taxa de falha
  por escritório e por pessoa (pelos contadores do `ponto_cadastro_facial`; o Master zera para medir de novo), para medir antes de ligar a
  chave para os clientes. Sem dado demográfico.
- Texto da chave `ponto-facial` no Master com o limite declarado (seção 3).
- Foto de cada batida (se a P1 mantiver): cifrada como a selfie, chave `ChavesDePonto::fotoFacial()`, apagada pelo
  `app:purgar-dados-expirados` no prazo do escritório.
- RIPD e textos do aceite anotados em `bluejus-coordenacao/pacote-juridico.md` para os advogados (não trava).
- `mudancas/` em cada PR; Novidades: "Para o cliente" em linguagem simples.

## 8. Produção (passo do Samuel, depois do PR 1 e do PR 2 no ar)

Roteiro manual, entregue pronto no PR 1:

1. Gerar `PONTO_FACIAL_TOKEN` (`openssl rand -hex 32`) e `PONTO_FACIAL_CHAVE` (`openssl rand -hex 32`) e
   acrescentar ao `.env.prod` (linha nova com `printf '\n...'`).
2. `docker compose -f docker-compose.prod.yml --profile facial build facial`.
3. `docker compose -f docker-compose.prod.yml --profile facial up -d facial`.
4. Recriar o `php` para entrar na rede `facial_net` e recarregar o nginx (sem o reload, 502):
   `docker compose -f docker-compose.prod.yml up -d php && docker compose -f docker-compose.prod.yml exec nginx nginx -s reload`.
5. Conferir: `docker compose -f docker-compose.prod.yml exec php php bin/console app:conferir-segredos` e a saúde do
   serviço.
6. A chave `ponto-facial` continua desligada no Master até a medição do PR 5.

`docker-compose.prod.yml`, `docker-compose.yml` e o workflow novo são arquivos quentes: aviso ao Coordenador antes.

## 9. Testes (resumo)

- Python: cada motivo de recusa e o caminho feliz; os pesos conferidos por sha256 no build.
- Unit: cofre (abre só com o mesmo escritório e a mesma pessoa; chave errada falha); comparação e limiar; desafio
  (vence, uso único).
- Functional: sem aceite não há facial; recusa some o botão e a batida segue; excluir apaga a linha; desligamento
  apaga; purga do escritório limpa; batida facial grava `metodo = facial` e o comprovante diz "Reconhecimento facial";
  motor fora do ar não perde a batida; chave do Master desligada esconde tudo; outro escritório nunca vê o cadastro.
- `tests/Arquitetura` e a suíte completa antes de cada PR.

## Decisões do Coordenador (01/12)

- **P1.** O template nunca usa foto. A opção do escritório "Guardar foto de cada batida facial" fica (desenho e
  ESPEC), desligada de padrão, com a foto cifrada como a selfie e apagada no prazo.
- **P2.** A obrigatória vale só para quem autorizou. Recusa, sem câmera e motor fora do ar batem pelo sistema.
  Depois de 3 falhas seguidas aparece "Registrar sem facial": grava pelo sistema e deixa o evento "Facial não
  conferida" na trilha.
- **P3. Desvio técnico do desenho:** o passo "Pisque os olhos" vira "Vire o rosto para a esquerda" ou "Vire o
  rosto para a direita", lado sorteado pelo servidor. Os 5 pontos do YuNet não mostram as pálpebras, então piscar
  não pode ser conferido no servidor; o giro pode.
- **P4.** Enxugado (seção 4): 1 tabela nova e 1 linha em `recurso_estado`. A aprovar pelo Samuel.

## 11. Estado da frente (01/12/2026, parada para desligar o computador)

PR 1 (#1004), PR 2 (#1007) e o `camera=(self)` do nginx (#1008) estão no master. Branch `facial-tela` (PR 3), com
o master trazido; PR ainda não aberto.

Decisões do Coordenador de 01/12, depois da seção 10:

- (a) A aba Configurações abre também para quem só tem a facial, mostrando só o bloco do cadastro facial ("ativo
  desde..." e "Excluir meu cadastro"). Criação fora do desenho e do sistema, aprovada.
- (b) O alerta pré-batida aparece **antes** da câmera, como no desenho: checagem prévia só de leitura (sem gravar
  nada); a recusa do servidor na batida continua como a trava final. Entra no PR 4.
- (c) Na primeira passagem pela câmera (o cadastro) aparece "Cadastro facial feito." e a batida sai como "Registro no
  sistema". "Identidade confirmada por facial" só com conferência de verdade (PR 4). Desvio do desenho, registrar no
  corpo do PR 3.

**Próximo passo do PR 3** (revisão ALTO: aprovado com ressalvas, 5 achados; o da sessão sem trava não procede, o
handler nativo de arquivo trava a sessão):

1. Texto do cadastro (c) no JS e no catálogo (pt_BR e en), com teste.
2. `POST /ponto/facial/nao-conferida` zera `falhas_seguidas` ao gravar o evento (não repete sem 3 falhas novas), e
   teste funcional do caminho de sucesso.
3. Corrigir o comentário "de 8 a 12 quadros" em `public/js/ponto-facial.js` (o código manda 12; o servidor aceita 6
   a 12).
4. Testes (a): quem só tem a facial não vê nem grava nenhuma outra configuração do Ponto (GET e POST de cada seção);
   colaborador comum com a chave ligada e sem a facial não abre a aba.
5. Suíte completa: a rodada de 01/12 foi interrompida em 33% sem falha; antes, um run único de `tests/Ponto` travou
   1h30 (causa não investigada). Rodar por pasta se travar e achar o teste.
6. Re-revisão (ALTO), `mudancas/` validado, PR com base master e "Revisado: N achados".

**Próximo passo do PR 4:**

- Conferência na batida: `POST /ponto/batida` com `facial: {desafio, quadros}` (seção 6), `metodo = facial`,
  "Identidade confirmada por facial", comprovante e aba (itens D7 e D8 do inventário).
- Liberar o botão para quem já tem template (ponto único em `AcessoAoCadastroFacial`, marcado no PR 3).
- Checagem prévia do alerta pré-batida antes da câmera (b).
- Na obrigatória, a batida por "Registrar sem facial" exige e consome o evento "Facial não conferida" e zera as
  falhas seguidas.

### Estado do PR 4 (02/12/2026, branch `facial-conferencia`)

Feito (sem migration nem coluna nova):

- `ComparacaoFacial` (cosseno, limiar padrão 0,363) e `ConferenciaDoRostoNaBatida`. A conferência roda **depois** da
  cerca e do alerta e antes de a batida existir (ajuste da ordem da seção 6: não gasta o motor nem conta falha numa
  batida que a cerca ou o alerta recusariam). Ordem: a facial vale, motor e cofre configurados, cadastro autorizado
  com template, quadros na forma, desafio de uso único, limite (5 a cada 10 min), motor, comparação.
- Falha (recusa do motor ou `rostos_diferentes`): COMMIT próprio com o cadastro travado (`registrarTentativa(false)`),
  sem batida, 422 com `facial: {motivo, detalhe, falhasSeguidas, semFacial, batidaNormal}`. Acerto: nada antes; o
  acerto entra no COMMIT da batida, com `metodo = facial` na trilha (" · facial"), no comprovante ("Facial") e em
  `data.metodo`. Motor fora do ar ou template ilegível: a batida entra pelo sistema, com o evento "Facial não
  conferida" (`indisponivel`) ligado a ela, e a resposta diz isso.
- `semFacial: {motivo}` (`falhas`, `sem_camera`, `recusa`, `sem_internet`) grava o evento ligado à batida
  (`registro_id`, `motivo`) no mesmo COMMIT; `falhas` exige as 3 falhas seguidas e as zera. `POST
  /ponto/facial/nao-conferida` ficou, mas só confere (nada grava).
- Facial obrigatória (P2): vale só para quem autorizou e tem template, com a facial valendo, motor e cofre. Sem facial
  nem `semFacial`: 422 `facialObrigatoria`. A batida da fila sem internet entra como `sem_internet`.
- `GET /ponto/batida/previa?tipo=` (decisão (b)): só leitura, mesmo formato do alerta da batida. A tela abre a janela
  "Antes de registrar" antes da câmera; o "Registrar assim mesmo" volta para a câmera com a confirmação.
- O botão aparece para quem tem template (`data-modo="conferir"`); sem template, segue o cadastro do PR 3.
- Decisão (c) na obrigatória: o `POST /ponto/facial/cadastrar` que grava deixa na sessão a marca
  `CadastroFacialRecemFeito` (escritório, pessoa e horário; 90 s; uso único). A batida seguinte dessa pessoa, nesse
  escritório, passa pela obrigatória como "Registro no sistema", sem evento; sem a marca, nada muda. Na tela, o cadastro
  feito na obrigatória deixa a facial no modo conferir para as próximas batidas da página.
- Trabalho externo (E12) com a facial: o toque externo deixa o tipo e o motivo com a facial, e a câmera, o "Registrar
  sem facial" e o "Registrar pelo sistema" batem externos de novo. O alerta confirmado sobrevive à volta pelo
  `semFacial` e pelo "Tentar novamente" da obrigatória.

**Foto da batida facial e purga (item 6 do PR 4, opção (1) decidida pelo Coordenador, commit próprio).** O armazenamento
não deixa apagar por pasta ou prefixo sem coluna (`ChaveDeArquivo` não aceita `/`; `listar` só existe para a categoria
com isolamento físico, D7), e a opção (3) pediria migration. Ficou assim, sem migration nem coluna:

- Categoria nova isolada `PONTO_FOTO_FACIAL` (`CategoriaDeArquivo` e `CategoriaComIsolamentoFisico`) em
  `uploads/pastas/ponto-facial/<escritório>/`, nome `AAAA-MM-r<registro>.cifrado` (`ChavesDePonto::fotoFacial()`; o
  mês é o da batida). Fora do espelho do R2, como o `BACKUP_ZIP` (`PoliticaDeEspelhamento::NUNCA_ESPELHADAS`); do
  código do R2 só entrou esse registro e a linha exigida pelo `match` exaustivo do `LayoutDeChaveRemota`. A purga do
  escritório inteiro (`PurgarEscritorioUseCase`) já leva o diretório novo, porque percorre as categorias isoladas.
- `FotoDaBatidaFacial`: **depois do COMMIT** da batida com o rosto conferido, só com "Guardar foto de cada batida
  facial" marcada e o cofre da selfie configurado, guarda o primeiro quadro cifrado por
  `CofreDaSelfie::cifrarComContexto` com o contexto `|ponto-foto-facial|escritorio:<id>|registro:<id>`. Qualquer falha
  (cofre, disco) vai só ao log; a batida fica.
- `PurgarFotosFaciaisVencidasUseCase`, no `app:purgar-dados-expirados` (passo A5, com `--dry-run`): escritório por
  escritório (os que têm a linha de configuração; sem ela, nunca houve foto), lista só a pasta dele e apaga, pela
  `RemocaoAposTransacao`, as fotos cujo mês do nome ficou mais de `mesesDaFotoFacial()` meses para trás do mês corrente
  (em dezembro de 2026, com 12 meses, saem as de novembro de 2025 para trás). Vale também com a opção desligada depois.
  Falha num escritório vai ao log e não para os outros.
- Desvio consciente da D8 da skill de armazenamento ("arquivo novo: o storage cunha o nome"): o nome aqui é
  determinístico, porque é ele que guarda o mês para a purga sem coluna. Ainda não há tela que mostre a foto.

Limitação conhecida: a validação em tela cheia da batida com a facial mostra a etapa "Identidade confirmada" antes da
resposta; quando o motor está fora do ar, o resultado diz "registrado pelo sistema" e não "Identidade confirmada por
facial".

### Coluna "Reconhecimento facial" na folha (02/12/2026, branch `folha-coluna-facial`)

A folha deixa de ficar de fora: ganha a coluna "Reconhecimento facial", a última da linha do dia, na tela (/ponto e
ficha), no PDF e no XLSX (coluna K). Contrato do Coordenador e do Samuel:

- Migration `Version20261202170000`: `registro_ponto.facial_conferida BOOLEAN DEFAULT NULL`, sem backfill. `true` = rosto
  conferido; `false` = a batida entrou sem a facial e o evento "Facial não conferida" ficou gravado (falhas, sem câmera,
  recusa, sem internet, motor ou template indisponível); `null` = sem facial (inclusive a 1ª batida depois do cadastro e
  o sem facial em que o evento não se aplica: sem cadastro, recusou ou a facial desligada).
- Coerência com o evento: `RegistrarFacialDaBatidaUseCase::marcar()` decide a coluna antes do INSERT, dentro da
  transação da batida, com a regra única `RegistrarFacialNaoConferidaUseCase::vaiGravar()` e o cadastro travado até o
  COMMIT; depois do INSERT, o evento é gravado só quando a coluna é `false`. Nunca há `false` sem evento nem evento sem
  `false`. O "Registrar sem facial" sem as falhas seguidas é recusado antes do INSERT, como antes.
- O dia: "Não" se alguma batida escolhida tem `false`; "Sim" se há `true` e nenhum `false`; vazio sem batida com
  facial (`FolhaPontoBuilder`, chaves `facial` e `facialPorBatida`, como os selos: só as escolhidas). A batida ajustada
  leva o valor da original; a inclusão do gestor, nulo.
- Tela: a dica da célula traz o detalhe por batida ("Entrada: Sim · Saída: Não"); legenda "Reconhecimento facial vazio:
  sem reconhecimento facial." abaixo da tabela (catálogo `ponto_folha`), com a mesma pontuação do PDF e do XLSX.
- PDF e XLSX: "Não (Saída)" / "Não (Entrada, Saída)" com as batidas sem a facial; a legenda do vazio abaixo da tabela
  (PDF) e nas observações gerais (XLSX). No PDF, a observação mantém os 316 do desenho (decisão 27); os 90 da coluna
  nova saíram da folga das colunas estreitas (dia, semana, batidas, extras e saldo), na mesma ordem.
- PDF: quando os nomes inteiros não cabem nem em 8, saem as iniciais ("Não (E, S)", "Não (E, I, R, S)"); a legenda
  do PDF explica também as iniciais (E = Entrada, I = Repouso (início do intervalo), R = Retorno, S = Saída). As
  duas linhas do título da coluna saem no mesmo tamanho.
- XLSX: as faixas que iam até a J (título, período, regime, empregado, observações, assinaturas e rodapé) vão até a
  K; a K tem largura para "Não (Entrada, Repouso, Retorno, Saída)" e quebra de texto.
- Backup do ponto: cada batida leva `facial_conferida` (true, false ou null). Não há restauração que leia o arquivo.
- Dados assinados: o texto INTEIRO (não as iniciais) entra por último em cada dia, só no dia que o tem. O dia sem facial fica sem a chave, então a
  impressão das folhas emitidas e dos aceites de antes da coluna continua a mesma (teste com a impressão do código
  anterior).

### PR 5: limiares, medição e textos no Master (03/12/2026)

Sem migration, tabela nem coluna. A foto de cada batida e a purga dela já tinham entrado no PR 4.

- **Ajustes** (`AjustesDaFacial`): grupo "Reconhecimento facial do Ponto" em Configurações globais, com
  `facialLimiar` (0,363 a 0,700; padrão 0,363) e `facialQuadros` (10 a 12; padrão 12), no JSON da `ConfiguracaoGlobal`,
  validados no `CatalogoDeConfiguracoes`. A conferência da batida lê o limiar a cada pedido; valor fora da faixa gravado
  por outro caminho cai no padrão. O número de quadros vai na resposta do desafio e a câmera o segue (no cadastro também).
  O servidor continua aceitando de 6 a 12, que é o protocolo do serviço. O limiar entre os quadros de uma mesma captura é
  do serviço `facial` e não muda por aqui. Os pisos: abaixo de 0,363 o modelo não considera a mesma pessoa; com menos de
  10 quadros a prova de vida recusa muito mais gente no giro.
- **Quadro da taxa de falha** na mesma seção (`GET /master/ponto-facial`): a soma por escritório e a linha de cada pessoa
  com ao menos uma tentativa. Conta as passagens pela câmera no cadastro e na batida. Só nomes e contadores.
- **Zerar e medir de novo** (`POST /master/ponto-facial/zerar`): tentativas e falhas de todos a zero, com a linha
  `fac_zerar` no `audit_log`, sem escritório. As falhas seguidas (P2), o template e a autorização ficam.
- **Texto da chave** `ponto-facial` em Telas e recursos com o limite da seção 3. A chave continua desligada.

### Captura guiada ao vivo: a parte do servidor (03/12/2026)

A pessoa comum não consegue virar o rosto no tempo fixo da captura. A câmera passa a esperar a pessoa: manda um quadro
pequeno por vez, o servidor responde a pose, e a tela guarda os quadros certos para o envio de sempre. Sem migration, tabela,
biblioteca nem env nova. **A pose só guia.** Quem confere a prova de vida e a identidade continua sendo o `/analisar`, com
todas as regras da seção 3.

- **Serviço:** `POST /pose`, com o mesmo token. Entrada `{"desafio": "esquerda"|"direita", "quadro": "<jpeg base64>"}` (um
  quadro de até 60 KB). Saída 200 `{"pose": ...}`: `frente`, `virado` (para o lado do desafio), `oposto`, `transicao`,
  `sem_rosto`, `mais_de_um_rosto` ou `rosto_pequeno`. JPEG ilegível ou fora de 160 a 640 px: 400 `quadro_invalido`. Só
  detecção, sem vetor, com as mesmas funções e os mesmos limiares da análise (`vida.pose`): o quadro aprovado aqui conta do
  mesmo jeito lá. A análise ainda confere o que um quadro sozinho não mostra (quadros iguais, o mesmo rosto em todos).
- **Posição do rosto** (para a tela aproximar e centralizar o vídeo e dizer "chegue mais perto"): com exatamente um rosto,
  inclusive em `rosto_pequeno`, a resposta leva também `"rosto": {"x", "y", "largura", "altura"}`: centro e tamanho da caixa,
  em fração da imagem como chegou (sem espelho), de 0 a 1, com 3 casas. Em `sem_rosto` e `mais_de_um_rosto` a chave não vem.
  O PHP só repassa 4 números finitos; se vierem ruins, responde a pose sem `rosto`. Não vai a log.
- **A pose não ocupa a vaga da análise:** tem detector e fila próprios, até 8 consultas ao mesmo tempo (503 `ocupado` acima
  disso), e o serviço aceita 16 conexões, para 8 ficarem sempre livres para as análises. Medido com 1 CPU: 8 ms por consulta;
  uma análise de 12 quadros leva 0,7 s, e 2,5 s com consultas de pose sem parar (o PHP espera 5 s).
- **Rota:** `POST /ponto/facial/pose` `{"desafio": "<id>", "quadro": "<base64>"}`, com as guardas das outras (módulo, depois
  CSRF AJAX). Respostas:

  | Situação | Corpo | Quando |
  |---|---|---|
  | 200 | `{"pose": "...", "rosto": {...}}` | uma das 7 poses; `rosto` só com exatamente um no quadro |
  | 422 | `{"motivo": "quadros_invalidos"}` | não é JPEG em base64 de até 60 KB, ou o serviço não leu |
  | 422 | `{"motivo": "desafio"}` | vencido, de outro id ou de outro escritório |
  | 429 | `{"motivo": "limite"}` | acima de 1.800 consultas em 10 minutos (3 por segundo), por pessoa e escritório |
  | 503 | `{"motivo": "indisponivel"}` | serviço fora do ar, ocupado, sem resposta em 2 s, não configurado ou com a imagem sem `/pose` |

  Com 503 a tela volta sozinha à captura por tempo. O limite é separado do das tentativas (5 em 10 minutos). Nenhuma dessas
  respostas escreve no log do sistema acima do nível de depuração.
- **Teto global no nginx:** no máximo 2 consultas de pose ao mesmo tempo, no sistema inteiro, para a batida nunca esperar por
  elas (o PHP de produção tem 5 processos para todos os escritórios). O excedente recebe na hora um 503 **sem JSON**, e a tela
  tenta de novo mais devagar. Corpo acima de 128 KB é 413. Nenhuma outra rota muda. O Deploy aplica e recarrega sozinho.
- **Os quadros não são guardados**, nem em log (a exceção é a foto da batida, se o escritório a ligar). O corpo grande do pedido (acima de 16 KB) pode passar por um arquivo temporário
  do servidor, do PHP ou do nginx, apagado no fim do pedido. Na rota da pose, só o do PHP: o nginx segura até 128 KB na memória.
- **Desafio:** a consulta confere o desafio na sessão, sem gastar nem renovar. A sessão fica aberta até o fim da consulta (2 s
  no máximo): soltá-la antes faria a resposta regravar o login, e um "Sair" em outra aba poderia ser desfeito. A validade subiu de 90 s (o valor da seção 2) para **120 s**: a captura guiada leva até 75 s, e o desafio é pedido antes da
  permissão da câmera e usado depois do envio dos quadros. A marca do cadastro recém-feito continua em 90 s.
- **Produção:** a imagem do `facial` precisa ser refeita (runbook, seção 7). Até lá, o `/pose` responde 404 e a tela usa a
  captura por tempo.
