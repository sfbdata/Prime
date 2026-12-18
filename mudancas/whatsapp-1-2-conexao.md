---
tipo: novidade
---
## Changelog
- WhatsApp (API oficial da Meta), etapa 1.2, ainda atrás da chave do Master, que fica desligada: conexão do número pelo Embedded Signup. O código da Meta vira token, que é cifrado no `CofreDoWhatsapp`; os avisos da conta são assinados e o número é registrado com o PIN de duas etapas.
- Plano B no painel do Master: ligar, ligar de novo e desconectar o número de um escritório com o token colado. O Master vê só o estado, o número e os ids, nunca mensagens.
- Aba Conexão, só para o usuário primário: dados do número e do aceite, nome exibido (pedido à Meta), foto do perfil (enviada à Meta e lida na hora), horário de atendimento, mensagens automáticas com prévia das variáveis e desconectar com confirmação.
- Conferente de segredos passa a checar `META_APP_ID`, `META_APP_SECRET`, `META_CONFIG_ID` e `WHATSAPP_VERIFY_TOKEN`.

## Para o cliente
- O WhatsApp do BlueJus ganhou a parte de conexão do número: o escritório liga o próprio número oficial pela Meta, escolhe o horário de atendimento e escreve as mensagens de boas-vindas e de ausência. A função ainda não está liberada: chega primeiro ao escritório piloto.
