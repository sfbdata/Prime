---
tipo: novidade
---
## Changelog
- Nova Pasta (desenho 03 VS 09.12.26, D4 a D7): a lista ganha a última linha "Cadastrar “NOME” como cliente novo", que
  abre o painel do cliente novo com o campo CPF OU CNPJ (máscara e dígitos conferidos na hora), o aviso de documento
  já cadastrado com a caixa "É a mesma pessoa" e o texto fixo sobre o documento como chave.
- Nova rota `GET /expediente/nova-pasta/documento?d=`: diz se o documento é válido e se já existe no escritório
  (nome e pastas só para quem vê o cliente; nunca devolve o documento).
- `pasta_new` aceita `cliente_documento` e `cliente_mesma`: cria o cliente (PF ou PJ) com o nome e o documento na
  mesma transação da pasta, ou liga ao cadastro que já existe quando a pessoa confirma que é a mesma. O servidor
  confere os dígitos e o duplicado de novo; cadastro simultâneo do mesmo documento é recusado sem criar a pasta.
- Quarto passo do "cliente único pelo CPF/CNPJ". Sem os campos novos, a Nova Pasta continua como antes.

## Para o cliente
- Ao abrir uma pasta para um cliente que ainda não está no sistema, você informa o CPF ou CNPJ e o cadastro nasce
  junto com a pasta, já com o documento como identificação.
- Se o documento já pertence a um cliente cadastrado, o sistema avisa e você pode usar o cadastro que já existe,
  sem duplicar o cliente.
