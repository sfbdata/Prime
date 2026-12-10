---
tipo: interno
---
## Changelog
- Master Med, P1: nove tabelas globais (sem escritório) em `App\MasterMed` que guardam o espelho do Med no Prime
  (`med_conta`, `med_usuario`, `med_inscricao`, `med_consumo_do_mes`, `med_fato_recebido`, `med_ordem` (auditável),
  `med_integracao`, `med_conferencia_diaria`, `med_correcao_da_conferencia`), com entidades, repositórios e uma
  migration (`Version20261210110000`). Só persistência: sem rota, tela, API nem cifra (a cifra de `med_ordem.dados`
  e a limpeza por prazo vêm nos próximos passos).

## Para o cliente
- O sistema ganhou o lugar onde o painel do Master Med vai guardar um resumo das contas de médicos, para a equipe do BlueJus acompanhar o Med. Só números e dados profissionais ficam nessa base. Os dados do seu escritório, dos seus clientes e dos pacientes não entram.
