---
tipo: novidade
---
## Changelog
- Master Med, aba Central de Notificações (spec `docs/specs/master-med.md`, regra 13): uma linha por aviso, do mais novo ao mais antigo, com o título (o texto inteiro aparece ao parar o mouse), o alvo ("Todas as contas"), a data de criação e a situação: "Enviada" quando o Med confirmou e "Programada" enquanto o pedido está aberto. Pedido recusado ou sem resposta do Med aparece na própria linha, com o motivo.
- O botão "Novo aviso" abre uma janela do painel com Título (até 80 caracteres), Texto (até 500, com quebra de linha) e "Some em" (data opcional, a partir de amanhã, vale até o fim do dia). O alvo é um texto fixo, "Todas as contas". A janela avisa que o aviso aparece no painel do médico, nunca chega ao paciente, não deve ter dado de paciente e não pode ser retirado depois de publicado. Fica desligado sem o Med conectado.
- Criar o aviso grava o aviso e PEDE ao Med que o publique (ordem `aviso.publicar`, sem conta), no mesmo salvamento. O aviso só vira "Enviada" quando o Med confirma essa ordem, pela resposta na hora ou pelo fato `ordem.confirmada`; a resposta de outro pedido não muda nada. O servidor confere tamanhos (depois de tirar os espaços das pontas), UTF-8, caracteres de controle e a data, e recusa o mesmo título e texto pedidos nos últimos 5 minutos ou ainda esperando o Med; o que o Med recusou não conta (duplo clique ou recarregar a página não criam dois avisos).
- O alvo por questionário (contas com questionário incompleto, do desenho) fica de fora: o Med ainda manda o questionário sempre vazio, então hoje só existe "Todas as contas". Entra quando o Med mandar o dado.
- Auditoria: a trilha mostra "Aviso criado" (com o responsável, "Todas as contas" e o título) e a resposta do Med (confirmado, recusado ou sem resposta). O texto do aviso não vai para a trilha nem para o log.
- Uma tabela nova (`med_aviso`, uma migration). Textos novos em pt_BR e en.

## Para o cliente
- No painel do Master Med, a Central de Notificações agora permite criar avisos que aparecem dentro do painel de todos os médicos. O aviso só aparece para o médico depois que o Med confirmar o envio, nunca chega ao paciente e, depois de publicado, não pode ser retirado.
