---
tipo: alteracao
---
## Changelog
- Expediente (lista): linhas da tabela com mais respiro (16px nas colunas de texto, 12px em Prioridade, Marcadores e Situação, 10px em Responsável); o modo compacto não muda.
- Expediente (lista): botão de republicar na célula do número menor (22x22) e com o hover azul do desenho; contador com cantos de 4px.
- Expediente (lista): marcador da linha como botão de fundo transparente com ícone da pasta na cor do marcador e seta para trocar; sem marcador, a etiqueta ganha a seta.
- Expediente (lista): coluna "Réu" passa a se chamar "Réu/Parte" (tabela, menu de colunas e CSV), com as dicas "Réu ou parte contrária do cliente · clique para ordenar" e "Réus/Partes: A · B" (pt_BR e en).
- Expediente (barra): botão "Recebidas" sempre cinza, sem o verde de pendência; o número de pendentes fica vermelho de cantos 4px; hover azul sem aumentar o botão.
- Expediente (menu da linha): selo do "Quem colabora" com cantos de 4px.
- Expediente (lista): a prioridade de cada pasta é um botão na própria linha, com menu de 3 opções (Normal, Alta, Urgente) que grava sem recarregar a página; sem permissão de editar a pasta, aparece só o texto, sem seta.
- Expediente (menus): o X de fechar dos menus Situação, Prioridade e Marcador e o da janela Nova Pasta ganham fundo mais claro e borda fina.
- Expediente (responsável): o menu de responsável, no filtro e na linha, passa a ter o cabeçalho claro, com busca de 34px, X de 30px e hover azul; vale só no Expediente, com par no tema escuro.
- Expediente (título): título de 37px com o ícone da pasta de 36px e 30px de recuo no topo; botão "Lixeira" com medidas e hover próprios e a dica "Pastas com itens na lixeira que você pode restaurar" (pt_BR e en).
- Expediente (Lixeira): janela de 720px com cabeçalho azul, nota e linhas separadas por divisor; "Restaurar tudo" com contorno azul e "Excluir de vez tudo" em vermelho cheio; a confirmação de excluir de vez agora aparece na própria linha, com Cancelar e Excluir de vez, e chama o servidor como antes; estado vazio com ícone e "A lixeira está vazia."; o resultado das ações vai para o rodapé, em verde. Tema escuro com os pares.
- Minhas Demandas: sem mudança. As regras novas valem só no Expediente.
- Expediente (menu de prioridade): cores legíveis no tema escuro, teclado com Home e End, foco devolvido ao botão e aviso de erro se a sessão tiver expirado.

## Para o cliente
- Na lista de pastas do Expediente, as linhas ficaram um pouco mais espaçadas e fáceis de ler.
- O botão de compartilhar pasta, ao lado do número, ficou menor e muda de cor quando você passa o mouse.
- O marcador de cada pasta agora aparece mais limpo, com a pasta colorida e uma seta que indica que dá para trocar o marcador.
- A coluna "Réu" agora se chama "Réu/Parte", porque a pasta pode ter outra parte que não é réu. O nome vale também na planilha exportada.
- O botão "Recebidas" fica sempre cinza; quando há convites esperando, só o número vermelho avisa.
- Dá para mudar a prioridade da pasta direto na lista do Expediente: clique na prioridade, escolha Normal, Alta ou Urgente e pronto, sem abrir a pasta. Quem só pode ver a pasta continua vendo a prioridade, mas sem poder mudar.
- A Lixeira do Expediente ficou mais clara: cada pasta aparece numa linha, "Excluir de vez" pede a confirmação ali mesmo, na linha, e o resultado aparece embaixo, ao lado do botão Fechar. Nada deixou de funcionar.
- O título "Expediente" e o botão "Lixeira" ficaram do tamanho do desenho novo, e o botão agora explica que mostra as pastas com itens que você pode restaurar.
- Os menus do Expediente (situação, prioridade, marcador e responsável) e a janela de nova pasta ficaram mais parecidos com o desenho novo: botão de fechar mais visível e, no responsável, um topo claro com a busca.
- A tela Minhas Demandas continua exatamente como era.
- O menu de prioridade ficou legível no tema escuro, funciona melhor pelo teclado e avisa se a sua sessão expirou em vez de fingir que salvou.
