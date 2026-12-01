# Service Desk no Financeiro do Master

Pedido do Farlei de 01/12 (M10.3). Desenho: artefato "05 - Perfis 1.2 - VS 03.11.26", sub-aba `sd` do
Financeiro (marcação `finSd`, lógica `aba === 'sd'`). Risco BAIXO (dado da plataforma, só o Master vê).

## O que entra

1. **Sub-aba "Service Desk"** no Financeiro, entre "Custos e infraestrutura" e "Campanhas", como no `finAbas`.
2. **Cobrança do Service Desk**: as 5 chaves do desenho, gravadas em `configuracao_global`
   (`serviceDesk.cobrar`, `serviceDesk.pedirAceite`, `serviceDesk.cartao`, `serviceDesk.pix`, `serviceDesk.saldo`).
   Padrão quando nunca gravadas: "Cobrar" desligada (hoje o Service Desk não cobra; ligar é decisão do Master),
   as outras 4 ligadas, como no desenho.
3. **Serviços e valores**: tabela nova `service_desk_servico` (aprovada pelo Samuel): id, nome, valor_centavos,
   cobrado_por (chamado/hora/servico/mes), ofertado, ordem, alterado_em. A migration
   `Version20261201180000` cria a tabela com os 5 serviços de exemplo do desenho. Editar nome, valor, "cobrado
   por" e oferta na própria linha; "Novo serviço" e excluir.
4. **KPIs e "Atendimentos cobrados"**, lidos do dado real (`service_desk_movimento`), decisão do Coordenador de 01/12:
   - Atendimento pago = débito de chamado (`tipo = debito`), forma "Saldo pré-pago". Se há reembolso do mesmo
     chamado, a situação é "Estornado".
   - Aguardando pagamento = recarga de saldo ainda não confirmada (`tipo = credito`, `confirmado_em` nulo), com a
     forma da recarga (Pix ou cartão).
   - FATURADO NO MÊS = soma dos débitos pagos e não estornados do mês corrente; A RECEBER = soma das recargas
     pendentes; VALOR MÉDIO = faturado dividido pelos atendimentos pagos do mês; SERVIÇOS OFERECIDOS = "N de M".
   - Em produção hoje sai zero e a lista vazia (nenhum débito de chamado é gravado ainda), com o texto de vazio do
     desenho.
5. Toda mudança é auditada no escopo da plataforma. Rotas só para `ROLE_SUPER_ADMIN`, com CSRF.

## Desvios do desenho (decididos)

- O desenho guarda tudo no navegador (`localStorage`); aqui grava no servidor.
- "Cobrar" nasce desligada (o desenho nasce ligada), porque o sistema hoje não cobra o Service Desk.
- A nota "Dados de demonstração..." do desenho não entra: os dados são reais.

## Pendentes com nome

- **Botões "Marcar como pago" e "Estornar"** da lista: ficam fora até existir a cobrança do Service Desk pela
  integração bancária (decisão do Coordenador de 01/12).
- **Unificar ou aposentar `service_desk_preco`**: a tabela antiga (um preço global por tipo de chamado, sem tela
  nem rota) convive com a `service_desk_servico`. Decidir quando a cobrança por chamado for ligada.
- **As 5 chaves ainda não mudam nada fora do painel**: nenhum fluxo cobra o Service Desk hoje. Elas passam a valer
  quando a cobrança existir.
