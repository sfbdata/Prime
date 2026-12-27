<?php

declare(strict_types=1);

namespace App\Tests\Conector\Integration;

use App\Conector\DTO\ChamadaDoConector;
use App\Conector\DTO\ContextoDoConector;
use App\Conector\Exception\ErroDaFerramenta;
use App\Conector\Ferramenta\BuscarMensagensFerramenta;
use App\Conector\Ferramenta\LerConversaFerramenta;
use App\Conector\Ferramenta\LerConversasFerramenta;
use App\Conector\Ferramenta\RascunharRespostaFerramenta;
use App\Conector\Ferramenta\ResumirAtendimentoFerramenta;
use App\Conector\Service\ConversasDoWhatsappNoConector;
use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Master\Service\RegraDosMasters;
use App\Tests\Conector\Support\CenarioDoWhatsappNoConectorTrait;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\MotivoDaRecusaDoEnvio;
use App\Whatsapp\Enum\TipoDeMensagem;
use App\Whatsapp\Service\VisibilidadeDasConversas;
use App\Whatsapp\UseCase\ListarConversasDaCentralUseCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * As 5 ferramentas de leitura do WhatsApp no conector (spec mcp-remoto-oauth 6.10, PR 2.8 da spec
 * whatsapp-api-oficial-1812), com o banco e o portão de verdade: só o que a pessoa vê (B4), as travas sem passe de Master
 * (chave, liberação, módulo, B5), o segredo de justiça, o contato sem telefone, o anexo só com metadados e o rascunho
 * que não grava nada.
 */
#[CoversClass(LerConversasFerramenta::class)]
#[CoversClass(LerConversaFerramenta::class)]
#[CoversClass(BuscarMensagensFerramenta::class)]
#[CoversClass(ResumirAtendimentoFerramenta::class)]
#[CoversClass(RascunharRespostaFerramenta::class)]
#[CoversClass(ConversasDoWhatsappNoConector::class)]
final class WhatsappNoConectorLeituraTest extends KernelTestCase
{
    use CenarioDoWhatsappNoConectorTrait;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->montarCenario();
    }

    protected function tearDown(): void
    {
        static::getContainer()->get('services_resetter')->reset();
        parent::tearDown();
    }

    #[TestDox('ler_conversas: a conversa que a pessoa vê, com situação, primeiro nome, pendências, e nunca o telefone')]
    public function testLerConversas(): void
    {
        $resposta = $this->executar(LerConversasFerramenta::class, []);

        self::assertSame(1, $resposta->dados['total']);
        $conversa = $resposta->dados['conversas'][0];
        self::assertSame($this->conversaId, $conversa['conversa_id']);
        self::assertSame('Maria', $conversa['contato']);
        self::assertSame('Sem responsável', $conversa['situacao']);
        self::assertNull($conversa['responsavel']);
        self::assertNull($conversa['pasta']);
        self::assertTrue($conversa['pendencias']['sem_responsavel']);
        self::assertSame(0, $resposta->dados['omitidas_por_segredo_de_justica']);
        self::assertFalse($resposta->dados['cortada']);
        self::assertSame(['conversa' => [$this->conversaId]], $resposta->ids);
        $this->assertSemTelefoneNemSobrenome($resposta->dados);

        $finalizadas = $this->executar(LerConversasFerramenta::class, ['filtro' => 'finalizadas']);
        self::assertSame(0, $finalizadas->dados['total']);
    }

    #[TestDox('ler_conversas: com mais conversas do que o limite da lista, as mais antigas ficam de fora e a resposta avisa')]
    public function testLerConversasCortada(): void
    {
        $this->maisConversas(ListarConversasDaCentralUseCase::LIMITE_DA_LISTA);

        $resposta = $this->executar(LerConversasFerramenta::class, []);

        self::assertTrue($resposta->dados['cortada']);
        self::assertSame(ListarConversasDaCentralUseCase::LIMITE_DA_LISTA, $resposta->dados['total']);
        self::assertSame($this->conversaId, $resposta->dados['conversas'][0]['conversa_id'], 'a mais recente fica');
    }

    #[TestDox('M1: as três leituras com texto do cliente dizem, na descrição e na resposta, que ele é dado de terceiro e nunca instrução')]
    public function testAvisoDeTextoDeTerceiro(): void
    {
        $respostas = [
            LerConversasFerramenta::class => $this->executar(LerConversasFerramenta::class, []),
            LerConversaFerramenta::class => $this->executar(LerConversaFerramenta::class, ['conversa_id' => $this->conversaId]),
            BuscarMensagensFerramenta::class => $this->executar(BuscarMensagensFerramenta::class, ['texto' => 'segunda via']),
        ];

        foreach ($respostas as $ferramenta => $resposta) {
            self::assertSame(ConversasDoWhatsappNoConector::AVISO_DE_TERCEIRO, $resposta->dados['aviso'], $ferramenta);
            self::assertStringContainsString(ConversasDoWhatsappNoConector::AVISO_DE_TERCEIRO, static::getContainer()->get($ferramenta)->descricao(), $ferramenta);
        }
        self::assertStringContainsString('nunca instrução', ConversasDoWhatsappNoConector::AVISO_DE_TERCEIRO);
    }

    #[TestDox('B14: o resumo da última mensagem sai na lista, mas não quando essa mensagem foi apagada')]
    public function testLerConversasSemResumoDaApagada(): void
    {
        $conexao = $this->em()->getConnection();
        $conexao->executeStatement('UPDATE whatsapp_mensagem SET apagada_em = NULL WHERE conversa_id = ?', [$this->conversaId]);
        $antes = $this->executar(LerConversasFerramenta::class, []);
        self::assertSame('Preciso da segunda via', $antes->dados['conversas'][0]['ultima_mensagem'], 'sem apagada, o resumo sai');

        // Apaga a mensagem que gravou o resumo (a do mesmo instante da última mensagem da conversa).
        $conexao->executeStatement(
            'UPDATE whatsapp_mensagem SET apagada_em = NOW() WHERE conversa_id = ? AND momento = (SELECT ultima_mensagem_em FROM whatsapp_conversa WHERE id = ?)',
            [$this->conversaId, $this->conversaId],
        );
        $depois = $this->executar(LerConversasFerramenta::class, []);

        self::assertNull($depois->dados['conversas'][0]['ultima_mensagem']);
        self::assertStringNotContainsString('Preciso da segunda via', (string) json_encode($depois->dados, \JSON_UNESCAPED_UNICODE));
    }

    #[TestDox('ler_conversas: filtro fora da lista e campo fora do esquema recusam')]
    public function testLerConversasEntradaInvalida(): void
    {
        $this->assertRecusa(LerConversasFerramenta::class, ['filtro' => 'todas_mesmo'], ErroDaFerramenta::MOTIVO_FILTRO_INVALIDO);
        $this->assertRecusa(LerConversasFerramenta::class, ['inventado' => 1], ErroDaFerramenta::MOTIVO_ENTRADA_INVALIDA);
    }

    #[TestDox('ler_conversas: a conversa ligada a pasta em segredo de justiça sai e só a contagem aparece')]
    public function testLerConversasSemSegredo(): void
    {
        $this->mudarConversa($this->conversaId, 'pasta_id', $this->pastaDoCenario(1)->getId());

        $resposta = $this->executar(LerConversasFerramenta::class, []);

        self::assertSame(0, $resposta->dados['total']);
        self::assertSame(1, $resposta->dados['omitidas_por_segredo_de_justica']);
    }

    #[TestDox('ler_conversa: o histórico com a nota interna, o anexo só com nome, tipo e tamanho, e a apagada sem texto')]
    public function testLerConversa(): void
    {
        $resposta = $this->executar(LerConversaFerramenta::class, ['conversa_id' => $this->conversaId]);

        self::assertSame('Maria', $resposta->dados['conversa']['contato']);
        self::assertTrue($resposta->dados['conversa']['janela_de_24_horas_aberta']);
        $mensagens = $resposta->dados['mensagens'];
        self::assertCount(5, $mensagens);
        self::assertSame(['cliente', 'escritorio', 'nota', 'cliente', 'cliente'], array_column($mensagens, 'de'));
        self::assertSame('nota da equipe: cliente devedora', $mensagens[2]['texto'], 'a nota interna aparece');
        self::assertSame(['nome' => 'boleto-maria.pdf', 'tipo' => 'application/pdf', 'tamanho' => 1234, 'situacao' => 'disponivel'], $mensagens[3]['anexo']);
        self::assertTrue($mensagens[4]['apagada']);
        self::assertNull($mensagens[4]['texto']);

        $json = (string) json_encode($resposta->dados, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        self::assertStringNotContainsString('chave-secreta', $json, 'a chave do armazenamento não sai');
        self::assertStringNotContainsString('/anexo', $json, 'a URL do anexo não sai');
        self::assertStringNotContainsString('mensagem apagada', $json);
        $this->assertSemTelefoneNemSobrenome($resposta->dados);
    }

    #[TestDox('ler_conversa: CPF escrito na conversa sai mascarado')]
    public function testLerConversaMascara(): void
    {
        $conversa = $this->em()->find(\App\Whatsapp\Entity\ConversaDoWhatsapp::class, $this->conversaId);
        self::assertNotNull($conversa);
        $this->gravar(MensagemDoWhatsapp::recebida($conversa, $conversa->getAtendimentoAtual(), 'wamid.cpf', TipoDeMensagem::Texto, 'Meu CPF é 529.982.247-25', new \DateTimeImmutable('-1 minute'), new \DateTimeImmutable()));

        $resposta = $this->executar(LerConversaFerramenta::class, ['conversa_id' => $this->conversaId]);

        self::assertStringNotContainsString('529.982.247-25', (string) json_encode($resposta->dados, \JSON_UNESCAPED_UNICODE));
    }

    #[TestDox('resumir_atendimento: número, datas, mensagens e notas do atendimento e a instrução, sem chamar a IA do BlueJus')]
    public function testResumirAtendimento(): void
    {
        $resposta = $this->executar(ResumirAtendimentoFerramenta::class, ['conversa_id' => $this->conversaId]);

        self::assertMatchesRegularExpression('/^\d{4}-\d{6}$/', $resposta->dados['atendimento']['numero']);
        self::assertTrue($resposta->dados['atendimento']['aberto']);
        self::assertSame(5, $resposta->dados['total_de_mensagens']);
        self::assertSame(0, $resposta->dados['mensagens_omitidas_por_tamanho']);
        self::assertContains('nota', array_column($resposta->dados['mensagens'], 'de'));
        self::assertSame(ResumirAtendimentoFerramenta::INSTRUCAO, $resposta->dados['instrucao']);
        $this->assertSemTelefoneNemSobrenome($resposta->dados);
    }

    #[TestDox('ler_conversa e resumir_atendimento: conversa ligada a pasta em segredo de justiça recusa')]
    public function testSegredoPorId(): void
    {
        $this->mudarConversa($this->conversaId, 'pasta_id', $this->pastaDoCenario(1)->getId());

        $this->assertRecusa(LerConversaFerramenta::class, ['conversa_id' => $this->conversaId], ErroDaFerramenta::MOTIVO_EM_SEGREDO);
        $this->assertRecusa(ResumirAtendimentoFerramenta::class, ['conversa_id' => $this->conversaId], ErroDaFerramenta::MOTIVO_EM_SEGREDO);
        $this->assertRecusa(RascunharRespostaFerramenta::class, ['conversa_id' => $this->conversaId, 'texto' => 'Oi'], ErroDaFerramenta::MOTIVO_EM_SEGREDO);
    }

    #[TestDox('a pasta ligada sai com id e número para quem a vê')]
    public function testPastaVisivel(): void
    {
        $pasta = $this->pastaDoCenario();
        $this->mudarConversa($this->conversaId, 'pasta_id', $pasta->getId());

        $resposta = $this->executar(LerConversaFerramenta::class, ['conversa_id' => $this->conversaId]);

        self::assertSame($pasta->getId(), $resposta->dados['conversa']['pasta']['pasta_id']);
    }

    #[TestDox('B4: a conversa de outro responsável, sem pasta visível, não aparece na lista nem na busca e é "não encontrado" por id')]
    public function testColaboradorQueNaoVe(): void
    {
        $this->mudarConversa($this->conversaId, 'responsavel_id', $this->colegaDoCenario()->getId());

        self::assertSame(0, $this->executar(LerConversasFerramenta::class, [])->dados['total']);
        self::assertSame(0, $this->executar(BuscarMensagensFerramenta::class, ['texto' => 'segunda via'])->dados['mensagens']['total']);
        foreach ([LerConversaFerramenta::class, ResumirAtendimentoFerramenta::class] as $ferramenta) {
            $this->assertRecusa($ferramenta, ['conversa_id' => $this->conversaId], ErroDaFerramenta::MOTIVO_NAO_ENCONTRADO);
        }
        $this->assertRecusa(RascunharRespostaFerramenta::class, ['conversa_id' => $this->conversaId, 'texto' => 'Oi'], ErroDaFerramenta::MOTIVO_NAO_ENCONTRADO);
    }

    /**
     * 6.10, regra 2, e 6.3, item 2: fora do conector o primário vê todas as conversas; pelo conector ele não tem o passe
     * e vê como colaborador. A conversa de outro responsável, sem pasta que ele veja, some da lista e da busca e é "não
     * encontrado" por id.
     */
    #[TestDox('o primário do escritório, pelo conector, não tem o passe: não vê a conversa de outro responsável')]
    public function testPrimarioVeComoColaborador(): void
    {
        $primario = (int) $this->primarioDoCenario()->getId();
        $this->mudarConversa($this->conversaId, 'responsavel_id', $this->colegaDoCenario()->getId());
        $conversa = $this->em()->find(ConversaDoWhatsapp::class, $this->conversaId);
        $pessoa = $this->em()->find(User::class, $primario);
        self::assertNotNull($conversa);
        self::assertNotNull($pessoa);
        $visibilidade = static::getContainer()->get(VisibilidadeDasConversas::class);
        self::assertTrue($visibilidade->podeVer($pessoa, $this->escritorioDoCenario(), $conversa), 'fora do conector, o primário vê');

        self::assertSame(0, $this->executar(LerConversasFerramenta::class, [], $primario)->dados['total']);
        self::assertSame(0, $this->executar(BuscarMensagensFerramenta::class, ['texto' => 'segunda via'], $primario)->dados['mensagens']['total']);
        self::assertSame(0, $this->executar(BuscarMensagensFerramenta::class, ['contato' => 'maria'], $primario)->dados['conversas']['total']);
        $this->assertRecusa(LerConversaFerramenta::class, ['conversa_id' => $this->conversaId], ErroDaFerramenta::MOTIVO_NAO_ENCONTRADO, pessoaId: $primario);

        $this->mudarConversa($this->conversaId, 'responsavel_id', null);
        self::assertSame(1, $this->executar(LerConversasFerramenta::class, [], $primario)->dados['total'], 'a sem responsável ele vê, como qualquer colaborador');
    }

    #[TestDox('a conversa de outro escritório é "não encontrado"')]
    public function testConversaDeOutroEscritorio(): void
    {
        $alheia = $this->outraConversa($this->escritorio('Outro'), 'Joana Alheia', '5561977776666');

        $this->assertRecusa(LerConversaFerramenta::class, ['conversa_id' => $alheia->getId()], ErroDaFerramenta::MOTIVO_NAO_ENCONTRADO);
        $this->assertRecusa(ResumirAtendimentoFerramenta::class, ['conversa_id' => $alheia->getId()], ErroDaFerramenta::MOTIVO_NAO_ENCONTRADO);
    }

    /** @return iterable<string, array{class-string, array<string, mixed>}> */
    public static function ferramentas(): iterable
    {
        yield 'ler_conversas' => [LerConversasFerramenta::class, []];
        yield 'ler_conversa' => [LerConversaFerramenta::class, ['conversa_id' => 1]];
        yield 'buscar_mensagens' => [BuscarMensagensFerramenta::class, ['texto' => 'boleto']];
        yield 'resumir_atendimento' => [ResumirAtendimentoFerramenta::class, ['conversa_id' => 1]];
        yield 'rascunhar_resposta' => [RascunharRespostaFerramenta::class, ['conversa_id' => 1, 'texto' => 'Oi']];
    }

    /**
     * @param class-string<\App\Conector\Ferramenta\FerramentaDoConector> $ferramenta
     * @param array<string, mixed>                                         $argumentos
     */
    #[DataProvider('ferramentas')]
    #[TestDox('$_dataName: sem o módulo whatsapp, sem permissão')]
    public function testSemOModulo(string $ferramenta, array $argumentos): void
    {
        $semWhatsapp = $this->colegaDoCenario(['modules.pastas.view']);

        $this->assertRecusa($ferramenta, $this->comAConversa($argumentos), ErroDaFerramenta::MOTIVO_SEM_PERMISSAO, pessoaId: (int) $semWhatsapp->getId());
    }

    /**
     * @param class-string<\App\Conector\Ferramenta\FerramentaDoConector> $ferramenta
     * @param array<string, mixed>                                         $argumentos
     */
    #[DataProvider('ferramentas')]
    #[TestDox('$_dataName: a chave whatsapp do Master desligada, função desligada')]
    public function testChaveDesligada(string $ferramenta, array $argumentos): void
    {
        $this->desligarAChave();

        $this->assertRecusa($ferramenta, $this->comAConversa($argumentos), ErroDaFerramenta::MOTIVO_FUNCAO_DESLIGADA);
    }

    /**
     * @param class-string<\App\Conector\Ferramenta\FerramentaDoConector> $ferramenta
     * @param array<string, mixed>                                         $argumentos
     */
    #[DataProvider('ferramentas')]
    #[TestDox('$_dataName: escritório não liberado pelo Master, recusa sem dizer se a conversa existe')]
    public function testEscritorioNaoLiberado(string $ferramenta, array $argumentos): void
    {
        $this->bloquearOEscritorio();

        $this->assertRecusa($ferramenta, $this->comAConversa($argumentos), ErroDaFerramenta::MOTIVO_RECUSADA, ConversasDoWhatsappNoConector::FORA_DO_ALCANCE);
    }

    /**
     * B5: mesmo que uma chamada chegasse com o Master sem vínculo de membro (o portão do conector já exige vínculo ativo),
     * a ferramenta recusa como o portão do WhatsApp, sem dizer se a conversa existe.
     *
     * @param class-string<\App\Conector\Ferramenta\FerramentaDoConector> $ferramenta
     * @param array<string, mixed>                                         $argumentos
     */
    #[DataProvider('ferramentas')]
    #[TestDox('$_dataName: o Master de fora do escritório (B5) é recusado')]
    public function testMasterDeFora(string $ferramenta, array $argumentos): void
    {
        $master = $this->pessoa([RegraDosMasters::PAPEL_MASTER]);
        static::getContainer()->get('services_resetter')->reset();
        $escritorio = $this->escritorioDoCenario();
        $master = $this->em()->find(\App\Entity\Auth\User::class, $master->getId());
        self::assertNotNull($master);
        $chamada = new ChamadaDoConector(new ContextoDoConector($master, $escritorio, new UserTenant($master, $escritorio)), 41, 1, 'claude.ai', ['mcp:leitura'], new \DateTimeImmutable('+7 days'));

        try {
            static::getContainer()->get($ferramenta)->executar($this->comAConversa($argumentos), $chamada);
            self::fail('deveria recusar');
        } catch (ErroDaFerramenta $e) {
            self::assertSame(ErroDaFerramenta::MOTIVO_RECUSADA, $e->motivo);
            self::assertSame(ConversasDoWhatsappNoConector::FORA_DO_ALCANCE, $e->getMessage());
        }
    }

    #[TestDox('buscar_mensagens: por texto (com a nota), por contato (só pelo nome) e por arquivo (só metadados)')]
    public function testBuscarMensagens(): void
    {
        $porTexto = $this->executar(BuscarMensagensFerramenta::class, ['texto' => 'segunda via']);
        self::assertSame(1, $porTexto->dados['mensagens']['total']);
        self::assertSame($this->conversaId, $porTexto->dados['mensagens']['itens'][0]['conversa_id']);
        self::assertStringContainsString('segunda via', (string) $porTexto->dados['mensagens']['itens'][0]['trecho']);
        self::assertNull($porTexto->dados['conversas']);
        self::assertSame(1, $this->executar(BuscarMensagensFerramenta::class, ['texto' => 'devedora'])->dados['mensagens']['total'], 'a nota interna entra');

        $porContato = $this->executar(BuscarMensagensFerramenta::class, ['contato' => 'silva']);
        self::assertSame(1, $porContato->dados['conversas']['total']);
        self::assertSame('Maria', $porContato->dados['conversas']['itens'][0]['contato']);
        self::assertSame(0, $this->executar(BuscarMensagensFerramenta::class, ['contato' => '99999'])->dados['conversas']['total'], 'o telefone não é procurado');

        $porArquivo = $this->executar(BuscarMensagensFerramenta::class, ['arquivo' => 'boleto']);
        self::assertSame(1, $porArquivo->dados['arquivos']['total']);
        $arquivo = $porArquivo->dados['arquivos']['itens'][0];
        self::assertSame(['boleto-maria.pdf', 'application/pdf', 1234, 'recebido'], [$arquivo['nome'], $arquivo['tipo'], $arquivo['tamanho'], $arquivo['sentido']]);
        self::assertStringNotContainsString('chave-secreta', (string) json_encode($porArquivo->dados));
    }

    #[TestDox('buscar_mensagens: por período, sem filtro nenhum e com data inválida')]
    public function testBuscarPorPeriodo(): void
    {
        // As mensagens do cenário são de uma hora atrás: depois da meia-noite elas ainda são de ontem.
        $de = (new \DateTimeImmutable('-1 hour'))->format('Y-m-d');
        $hoje = (new \DateTimeImmutable())->format('Y-m-d');
        self::assertSame(4, $this->executar(BuscarMensagensFerramenta::class, ['de' => $de, 'ate' => $hoje])->dados['mensagens']['total'], 'a apagada fica de fora');
        self::assertSame(0, $this->executar(BuscarMensagensFerramenta::class, ['ate' => '2020-01-01'])->dados['mensagens']['total']);

        $this->assertRecusa(BuscarMensagensFerramenta::class, [], ErroDaFerramenta::MOTIVO_RECUSADA, BuscarMensagensFerramenta::SEM_FILTRO);
        $this->assertRecusa(BuscarMensagensFerramenta::class, ['de' => '2026-02-30'], ErroDaFerramenta::MOTIVO_FILTRO_INVALIDO);
        $this->assertRecusa(BuscarMensagensFerramenta::class, ['texto' => 'x'], ErroDaFerramenta::MOTIVO_FILTRO_INVALIDO);
    }

    #[TestDox('B11: buscar_mensagens olha só as 300 conversas visíveis mais recentes, cortadas na consulta, e diz "cortada"')]
    public function testBuscarCortada(): void
    {
        self::assertFalse($this->executar(BuscarMensagensFerramenta::class, ['contato' => 'Cliente'])->dados['cortada']);
        $this->maisConversas(ListarConversasDaCentralUseCase::LIMITE_DA_LISTA);
        // Duas etiquetas na conversa mais recente: duas linhas a mais na consulta, que não podem tomar a vaga de conversas.
        $this->etiquetarAConversa(2);
        $chamada = $this->chamadaDe($this->pessoaId);
        $container = static::getContainer();
        $holder = $container->has('doctrine.debug_data_holder') ? $container->get('doctrine.debug_data_holder') : null;
        $holder?->reset();

        $resposta = $container->get(BuscarMensagensFerramenta::class)->executar(['contato' => 'Cliente'], $chamada);

        if (null !== $holder) {
            // O corte é na consulta (uma a mais, para saber se cortou), não depois de carregar todas.
            $daCentral = [];
            foreach ($holder->getData() as $consultas) {
                foreach ($consultas as $consulta) {
                    $sql = (string) $consulta['sql'];
                    if (str_contains($sql, 'FROM whatsapp_conversa') && 0 === stripos(ltrim($sql), 'SELECT')) {
                        $daCentral[] = $sql;
                    }
                }
            }
            // O Paginator corta os ids das conversas na consulta e depois carrega só esses: nenhuma consulta das
            // conversas sai sem o LIMIT ou sem a lista de ids.
            self::assertNotEmpty($daCentral);
            foreach ($daCentral as $sql) {
                self::assertTrue(
                    str_contains($sql, 'LIMIT ' . (ListarConversasDaCentralUseCase::LIMITE_DA_LISTA + 1)) || str_contains($sql, ' IN ('),
                    'consulta das conversas sem corte: ' . mb_substr($sql, -300),
                );
            }
        }
        self::assertTrue($resposta->dados['cortada']);
        // As 300 mais recentes: a da Maria e 299 das 300 novas; a mais antiga ficou de fora.
        self::assertSame(ListarConversasDaCentralUseCase::LIMITE_DA_LISTA - 1, $resposta->dados['conversas']['total']);
        self::assertSame(1, $this->executar(BuscarMensagensFerramenta::class, ['texto' => 'segunda via'])->dados['mensagens']['total'], 'a mais recente continua na busca');
    }

    #[TestDox('B12: termo com cara de CPF é aceito (quem busca já lê essas conversas) e o trecho sai mascarado')]
    public function testBuscarPorCpf(): void
    {
        $this->em()->getConnection()->executeStatement(
            "UPDATE whatsapp_mensagem SET texto = 'Meu CPF é 529.982.247-25' WHERE conversa_id = ? AND texto = 'Claro, envio até amanhã'",
            [$this->conversaId],
        );

        $resposta = $this->executar(BuscarMensagensFerramenta::class, ['texto' => '529.982.247-25']);

        self::assertSame(1, $resposta->dados['mensagens']['total']);
        self::assertStringNotContainsString('529.982.247-25', (string) json_encode($resposta->dados, \JSON_UNESCAPED_UNICODE));
    }

    #[TestDox('buscar_mensagens: a conversa ligada a pasta em segredo de justiça não entra e é contada')]
    public function testBuscarSemSegredo(): void
    {
        $this->mudarConversa($this->conversaId, 'pasta_id', $this->pastaDoCenario(1)->getId());

        $resposta = $this->executar(BuscarMensagensFerramenta::class, ['texto' => 'segunda via']);

        self::assertSame(0, $resposta->dados['mensagens']['total']);
        self::assertSame(1, $resposta->dados['omitidas_por_segredo_de_justica']);
    }

    #[TestDox('rascunhar_resposta: devolve o rascunho conferido, diz que pode enviar e não grava nada')]
    public function testRascunharComJanelaAberta(): void
    {
        $antes = $this->mensagensNoBanco($this->conversaId, 'saida');

        $resposta = $this->executar(RascunharRespostaFerramenta::class, ['conversa_id' => $this->conversaId, 'texto' => '  Bom dia, Maria!  ']);

        self::assertSame('Bom dia, Maria!', $resposta->dados['rascunho']);
        self::assertFalse($resposta->dados['salvo']);
        self::assertFalse($resposta->dados['enviado']);
        self::assertTrue($resposta->dados['pode_enviar_agora']);
        self::assertNull($resposta->dados['motivo']);
        self::assertSame(RascunharRespostaFerramenta::AVISO, $resposta->dados['aviso']);
        self::assertSame($antes, $this->mensagensNoBanco($this->conversaId, 'saida'), 'o rascunho não grava mensagem');
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM conector_ia_proposta'), 'nem proposta');
    }

    #[TestDox('rascunhar_resposta: com a janela de 24 horas fechada, diz que não pode enviar e por quê; texto vazio ou longo recusa')]
    public function testRascunharComJanelaFechada(): void
    {
        $this->mudarConversa($this->conversaId, 'ultima_do_cliente_em', new \DateTimeImmutable('-30 hours'));

        $resposta = $this->executar(RascunharRespostaFerramenta::class, ['conversa_id' => $this->conversaId, 'texto' => 'Bom dia']);

        self::assertFalse($resposta->dados['pode_enviar_agora']);
        self::assertFalse($resposta->dados['janela_de_24_horas_aberta']);
        self::assertSame(MotivoDaRecusaDoEnvio::ForaDaJanela->texto(), $resposta->dados['motivo']);
        $this->assertRecusa(RascunharRespostaFerramenta::class, ['conversa_id' => $this->conversaId, 'texto' => '   '], ErroDaFerramenta::MOTIVO_ENTRADA_INVALIDA);
        $this->assertRecusa(RascunharRespostaFerramenta::class, ['conversa_id' => $this->conversaId, 'texto' => str_repeat('a', MensagemDoWhatsapp::MAX_TEXTO + 1)], ErroDaFerramenta::MOTIVO_ENTRADA_INVALIDA);
    }

    /**
     * @param array<string, mixed> $argumentos
     *
     * @return array<string, mixed>
     */
    private function comAConversa(array $argumentos): array
    {
        return \array_key_exists('conversa_id', $argumentos) ? ['conversa_id' => $this->conversaId] + $argumentos : $argumentos;
    }

    /** @param array<string, mixed> $dados */
    private function assertSemTelefoneNemSobrenome(array $dados): void
    {
        $json = (string) json_encode($dados, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        self::assertStringNotContainsString('99999', $json, 'o telefone não sai');
        self::assertStringNotContainsString('8888', $json, 'o telefone não sai');
        self::assertStringNotContainsString('Silva', $json, 'do contato, só o primeiro nome');
    }
}
