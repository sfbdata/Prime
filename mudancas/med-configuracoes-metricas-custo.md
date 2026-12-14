---
tipo: novidade
---
## Changelog
- Master Med, aba Métricas (spec `docs/specs/master-med.md`, seção 4): uma linha por conta viva com visitas dos últimos 30 dias, conversão (contatos sobre visitas, uma casa decimal), as duas origens que mais trazem visita e o selo "Sem rastreio sensível". Conta sem visita registrada mostra "-". Nada clínico e nada sobre o visitante.
- Novo fato `site.visitas_do_dia` no espelho (`MedSiteDoDia`, tabela `med_site_do_dia`): um retrato por conta, dia e origem; fato mais antigo é descartado, o mais novo substitui. Qualquer outro tipo `site.*` segue sem espelho.
- Master Med, aba Configurações: formulário de verdade (POST `/master/med/configuracoes`, CSRF, só quem administra o Med). Domínio, modelo, armazenamento, usuários por conta, agenda e as duas travas. Cada salvamento vira uma linha no histórico (`med_configuracao`), sem alteração quando nada mudou, auditado e visível na trilha de Segurança e auditoria. Sem linha salva, os campos mostram o padrão sugerido.
- Envio ao Med (`EnvioDaConfiguracaoAoMed`) pronto e desligado por padrão: a ordem `configuracao.definir` entra na lista fechada, com as chaves propostas pelo BlueJus, que o PR do Med precisa confirmar.
- Financeiro: custo do mês vem dos lançamentos de Custos na nova categoria "Med BlueJus"; resultado é o custo com sinal negativo. Essa categoria fica fora de todos os números e do quadro por categoria da tela de Custos (só aparece na lista, marcada "soma só no Med").
- Uma migration (duas tabelas novas). Textos novos em pt_BR e en.

## Para o cliente
- No painel do Master Med, a aba Métricas mostra quantas visitas cada site de médico recebeu nos últimos 30 dias e quantas viraram contato. A aba Configurações agora salva de verdade as regras gerais dos sites (domínio, espaço, número de usuários e agenda), guarda o histórico de quem mudou o quê e mostra isso na aba de auditoria. Por enquanto essas regras ficam guardadas no BlueJus, aguardando o Med. O custo do Med passa a ser lançado em Custos e aparece no Financeiro do painel, sem misturar com os custos do BlueJus.
