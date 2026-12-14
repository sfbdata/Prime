---
tipo: novidade
---
## Changelog
- Master Med, aba Chamados e orçamentos (spec `docs/specs/master-med.md`, regra 11): uma linha por chamado não concluído de conta viva, com tipo, abertura, esforço (horas e valor da hora) e valor do orçamento. Busca na própria aba e contador no nome da aba. "Lançar ou revisar orçamento" abre uma janela com horas e valor da hora e "Concluir chamado" pede confirmação; as duas ações só PEDEM ao Med (ordens `chamado.orcar` e `chamado.concluir`, ligadas ao chamado) e o chamado só muda quando o Med confirmar.
- Master Med, aba Indicações: quem indicou, indicado, data, prêmio (destaque na vitrine por 30 dias quando a conta é criada) e situação.
- Espelho: entram os fatos `chamado.aberto`, `chamado.atualizado`, `orcamento.respondido`, `indicacao.criada` e `indicacao.atualizada` (tabelas `med_chamado` e `med_indicacao`, uma migration). A conferência diária ganha as seções `chamados` e `indicacoes` (cria, corrige e remove, com a mesma trava de remoções demais), sem guardar o assunto nem o nome do indicado nas correções.
- Visão geral: novo alerta de chamado aguardando orçamento ou com orçamento enviado. Financeiro: "Ajustes aprovados" passa a somar os orçamentos aceitos no mês corrente, com o mês escrito na tela (pt_BR e en).
- Textos novos em pt_BR e en.

## Para o cliente
- No painel do Master Med, a aba Chamados e orçamentos agora mostra os pedidos de ajuste dos médicos: o que foi pedido, quando, quantas horas e quanto custa. Dali dá para lançar o orçamento ou concluir o chamado, e o Med confirma depois. A aba Indicações mostra quem indicou quem e se o convite já virou conta. O Financeiro passa a mostrar quanto foi aprovado em ajustes no mês, e a Visão geral avisa quando há chamado esperando orçamento.
