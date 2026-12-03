---
tipo: alteracao
---
## Changelog
- Contribua (Asaas): a nota fiscal automática da assinatura de espaço aceita o NBS (`CONTRIBUA_ASAAS_NFSE_NBS`, enviado em `taxes.nbsCode`) e o código nacional do serviço (`CONTRIBUA_ASAAS_NFSE_CODIGO_NACIONAL`, enviado em `taxes.federalServiceTaxCode`), exigidos pelo Portal Nacional da NFS-e para empresas do Simples desde 01/11/2026. Vazias, as chaves não vão no corpo e nada muda.
- O envio de PIS, COFINS, CSLL, INSS e IR (zero quando a alíquota é zero) foi mantido: a documentação do Asaas se contradiz sobre aceitar zero para o Simples, e só o teste real resolve.
- Runbook `contribua-asaas-passo-a-passo.md`, seção 2: emissor do DF trocado pelo Portal Nacional (certificado e-CNPJ A1 ou CNPJ e senha), variáveis e valores decididos, pontos a confirmar.

## Para o cliente
- A nota fiscal mensal da assinatura do seu espaço passa a ser emitida pelo sistema nacional de notas de serviço, que agora é o padrão obrigatório para empresas do Simples Nacional. Para você, a nota continua chegando por e-mail todo mês, do mesmo jeito.
