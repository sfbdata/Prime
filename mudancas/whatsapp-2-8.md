---
tipo: novidade
---
## Changelog
- WhatsApp pela API oficial, PR 2.8 (ferramentas do conector MCP, spec `docs/specs/whatsapp-api-oficial-1812.md` §8 linha 2.8 e §10 B12; `docs/specs/mcp-remoto-oauth.md` §6.10): sete ferramentas novas no catálogo fechado do conector, todas na aba e na chave `whatsapp`.
- Leitura: `ler_conversas` (lista com os filtros da central), `ler_conversa` (histórico com notas internas e anexos só por nome, tipo e tamanho), `buscar_mensagens` (texto, contato pelo nome, arquivo ou período), `resumir_atendimento` (dados do atendimento atual para o cliente de I.A. resumir, sem chamar a I.A. do BlueJus) e `rascunhar_resposta` (confere o texto e a janela de 24 horas, sem gravar).
- Gravação, com o escopo `mcp:escrita`: `registrar_nota_interna` (grava direto pelo `EscreverNotaInternaUseCase`) e `enviar_mensagem` (sempre proposta; só o `confirmar_acao` põe a mensagem na fila, pelo `ResponderConversaUseCase`, depois de reconferir portão, alcance, responsável, guarda de envio e segredo).
- Guardas em toda chamada: chave `whatsapp` ligada, módulo `whatsapp`, escritório liberado pelo Master, nunca o Master sem vínculo (B5), conversa no alcance da pessoa (B4; pelo conector o primário vê como colaborador, regra 6.3). Conversa ligada a pasta em segredo sai das listas e da busca e é recusada por id. Do contato sai só o primeiro nome; o telefone nunca sai. Textos mascarados pela `ProtecaoDoTextoDoChat`. Sem migration.
- Ficam para o 2.8b: `exportar_registro` e `vincular_pasta`.

## Para o cliente
- Quem usa o BlueJus no Claude (o conector) vai poder ler e buscar as conversas do WhatsApp que já vê na central, pedir um resumo do atendimento, preparar uma resposta e registrar nota interna. Enviar mensagem ao cliente sempre pede uma confirmação antes. O telefone do contato e as conversas de pastas em segredo de justiça não saem pelo conector.
