---
tipo: alteracao
---
## Changelog
- Cliente: nova coluna `cliente.documento` com o CPF ou o CNPJ sem máscara (CNPJ com letras em maiúsculas),
  preenchida pela migration `Version20261210100000` e mantida pelo `setCpf`/`setCnpj`.
- Índice único `uniq_cliente_tenant_documento` (escritório + documento, só quando há documento): o banco
  passa a recusar um segundo cliente com o mesmo CPF ou CNPJ no mesmo escritório, mesmo com outra máscara.
- A checagem de "já cadastrado" (validação do cadastro, busca por CPF/CNPJ e inclusão de cliente pela pasta)
  compara pelo documento sem máscara. Primeiro passo do "cliente único pelo CPF/CNPJ" da Nova Pasta.

## Para o cliente
- Cada CPF ou CNPJ agora pode ter um só cadastro de cliente no escritório. Se alguém tentar cadastrar de
  novo o mesmo documento, escrito com ou sem pontos e traço, o sistema avisa que ele já está cadastrado.
