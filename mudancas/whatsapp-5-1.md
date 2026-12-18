---
tipo: novidade
---
## Changelog
- WhatsApp (PR 5.1): código do dia do escritório (F09, C27), duas letras e três números tirados de um HMAC com o segredo do servidor sobre escritório e data, no fuso do escritório; não fica no banco nem no navegador. Trocar o `kernel.secret` (APP_SECRET) troca o código de todos os escritórios na hora.
- Conferência do código (F120) em rota JSON com limite de 20 por hora por usuário (`whatsapp_codigo_do_dia`) e registro na trilha do WhatsApp (só o resultado, nunca o código digitado).
- Mensagem recebida com o código do dia (hoje ou ontem, em qualquer grafia) ou com um código falso no formato exato do gerado ("XY482") fica marcada de segurança (`de_seguranca`, F64). Correção de defeito do desenho: "valor de 500" não vira mais o código "DE 500".
- Modal "Verificação de segurança do cliente" pronto (partial, CSS e JS), para a central de atendimento incluir.
- Aviso de segurança ao cliente com a frase única da B11, e teste de que o texto antigo "não pedimos código" não volta.

## Para o cliente
- O WhatsApp do escritório ganhou o código do dia: um código curto que muda à meia-noite e serve para o cliente conferir se quem cobra em nome do escritório é mesmo o escritório. A equipe confere o código que o cliente recebeu e o sistema diz na hora se é verdadeiro, se venceu ou se é golpe, já com o texto pronto para responder ao cliente. Ainda não aparece na tela: entra junto com a central de atendimento.
