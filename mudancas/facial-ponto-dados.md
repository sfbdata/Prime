---
tipo: interno
---
## Changelog
- Reconhecimento facial do Ponto (M19.1, PR 2): tabela `ponto_cadastro_facial` (migration `Version20261201200000`), uma linha por pessoa e escritório, com a decisão da janela "Cadastro facial" (autorizado ou recusado, versão do texto, quando, IP e navegador), o template do rosto cifrado (BYTEA, nunca a foto) e os contadores de tentativa. Regras no banco: a situação é uma das duas e a recusa nunca guarda template.
- A função `ponto-facial` entra no catálogo do Master ("Ponto: reconhecimento facial") e nasce desligada para todos (linha em `recurso_estado` com `ativo = false`), com a camada Escritório nas Configurações do ponto.
- Cofre do template (`App\Ponto\Facial\CofreDoTemplateFacial`): XChaCha20-Poly1305 com a chave própria `PONTO_FACIAL_CHAVE` (64 hexadecimais), cabeçalho com versão e o escritório e a pessoa nos dados associados. Sem a chave, o cadastro facial fica indisponível. O `app:conferir-segredos` passa a conferir a chave (vazia é só aviso).
- Rotas JSON da própria pessoa: `POST /ponto/facial/autorizar`, `/ponto/facial/recusar` e `/ponto/facial/excluir`, com os eventos "Facial autorizada", "Facial não autorizada" e "Cadastro facial excluído" na trilha do Ponto, sem dado biométrico. `POST /ponto/configuracoes/facial` grava as opções do escritório (facial obrigatória, guardar foto, meses da foto) só no audit_log.
- O cadastro facial sai junto no desligamento da pessoa do escritório e na purga do escritório.

## Para o cliente
- Seguimos preparando o ponto com reconhecimento facial feito pelo próprio BlueJus. Agora o sistema já sabe guardar, de forma cifrada, a autorização de cada pessoa e os números que descrevem o rosto (nunca a foto). Cada pessoa poderá autorizar, recusar ou apagar o próprio cadastro, e o cadastro é apagado quando a pessoa sai do escritório. A opção ainda não aparece nas telas; ela chega nas próximas versões.
