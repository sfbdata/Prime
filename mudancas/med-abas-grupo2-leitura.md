---
tipo: novidade
---
## Changelog
- Master Med, abas do grupo 2 só para leitura (spec `docs/specs/master-med.md` seção 4, regras 4 a 7, e seção 9): Planos e armazenamento, Financeiro, Desempenho dos sites e Segurança e auditoria passam a mostrar uma linha por conta viva (ou a trilha), com as tabelas do desenho 21 (`.gh`, `.gdes`, `.gaud`, barra `.bq`) e o modo cartão no celular. Sem conta viva e sem linha na trilha, cada aba continua como a casca.
- Planos: armazenamento usado (mês mais recente do consumo) de limite, com barra de percentual que para em 100; sem limite informado, só o usado e "sem limite informado". Usuários ativos da conta no espelho e "de N liberados" quando há limite. Modalidade e agenda, ou "não informado". "Ajustar limite de armazenamento" fica visível e desligada, com o motivo no title (o Med ainda não aceita a ordem).
- Financeiro: mensalidade R$ 0,00 (plano gratuito), custo e ajustes "-" (ainda sem fonte), consumo em GB e o selo "Em operação" ou "Sem custo" (conta suspensa). Os 4 números do topo seguem em zero.
- Desempenho: o Med ainda não mede, então as contas mostram "-" e o selo "Sem medição"; a suspensa mostra "fora do ar" e "Suspensa". Nunca "Saudável" nem "Observar".
- Auditoria: nova trilha de leitura (`MontadorDaTrilhaDeAuditoria`) montada do que o BlueJus guarda do Med, sem ler `audit_log` e sem decifrar o `dados` da ordem: pedidos ao Med e as respostas (confirmada, recusada com o motivo traduzido, sem resposta), conferências de CRM (uma linha por ato), contas criadas (inclusive as que saíram) e mensagens do Med recusadas (texto genérico). Janela de 12 meses, no máximo 1000 linhas e teto de 200 para as mensagens recusadas; busca no cliente por ação, conta, detalhe e responsável; contador da aba com o total de linhas.
- Sem migration, sem consulta por linha. Textos novos em pt_BR e en.

## Para o cliente
- No painel do Master Med, as abas Planos e armazenamento, Financeiro, Desempenho dos sites e Segurança e auditoria agora mostram os dados das contas dos médicos: quanto cada um usa de espaço e de usuários, o custo do plano (gratuito) e uma lista com tudo o que o Master pediu ao Med e o que o Med respondeu. Nesta etapa a tela só mostra: o ajuste de limite aparece desligado até o Med aceitar essa mudança, e a medição de desempenho dos sites aparece como "Sem medição" até o Med começar a medir.
