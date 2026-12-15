---
tipo: novidade
---
## Changelog
- Configurações > Integrações: com o vínculo ativo, novo bloco "Documentos da pasta enviados ao FinBlue" com as chaves "Contrato de honorários" e "Documento de identificação do cliente" (desligadas por padrão) e a escolha entre Referência e Cópia, só para o usuário primário. Cada mudança entra no histórico da integração. Vínculo novo volta as chaves para desligado e o modo para Referência.
- Pasta > Documentos: quando o nome do arquivo parece contrato de honorários ou documento de identificação, mas a categoria marcada é outra, a linha pergunta "Enviar ao FinBlue?" com Sim e Não, para quem pode editar a pasta e só com a chave daquele tipo ligada. Sem resposta, o documento não sai. O Sim pode ser desfeito no menu do documento, em "Não enviar mais ao FinBlue". A resposta aparece na linha do tempo da pasta. Vínculo novo apaga as respostas.
- API do FinBlue: rotas novas, só de leitura, para a lista de documentos, os ids disponíveis e o arquivo. Sai só o documento com categoria Contrato de honorários ou Identificação, ou com o Sim do escritório, da chave ligada. Pasta com cadeado, em segredo de justiça ou excluída e documento na lixeira nunca saem. A regra é conferida de novo em cada leitura do arquivo, e cada leitura entra na auditoria do escritório. O FinBlue passa a mostrar os documentos quando a versão dele for atualizada.

## Para o cliente
- Agora o escritório vinculado ao FinBlue escolhe quais documentos da pasta o financeiro recebe: o contrato de honorários e o documento de identificação do cliente. Fica em Configurações, Integrações. Os dois vêm desligados, e só o usuário primário do escritório liga ou desliga. Também dá para escolher se o FinBlue só guarda o atalho do arquivo (Referência) ou uma cópia própria (Cópia). Ao vincular o escritório a um FinBlue de novo, tudo volta a vir desligado.
- Na aba Documentos da pasta, quando um arquivo parece ser um desses documentos, mas está marcado com outra categoria, o BlueJus pergunta "Enviar ao FinBlue?". Só vai se alguém do escritório responder Sim. Respondeu Não, a pergunta não volta. Se o Sim foi engano, abra o menu do documento e escolha "Não enviar mais ao FinBlue".
- Pasta com cadeado ou em segredo de justiça e documento na lixeira ficam sempre de fora. Os documentos aparecem no FinBlue quando a versão dele for atualizada.
