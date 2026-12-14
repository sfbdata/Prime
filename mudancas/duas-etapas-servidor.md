---
tipo: seguranca
---
## Changelog
- Verificação em duas etapas (TOTP), parte do servidor (spec duas-etapas, PR1): 4 colunas novas em `user` (migration `Version20261211170000`), ativação em dois passos, desativar e gerar códigos de recuperação com o código atual, conferência na entrada com anti-reuso, lock e limite de 5 tentativas em 15 minutos, 8 códigos de recuperação de uso único e o comando `app:auth:zerar-duas-etapas` para o suporte. Quem tem a verificação ligada só entra depois do código (senha, Google ou Facebook). Ativar, desativar ou zerar encerra as outras sessões e o "Manter conectado". O segredo vai cifrado e os códigos só como resumo; nenhum deles entra na auditoria. A tela do código e a das Configurações vêm nos próximos PRs.

## Para o cliente
- O BlueJus ganhou a base da verificação em duas etapas: quem ligar essa proteção vai entrar com a senha e mais um código de seis dígitos do aplicativo autenticador do celular. A opção para ligar aparece nas Configurações, em Segurança, numa próxima versão.
