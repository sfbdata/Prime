---
tipo: novidade
---
## Changelog
- Voto (desenho "18 - Voto - VS 09.12.26", decisões 08/12 "Voto lote 3"): o menu da linha da aba Acompanhar ganha "Documento de auditoria" (`voto_assembleia_documento_auditoria`, GET `/voto/assembleias/{id}/relatorio/pautas/{pauta}/auditoria.pdf`). Versão enxuta, só com dado que existe: nome, identificação, faixa horária (hora cheia) e comprovante BJV de quem votou, mais o código BJA do documento (HMAC da pauta e das fichas). Sem IP, aparelho, localização nem imagens; nunca opção, contador ou voto nominal.
- Só quem vê a relação de votantes (comissão, auditoria e administração): 403 para os demais e o item some do menu; 404 fora do escritório, em rascunho, arquivada, cenário sem lista ou pauta de outra assembleia; pauta que espera a mesa volta ao Acompanhar com o aviso. Cada emissão grava `voto_audoc` no `audit_log`, só com ids.
- O texto da aba Acompanhar volta a ser o inteiro do desenho, agora que Lista nominal e Documento de auditoria existem.

## Para o cliente
- No BlueJus Voto, em Acompanhar, as opções de cada votação incluem "Documento de auditoria": um PDF com quem votou, a faixa de horário e o código do comprovante de cada um. Nunca mostra em quem a pessoa votou.
- Só a comissão, a auditoria e a administração do escritório baixam o documento, e cada emissão fica registrada.
