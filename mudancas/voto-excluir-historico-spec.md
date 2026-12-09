---
tipo: interno
---
## Changelog
- Spec `docs/specs/voto-excluir-historico-0912.md` (bloco 5 do desenho "18 - Voto - VS 09.12.26", risco ALTO): "Excluir histórico da assembleia" para a comissão, com todas as votações encerradas. Apaga opções e contadores, votos nominais, participações, unidades e ocorrências; deixa a casca (assembleia, pautas, equipe) com `historico_excluido_em` e `historico_excluido_por_nome`; grava `voto_exclh` no `audit_log` com o selo de integridade (SHA-256 de uma fotografia canônica), sem dado de votante. "Apagar votação" continua. Só a spec, sem código.

## Para o cliente
- Ficou definido como vai funcionar a próxima função do BlueJus Voto, que vai permitir à comissão apagar os dados de uma assembleia já encerrada e guardar só o registro de que ela existiu.
