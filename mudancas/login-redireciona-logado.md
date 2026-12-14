---
tipo: alteracao
---
## Changelog
- Quem já está logado e abre `/login` vai direto para o sistema, inclusive o Master (antes ele via a tela de entrada). O link "Abrir a tela de entrada" de /master > Configurações globais passa a usar `/login?ver=1`, que mostra a tela só para o Master logado, com a prévia do tema comemorativo. Para os outros logados e para o visitante o parâmetro não muda nada.

## Para o cliente
- Se você já entrou no BlueJus e abrir a página de entrada de novo, o sistema leva você direto para dentro, sem pedir a senha outra vez. Agora isso vale para todos os usuários, inclusive o Master do sistema.
