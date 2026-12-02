---
tipo: novidade
---
## Changelog
- Ponto (M19.1): coluna "Reconhecimento facial" na folha de ponto, por último, na tela (/ponto e ficha do colaborador), no PDF e no XLSX (coluna K). O dia mostra "Sim" (rosto conferido), "Não" (batida sem a facial com o evento "Facial não conferida") ou vazio (sem reconhecimento facial), com a legenda do vazio. Na tela, a dica traz o detalhe por batida; no PDF e no XLSX, "Não (Saída)" diz quais batidas.
- A batida guarda o resultado em `registro_ponto.facial_conferida` (migration `Version20261202150000`, sem backfill: as batidas antigas ficam vazias). O valor é decidido antes do INSERT, com a mesma regra do evento "Facial não conferida", e a batida ajustada leva o da original.
- O PDF: as colunas estreitas cederam a folga para a nova (a observação mantém a largura). Quando os nomes das batidas não cabem, saem as iniciais ("Não (E, S)"), explicadas na legenda. O valor entra inteiro nos dados assinados, e só no dia que o tem, então as folhas emitidas e os aceites de antes continuam conferindo.
- O XLSX: título, período, regime, empregado, observações, assinaturas e rodapé vão até a coluna K.
- O backup do ponto leva `facial_conferida` em cada batida.

## Para o cliente
- A folha de ponto ganhou a coluna "Reconhecimento facial": para cada dia, mostra "Sim" quando o rosto foi conferido, "Não" quando alguma batida foi registrada sem a conferência do rosto, e fica vazia quando o dia não teve reconhecimento facial. Aparece na tela, no PDF e na planilha.
