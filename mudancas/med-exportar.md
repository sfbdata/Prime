---
tipo: novidade
---
## Changelog
- Master Med, três saídas novas no servidor (spec `docs/specs/master-med.md`, PR 10, sem migration): o "Relatório" do topo (`/master/med/relatorio`, página própria que abre em outra aba e chama a impressão sozinha, A4 paisagem), o "Exportar CSV" do rodapé de Contas (`/master/med/contas.csv`) e o ícone "Exportar os dados desta conta (portabilidade)" de cada linha (`/master/med/contas/{id}/dados.csv`). Todas GET, com a mesma guarda das ações do painel (Master do BlueJus ou Master Med), `Cache-Control: private, no-store` e `nosniff`. Sempre todas as contas vivas, sem depender do filtro da tela; conta que não existe ou não está viva dá 404. O Relatório usa uma CSP restrita (script só do próprio domínio, nada inline).
- CSV em UTF-8 com BOM e `;`, com a célula protegida contra fórmula de planilha (a mesma regra do Comercial, agora em `Shared/Formato/CelulaDeCsv`; o método antigo delega e o comportamento não muda). Rótulos e valores em pt_BR e en. Nunca e-mail, telefone, dado de paciente nem conteúdo clínico.
- Cada exportação grava uma linha no `audit_log`, sem escritório, com autor, rota e data (`med_export`, `med_lista`, `med_relat`; sem nome, CRM nem valor exportado). Se o registro falha, a exportação não sai. A trilha de Auditoria do Master Med e a trilha geral do `/master` mostram as três ações com texto legível.
- A leitura das contas vivas (contas, inscrições, totais e armazenamento) saiu do painel para o `LeitorDasContasDoPainel`, que o painel e as três saídas dividem: o painel mostra o mesmo de antes e as saídas fazem o mesmo número de consultas com 1 ou com 30 contas. Simular, Nova conta e Ajustar limite seguem desligados.
- O ícone de exportar e os botões Relatório e Exportar CSV passam a ser links com o mesmo visual dos botões. Textos novos em pt_BR e en.

## Para o cliente
- No painel do Master Med, agora dá para imprimir o relatório com a lista de médicos, baixar essa lista em planilha e baixar os dados cadastrais de uma conta em particular, para quando o médico pedir os dados dele. Cada vez que alguém faz isso, o sistema anota quem fez e quando, na aba de segurança e auditoria. Nada de dado de paciente sai nesses arquivos.
