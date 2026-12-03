---
tipo: novidade
---
## Changelog
- Ponto (M19.1, PR 5): Configurações globais do Master ganham o grupo "Reconhecimento facial do Ponto", com a similaridade mínima do rosto (0,363 a 0,700; padrão 0,363) e os quadros capturados pela câmera (10 a 12; padrão 12). Os valores ficam na `ConfiguracaoGlobal`, sem migration; a conferência da batida usa o limiar gravado e a câmera segue o número de quadros, que vem com o desafio.
- Quadro da taxa de falha da facial por escritório e por pessoa, só com nomes e contadores (`GET /master/ponto-facial`), e "Zerar e medir de novo" (`POST /master/ponto-facial/zerar`), com a linha `fac_zerar` no `audit_log`. Só o Master.
- A descrição da chave "Ponto: reconhecimento facial" em Telas e recursos diz o limite da conferência. A chave continua desligada.

## Para o cliente
- No Painel do Master, em Configurações globais, dá para ajustar o quanto o rosto da batida precisa se parecer com o do cadastro e quantas imagens a câmera captura, e acompanhar a taxa de falha do reconhecimento facial do ponto por escritório e por pessoa, com um botão para zerar e medir de novo.
