---
tipo: correcao
---
## Changelog
- `DigitoVerificador::cnpjValido` passa a aceitar também o CNPJ alfanumérico (12 primeiras posições com letras ou números, 2 dígitos verificadores; valor do caractere = código ASCII menos 48). Resultado dos CNPJs numéricos não muda. Novo `ehCnpjAlfanumerico`.
- Constraint `App\Validator\Cnpj` passa a usar o `DigitoVerificador` (um só cálculo) e ganha a opção `inicial`; nova constraint `App\Validator\Cpf`, com a mesma opção: valor igual ao já gravado não é conferido, para registro antigo não travar a edição.
- Servidor passa a recusar dígito verificador errado em: checkout do Contribua (Pix e cartão, `IniciarAssinaturaUseCase` e `AssinarComTokenUseCase`), Meu Perfil (modal: CPF e CNPJ), Cobrança (edição da qualificação da pessoa e pessoa vinculada ao objeto), edição de Cliente PF e PJ (CPF, CNPJ, CPF do representante), novo cliente pela pasta (`PastaController::novoCliente`) e importação do cadastro de condôminos (a pessoa entra sem o documento e a linha é reportada).
- Aviso na tela ao sair do campo e ao enviar: checkout do Contribua e janela de novo cliente da pasta (novo `public/js/documento-valido.js`, também com o CNPJ alfanumérico).
- Testes: `DigitoVerificadorTest` (alfanumérico), `CpfCnpjConstraintTest`, `DocumentoNosFormulariosTest`, `DocumentoDoCadastroDeCondominosTest` e casos novos no Contribua, Perfil e pasta. Números de fixtures com dígito errado foram trocados por números fictícios válidos.

## Para o cliente
- Se alguém digitar um CPF ou CNPJ com número errado, o sistema avisa na hora ("CPF inválido. Confira os números."), em vez de aceitar e dar problema depois. Isso vale no pagamento do plano (inclusive Pix recorrente), no Meu Perfil, no cadastro de pessoas e clientes e na importação de condôminos.
- Cadastros antigos com número errado continuam abrindo e podem ser editados normalmente: o aviso só aparece se o número for mudado.
- O sistema já reconhece o novo CNPJ com letras, das empresas abertas a partir de julho de 2026.
