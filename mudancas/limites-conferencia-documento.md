---
tipo: seguranca
---
## Changelog
- Nova Pasta (regra do dono, 11/12/2026): quem tem acesso restrito acha o cliente que já existe e liga a pasta nova a ele, mesmo que as pastas antigas desse cliente estejam fora do escopo dele ou com cadeado (é um novo contrato). O Importar em lote segue fechado ao acesso restrito, como antes. `ClienteDaNovaPasta::alcanca`, a busca da Nova Pasta e o `CriarPastaUseCase` (cliente escolhido) usam a permissão de ver cliente sem o teto do acesso restrito (`canAccessResourceIgnoringPastaLock`). Continua igual: outro escritório não aparece e quem não tem a permissão de ver cliente recebe `{oculto: true}` e a pasta sem cliente. No painel do cliente da Nova Pasta o restrito vê os dados do cliente (nome, documento parcial, qualificação e campos que faltam), como o dono decidiu ("pode ver os dados do cliente"); a ficha do cliente (`/cliente/{id}`) segue fechada pelo escopo. O cadeado e o escopo seguem protegendo as pastas: o número, a contagem e o conteúdo das pastas antigas não aparecem.
- Conferência dos 3 últimos dígitos: sem limite de tentativas (decisão do dono: não limitar o trabalho do funcionário). Saem o limitador `nova_pasta_conferencia`, a `MuitasConferenciasException` e a resposta 429. Risco aceito pelo dono: com tentativas ilimitadas, quem alcança o cliente pela Nova Pasta reconstrói o documento inteiro pelos 3 dígitos; ver o documento do cliente é permitido ao funcionário.
- Consulta do CPF/CNPJ da Nova Pasta (`/expediente/nova-pasta/documento`): passa de GET com `?d=` para POST com o documento no corpo e o token CSRF `ajax` no cabeçalho, para o documento não ficar no log de acesso nem no histórico do navegador.
- Push Processual, vincular e desvincular publicação: a pasta que o cadeado oculta recebe a mesma recusa da pasta que não existe ("Pasta não encontrada." e "não está vinculado a esta pasta"), sem revelar que ela existe. Quem vê a pasta mas só visualiza segue com o aviso de permissão.
- Spec do Master Med (seção 7.1): a entrada de fatos do Med e a coluna `dados` da `MedOrdem` não guardam dado de paciente.

## Para o cliente
- Ao abrir uma pasta nova para um cliente que já é do escritório, a pessoa com acesso restrito agora encontra o cliente e liga a pasta a ele, mesmo que as pastas antigas desse cliente não sejam dela. As pastas antigas continuam protegidas: ela não vê o número nem o conteúdo delas.
- A conferência dos 3 últimos dígitos do CPF/CNPJ não bloqueia mais depois de vários erros.
- A consulta do CPF/CNPJ na Nova Pasta ficou mais segura: o número não aparece mais no endereço da página.
- No Push Processual, ao vincular uma publicação a uma pasta que você não pode ver, o aviso é o mesmo de uma pasta que não existe.
