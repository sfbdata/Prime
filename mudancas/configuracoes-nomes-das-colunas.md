---
tipo: novidade
---
## Changelog
- Configurações: seção "Nomes das colunas do Expediente", com 9 campos (até 24 caracteres; em branco, o nome padrão), por usuário e escritório (chave `expediente.nomes_colunas` em `preferencia_usuario`, rota `POST /perfil/configuracoes/colunas`). O nome vale no título da coluna da Lista do Expediente e das Minhas Demandas, no menu "Colunas da tabela" e no cabeçalho do CSV exportado. "Restaurar padrão" limpa os nomes também.

## Para o cliente
- Em Configurações (menu do seu perfil), a nova parte "Nomes das colunas do Expediente" deixa trocar o nome de uma coluna da lista pelo termo que o escritório usa, por exemplo "Réu/Parte" por "Parte contrária". O novo nome aparece na lista, no menu de colunas e na planilha exportada. Vale só para você; deixe o campo em branco para voltar ao nome padrão.
