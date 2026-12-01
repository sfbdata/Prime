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

1. O navegador abre a câmera (já é assim no desenho) e pede ao servidor um **desafio**: uma sequência aleatória de
   2 passos (ver P3), válida por 90 s e de uso único, guardada na sessão.
2. A tela cheia mostra os passos ("Posicione o rosto na área de marcação", o passo do desafio, "Mantenha a
   posição") e captura de 8 a 12 quadros JPEG pequenos (320 px de largura) ao longo deles.
3. Os quadros vão junto com a batida (`POST /ponto/batida`, campo `facial`). O PHP repassa ao serviço `facial` na
   rede interna e **descarta os quadros** (nada vai a disco, nem a log).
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
  - entrada: `{"desafio": ["esquerda","direita"], "quadros": ["<jpeg base64>", ...]}` (de 6 a 12 quadros, até 60 KB
    cada; acima disso, 413);
  - saída: `{"ok": true, "vetor": [128 floats normalizados], "vida": {"passou": true}}` ou
    `{"ok": false, "motivo": "sem_rosto" | "mais_de_um_rosto" | "rosto_pequeno" | "desafio_nao_cumprido" |
    "quadros_iguais" | "rostos_diferentes"}`.
- Regras da prova de vida (todas no servidor):
  - exatamente 1 rosto por quadro, com confiança mínima e tamanho mínimo;
  - o primeiro e o último trecho de frente;
  - no meio, o giro na direção e na ordem do desafio (ângulo estimado pelos 5 pontos do YuNet: olhos, nariz e boca);
  - os quadros não podem ser iguais entre si (foto parada);
  - todos os quadros do mesmo rosto (similaridade mínima entre eles).
  O vetor devolvido é a média dos quadros de frente, normalizada.
- Limite declarado (vai nos textos do Master e no RIPD): confere quem bateu, mas não resiste a vídeo de boa
  qualidade, máscara, deepfake ou câmera virtual.
- PHP: interface `MotorFacial` (`analisar(desafio, quadros): ResultadoFacial`), com 3 implementações:
  `HttpMotorFacial` (envs `PONTO_FACIAL_URL`, `PONTO_FACIAL_TOKEN`), `MotorFacialNaoConfigurado` (sem URL, a
  facial some da tela) e um dublê de teste.
- Testes: pytest com imagens sintéticas e fotos livres de licença (prova de vida aceita e recusa cada motivo); unit
  PHP do cliente (timeout de 5 s, erro de rede vira "indisponível", nunca batida perdida). Workflow
  `facial-ponto.yml` igual ao do validador (arquivo quente: aviso antes).

## 4. Dados, aceite e exclusão (PR 2, migration `Version20261201200000`)

Tabelas e colunas **a aprovar pelo Samuel** (decisão técnica):

| Tabela/coluna | Campos | Por quê |
|---|---|---|
| `ponto_cadastro_facial` (nova) | id, tenant_id, user_id (único por escritório), situacao (`autorizado`/`recusado`), template_cifrado (bytea, nulo na recusa), versao_chave, versao_modelo, versao_texto_aceite, decidido_em, ip, navegador | Aceite e recusa por escritório (o controlador do dado é o escritório); template sem foto |
| `ponto_facial_tentativa` (nova) | id, tenant_id, user_id, em, resultado (`ok`/motivo), similaridade (2 casas) | Medir falha por pessoa antes de ligar (viés) e ajustar o limiar (PR 5). Purga em 90 dias |
| `registro_ponto.metodo` | varchar(10), padrão `sistema` | Batida facial na folha, no comprovante e na trilha (" · facial") |
| `ponto_config_escritorio` | facial_modo (`opcional`/`obrigatoria`), facial_foto (bool), facial_foto_meses (6, 12, 24) | "Uso da facial", "Guardar foto" e "Guardar fotos por" (P78) |
| `registro_ponto.foto_chave` | varchar nulo | Só se a P1 mantiver a foto |
| `recurso_estado` | linha `ponto-facial` com `ativo = false` | A chave nasce desligada no Master (precedente da Assinatura) |

Uma migration só, com tudo, para não haver duas abertas ao mesmo tempo.

- **Cifra:** `CofreDoTemplateFacial`, igual ao `CofreDaSelfie`: XChaCha20-Poly1305, dados associados =
  cabeçalho + escritório + pessoa (um template copiado para outra linha não abre), chave nova `PONTO_FACIAL_CHAVE`
  (64 hex) no `ConferenteDeSegredos`. Sem a chave, a facial fica indisponível e nada quebra.
- **Aceite:** a janela "Cadastro facial" grava a autorização com a versão do texto, IP e navegador. "Não autorizo"
  grava a recusa: a pessoa bate pelos outros meios, sem penalidade (P77), e o botão facial some para ela.
- **Exclusão:**
  1. "Excluir meu cadastro", com confirmação (D4): apaga a linha (template junto), na hora.
  2. Desligamento do escritório (`RemoverColaboradorDoEscritorioUseCase`): apaga o cadastro e as tentativas dela
     naquele escritório.
  3. Purga do escritório: as 2 tabelas entram na `ORDEM_DELECAO`.
  As batidas ficam (são registro de ponto), só com `metodo = facial`.
- **Trilha do Ponto:** "Facial autorizada", "Facial não autorizada" e "Cadastro facial excluído" (os eventos que o
  desenho registra), no mesmo COMMIT. Sem dado biométrico no detalhe.
- **Configuração:** "Uso da facial", "Guardar foto" e "Guardar fotos por" mudam só no `audit_log` (D5).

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

- `POST /ponto/facial/desafio` (CSRF AJAX): devolve `{id, passos}`; guarda na sessão com validade de 90 s.
- `POST /ponto/batida` aceita `facial: {desafio, quadros}`. Ordem: consome o desafio (uso único; vencido ou de
  outra sessão = recusa), chama o motor, compara com o template, grava a tentativa e só então segue o fluxo de hoje
  (cerca, alertas, NSR, comprovante, trilha) com `metodo = facial`.
- Limiar padrão: cosseno de 0,363 (o valor do opencv_zoo para o SFace), ajustável no Master no PR 5.
- Limite de tentativas: 5 por pessoa a cada 10 minutos (`RateLimiter`), para não usar o motor como oráculo.
- **Batida normal sempre vale** (ver P2): motor fora do ar, sem câmera, sem cadastro ou recusa, a batida segue pelo
  sistema.
- Comprovante, folha e trilha: "Reconhecimento facial" e " · facial" (o código já tem os rótulos).

## 7. Auditoria, limiares e textos (PR 5)

- Master: o limiar de similaridade e o número de quadros em Configurações globais; um quadro com a taxa de falha
  por escritório e por pessoa (dos últimos 90 dias, pela `ponto_facial_tentativa`), para medir antes de ligar a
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

## Perguntas ao Coordenador

- **P1. Foto de cada batida.** O desenho e a P78 (aceita em 09/11) têm "Guardar foto de cada batida facial" e
  "Guardar fotos por 6/12/24 meses". A decisão (l) diz "template cifrado, sem foto". Recomendo: o template nunca usa
  foto (vale a decisão l) e a opção do escritório fica, desligada de padrão, com a foto cifrada e apagada no prazo
  (como a D10 já previa). Alternativa: tirar a opção da tela (desvio do desenho).
- **P2. Obrigatória x batida normal sempre vale.** O desenho tem "Obrigatória em toda batida" e, se o rosto não é
  reconhecido, mostra o erro e não registra. Recomendo: a obrigatória vale só para quem autorizou; recusa, sem
  câmera e motor fora do ar batem pelo sistema; depois de 3 falhas seguidas aparece "Registrar sem facial", que grava
  pelo sistema e deixa o evento "Facial não conferida" na trilha para o gestor ver.
- **P3. "Pisque os olhos".** O desenho pede sempre piscar. Os 5 pontos do YuNet não mostram as pálpebras, então
  piscar não dá para conferir no servidor com segurança. Recomendo: o passo do meio vira o desafio aleatório "Vire o
  rosto para a esquerda" / "Vire o rosto para a direita" (2 giros em ordem sorteada). É troca de texto de um passo,
  necessária para a prova de vida valer.
- **P4. Tabelas e colunas da seção 4** (decisão técnica do Samuel): 2 tabelas novas, `metodo` (e `foto_chave`, se a
  P1 mantiver) em `registro_ponto`, 3 colunas em `ponto_config_escritorio`, tudo na `Version20261201200000`.
