---
tipo: novidade
---
## Changelog
- Painel do Master, Financeiro: nova sub-aba "Tela Contribuição" com um interruptor por bloco da página Contribua (campanha, convênio, perguntas, quem somos, espaço, Indique e ganhe, sugestões, apoio e suporte), pela rota `master_recurso_alternar` (pedido de 01/12, M1).
- Catálogo de recursos: 8 chaves novas `ctb-*` no grupo "Tela Contribuição" (também aparecem na aba Telas e recursos). Nascem ligadas, sem migration.
- Página Contribua: bloco desligado some para o usuário e o Master o vê marcado em vermelho (`bj-recurso-off`). A chave "Só Master" do Indique e ganhe saiu da página e vive só no painel do Master.
- O link "Configurar campanha (Master)" da janela da campanha abre o painel do Master em Financeiro > Campanhas (antes levava a uma âncora da página Contribua que não existe mais).

## Para o cliente
- No Painel do Master, em Financeiro, a nova aba "Tela Contribuição" liga e desliga cada bloco da página Contribua. O bloco desligado some para os escritórios; o Master continua vendo, marcado em vermelho.
- A chave do "Indique e ganhe" saiu da página Contribua e agora fica nessa mesma aba do Painel do Master.
