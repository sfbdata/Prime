---
tipo: novidade
---
## Changelog
- Verificação em duas etapas por código enviado ao e-mail, como segunda forma além do aplicativo autenticador (coluna `user.dois_fatores_metodo`, migration Version20261218100000).
- O código por e-mail vale 10 minutos, serve uma vez e só para a finalidade pedida (entrada, ativação ou confirmação); fica guardado como resumo HMAC na sessão.
- Limites de envio: espera de 60 segundos para reenviar, 3 envios por entrada, 5 por hora e 10 por dia por usuário; erros de código seguem a mesma janela de tentativas do aplicativo.
- O Master continua só com o aplicativo autenticador; os códigos de recuperação valem para as duas formas.

## Para o cliente
- Agora dá para ligar a verificação em duas etapas recebendo o código no e-mail, sem instalar aplicativo. Em Configurações, SEGURANÇA DA ENTRADA, escolha "Código por e-mail" ao ativar.
- Na entrada, depois da senha (ou do Google), o BlueJus envia um código de seis dígitos ao seu e-mail. Se não chegar, use "Reenviar código".
- O aplicativo autenticador continua disponível e é a opção mais segura. Os códigos de recuperação servem nas duas formas.
