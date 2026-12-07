---
tipo: alteracao
---
## Changelog
- Ponto, cerca da batida no servidor (`CercaDoPonto`): o teto da precisão do GPS que conta a favor de quem está perto da borda do raio passa de 50 m para 250 m (`TETO_DA_PRECISAO_METROS`). A batida com o círculo da precisão encostando no raio (distância menos precisão até o raio) é aceita normalmente, sem aviso, com a precisão até 250 m. Acima de 250 m continua a recusa 422 "GPS impreciso"; quem está com certeza fora (distância menos precisão além do raio) continua com a recusa 403 "fora do raio". Os textos e os códigos das recusas, o trabalho externo e a tela não mudam (spec `docs/specs/ponto-cerca-gps-incerto.md`, reabre a decisão de 11/09/2026).
- Trilha de auditoria do Ponto: ação nova `batida_aceita_pela_margem` ("Batida aceita pela margem do GPS"), gravada na mesma transação da batida quando ela só entrou por causa da precisão (`PosicaoNaCerca::aceitaPelaMargem()`), com o id da batida, a sede, a distância, o raio e a precisão em metros arredondados. Batida de trabalho externo, home office ou com a geolocalização desligada não gera o evento. Rótulo e texto do detalhe no catálogo `ponto_servidor` (pt_BR e en). Sem migration.

## Para o cliente
- No Ponto, quem está dentro do raio da sede, mas com o sinal do GPS do celular fraco, consegue registrar a batida sem receber a mensagem de erro do GPS. A batida só é recusada quando o sistema tem certeza de que a pessoa está fora do raio, ou quando o sinal está muito ruim (precisão acima de 250 m).
- Na aba Auditoria do Ponto, a batida que entrou graças à margem do GPS aparece também como "Batida aceita pela margem do GPS", com a sede, a distância, o raio e a precisão da leitura.
