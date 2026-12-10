---
tipo: novidade
---
## Changelog
- Importar em lote (desenho 03 VS 09.12.26, L1 e L2): o nome de cada pasta do computador é lido como no desenho
  (CPF/CNPJ com dígito conferido, processo CNJ, código de origem, complemento) e a linha mostra os chips. O
  complemento vira a ação da pasta.
- `expediente_importar_lote_pasta` aceita `documento`: liga a pasta ao cliente que já existe (se a pessoa o vê) ou
  cria o cadastro com nome e documento, como a Nova Pasta. Documento de cliente que a pessoa não vê: a pasta nasce
  sem cliente e a linha avisa. Cadastro simultâneo do mesmo documento: a linha avisa e o lote continua.
- Seletor "Cada pasta nova vem de:" (nível da pasta do cliente), depois da pergunta "Criar N pastas / 1 pasta só",
  que continua. A mensagem do fim conta as pastas que nasceram ligadas a um cliente que existia.
- Quinto passo do "cliente único pelo CPF/CNPJ". Código de origem e processo ainda não são guardados na pasta.

## Para o cliente
- Ao importar pastas do computador, o sistema reconhece o CPF ou CNPJ escrito no nome da pasta e já liga cada pasta
  ao cliente certo, ou cadastra o cliente novo com o documento.
- Dá para escolher em que nível das subpastas está o cliente, quando a pasta escolhida tem várias camadas.
