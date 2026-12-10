---
tipo: novidade
---
## Changelog
- Nova rota `GET /expediente/nova-pasta/clientes?q=` (`BuscarClientesDaNovaPastaUseCase`): os cadastros do escritório
  pelo nome (sem acento, a partir de 2 letras, até 7), na ordem do desenho 03 VS 09.12.26, com o documento sem os
  4 últimos caracteres (`DocumentoParcial`), quantas pastas a pessoa vê, a última delas, quantos campos da
  qualificação faltam (`PendenciasDoCadastro::camposQueFaltam`) e o selo de nome repetido. À parte, os nomes que só
  existem como texto nas pastas (`PastaRepository::nomesSoEmTextoParecidos`). Respeita o cadeado e o acesso restrito.
- Segundo passo do "cliente único pelo CPF/CNPJ" da Nova Pasta. A tela ainda não usa a rota: entra no próximo passo.

## Para o cliente
- O sistema passou a saber listar, ao abrir uma pasta, os clientes já cadastrados com aquele nome, com quantas pastas
  cada um tem e o CPF ou CNPJ parcialmente escondido. A lista aparece na tela de Nova Pasta na próxima etapa.
