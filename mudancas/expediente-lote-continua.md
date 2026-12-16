---
tipo: correcao
---
## Changelog
- Expediente, Importar em lote: recusa ou erro ao criar uma pasta (409, 422, 500) fica na linha dela e o lote continua com as demais. O lote só para com conexão caída, servidor fora do ar (502 em diante), sessão vencida, falta de permissão ou espaço esgotado, e as linhas não tentadas seguem à espera, sem marca de erro.
- Expediente, Importar em lote: tentar de novo depois de uma falha sem resposta certa não cria pasta em dobro. A tela manda `tentou_ha`, `nome_tentado` e `confirmadas`, e `PastaDaTentativaAnterior` devolve a pasta já criada pela mesma pessoa com os mesmos dados. A retomada segue do arquivo em que o envio parou; o arquivo que estava a caminho na queda não é reenviado e aparece na lista dos não anexados. Sem migration.
- Expediente, Nova Pasta: a pesquisa de cliente por nome filtra no banco (`ClienteRepository::idsPeloTrechoDoNome`, mesma normalização do `NomeNormalizado`) e carrega só os clientes mostrados, em vez de todos os do escritório. Acento, permissão, acesso restrito, cadeado e ordem dos resultados não mudam.

## Para o cliente
- Na importação de pastas em lote, se uma pasta der erro, as outras continuam sendo importadas. O motivo aparece na linha da pasta que não foi criada.
- Se a internet cair no meio da importação, o sistema para e avisa. Clique em "Importar" de novo para continuar de onde parou, sem criar pasta repetida.
- O arquivo que estava sendo enviado no momento da queda aparece no aviso final, para você conferir se ele chegou à pasta.
- Na Nova Pasta, a pesquisa de cliente pelo nome ficou mais rápida em escritórios com muitos clientes.
