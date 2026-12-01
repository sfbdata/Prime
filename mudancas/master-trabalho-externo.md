---
tipo: alteracao
---
## Changelog
- Painel do Master: nova seção "Trabalho Externo" (`#sec=te`, depois de "Recompensas") com as configurações globais da Central: visibilidade da aba (e motivo da suspensão), disponibilidade da Central e "aceitar só rascunhos", permissões da Equipe do Master, privacidade para contas externas e, com a aba de vagas ativa, alertas de vagas, mensagens motivacionais, tempo padrão, divulgação máxima e candidatos enviados, com o link "Ver exemplo de mensagem", que abre o exemplo na tela do módulo (pedido de 01/12, M1.2).
- Cada mudança grava na hora, pelo mesmo endpoint `trabalho_externo_configuracao` (só Master), e o estado é lido das rotas JSON do módulo. Sem tabela nem migration.
- Tela do Trabalho Externo: o menu do Master perdeu as configurações (modais "Equipe e privacidade" e "Ofertas, avisos e mensagens", visibilidade, Central e alertas de vagas). Ficam "Campanha por e-mail" e "Copiar link da aba", e um link "Configurações no painel do Master" leva à nova seção. O JS e o CSS que ficaram sem uso saíram.

## Para o cliente
- No Painel do Master, as chaves que ligam e desligam funções do Trabalho Externo passaram para a nova seção "Trabalho Externo". Quem decide quem vê a aba, se a Central recebe pedidos, o que a equipe pode fazer e o que os externos enxergam agora faz tudo num lugar só, sem entrar na tela do módulo. Nenhuma opção foi retirada: elas só mudaram de lugar.
