---
tipo: correcao
---
## Changelog
- CNPJ alfanumérico (formato novo, com letras) aceito na Cobrança: cadastro e edição de pessoa, pessoa vinculada ao objeto, aviso de pessoa possivelmente duplicada e importação do cadastro de condôminos. Letras gravadas em maiúsculas e sem máscara; a comparação do documento considera as letras, então dois CNPJs com letras diferentes e os mesmos números são pessoas diferentes. CPF e CNPJ só com números seguem casando as mesmas pessoas de antes (inclusive os gravados com máscara), e dígito verificador errado continua recusado. Texto com letras que não é um CNPJ com letras (por exemplo "CPF 123.456.789-01") segue com o tratamento de sempre.
- O CNPJ da pessoa aparece formatado (com pontos, barra e traço) nas telas de responsáveis e vínculos do objeto, inclusive o CNPJ com letras.
- Os campos de CNPJ do cadastro de pessoa não abrem mais o teclado só de números no celular e aceitam as 18 posições da máscara.

## Para o cliente
- O CNPJ novo, que tem letras, agora é aceito na Cobrança: no cadastro das pessoas cobradas, nos responsáveis das unidades e na importação do cadastro de condôminos.
- O CNPJ das pessoas passa a aparecer com a pontuação certa (00.000.000/0000-00) nas telas de responsáveis.
