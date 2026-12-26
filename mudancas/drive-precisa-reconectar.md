---
tipo: correcao
---
## Changelog
- Google Drive: quando o Google recusa o token de um escritório na renovação, o `app:sync:reconciliar` não falha mais. Antes, um token morto fazia a tarefa sair com código 1 de hora em hora, com um alerta na Central do Master e um e-mail "Tarefa agendada falhou" a cada rodada (desde 23/12).
- A conexão fica "precisa reconectar" (`TenantDriveConexao::marcarPrecisaReconectar()`: inativa, sem apagar pasta-raiz nem reconhecimento) e sai das rodadas seguintes. Quem conectou o Drive (ou, se saiu do escritório, os administradores ativos) recebe um aviso único com o link da tela do Drive; o Master recebe um alerta único na Central (a falha da tarefa, com o escritório no comando). Reconectar a conta reativa a conexão com a mesma pasta-raiz; trocar só a pasta-raiz não a reativa.
- `GoogleDriveClientInterface::tokenRecusado()`: os laços do reconciliador contam a falha de cada item e seguem; é por aqui que a rodada sabe da recusa. Os outros escritórios continuam na mesma rodada.

## Para o cliente
- Quando o Google deixa de aceitar o acesso ao Drive do escritório, o envio das pastas para e quem conectou o Drive (ou os administradores do escritório) recebe um aviso para reconectar, com o link da tela do Drive. A tela mostra "Precisa reconectar" e o botão "Reconectar conta"; a pasta-raiz continua a mesma.
- A equipe BlueJus recebe um alerta só, em vez de um a cada hora.
