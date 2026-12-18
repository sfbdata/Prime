---
tipo: interno
---
## Changelog
- Spec do WhatsApp pela API oficial (`docs/specs/whatsapp-api-oficial-1812.md`): decisão B14 do Samuel. O consentimento (opt-in) não trava envio nenhum; só o bloqueio e o descadastro travam. O consentimento fica como coluna da planilha de importar e exportar contatos, sem aviso de opt-in. Ajustados a correção O2, o `motivo_fora` da campanha e as linhas dos PRs 1.2, 2.5 e 3.1.

## Para o cliente
- Definição de como a futura central de WhatsApp vai tratar a autorização dos contatos: o escritório poderá falar com os próprios clientes, e só não recebe mensagem quem bloqueou ou pediu para sair. Nada muda no sistema agora.
