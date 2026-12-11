---
tipo: novidade
---
## Changelog
- Master Med, conferência diária (spec `docs/specs/master-med.md` 7.2(a) e 7.3 "Retrato"): comando `app:master-med:conferir`, na agenda às 4h40. Lê do Med, por página e assinado (GET da seção 7.0, mensagem nova por pedido), o retrato de contas, usuários, inscrições, consumo, chamados, artigos e indicações, e corrige o espelho a favor do Med, numa transação única.
- O retrato passa pela mesma lista fechada da API 1: campo proibido ou desconhecido, formato errado, tipo trocado, item repetido ou cursor repetido abandonam a conferência inteira, sem aplicar nada, com registro de segurança (sem valor de campo). Med fora do ar ou status diferente de 200: a conferência falha e o espelho fica como estava.
- Cada correção fica em `med_correcao_da_conferencia` com a seção, o registro e o nome do campo (nunca o valor); conta ou usuário que o Med não tem mais sai do espelho. Trava: se a conferência for remover mais de max(3, 5%) das contas ou max(10, 5%) dos usuários, é abandonada (`remocoes_demais`) e as contagens vão ao canal `audit`.
- Proteções: fato mais novo que a leitura não é desfeito; limites da conta pelo mês mais recente do consumo; toda chamada com tempo máximo e sem redirecionamento, resposta até 4 MiB, até 400 páginas por seção, 20 000 itens, 96 MiB de memória a mais na leitura (nunca acima de 75% do `memory_limit`) e 10 minutos para ler o retrato inteiro (`prazo_esgotado`). Erro inesperado marca a conferência como falhou e o comando sai com erro (aviso do agendador); conferência que ficou `rodando` por mais de uma hora (processo que caiu) vira falhou com `processo_interrompido` na execução seguinte.
- Conferências com mais de 180 dias são apagadas pelo próprio comando. Sem o Med configurado, o comando só faz a limpeza e não grava conferência. Sem migration.

## Para o cliente
- Todo dia de madrugada o BlueJus confere com o Med BlueJus as contas, os usuários e o consumo do painel do Master Med, e corrige o que estiver diferente, guardando o registro de cada correção. Se o Med mandar algum dado fora da lista combinada, a conferência do dia é descartada inteira e o painel continua com os dados da última conferência boa.
