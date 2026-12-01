---
tipo: novidade
---
## Changelog
- Painel do Master, seção "Financeiro": nova sub-aba "Service Desk", entre "Custos e infraestrutura" e "Campanhas" (pedido de 01/12, M10.3).
- Quatro números no alto: "Faturado no mês", "A receber", "Valor médio" e "Serviços oferecidos". Vêm do dado real do Service Desk: atendimento pago é o débito de um chamado no saldo pré-pago (estornado quando o chamado foi reembolsado); "a receber" são as recargas de saldo ainda não confirmadas.
- "Cobrança do Service Desk": cinco chaves (Cobrar o Service Desk, Pedir o aceite do cliente antes de cobrar, Cartão de crédito, Pix, Saldo pré-pago), gravadas na configuração global. "Cobrar" nasce desligada, porque hoje o Service Desk não cobra; as outras nascem ligadas. Por enquanto as chaves só ficam guardadas: passam a valer quando a cobrança do Service Desk existir.
- "Serviços e valores": lista dos serviços que podem ser contratados, com nome, valor em reais, "cobrado por" (chamado, hora, serviço fechado ou mês) e oferta, editáveis na própria linha, mais "Novo serviço" e excluir. Começa com os 5 serviços de exemplo do desenho. Valor acima de R$ 100.000,00, negativo ou inválido é recusado e o campo volta ao valor anterior.
- "Atendimentos cobrados": os 50 mais recentes (data, conta, serviço, forma, valor e situação), com filtro por situação. Os botões "Marcar como pago" e "Estornar" ficam para quando a cobrança passar pela integração bancária.
- Rotas novas (só Master, CSRF): `GET /master/service-desk`, `POST /master/service-desk/cobranca/{chave}`, `POST /master/service-desk/servicos`, `POST /master/service-desk/servicos/{id}` e `/servicos/{id}/excluir`. Tabela nova `service_desk_servico` (migration `Version20261201180000`, aditiva). As mudanças entram na Trilha de Auditoria da plataforma.

## Para o cliente
- O Master ganhou um lugar para preparar a assistência paga do Service Desk: escolher as formas de pagamento, montar a lista de serviços com preços e acompanhar o que foi cobrado. O Service Desk dos escritórios continua sem custo até o Master ligar a cobrança, e essa tela é só do Master.
