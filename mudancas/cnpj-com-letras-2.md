---
tipo: correcao
---
## Changelog
- CNPJ alfanumérico (formato novo, com letras) aceito no Meu Escritório (CNPJ do escritório), no cadastro do cliente empresa (cadastro, edição, conferência de documento já cadastrado, busca e exibição formatada), nos réus e no cadastro da pasta, e nos dados de pagamento das recompensas no Master. Letras gravadas em maiúsculas e sem máscara; o duplicado e a busca comparam as letras. O filtro de documento da listagem, a busca rápida de pastas e o aviso de documento repetido na pasta também reconhecem o CNPJ com letras. CPF e CNPJ só com números seguem iguais, e dígito verificador errado continua recusado.
- Checkout do Contribua (cartão e Pix recorrente): CNPJ com letras é recusado no servidor, antes de chamar o gateway (Asaas), com a mensagem "O pagamento ainda não aceita CNPJ com letras. Use o CPF do responsável pelo escritório." O campo mantém as letras digitadas e o CNPJ do escritório com letras não é mais pré-preenchido. A comparação de CNPJ da conta com o do indicador (antifraude das recompensas) passa a considerar as letras.
- Comprovante e folha do Ponto mostram o CNPJ do escritório com letras na máscara certa.
- Os campos de documento que aceitam CNPJ não abrem mais o teclado só de números no celular.

## Para o cliente
- O CNPJ novo, que tem letras, agora é aceito no Meu Escritório, no cadastro de clientes empresa, nos réus da pasta e nos dados de pagamento das recompensas.
- No pagamento da assinatura (cartão e Pix), o CNPJ com letras ainda não é aceito: aparece um aviso pedindo o CPF do responsável pelo escritório.
