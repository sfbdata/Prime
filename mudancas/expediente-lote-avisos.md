---
tipo: novidade
---
## Changelog
- Expediente: a busca da lista também acha a pasta pelo código de origem da pasta importada em lote.
- Importar em lote: rota `expediente_importar_lote_conferir` que diz, por linha, quantas pastas o cliente já tem (pelo CPF/CNPJ de um cadastro visível, senão pelo nome sem acento) e se a mesma pasta de origem já foi importada (pelo código de origem). Só conta pasta que a pessoa vê pelo cadeado.

## Para o cliente
- Na busca do Expediente, o código de origem de uma pasta importada em lote agora também encontra a pasta.
- O Importar em lote passa a saber, antes de importar, se o cliente já tem pastas e se a mesma pasta de origem já entrou antes (os avisos aparecem na janela na próxima etapa).
