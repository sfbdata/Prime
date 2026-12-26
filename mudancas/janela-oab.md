---
tipo: novidade
---
## Changelog
- Janela que pede o cadastro da OAB no Push Processual (decisão A38, pedido do Farlei de 26/12/2026). Aparece depois da entrada para quem vê o Push no menu (produto Expediente, módulo djen e módulo push ligado) quando o escritório não monitora nenhuma OAB ativa, ou quando a OAB do perfil da pessoa não está entre as monitoradas. Quem não tem OAB no perfil só a vê quando o escritório não monitora nenhuma.
- "Cadastrar agora" leva a `/push-processual/oabs`; "Agora não", o X, o Esc e o clique fora fecham e ela volta no dia seguinte (localStorage por pessoa e escritório, sem gravar no banco). Não bloqueia o uso, não aparece na própria tela do cadastro das OABs nem nas telas públicas, e espera as outras janelas abertas (modal, alerta do ponto, espaço, gênero).
- Regra em `Djen/Service/JanelaDaOabMonitorada` (número só com os dígitos e sem zeros à esquerda, UF sem caixa); condição da tela em `Djen/Twig/JanelaDaOabMonitoradaExtension` (`pedir_oab_monitorada()`); parcial `layout/_globais/janela_oab_monitorada.html.twig`, com o componente do pop-up do espaço do redesign (sem modal do Bootstrap), CSS `css/janela-oab-monitorada.css` e JS `js/janela-oab-monitorada.js`.

## Para o cliente
- Quem ainda não cadastrou a OAB no Push Processual passa a ver, ao entrar no sistema, um convite para cadastrar. Com a OAB cadastrada, o BlueJus acompanha o Diário de Justiça Eletrônico e mostra as publicações e intimações novas. Dá para responder "Agora não": o convite some e volta no dia seguinte, sem atrapalhar o uso do sistema.
