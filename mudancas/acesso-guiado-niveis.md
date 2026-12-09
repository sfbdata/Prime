---
tipo: novidade
---
## Changelog
- Acesso guiado em 3 níveis (desenho bj-guia-v3.js de 09/12/26): estado em `guia.estado` com progresso por nível (`base`, `av`, `pro` por fase: fim, passo, vezes), tratamento (`trat`) e sessão para retomar; mesclagem profunda no `GravarEstadoDoGuiaUseCase`; o formato antigo `{fim}` continua aceito.
- Janela de escolha dos níveis (Conhecer o sistema, Simulação de atendimento, Domínio por módulo) com selos CONCLUÍDO, PAROU NO nº e NÃO VISTO.
- Entradas novas: capelo na barra do topo, item "Acesso guiado" no menu do perfil e botão "Abrir acesso guiado" em Configurações.
- Nível base: passos 1, 4, 16 e 17 com os textos do desenho, tratamento Dr./Dra.; "Ver depois" guarda o passo e "Repetir" no último passo.

## Para o cliente
- O Acesso guiado agora tem três caminhos: conhecer o sistema, uma simulação de atendimento e um treinamento por módulo. Cada um fica guardado no ponto em que você parou.
- Abra pelo capelo na barra azul do topo, pelo item Acesso guiado no menu do seu perfil ou em Configurações.
- O guia chama você pelo nome, com Dr. ou Dra., e "Ver depois" retoma do mesmo passo.
