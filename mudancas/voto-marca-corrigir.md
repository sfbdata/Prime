---
tipo: alteracao
---
## Changelog
- Voto: a importação da lista de unidades (colar, XLSX/CSV ou tabela da tela) não descarta mais a linha com CPF ou e-mail inválido. A unidade entra na lista com a marca "Corrigir" (coluna nova `marca_corrigir` em `voto.assembleia_unidade`, migration `Version20261215130000`), guardando só o valor que veio na planilha, cortado. O valor inválido nunca vai para as colunas `cpf` e `email` (ficam nulas): não recebe link, não identifica o eleitor no portal e não sai em ata, lista, relatório, comprovante, log nem auditoria. Aptidão, peso, hash da lista e link não mudam. Sem unidade, fração inválida ou faltando e duplicada continuam recusadas. Primeira linha que parece o cabeçalho da planilha (e-mail sem "@", ponto nem dígito; CPF sem dígito) é recusada com o motivo "Parece o cabeçalho da planilha.". Com 5 ou mais linhas e mais da metade com CPF ou e-mail inválido (provável coluna trocada), a importação inteira é recusada sem gravar nada.
- Voto: a tela de unidades mostra a etiqueta "Corrigir" na linha (com o dado errado e o valor da planilha) e um aviso no alto com a quantidade e atalhos para as unidades. O "Editar" (antes da abertura) e a correção de contato (depois) abrem com o valor errado preenchido e apagam a marca quando o dado fica válido ou vazio; valor inválido continua recusado.
- Voto: antes de abrir a votação (janela Abrir votação das pautas e do telão, oferta depois de publicar e conferência da publicação), o sistema avisa "N unidades ainda precisam de correção"; o gestor pode abrir mesmo assim. A abertura programada não é bloqueada. Excluir o histórico apaga a marca junto com a unidade; duplicar a votação leva a marca do CPF.

## Para o cliente
- Ao importar a lista de unidades, a unidade com CPF ou e-mail digitado errado não some mais da lista: ela entra, vota pelo link normalmente e fica marcada com "Corrigir".
- Na tela de unidades, a unidade marcada mostra o que está errado e o que veio na planilha, e um aviso no alto diz quantas ainda precisam de correção, com atalhos para chegar a elas.
- Basta clicar em "Editar", conferir o dado (ele já aparece preenchido) e salvar; deixar o campo vazio também resolve, porque CPF e e-mail são opcionais. Isso vale antes e depois de a votação abrir.
- Antes de abrir a votação, o sistema avisa quantas unidades ainda precisam de correção. Você pode abrir mesmo assim.
- Se a planilha veio com as colunas fora de ordem (mais da metade das linhas com CPF ou e-mail inválido), o sistema não importa nada e pede para conferir a ordem das colunas. A linha de cabeçalho da planilha também não vira unidade.
- Se a unidade já votou e o CPF dela está marcado para corrigir, o CPF não pode ser trocado, mas deixar o campo vazio tira o aviso; a mensagem explica isso.
- O CPF ou o e-mail errado não recebe link, não serve para entrar no portal e não aparece na ata, na lista de presença, no relatório nem no comprovante.
