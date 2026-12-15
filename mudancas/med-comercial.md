---
tipo: novidade
---
## Changelog
- Master Med, aba Comercial e e-mails (spec `docs/specs/master-med.md`, linha 9): uma linha por campanha da Central do Med, da mais nova para a mais antiga (até 100), com o nome (ou o assunto), o público, a data de envio (a agendada ou a da criação), quantos destinatários receberam, a abertura em porcentagem ("-" quando não há abertura, a leitura não é rastreada ou ninguém recebeu) e a situação: Enviada, Programada, Enviando ou Cancelada. Testes não aparecem, nem as campanhas que o Master removeu do Relatório.
- O botão "Nova campanha" leva o Master do BlueJus à Central de envios do `/master` aberta como Central do Med (`/master?central=med#sec=com`): uma faixa no alto explica que a campanha aparece no Master Med e traz o link "Voltar ao Comercial do BlueJus". Quem é só Master Med vê o botão desligado, com o motivo, e o servidor recusa o acesso.
- Sem tabela nova: a campanha do Med é gravada no próprio Comercial com a central `med`. O Comercial e as Indicações não listam, não contam nem buscam as campanhas do Med, e o Med não lista as do Comercial nem as antigas sem central. Pedidos sem central (como o conector de I.A.) também deixam o Med de fora. Sem o parâmetro `central=med`, nada muda na tela, no JSON nem nas consultas do Comercial.
- A caixa de e-mail é uma só: a campanha do Med entra na mesma fila, gasta a mesma cota diária e para com a mesma chave de envio.
- O servidor só aceita a central `med` (outro valor é recusado) e recusa `med` no modo venda. Editar uma campanha não troca a central dela, e encaminhar preserva.
- Textos novos em pt_BR e en. Sem migration.

## Para o cliente
- No painel do Master Med, a aba Comercial e e-mails agora mostra as campanhas enviadas para os médicos, com quantos receberam e quantos abriram. Quem administra o BlueJus cria a campanha por lá; a conta do médico não envia e-mail a paciente.
