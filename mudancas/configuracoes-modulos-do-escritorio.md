---
tipo: novidade
---
## Changelog
- Configurações: seção "Módulos do escritório" com um interruptor por módulo (Demandas, Minhas Metas, Push Processual, Assinatura, Agenda, Trabalho Externo, Ponto Eletrônico, Voto, Cálculo, Service Desk, Cobranças, Kanban e BlueJus IA), só os que o escritório tem. Vale para o escritório inteiro; altera o usuário primário ou o Master (rota `POST /perfil/configuracoes/modulos`); os outros veem a lista travada. Tabela nova `modulo_do_escritorio` (migration `Version20261202130000`), com quem alterou e quando, no registro de auditoria. O módulo desligado some do menu lateral e da barra do topo e a rota dele responde 403 (`BloqueioDeModuloDesligado`); rotas públicas e o Master passam. Com a BlueJus IA desligada, a conversa com a IA sai da lista da Central e as rotas `central_ia_*` também fecham. "Restaurar padrão" do primário religa todos.

## Para o cliente
- Em Configurações (menu do seu perfil), o usuário primário do escritório agora pode desativar os módulos que o escritório não usa, como Agenda ou Cálculo. O módulo desativado some do menu de cima e do menu lateral de todos do escritório, e os dados dele continuam guardados: ao ativar de novo, tudo volta. As outras pessoas do escritório veem quais módulos estão ativos, sem poder mudar. "Restaurar padrão" ativa todos de novo.
