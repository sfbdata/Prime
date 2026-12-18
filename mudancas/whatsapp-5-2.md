---
tipo: novidade
---
## Changelog
- WhatsApp (PR 5.2, parte de servidor da aba Alerta, F121, F122, C28): tabela `whatsapp_modelo_de_alerta` (migration Version20261218170000) com nome, texto, quem salvou e `modelo_id` nulo, que o 5.2b liga ao modelo de utilidade enviado à Meta.
- Rotas JSON em `/whatsapp/alerta`: abrir a aba (texto padrão do desenho com o número conectado e o do golpista, prévia com o cliente de exemplo, modelos salvos e o resumo do público), lista de quem recebe, prévia, salvar e excluir modelo. Só o primário do escritório (§5), com CSRF e sem cache.
- Público do alerta: todos os contatos do WhatsApp do escritório, menos os bloqueados e os descadastrados (B15); o consentimento não tira ninguém (B14) e contato sem telefone recebe pelo identificador da Meta. Vêm por nome, cortados pelo limite de destinatários da Meta (250 enquanto ela não informa, sem teto quando a Meta diz ilimitado), com a contagem de quem ficou de fora por motivo.
- Modelos: até 30 por escritório; salvar com o nome de um que existe troca o texto. Com 30, o novo entra e o mais antigo sai (como no desenho), e a resposta avisa qual saiu. Salvar e excluir ficam na trilha do WhatsApp, com o nome e nunca o texto.
- A exclusão do escritório (purga) apaga também os modelos de alerta.
- O backup do escritório (primário) passa a levar os modelos de alerta, com nome, texto, quem salvou e quando; o colaborador não os leva.

## Para o cliente
- O WhatsApp do escritório está ganhando a aba Alerta, para avisar os clientes quando um golpista usa o nome do escritório. Nesta etapa o sistema já monta o texto de aviso pronto, mostra como ele chega ao cliente, guarda até 30 textos próprios do escritório (ao salvar o 31º, o mais antigo dá lugar ao novo, com aviso) e separa quem recebe: todas as conversas do WhatsApp do escritório, menos quem foi bloqueado ou pediu para sair. Ainda não aparece na tela e ainda não envia: o envio e a tela entram nas próximas etapas.
