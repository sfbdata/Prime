---
tipo: novidade
---
## Changelog
- Verificação em duas etapas nas Configurações (spec duas-etapas, PR3; desenhos `bj-config.js` e `bj-2fa.js` de 11/12/26): seção SEGURANÇA DA ENTRADA no modal, entre CONTA e ACESSO GUIADO, com o estado, os códigos de recuperação restantes e os botões Ativar, Desativar e Gerar novos códigos. Ativação em três passos (chave, código, códigos de recuperação com copiar e baixar). Desativar e gerar códigos aceitam também um código de recuperação, como no desenho: quem perdeu o celular consegue trocar de aparelho sozinho. A trilha de auditoria diz com qual código a mudança foi confirmada. Script em `js/duas-etapas-config.js`; a chave e os códigos saem da página ao fechar a janela.

## Para o cliente
- Agora dá para proteger a sua entrada com a verificação em duas etapas. Abra o menu do seu perfil, entre em Configurações e, em Segurança da entrada, clique em "Ativar verificação em duas etapas". Você cadastra a chave num aplicativo autenticador do celular (como Google Authenticator, Microsoft Authenticator ou Authy) e, a partir daí, a entrada pede a senha e um código de seis dígitos. O sistema entrega oito códigos de recuperação para usar se você ficar sem o celular: guarde em lugar seguro. Ligar é opcional, vale só para a sua conta e você pode desligar quando quiser.
