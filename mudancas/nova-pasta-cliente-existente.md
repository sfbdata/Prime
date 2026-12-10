---
tipo: novidade
---
## Changelog
- Nova Pasta (desenho 03 VS 09.12.26): a lista do próprio desenho substitui a sugestão do navegador. Mostra os
  cadastros do escritório (documento parcial, pastas, última pasta, campos a completar, selo de nome repetido) e,
  abaixo, os nomes que só existem como texto nas pastas.
- Escolher um cadastro abre o painel do cliente: pastas dele, qualificação do cadastro (com o documento parcial) e o
  que falta preencher. Para salvar, a pessoa digita os 3 últimos dígitos do CPF/CNPJ; quem confere é o servidor
  (`POST /expediente/nova-pasta/clientes/{id}/conferir`, limite `nova_pasta_conferencia`: 10 tentativas a cada
  15 minutos por pessoa), e o `pasta_new` confere de novo antes de ligar o cliente à pasta.
- Novas rotas `GET /expediente/nova-pasta/clientes/{id}` e o campo opcional `cliente_id` no `pasta_new`. Sem cliente
  escolhido, a Nova Pasta continua como antes. A busca deixa de fora o cliente que a pessoa não pode ver.
- Terceiro passo do "cliente único pelo CPF/CNPJ". Cadastrar cliente novo pelo documento vem no próximo passo.

## Para o cliente
- Ao abrir uma pasta, você escolhe o cliente numa lista com os que já estão cadastrados. A qualificação dele vem
  pronta para a pasta nova, e o sistema mostra o que ainda falta preencher.
- Para garantir que é a mesma pessoa, o sistema pede os 3 últimos dígitos do CPF ou CNPJ antes de salvar. O
  documento completo nunca aparece na tela.
