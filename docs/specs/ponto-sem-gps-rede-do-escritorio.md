# Ponto: batida sem GPS pela rede do escritório (frente 38, M4.1)

Risco **ALTO** (ponto eletrônico, regra da cerca). Aberta em 08/12/2026. Base `origin/master`.

## 1. Fontes

- Pedido do Farlei (08/12/2026, M4): no computador o GPS falha e a tela mostra "Ponto não registrado / Não foi
  possível obter a sua localização". "Se o meu computador já tá logado, é porque eu já estou autorizado naquele
  perímetro [...] o GPS não conseguiu fazer a leitura agora, mas ele tá logado no perímetro autorizado, eu vou
  validar. E mesmo assim, depois do ponto validado, ele poderia depois fazer a confirmação da geolocalização."
- Investigação de 08/12: não existe sinal de local além do GPS. A batida e a sede não guardam rede nem aparelho. A
  tela vermelha nasce no navegador (`templates/ponto/index.html.twig`, toque sem posição) e nada chega ao servidor.
- Decisão do Coordenador (08/12): rede do escritório **aprendida** das batidas com GPS dentro da sede; rede conhecida
  por **14 dias**; só vale depois de vista em **2 dias diferentes ou por 2 pessoas**; o IP só é guardado
  **embaralhado**; conferência da localização em até **10 minutos**; "local divergente" como selo no espelho, igual
  ao de home office. A rede cadastrada à mão fica para depois.
- Decisão do Samuel (08/12): aprovada a tabela `ponto_rede_da_sede` e as colunas da marca na batida.
- Produção (08/12): o IP real chega à aplicação (`audit_log` de 3 dias só com IP público).
- Jurídico: item de 08/12 no `pacote-juridico.md` da coordenação. Não trava.

## 2. Entregas

| PR | O que entra | Muda resposta ou tela? |
|---|---|---|
| 1 | Aprender a rede (seção 3) | Não |
| 2 | Aceitar a batida sem GPS vinda de rede conhecida, com selo no espelho | Sim |
| 3 | Conferência da localização em até 10 minutos e selo "local divergente" | Sim |

As seções dos PRs 2 e 3 entram nesta spec no PR de cada um, antes do código.

## 3. PR 1: aprender a rede

### 3.1 A rede de um pedido (`App\Ponto\Service\RedeDoPedido`)

- **N1** Só IP **público** tem rede. IP ausente, inválido, privado, de loopback, de link local, reservado ou de CGNAT
  (100.64.0.0/10) não tem rede: nada é gravado. É a defesa contra proxy mal configurado: se o IP que chega for o do
  nginx (privado), o recurso se desliga sozinho, em vez de todo mundo parecer estar na mesma rede.
- **N1b** O IPv4 mapeado em IPv6 (`::ffff:a.b.c.d`) também não tem rede: na dúvida, não ensina. Qualquer outro IPv6
  de alcance global (inclusive 6to4) vale pelo prefixo.
- **N2** IPv4: o endereço inteiro. IPv6: o prefixo /64 (os 64 bits da rede; o resto muda por aparelho e por dia).
- **N3** O que se guarda é `HMAC-SHA256(chave, "<id do escritório>|<rede>")`, em hexadecimal (64 caracteres). A chave
  vem de `ChavesDoHmacDoPonto`, finalidade `ponto-rede`. O IP puro nunca é gravado nem vai para o log.
- **N4** O id do escritório entra na conta: a mesma rede dá valores diferentes em escritórios diferentes, então a
  tabela não liga um escritório ao outro.
- **N5** Sem o segredo `PONTO_HMAC_SECRET`, não há rede: nada é gravado e nada quebra.
- **N6** A versão da chave não é guardada. Trocar o segredo faz as redes serem aprendidas de novo.

### 3.2 A tabela `ponto_rede_da_sede`

Uma linha por **escritório, sede, rede, pessoa e dia**: `tenant_id`, `sede_id`, `user_id`, `rede` (64 caracteres),
`dia` (data), `vista_em` (a última vez naquele dia). Única em (`sede_id`, `rede`, `user_id`, `dia`). FKs de
escritório, sede e pessoa `ON DELETE CASCADE`. Índice (`tenant_id`, `rede`) para a consulta do PR 2.

Nenhuma coordenada, precisão, IP puro, navegador ou texto livre.

Uma sede pode ter **várias redes** ao mesmo tempo (decisão do Samuel, 08/12: o escritório usa 3 a 4 internets): cada
rede é aprendida e vale por conta própria, sem limite de quantidade por sede.

### 3.3 Quando grava

- **A1** Só a batida **gravada** que entrou pela cerca **dentro de uma sede**, com a distância até o raio (a aceita só
  pela margem da precisão não ensina rede).
- **A2** Não grava: home office, geolocalização desligada, trabalho externo, batida que chegou da fila sem internet
  (a rede da chegada não é a de onde a pessoa bateu), envio repetido e qualquer batida recusada.
- **A3** O dia é o da chegada do pedido ao servidor. A segunda batida da mesma pessoa, na mesma sede e rede, no mesmo
  dia, só atualiza `vista_em`.
- **A4** A gravação nunca muda a resposta da batida: transação própria, depois do COMMIT da batida; a falha vai para
  o log (sem o IP) e a pessoa recebe a resposta de sempre.
- **A5** Nada muda na tela, nos textos, nos códigos de resposta nem na regra da cerca.

### 3.4 Limpeza

- **L1** Tarefa diária `app:ponto:limpar-redes` (1h40, no `AgendaDeTarefas`): apaga as linhas com `dia` anterior a
  hoje menos `RedeDaSede::GUARDA_EM_DIAS` (14), de todos os escritórios, numa instrução só.
- **L2** A linha de exatamente 14 dias atrás fica. Rodar de novo apaga 0. Devolve e registra no log a contagem.
- **L3** A limpeza é global de propósito: exceção consciente ao filtro por escritório, dita no docblock.
- **L4** As linhas saem com a sede, a pessoa e o escritório (cascata) e entram na ordem da purga do escritório.

### 3.5 O que fica para o PR 2

A regra "rede conhecida" (nos últimos 14 dias, vista em 2 dias diferentes ou por 2 pessoas, numa sede ativa do
escritório) e a consulta que a responde entram no PR 2, com quem as usa. O PR 1 só acumula as observações.

### 3.6 Testes

- Unit: `RedeDoPedido` (público, privado, loopback, CGNAT, inválido, IPv6 /64, escritórios diferentes, sem segredo);
  o UseCase de registro (grava, não grava sem rede, falha vai para o log sem lançar); o corte da limpeza.
- Integração: gravação e atualização no mesmo dia, limpeza com a borda de 14 dias, linhas por escritório, e a linha
  recusada pelo banco que não estraga a conexão.
- Functional: a batida aceita na sede grava uma linha; fora do raio, trabalho externo, home office, geolocalização
  desligada, fila sem internet, aceita pela margem, IP privado e envio repetido não gravam; a falha na gravação não
  muda a resposta.
- Agenda (`AgendaDeTarefasTest`, `NomeDaTarefaAgendadaTest`) e purga do escritório.

## 4. PR 2: aceitar a batida sem GPS vinda de rede conhecida

Migration `Version20261208290000`. Decisão do Samuel (08/12): a marca fica em coluna de `registro_ponto`, como
`home_office` e `trabalho_externo`. Sem o botão de cadastrar rede à mão: só o aprendizado automático.

### 4.1 Rede conhecida (`RedeDaSedeRepository::sedeDaRedeConhecida`)

- **C1** Uma rede é **conhecida** numa sede quando, nas observações dos últimos `RedeDaSede::GUARDA_EM_DIAS` (14) dias
  (o mesmo corte da limpeza: `dia >= hoje - 14`), ela foi vista em **2 dias diferentes ou por 2 pessoas diferentes**.
- **C2** Só vale sede **ativa** (`removida_em IS NULL`) **do escritório da sessão**. A consulta filtra por
  `tenant_id` na observação e na sede.
- **C3** A mesma rede conhecida em mais de uma sede do escritório: vale a sede em que foi vista por último (maior
  `vista_em`); empate, a de menor id.
- **C4** Uma sede pode ter várias redes conhecidas ao mesmo tempo.

### 4.2 O segundo raciocínio (`POST /ponto/batida`)

- **R1** Só entra em cena quando a cerca vale (não é home office nem geolocalização desligada) e o pedido veio **sem
  latitude ou sem longitude**. Com qualquer posição enviada, vale a regra de hoje, sem exceção: coordenada inválida,
  precisão inválida, fora do raio e GPS impreciso continuam recusando, mesmo vindos da rede do escritório.
- **R2** O pedido da **fila sem internet** nunca entra pela rede (a rede da chegada não é a de onde a pessoa bateu).
- **R3** Se o IP público do pedido, embaralhado (§3.1), é rede conhecida (§4.1) de uma sede do escritório, a batida
  **segue o fluxo normal** depois da cerca (alerta de intervalo, facial, NSR, comprovante, trilha) e é gravada com:
  a sede da rede e o nome dela (`sede`, `sede_nome_snapshot`), **sem** latitude, longitude e precisão, e
  `validada_pela_rede = true`. Não é home office nem trabalho externo.
- **R4** Senão, a resposta de hoje, idêntica: 422, "Geolocalização é obrigatória para registrar o ponto.", e a recusa
  `sem_posicao` gravada.
- **R5** Falha ao consultar a rede (banco, segredo ausente, IP privado) é "rede não conhecida": vale R4. A consulta
  nunca lança para a batida; a falha vai para o log, sem o IP.
- **R6** A batida aceita pela rede **não** ensina rede (§3.3 A1 continua: só a aceita pelo GPS dentro da sede).
- **R7** Resposta da batida aceita pela rede: a de sucesso de hoje (mesma mensagem "registrado"), com
  `data.sede` (o nome da sede) e `data.pelaRede = true`; sem `data.distancia`.
- **R8** Trilha: além do evento da batida, o evento novo "batida aceita pela rede do escritório", no mesmo COMMIT,
  com o id da batida e o id e o nome da sede. Sem rede, sem IP.

### 4.3 Tela (`templates/ponto/index.html.twig`)

- **T1** Toque sem posição, **com internet**: em vez de abrir a tela vermelha direto, a tela envia a batida sem
  coordenada (o corpo de sempre, sem `latitude`, `longitude` e `precisaoGps`). Se o servidor aceitar, o resultado é o
  de sucesso de hoje. Se recusar por falta de posição (422 do R4), a tela vermelha de hoje, com o mesmo título, o
  mesmo detalhe e os mesmos botões.
- **T2** Toque sem posição, **sem internet**: a tela vermelha de hoje, direto. Nada vai para a fila sem posição.
- **T3** Permissão de localização negada, navegador sem geolocalização: valem T1 e T2 (o servidor decide pela rede).
- **T4** Nenhum elemento, texto ou cor nova na tela do toque (não há desenho). As outras respostas do servidor
  (alerta de intervalo, facial, envio repetido) seguem os caminhos de hoje.
- **T5** O atalho do cabeçalho (`presenca-ponto.js`) não muda nesta entrega.
- **T6** O toque do **trabalho externo** sem posição continua como hoje: a tela vermelha, direto, sem enviar (enviado
  sem coordenada, entraria como batida comum na sede, não como trabalho externo).
- **T7** A tela reconhece a recusa por falta de posição pela mensagem do servidor (`ponto_servidor.ponto.geo_obrigatoria`,
  traduzida na própria página), porque a resposta do R4 não ganha campo novo.
- **T8** Envio sem posição que fica **sem resposta** (a rede caiu no meio): não vai para a fila; a tela mostra o aviso
  de hoje ("sem confirmação" ou "sem rede"), nunca a tela vermelha, porque a batida pode ter entrado.
- **T9** O toque sem posição vai direto ao servidor, sem esperar uma leitura nova do GPS.

### 4.4 Selo no espelho

- **E1** O dia com batida `validada_pela_rede` mostra o selo **"Rede do escritório"** em
  `templates/ponto/_folha_table.html.twig`, com o mesmo componente e a mesma classe do selo de home office, e a dica
  "Batida aceita pela rede do escritório, sem leitura de GPS.". Textos em pt_BR e en no catálogo `ponto_folha`.
- **E2** O cálculo da folha não muda: é só um campo a mais por linha (`pelaRede`), como o `homeOffice`.
- **E3** A marca acompanha a batida onde a de home office acompanha: `MarcacaoDoPonto`, `BatidaAjustada`, o detalhe
  da trilha e o backup do escritório (`ColetorDoPonto`).
- **E4** (achado da revisão) O comprovante da batida aceita pela rede traz, no "Local do registro", o texto
  **"Rede do escritório"**, e não "Geolocalização não exigida": a cerca valia, e o texto vai selado no comprovante.
  O formato do comprovante não muda (o campo `local` já é texto livre); comprovantes antigos seguem conferindo.
- **R9** (comportamento fixado em teste) O pedido sem posição com `trabalhoExterno: true`, vindo da rede conhecida,
  entra como batida comum pela rede: a marca de trabalho externo e o motivo não são gravados. A tela não envia esse
  pedido (T6).
- **Risco aceito:** quem sai para a internet pelo IP do escritório (VPN, área de trabalho remota) bate sem GPS de
  qualquer lugar. É a premissa do caminho 1 (rede igual a presença); a conferência em 10 minutos (PR 3) reduz o risco.

### 4.5 Testes

- Integração: C1 a C4 (1 dia e 1 pessoa não basta; 2 dias basta; 2 pessoas basta; fora dos 14 dias não conta; sede
  encerrada não vale; rede de outro escritório não vale; duas sedes, vale a vista por último).
- Functional: sem posição com rede conhecida entra (sede, sem coordenada, marca, evento na trilha, resposta R7, sem
  recusa gravada, sem rede anotada); sem posição com rede vista 1 vez por 1 pessoa, IP privado, rede de outro
  escritório e fila sem internet respondem o 422 de hoje e gravam `sem_posicao`; com posição fora do raio vindo de
  rede conhecida continua 403; a falha na consulta responde o 422 de hoje.
- Unit: o serviço que decide (R2, R5), o campo `pelaRede` da folha.
- Tela: teste de JS no padrão dos que já existem para `ponto-batida.js` e para o `index.html.twig` (T1, T2).

## 5. PR 3: conferir o local depois e a marca "local divergente"

A batida aceita pela rede (§4) entra sem coordenada. Este PR confere o local **depois**: se o GPS do aparelho
responder em até **10 minutos**, a leitura vai ao servidor e fica registrada ao lado da batida. A batida nunca é
apagada nem alterada. Migration `Version20261208320000` (número do Coordenador).

### 5.1 O registro (`ponto_conferencia_de_local`, entidade `App\Ponto\Entity\ConferenciaDeLocal`)

- **F1** Uma linha por batida, no máximo (única em `registro_ponto_id`). Colunas: `id`, `tenant_id`,
  `registro_ponto_id`, `user_id`, `resultado` (`conferido` ou `divergente`, enum PHP com valor em texto),
  `latitude`, `longitude`, `precisao_gps`, `distancia_metros` (até a sede mais próxima), `sede_id` (a sede em que a
  leitura caiu, ou a mais próxima quando divergente), `lida_em` (hora do servidor na chegada).
- **F2** Só leitura depois de gravada (como `RedeDaSede`): sem setter, sem atualização.
- **F3** Sai junto com o escritório (`PurgarEscritorioUseCase`, antes de `registro_ponto`), entra na cobertura de
  `AuditavelCoberturaTest` como as outras tabelas do Ponto e no backup do escritório (`ColetorDoPonto`), ao lado da
  batida. O backup leva só o resultado (como a batida também não leva coordenada); a coordenada lida fica na tabela.

### 5.2 A rota (`POST /ponto/batida/{id}/conferencia`)

Corpo JSON: `latitude`, `longitude`, `precisaoGps`. Mesma proteção da rota da batida (login, escritório ativo, CSRF,
permissão de bater ponto). Regras em um UseCase (`ConferirLocalDaBatidaUseCase`), na ordem:

- **V1** A batida é da própria pessoa e do escritório atual. Senão, **404** (nunca 403: não revela que existe).
- **V2** A batida tem `validada_pela_rede`. Senão, **404**.
- **V3** A hora do servidor está em até **10 minutos** da hora da batida (`ConferenciaDeLocal::PRAZO_EM_MINUTOS`).
  Depois disso, **422** "O prazo para conferir o local desta batida terminou.".
- **V4** A batida ainda não tem conferência. Se tem, **409** "O local desta batida já foi conferido.".
- **V5** Coordenada ou precisão inválida (mesma validação da batida): **422**, sem registro.
- **V6** A leitura passa pela mesma `CercaDoPonto::avaliar`, com as sedes ativas do escritório:
  - dentro de alguma sede: grava `conferido`;
  - fora com certeza: grava `divergente`;
  - incerta: **não grava**; responde 200 com `resultado: "incerta"`, e a tela pode tentar de novo dentro do prazo.
- **V7** O registro e o evento da trilha vão na mesma transação. Dois pedidos ao mesmo tempo: a única do banco
  decide, e o segundo recebe o 409 de V4 (nunca erro 500).
- **V8** Trilha: eventos novos `LocalDaBatidaConferido` e `LocalDaBatidaDivergente` em `AcaoDaTrilhaDoPonto`, com o
  id da batida, o resultado, a sede e a distância. Sem IP e sem a rede. Textos em pt_BR e en.
- **V10** O servidor não limita quantas leituras `incerta` chegam nos 10 minutos (só a tela limita, K3). É aceito:
  `conferido` e `divergente` são finais, e a posição vem do navegador de qualquer forma (limite conhecido F17).
- **V9** Resposta de sucesso: `{success: true, data: {resultado}}`. A conferência não muda a batida, o NSR, o
  comprovante nem o cálculo da folha.

### 5.3 Tela (`templates/ponto/index.html.twig`)

- **K1** Depois da resposta de sucesso com `data.pelaRede`, a tela guarda o id da batida e a hora, e mantém a busca
  do GPS (`watchPosition`) por 10 minutos.
- **K1b** (achados da revisão) Com a pessoa parada o `watchPosition` pode não avisar de novo: a tela também pede uma
  posição nova a cada 30 segundos, até o prazo. Cada batida tem a conferência dela: duas batidas pela rede em menos
  de 10 minutos são conferidas as duas.
- **K2** A primeira leitura que chegar nesse prazo é enviada à rota, sem ação da pessoa e sem mudar a tela.
- **K3** Resposta `incerta`: a tela pode enviar uma leitura posterior, no máximo **3 envios** por batida. Resposta
  `conferido`, `divergente`, 404, 409 ou 422: para de tentar.
- **K4** Falha de rede no envio: conta como uma das 3 tentativas; nada vai para a fila sem internet.
- **K5** Nenhuma tela ou aviso novo para quem bate o ponto (não há desenho): a conferência é silenciosa.
- **K6** A resposta da batida aceita pela rede traz o id (`data.id`). As outras respostas da batida não mudam.
- **K7** O envio sai pelo módulo `PontoBatida` (`enviarConferenciaDoLocal`), com o prazo de envio: a tela não tem
  `fetch` próprio. Entre um envio e outro a tela espera 30 segundos, para não gastar os 3 envios com leituras iguais.

### 5.4 Selo no espelho

- **G1** O dia com batida de conferência `divergente` mostra o selo **"Local divergente"** em
  `templates/ponto/_folha_table.html.twig`, com o mesmo componente e a mesma classe do selo de home office, ícone
  `bi-geo-alt`, e a dica "A localização lida depois da batida ficou fora da área da sede.". Textos em pt_BR e en.
- **G2** O selo aparece onde o de home office aparece (espelho da pessoa e visão do gestor), sem mudar o cálculo.
- **G3** `conferido` não ganha selo: o dia segue só com "Rede do escritório".
- **G4** A consulta do espelho não ganha consulta por linha (sem N+1): a marca vem junto com as batidas do período.

### 5.5 Testes

- Unit: a regra do prazo (10 min exatos entra, 10 min e 1 s não) e o UseCase (V1 a V6) com repositórios do
  domínio mockados.
- Integração: a única por batida (V7) e a purga do escritório (F3).
- Functional: dentro (conferido, evento, sem selo), fora (divergente, evento, selo no espelho com combinador de
  filho direto), incerta (200, sem registro, nova tentativa aceita), fora do prazo, segunda tentativa (409), batida
  de outra pessoa (404), batida de outro escritório (404), batida que não foi pela rede (404), coordenada inválida,
  sem CSRF.
- Tela: teste do texto do script (K1 a K4), como o `BatidaSemPosicaoPelaRedeJsTest`.
