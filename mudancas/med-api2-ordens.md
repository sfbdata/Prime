---
tipo: novidade
---
## Changelog
- Master Med, API 2 (spec `docs/specs/master-med.md` 7.2 e 7.3): `PedirOrdemAoMedUseCase` grava a ordem do Master (`med_ordem`, estado pendente, prazo de 24 h) e a envia assinada ao Med em `POST {MED_API_URL}/api/bluejus/v1/ordens` (HMAC-SHA256 da seção 7.0, mensagem igual ao id da ordem, corpo idêntico em todo reenvio). Ainda sem tela: as abas que pedem ordens chegam nos próximos PRs.
- Lista fechada dos 15 tipos de ordem da tabela 7.3, com tipos estritos, tamanhos e teto de 8 KB; ordem inválida não grava nada. Os dados da ordem ficam cifrados na coluna (sodium secretbox, chave derivada do `kernel.secret`), nunca em log.
- Respostas: executada vira confirmada, recusada guarda o motivo, 422 recusa sem reenvio, 200 fora do formato fica entregue; 401, 413, 429, 5xx e falha de rede reenviam com espera crescente (1 min dobrando até 1 h, `Retry-After` no 429). Confirmação que chega pelo fato ou pela conferência fecha também a ordem expirada.
- Cadeia recorrente `CadeiasDoMasterMed` (a cada 60 s, transport `async`, trava `lock.med_ordens`): expira as vencidas e reenvia as pendentes, até 50 por volta e 60 s de envio; falha de uma ordem não para as outras.
- Ordem cuja conta saiu do espelho expira sem ser enviada (um aviso para uma conta nunca vira aviso para todas).
- Variáveis novas (vazias = nada é enviado): `MED_API_URL` (só `https://`; `http://` apenas em localhost), `MED_ORDENS_CHAVE_ID`, `MED_ORDENS_SEGREDO`. Documentadas em `.env`, `.env.test` e `.env.prod.example`. Sem migration.

## Para o cliente
- O BlueJus já sabe mandar ao Med BlueJus, com assinatura e dados cifrados, os pedidos do Master (suspender ou reativar conta, reter ou liberar site, responder chamado, publicar aviso), acompanhar a resposta e tentar de novo quando o Med não responde. Os botões que fazem esses pedidos chegam com as próximas abas do painel do Master Med.
