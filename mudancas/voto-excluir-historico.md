---
tipo: novidade
---
## Changelog
- Voto: "Excluir histórico da assembleia" no menu de três pontos (bloco 5 do desenho "18 - Voto - VS 09.12.26"; spec `docs/specs/voto-excluir-historico-0912.md`). Só quem edita, com a assembleia publicada, fora da simulação e todas as votações encerradas (apuradas ou canceladas); a janela exige escrever EXCLUIR. Numa transação, com as pautas travadas: apaga opções e contadores, votos nominais, participações, unidades e ocorrências; a casca (assembleia, pautas e equipe) fica com `historico_excluido_em` e `historico_excluido_por_nome` (migration `Version20261209210000`); o `audit_log` ganha `voto_exclh` com o selo de integridade (SHA-256 de uma fotografia canônica), os totais por pauta e as contagens, sem dado de votante. As fotos das candidaturas saem do armazenamento depois do COMMIT.
- Casca: cartão com a faixa "Histórico excluído em ... por ...", sem resultado, aptos nem votantes; fora de Votar, Acompanhar, Resultados e dos KPIs; as rotas que leem ou gravam o dado apagado respondem com o aviso (`BarreiraDoHistoricoExcluidoListener`, com a tabela "Rotas da casca"); o portal público e a conferência do código BJV tratam como não encontrada. "Apagar votação" continua.
- Master: a casca conta como votação, com a marca "histórico excluído", fora das contas de aptos, votantes, participação e quórum, na tela e no CSV.

## Para o cliente
- A comissão eleitoral agora pode excluir o histórico de uma assembleia já encerrada: as cédulas, os comprovantes, a lista de aptos, as ocorrências e o resultado são apagados para sempre. Fica guardado só o registro da exclusão, com quem fez, quando e um selo de integridade que prova o que existiu. Antes de excluir, gere a ata e o relatório.
