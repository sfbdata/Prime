---
tipo: novidade
---
## Changelog
- Configurações > Integrações: com o vínculo ativo, novo bloco "Documentos da pasta enviados ao FinBlue" com as chaves "Contrato de honorários" e "Documento de identificação do cliente" (desligadas por padrão) e a escolha entre Referência e Cópia, só para o usuário primário. Cada mudança entra no histórico da integração. Vínculo novo volta as chaves para desligado e o modo para Referência. Os documentos só aparecem no FinBlue quando a parte de lá entrar no ar.
- API do FinBlue: rotas novas, só de leitura, para a lista de documentos, os ids disponíveis e o arquivo. Sai só o documento com categoria Contrato de honorários ou Identificação, da chave ligada. Pasta com cadeado, em segredo de justiça ou excluída e documento na lixeira nunca saem. A regra é conferida de novo em cada leitura do arquivo, e cada leitura entra na auditoria do escritório.

## Para o cliente
- Nas Configurações, em Integrações, você já pode escolher quais documentos da pasta o FinBlue vai receber: o contrato de honorários e o documento de identificação do cliente. Os dois vêm desligados, e só o usuário primário do escritório liga ou desliga. Também dá para escolher se o FinBlue só guarda o atalho do arquivo (Referência) ou uma cópia própria (Cópia). Por enquanto, fica guardada a sua escolha: os documentos só vão aparecer no FinBlue quando a parte de lá entrar no ar. Pasta com cadeado ou em segredo de justiça e documento na lixeira ficam sempre de fora. Ao vincular o escritório a um FinBlue de novo, tudo volta a vir desligado.
