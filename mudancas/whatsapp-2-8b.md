---
tipo: novidade
---
## Changelog
- WhatsApp pela API oficial, PR 2.8b (spec whatsapp-api-oficial-1812, B12; spec mcp-remoto-oauth 6.10; desenho 22, lista `mcpL`): ferramenta `exportar_registro` no conector de I.A. Gera o registro da conversa em PDF com selo e código de validação pelo mesmo `ExportarConversaDoWhatsappUseCase` do "Exportar" da central (registro, nota "Registro exportado" na conversa e trilha). Exige `mcp:escrita`; notas internas só com `com_notas` verdadeiro. A resposta traz o código, o endereço público de validação e o endereço para baixar no BlueJus, nunca o PDF. Limite de 20 registros por minuto por pessoa, no mesmo limitador das respostas da central.
- As travas de toda ferramenta do WhatsApp valem: chave `whatsapp` do Master, módulo `whatsapp`, escritório liberado, Master de fora recusado (B5), B4 sem o passe do primário e conversa ligada a pasta em segredo recusada.
- `vincular_pasta` fica para depois do painel Dados do contato (2.4b), que traz o caso de uso de vincular a conversa à pasta.

## Para o cliente
- O app de I.A. conectado ao BlueJus (Claude e outros) agora gera, a seu pedido, o registro de uma conversa do WhatsApp com selo e código de validação, pronto para juntar à pasta. O documento fica no BlueJus, com o mesmo código que aparece na conversa; as notas internas da equipe só entram se você pedir.
