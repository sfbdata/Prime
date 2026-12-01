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
- Expediente (lista, telas estreitas): as colunas somem pela largura da própria tabela, não da janela: até 960px sai o Responsável, até 780px as Metas, até 620px a Ação (o Réu/Parte fica). Até 900px de janela a tabela tem 900px, rola de lado, o cabeçalho deixa de acompanhar a rolagem e o título e o corpo da página ficam com margens menores. Substitui os cortes de 19/10; as Demandas não mudam.
- Pasta (Documentos): confiança e contagens das sugestões com cantos de 4px; a faixa "Ganhe espaço" continua na tela durante a busca e a lista do "Revisar" abre com a entrada animada do desenho (respeita "reduzir movimento"); tamanhos na tela toda como no desenho ("380 KB" sem casa decimal a partir de 100, 1 casa abaixo); hover das linhas (#eef5fa) e dos itens da limpeza (#fffdf7) só dentro do explorador, com par no tema escuro; lápis do checklist com ícone de 12px; botão Revisar/Fechar com #a86200 (contraste 4,76:1).
- Pasta (Documentos): o "Atualizar" do painel de sugestões não recarrega mais a página: busca o painel refeito em `GET /pasta/{id}/documentos-sugeridos` (`pasta_documentos_sugeridos`, mesma permissão de ver a pasta; outro escritório dá 404) e troca só o painel, que continua aberto; o botão mostra "Atualizando…", não dispara duas vezes, o foco volta a ele e, em erro, o painel antigo fica com um aviso dentro dele (pt_BR e en).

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
- Em telas mais estreitas, a lista do Expediente esconde as colunas menos importantes só quando falta espaço de verdade: primeiro o Responsável, depois as Metas e por último a Ação. Em telas bem pequenas a tabela passa a rolar de lado em vez de espremer tudo, e as margens da página ficam menores para sobrar mais espaço.
- Na aba Documentos da pasta, o botão "Revisar" do aviso de espaço ficou um pouco mais escuro para ler melhor, e o aviso agora continua aparecendo quando você usa a busca.
- Os tamanhos dos arquivos ficaram mais limpos: "380 KB" em vez de "380,0 KB".
- Ao passar o mouse sobre um arquivo ou sobre um item do aviso de espaço, a cor de destaque ficou mais suave, como no desenho novo. As etiquetas de confiança das sugestões ficaram com cantos quadrados.
- Na aba Documentos da pasta, o botão "Atualizar" das sugestões de documentos agora refaz a análise ali mesmo, sem recarregar a página: o painel continua aberto, o que você estava vendo na aba não se perde e, se algo falhar, o painel anterior fica na tela com um aviso.
- Na aba Documentos da pasta, a lista de arquivos ganhou um destaque mais suave ao passar o mouse, os tamanhos aparecem mais curtos ("380 KB") e a faixa "Ganhe espaço" continua visível enquanto você busca.
- No painel de documentos sugeridos, o botão "Atualizar" refaz só o painel, sem recarregar a página inteira; se a "Organização sugerida" estava aberta, continua aberta.
