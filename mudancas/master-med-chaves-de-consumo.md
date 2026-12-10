---
tipo: interno
---
## Changelog
- Spec do Master Med (`docs/specs/master-med.md`): fecha as chaves de `consumo.do_mes` e `site.visitas_do_dia`,
  que o Med passou a enviar (M3, med-bluejus #56); o retrato `consumo` deixa de ser vazio. O armazenamento usado não
  conta os PDFs gerados e aparece como aproximado. Saem da lista `conta.excluida` (a exclusão já chega em
  `conta.atualizada`) e `site.desempenho_do_dia` (volta quando o Med medir o desempenho do site).
