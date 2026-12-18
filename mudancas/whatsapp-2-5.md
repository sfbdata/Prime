---
tipo: interno
---
## Changelog
- WhatsApp pela API oficial, PR 2.5, só o back-end (spec `docs/specs/whatsapp-api-oficial-1812.md`, §8 linha 2.5 e §10 B8, B14, B15): guarda única de envio (`GuardaDeEnvioDoWhatsapp`), que só recusa contato bloqueado pelo escritório, texto livre fora da janela de 24 horas, modelo não aprovado e falta de cota diária da Meta. Consentimento não trava envio (B14) e descadastro não trava a conversa individual (B15).
- Modelos de mensagem: criar dentro do BlueJus (só o usuário primário; marketing ou utilidade; nome, idioma, texto com variáveis e exemplos conferidos antes de ir à Meta), editar, excluir, sincronizar com a Meta e atualizar a situação pelo aviso `message_template_status_update` do webhook.
- Envio de modelo numa conversa, também fora da janela, com a mensagem gravada antes da Meta e o resultado (enviada ou falha com frase simples) depois; bloquear e desbloquear o contato na Meta (só o primário, dentro da janela); registrar descadastramento, que só tira o contato do envio em massa. Tudo na trilha, sem o texto da mensagem.
- Tabela nova `whatsapp_modelo` e coluna `whatsapp_mensagem.modelo_id` (migration `Version20261218140000`), apagadas na purga do escritório.
- Inclui o contrato do envio de texto do PR 2.2 (commit escolhido do `whatsapp-2-2`).
- O modelo de mensagem do WhatsApp entra na auditoria (`Auditavel`), como a conexão: edição e situação dada pela Meta; os carimbos `situacaoDaMetaEm`, `sincronizadoEm` e `atualizadoEm` ficam de fora.
- A tabela `whatsapp_modelo` entra no backup do escritório (`dados/whatsapp.json`, chave `modelos`, só no backup do primário, como a conexão e a configuração): o texto do modelo é escrito pelo escritório no BlueJus (B8), e a sincronização com a Meta não o traz de volta se o número ou a conta mudar. Vão nome, idioma, categoria, situação, qualidade, corpo, exemplos, motivo da rejeição, quem criou e as datas; nunca o id da Meta nem os componentes como a Meta os devolve. O aviso de situação do modelo atualiza o modelo guardado e também entra na trilha da conta (PR 4.1).

## Para o cliente
- Preparação dos modelos de mensagem do WhatsApp: o sistema já sabe criar os modelos que a Meta aprova, enviar um modelo para retomar a conversa depois de 24 horas, bloquear um contato e registrar quem pediu para sair das mensagens em massa. As telas para usar isso chegam numa próxima versão.
- Os modelos de mensagem do WhatsApp entram no backup do escritório, com o texto e os exemplos, para não se perderem se o número ou a conta mudar.
