# Voto: a mesa libera e encerra várias pautas de uma vez (D2) e a lista de aptos por votação (D5)

Risco **ALTO** na D2 (muda o estado de várias votações) e **BAIXO** na D5 (só leitura).
Origem: desenho 18 do Farlei de 16/12/2026 e pedido do Samuel de 17/12/2026. Situação: **aprovada** pelo Coordenador em
17/12/2026.

## 1. Como era

- O sistema já aceitava várias pautas abertas ao mesmo tempo: `PautaDaAssembleia::abrir()` só olha a própria pauta e a
  cédula traz todas. Faltava a mesa abrir e encerrar em conjunto.
- A lista de aptos é uma só por assembleia. Cada pauta escolhe quem vota pelos grupos dela.

## 2. D2: regras

1. Os botões ficam no telão. No desenho eles ficam na "Central de controle", tela que o sistema não tem.
2. "Liberar pautas (N aguardando)" abre a janela com as pautas que aguardam a mesa, todas marcadas. Com uma só, o botão
   leva o nome dela. A pauta com horário programado não entra: ela abre sozinha.
3. As marcadas abrem com a mesma convocação, duração e hora. A desmarcada continua aguardando.
4. Com duas ou mais abertas, a faixa avisa e "Encerrar as N pautas abertas" pede confirmação. Encerra só as que a mesa viu
   na confirmação, inclusive as suspensas. O motivo é "Determinação da mesa".
5. **Cada pauta tem a própria transação.** Se uma for recusada, as outras seguem, e o aviso vermelho diz qual foi e por quê.
   Erro ao gravar também vira falha daquela pauta e vai para o log. Se o erro for do banco, as seguintes também falham e o aviso lista todas. Motivo: uma pauta já aberta por outra pessoa não pode impedir a mesa de abrir o resto.
6. As pautas são tratadas em id crescente, uma trava por vez. Assim não há duas travas de pauta ao mesmo tempo.
7. Cada pauta grava quem abriu ou encerrou e a hora, como na ação de uma só. Não há trilha nova.
8. Só opera quem já podia: mesma guarda, mesmo token e mesma barreira da equipe. Com o histórico excluído, as duas rotas
   recusam.
9. Pauta de outra assembleia no pedido dá 404 antes de qualquer ação.
10. Abrir ou encerrar uma pauta só continua como era.

Urna, sigilo, cédula gravada e quórum não mudam. Não há migration.

## 3. D5: regras

1. `voto_assembleia_unidades?pauta={id}` mostra só as unidades que podem votar naquela pauta (`aceitaUnidade()`), com o nome
   da votação no título e "Ver todas as votações".
2. Os números de aptos, de quem abriu o link e de presentes são os dessa lista.
3. Importar, incluir e enviar links continuam valendo para a assembleia inteira, e a tela diz isso.
4. As ações de uma unidade voltam para a mesma lista. Pauta de outra assembleia dá 404.

## 4. Fora desta entrega

- A tela "Central de controle", com "Iniciar" e "Encerrar assembleia".
- "Presentes: N de M aptos" e abrir abaixo do quórum de instalação: a regra ainda não existe no sistema (C9).
