---
tipo: novidade
---
## Changelog
- Edição do colaborador (`tenant/edit_user_role`) no desenho 20 (pedido M8.2, spec editar-colaborador-desenho-20): botão "Colaboradores" no topo, cabeçalho com avatar, nome (lápis "Alterar nome" no próprio cabeçalho), e-mail · código, selo do perfil e "Ativo"; abas do desenho (mesmos ids e `?tab=`); Perfil e Senha, Dados Pessoais e Acessos Específicos com os componentes do desenho; desligamento confirmado dentro da página, com o substituto de antes; salvar por aba (D1).
- Abas de ponto (Jornada, Home Office, Batidas, Justificativas, Horas pagas) na pele do desenho, sem mudar regra nem dado enviado ao servidor (CSS `colaborador-ponto.css`); dias da semana em botões; corrige a carga do bloco que aparecia como "8:00/dia/dia".
- "Conceder acesso a uma pasta" na aba Acessos (D5): busca por número, cliente ou ação e permissões Ver, Editar e Excluir; mesma permissão e mesma gravação da aprovação de pedido de acesso (`AcessoDoColaboradorController`, `ConcederAcessoAPastaUseCase`).

## Para o cliente
- A tela de editar um colaborador ganhou o visual novo: o nome, o e-mail, o código e o perfil da pessoa ficam no alto, e as abas ficam logo abaixo. O nome se corrige pelo lápis ao lado dele. Cada aba continua com o seu próprio botão Salvar.
- Para tirar alguém do escritório, o botão "Remover do escritório" agora pede a confirmação na própria página, onde também se escolhe quem assume as tarefas da pessoa.
- Na aba Acessos, quem aprova pedidos de acesso pode dar acesso a uma pasta direto pela tela: basta buscar a pasta, marcar Ver, Editar ou Excluir e clicar em Conceder. Cada acesso da lista tem o botão Retirar.
- As abas de ponto (jornada, home office, batidas, justificativas e horas pagas) ficaram com o mesmo visual, e tudo continua funcionando como antes.
