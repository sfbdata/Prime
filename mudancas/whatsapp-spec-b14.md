---
tipo: interno
---
## Changelog
- Spec do WhatsApp pela API oficial (`docs/specs/whatsapp-api-oficial-1812.md`): decisão B14 do Samuel. O consentimento (opt-in) não trava envio nenhum; só o bloqueio e o descadastro travam. O consentimento fica como coluna da planilha de importar e exportar contatos, sem aviso de opt-in. Decisão B15: o "SAIR" não faz nada automático, e "Registrar descadastramento" só tira o contato do envio em massa; a guarda de envio trava só contato bloqueado pelo escritório, texto fora da janela, modelo não aprovado e cota. Ajustados a correção O2, o `motivo_fora` da campanha, a `whatsapp_consentimento` e as linhas dos PRs 1.2, 2.5 e 3.1.

## Para o cliente
- Ficou definida a regra da futura central de WhatsApp para a autorização dos contatos: o escritório poderá mandar mensagem aos próprios clientes, e só não recebe mensagem o contato que o próprio escritório bloqueou. Quem pedir para sair deixa de receber os envios em massa, e a conversa individual continua normal.
