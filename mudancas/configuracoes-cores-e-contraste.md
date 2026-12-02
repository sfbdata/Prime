---
tipo: novidade
---
## Changelog
- Configurações: seção "Cores e contraste", com intensidade das cores (Padrão, Mais viva, Forte) e modo para daltonismo (Vermelho e verde, Azul e amarelo), por usuário e escritório (chave `aparencia.cores` em `preferencia_usuario`, rota `POST /perfil/configuracoes/cores`). O filtro vale em todas as telas pelo `<html>`; "Restaurar padrão" volta também as cores.
- Spec `docs/specs/configuracoes-m8-secoes-e-finblue.md`: inventário das seções que faltam no modal e proposta do vínculo com o FinBlue.

## Para o cliente
- Em Configurações (menu do seu perfil), a nova parte "Cores e contraste" deixa as cores do sistema mais vivas ou mais fortes e tem um modo para quem tem dificuldade de distinguir vermelho e verde ou azul e amarelo. Vale só para você, em todas as telas, e "Restaurar padrão" desfaz.
