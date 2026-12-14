---
tipo: seguranca
---
## Changelog
- Verificação em duas etapas, janela do código na tela de entrada (spec duas-etapas, PR2; desenho "10 - Login - VS 11.12.26"): com a senha conferida, o `/login` abre a janela com o código de seis dígitos, o contador da troca e a opção do código de recuperação. O envio é por `fetch` (`js/auth/segunda-etapa.js`), com a recusa dentro da janela; sem JavaScript os mesmos formulários funcionam. Cancelar, X, Esc e clicar fora desistem também no servidor. CSS próprio em `css/duas-etapas.css`, que a janela das Configurações vai reaproveitar.

## Para o cliente
- Quem usa a verificação em duas etapas vê, depois da senha, uma janela que pede o código de seis dígitos do aplicativo autenticador do celular e mostra em quantos segundos ele troca. Sem o celular por perto, dá para entrar com um dos códigos de recuperação.
