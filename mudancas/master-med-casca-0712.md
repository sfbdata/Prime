---
tipo: novidade
---
## Changelog
- Master: a central do Med (`/master/med`) ganha a casca do desenho 21: título, botões "Perfis" e "Relatório", o aviso fixo de que o painel mostra só metadados, as 17 abas (em faixa e, em tela estreita, em lista suspensa; a aba aberta vai no endereço `#sec=chave`), os 8 indicadores da Visão geral em zero, "Crescimento" e "Precisa da sua atenção" vazios, e em cada aba o cartão com título, subtítulo, os textos fixos de regra (CFM, LGPD, travas do patrocínio) e o estado vazio. Nenhum dado de exemplo. As ações que dependem dos dados do Med (Nova conta, Exportar CSV, Salvar configurações, Nova campanha, Novo aviso, Novo patrocínio, Relatório, buscas e filtros) ficam desativadas até o Med enviar os dados. A troca de aba é do `public/js/master/med-painel.js`, sem script inline e sem gravar nada no navegador. O cartão provisório do PR anterior ("Nenhum dado do Med BlueJus chegou a este painel.") saiu, substituído pelas abas.
- Menu de cima: item "MASTER MED" no fim da barra, só para quem abre a central do Med (`RegraDosMasters::podeAdministrarOMed`, pela função Twig nova `pode_administrar_o_med()`); aceso com `aria-current="page"` na própria central. Para os demais usuários o menu não muda.
- Painel do Master: botão "Master Med" no cabeçalho, ao lado do "Voltar", que abre a central do Med em outra aba.

## Para o cliente
- O Master do Med BlueJus ganha a sua central com todas as seções do painel: visão geral, contas dos médicos, usuários e CRMs, planos, financeiro, desempenho dos sites, auditoria, configurações, comercial, indicações, chamados, recompensas, notificações, métricas, artigos, revisão de CRM e patrocínio. Por enquanto cada seção aparece vazia e os botões ficam desligados: eles passam a funcionar quando o Med BlueJus começar a enviar os dados. A central abre pelo novo item "Master Med" no menu de cima (só para quem administra o Med) e por um botão no Painel do Master.
