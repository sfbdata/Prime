---
tipo: correcao
---
## Changelog
- Facial do Ponto no modo conferir: antes da prévia e da câmera, a tela aplica a mesma cerca do toque (`externoAntesDaCamera`). Fora do raio, com o trabalho externo liberado no escritório, a janela do trabalho externo abre primeiro; o "Registrar" dela devolve o tipo e o motivo à facial (`continuarComExterno`), que segue para a prévia do alerta (uma vez) e a câmera (uma vez). A batida sai num toque só, externa, com o rosto e a confirmação do alerta. Cancelar a janela não abre a câmera. Dentro do raio, sem posição, em home office ou sem o trabalho externo, nada muda; o servidor continua conferindo tudo.

## Para o cliente
- Na facial obrigatória, quem está fora do escritório e precisa registrar como trabalho externo agora informa o local primeiro e faz o teste do rosto uma vez só. Antes, a câmera podia abrir duas vezes e o aviso de horário aparecer duas vezes na mesma batida.
- O mesmo vale para o botão "Registrar com reconhecimento facial" quando a facial é opcional: fora do escritório, a pessoa informa o local do trabalho externo e o ponto sai com o rosto conferido.
