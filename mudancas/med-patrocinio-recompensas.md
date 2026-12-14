---
tipo: novidade
---
## Changelog
- Master Med, aba Patrocínio e publicidade (spec `docs/specs/master-med.md`, regra 17): uma linha por patrocínio, com patrocinador, segmento, peça, período, contas (todas ou por UF), valor mensal e selo Encerrado, No ar ou Programado. Busca na própria aba e contador no nome da aba. "Novo patrocínio" abre uma janela e cadastra o patrocínio desligado, sem avisar o Med. O botão de ligar e desligar só PEDE ao Med (ordens `patrocinio.publicar` e `patrocinio.pausar`, ligadas ao patrocínio); ele só entra ou sai do ar quando o Med confirmar, e a resposta atrasada de um pedido antigo não muda nada.
- Receita do mês: o indicador "Receita mensal" da Visão geral, a "Receita de patrocínio" do Financeiro e o rodapé da aba somam o valor mensal dos patrocínios no ar que tocam o mês corrente, com o mês escrito na tela.
- Visão geral: novo alerta A5 para patrocínio no ar que termina em até 15 dias.
- Recompensas automáticas das indicações: a tarefa do worker pede ao Med (`recompensa.conceder`, pelo "Sistema") a recompensa de cada conta ativa ou em teste: destaque na vitrine na 1ª indicação convertida, fila prioritária na 3ª e identidade visual revisada na 5ª. Uma concessão por conta e recompensa (índice único e trava); pedido recusado não repete; sem resposta repete até 5 pedidos. A aba Indicações mostra o prêmio só nessas posições, com "aguardando o Med" até a confirmação.
- Auditoria: a trilha mostra patrocínio cadastrado, ligado, desligado e recompensa pedida pelo Sistema.
- Duas tabelas novas (`med_patrocinio` e `med_recompensa_concedida`, uma migration). Textos novos em pt_BR e en.

## Para o cliente
- No painel do Master Med, a aba Patrocínio e publicidade agora lista os patrocinadores que aparecem nos sites dos médicos: quem paga, qual peça, em que período, para quais contas e quanto por mês. Dá para cadastrar um patrocínio novo e pedir para ligar ou desligar, e o Med confirma depois. A receita do mês e o aviso de patrocínio que está acabando aparecem na Visão geral e no Financeiro. Quando um médico indica outros e eles criam conta, o sistema pede ao Med as recompensas dele sozinho, e a aba Indicações mostra quais já foram confirmadas.
