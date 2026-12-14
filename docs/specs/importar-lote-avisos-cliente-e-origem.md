# Avisos no "Importar em lote": cliente existente e pasta de origem já importada

Pedido do Farlei (M7 e M8, 11/12/2026), desenho "03 - EXPEDIENTE - VS 09.12.26" (`achaCli`, `jaVeio`, `marcL`, `avisos`).
Risco MÉDIO (leitura de cliente e de pasta com cadeado e escopo). Sem migration.

## O que a pessoa vê (por linha do lote, antes de importar)

1. Etiqueta verde `cliente já tem N pasta(s): 1360, 1355, 1349` (até 3 NUPs), cor `#1e7b45`, fundo `#e9f6ee`.
2. Aviso âmbar na linha: `Esta mesma pasta de origem já foi importada antes, na pasta 1366. Importar de novo cria uma
   segunda pasta.` A pessoa decide e pode desmarcar a linha.

## Regras

- **Cliente por documento:** a linha trouxe CPF/CNPJ válido de um cadastro que a pessoa vê (mesma regra do
  `DocumentoDaNovaPasta`): conta as pastas ligadas a esse cadastro.
- **Cliente por nome:** sem documento, ou documento sem cadastro visível: conta as pastas cujo nome do cliente é igual ao
  da linha, sem acento, sem caixa e sem espaço nas pontas (`UNACCENT(LOWER(TRIM(nome_cliente)))`).
- **Pasta de origem:** pasta com o mesmo `codigo_origem` (sem caixa). Vale a mais recente. O desenho casa pelo nome bruto
  da pasta de origem; o sistema guarda só o código, então o casamento é pelo código (decisão do Coordenador).
- **Cadeado e escopo:** só contam pastas que a pessoa vê (`soAsVisiveis`: cadeado e acesso restrito), do escritório
  dela, sem as excluídas. Pasta escondida não aparece nem no número nem na contagem.
- **Sem etiqueta** quando a contagem dá 0.
- A conferência só informa: não muda a criação da pasta (a rota `expediente_importar_lote_pasta` segue igual).
- **Pasta sem número** conta nos dois caminhos (como o `resumoDasPastasDosClientes`), mas não entra na lista de números.
- **Custo aceito:** linha com documento consulta o cadastro (o mesmo documento repetido, uma vez só por pedido); os nomes
  vão em consultas de 100 e trazem as pastas desses nomes para contar. Num escritório de 1.500 pastas isso é pouco; se
  o lote crescer muito, a contagem passa para o SQL.
- **Chave do nome no PHP:** `Latin-ASCII` depois de tirar o acento, para casar com o `UNACCENT` também em ø, ß e æ.

## Servidor

- `POST /expediente/importar-lote/conferir` (`expediente_importar_lote_conferir`), corpo JSON
  `{"_token": "...", "linhas": [{"nome": "...", "documento": "...", "codigo_origem": "..."}]}`.
  Porta: módulo Pastas e o CSRF do lote. Até 500 linhas (422 acima disso).
- Resposta, na mesma ordem: `{"linhas": [{"cliente": {"pastas": 2, "nups": ["1360", "1355"]} | null, "origem": "1366" | null}]}`.
- Busca da lista (`PastaRepository::aplicarBusca`): o código de origem também casa, atrás do cadeado como os outros
  campos de dentro da pasta.

## Tela (depois do merge do #1123)

`expediente-importar-lote.js` chama a rota ao montar a lista (regra, IA, Drive) e ao trocar o nome da linha (400 ms), e
pinta a etiqueta e o aviso sem redesenhar a lista. Depois de começar a importar não confere mais (a pasta recém-criada
acusaria a si mesma). Sem resposta, os avisos somem. Lote com mais de 500 linhas: só as 500 primeiras são conferidas.
