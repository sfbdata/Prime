---
tipo: novidade
---
## Changelog
- WhatsApp pela API oficial, PR 2.4b (spec `docs/specs/whatsapp-api-oficial-1812.md`): painel "Dados do contato" na central, no desenho "22 - WhatsApp - VS 17.12.26". Abre pelo nome no cabeçalho da conversa, por "Nomear contato" e pelo item "Dados do contato" dos três pontinhos.
- No painel: foto do contato (recortada no navegador e guardada como arquivo do escritório), edição de nome e telefone (a correção fica registrada na conversa como nota interna), observações internas, pasta vinculada e a grade de mídia e documentos da conversa.
- Pasta: vincular a conversa a uma pasta, registrar uma mensagem na pasta (cartão "WhatsApp" no registro da pasta) e guardar um arquivo da conversa nos documentos da pasta. Só aparece a pasta que a pessoa pode ver; registrar e guardar exigem poder movimentar a pasta (cadeado respeitado).
- Rotas JSON em `/whatsapp/central/conversas/{id}/painel/...` e `/whatsapp/central/painel/...`, com a visibilidade da B4 (404 igual para "não existe" e "não vê"), a guarda da B5, CSRF no header e a regra do responsável (conversa de outro responsável só para leitura). Cada alteração entra na trilha do WhatsApp, sem texto de mensagem nem de observação.

## Para o cliente
- Na central do WhatsApp, clique no nome do contato para ver os dados dele: dá para corrigir o nome e o telefone, pôr uma foto, escrever observações que o cliente não vê e ver todos os arquivos trocados na conversa.
- A conversa pode ser ligada a uma pasta do escritório. Depois disso, uma mensagem importante pode ser registrada na pasta e um arquivo recebido pode ser guardado direto nos documentos da pasta, sem baixar e enviar de novo.
