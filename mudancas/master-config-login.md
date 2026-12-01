---
tipo: alteracao
---
## Changelog
- Painel do Master > Configurações globais: dois grupos novos, "Links do rodapé da tela de entrada" (Termos, Privacidade, LinkedIn e Instagram: salvar endereço, abrir, restaurar o padrão, ocultar ou mostrar no rodapé) e "Quem recebe as mensagens de suporte". Cada botão grava na hora, nas mesmas rotas de antes (`/login/links/{chave}` e `/login/suporte/destinatario`), só para o Master (pedido de 01/12, M1.2c).
- Tela de login: saíram a edição do link pelo botão direito e o ⋮ "Quem recebe o suporte" do chat. O Master logado passa a ver a mesma tela de qualquer visitante, sem os links ocultos. O JS, o CSS e os textos sem uso saíram.

## Para o cliente
- O Master agora troca os links do rodapé da tela de login e escolhe quem recebe as mensagens de suporte no Painel do Master, em Configurações globais. A tela de login ficou igual para todo mundo. Nenhuma opção foi retirada: elas só mudaram de lugar.
