---
tipo: novidade
---
## Changelog
- Edição do colaborador (`tenant/edit_user_role`) no desenho 20 (pedido M8.2, spec editar-colaborador-desenho-20): botão "Colaboradores" no topo, cabeçalho com avatar, nome (lápis "Alterar nome" no próprio cabeçalho), e-mail · código, selo do perfil e "Ativo"; abas do desenho (mesmos ids e `?tab=`); Perfil e Senha, Dados Pessoais e Acessos Específicos com os componentes do desenho; desligamento confirmado dentro da página, com o substituto de antes; salvar por aba (D1).
- Abas de ponto (Jornada, Home Office, Batidas, Justificativas, Horas pagas) na pele do desenho, sem mudar regra nem dado enviado ao servidor (CSS `colaborador-ponto.css`); dias da semana em botões; corrige a carga do bloco que aparecia como "8:00/dia/dia".
- "Conceder acesso a uma pasta" na aba Acessos (D5): busca por número, cliente ou ação e permissões Ver, Editar e Excluir; mesma permissão e mesma gravação da aprovação de pedido de acesso (`AcessoDoColaboradorController`, `ConcederAcessoAPastaUseCase`).
- Desligado (etapa 3): campo "Motivo" na confirmação do desligamento, gravado em `saida_da_equipe.motivo_texto` (migration `Version20261201170000`, aditiva); "Ver" na lista de desligados abre a ficha em leitura (`app_tenant_user_desligado`, todas as abas desabilitadas, aviso com o motivo); "Reativar colaborador" manda um convite novo com o perfil escolhido (`app_tenant_user_reativar`, mesmo caso de uso do convite). O ponto da ficha saiu de `TenantController::editUserRole` para `FolhaDoPontoNaFicha`, sem mudar regra.
- Título "Colaboradores" na barra do topo da lista e da edição.

## Para o cliente
- A tela de editar um colaborador ganhou o visual novo: o nome, o e-mail, o código e o perfil da pessoa ficam no alto, e as abas ficam logo abaixo. O nome se corrige pelo lápis ao lado dele. Cada aba continua com o seu próprio botão Salvar.
- Para tirar alguém do escritório, o botão "Remover do escritório" agora pede a confirmação na própria página, onde também se escolhe quem assume as tarefas da pessoa.
- Na aba Acessos, quem aprova pedidos de acesso pode dar acesso a uma pasta direto pela tela: basta buscar a pasta, marcar Ver, Editar ou Excluir e clicar em Conceder. Cada acesso da lista tem o botão Retirar.
- As abas de ponto (jornada, home office, batidas, justificativas e horas pagas) ficaram com o mesmo visual, e tudo continua funcionando como antes.
- Ao desligar alguém, dá para escrever o motivo (por exemplo, "pedido de desligamento"). O motivo aparece depois na ficha da pessoa.
- Na lista de colaboradores, cada pessoa desligada tem o botão "Ver": ele abre a ficha dela só para consulta, com o aviso de que foi desligada e o motivo. O histórico de ponto, justificativas e horas pagas continua lá; o que foi apagado na saída (perfil, código, cargo, acessos, jornada) aparece em branco.
- Para trazer a pessoa de volta, use "Reativar colaborador" na ficha dela: o sistema manda um convite novo para o e-mail dela, com o perfil que você escolher. Ela volta à equipe quando aceitar o convite, sem os acessos específicos de antes.
- A barra do topo mostra "Colaboradores" nessas telas.
