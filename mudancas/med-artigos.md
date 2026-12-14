---
tipo: novidade
---
## Changelog
- Master Med, aba Artigos e conteúdo (spec `docs/specs/master-med.md`, regra 15): uma linha por artigo de conta viva, do mais novo ao mais antigo, com título, autor, data, análise da conferência de publicidade médica e situação (Publicado, Bloqueado ou Em conferência). Rascunho fica guardado e não aparece. Busca na própria aba por título, autor ou médico e contador no nome da aba.
- O botão "Liberar ou bloquear" abre uma janela com o título do artigo e só as ações que cabem na situação. Bloquear pede o motivo de uma lista fixa; liberar um artigo "A revisar" ou "Não conforme" avisa antes e é permitido. O botão só PEDE ao Med (ordens `artigo.liberar` e `artigo.bloquear`, ligadas ao artigo); a situação só muda quando o Med confirmar, e a resposta atrasada de um pedido antigo não muda nada. Um pedido por artigo de cada vez, com trava.
- Fatos `artigo.enviado` e `artigo.atualizado` com o retrato completo (fato mais antigo é descartado) e seção `artigos` na conferência diária: cria, corrige e remove, com a trava de remoções demais e os números no registro. A correção grava só o nome do campo. O texto do artigo nunca vem para o Prime.
- Auditoria: a trilha mostra "Liberação de artigo" e "Bloqueio de artigo" (pedida, confirmada, recusada, sem resposta), sem o título do artigo.
- Uma tabela nova (`med_artigo`, uma migration). Textos novos em pt_BR e en.

## Para o cliente
- No painel do Master Med, a aba Artigos e conteúdo agora lista os artigos que os médicos publicam nos próprios sites, com a análise automática de publicidade médica (conforme, a revisar ou não conforme). Dá para pedir ao Med que libere ou bloqueie um artigo, informando o motivo quando for bloquear, e o artigo só muda quando o Med confirmar.
