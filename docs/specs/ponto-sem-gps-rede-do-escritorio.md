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
