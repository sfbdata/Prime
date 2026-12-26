<?php

declare(strict_types=1);

namespace App\Tests\Conector\Integration;

use App\Conector\DTO\RespostaDaFerramenta;
use App\Conector\Exception\ErroDaFerramenta;
use App\Conector\Ferramenta\ConfirmarAcaoFerramenta;
use App\Conector\Ferramenta\EnviarMensagemExecutor;
use App\Conector\Ferramenta\EnviarMensagemFerramenta;
use App\Conector\Ferramenta\FerramentaDoConector;
use App\Conector\Ferramenta\RegistrarNotaInternaFerramenta;
use App\Conector\Service\ConversasDoWhatsappNoConector;
use App\Entity\Auth\User;
use App\Tests\Conector\Support\CenarioDoWhatsappNoConectorTrait;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\MotivoDaRecusaDoEnvio;
use App\Whatsapp\Message\EnviarMensagemDoWhatsapp;
use App\Whatsapp\Service\VisibilidadeDasConversas;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * As 2 ferramentas de gravação do WhatsApp no conector (spec mcp-remoto-oauth 6.10, PR 2.8 da spec
 * whatsapp-api-oficial-1812): a nota interna grava direto; o envio ao cliente é sempre proposta, e a confirmação
 * reconfere a janela de 24 horas antes de pôr a mensagem na fila.
 */
#[CoversClass(RegistrarNotaInternaFerramenta::class)]
#[CoversClass(EnviarMensagemFerramenta::class)]
#[CoversClass(EnviarMensagemExecutor::class)]
final class WhatsappNoConectorGravacaoTest extends KernelTestCase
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

    #[TestDox('registrar_nota_interna: grava a nota, que só a equipe vê, sem enviar nada ao cliente')]
    public function testRegistrarNota(): void
    {
        $saidas = $this->mensagensNoBanco($this->conversaId, 'saida');

        $resposta = $this->executar(RegistrarNotaInternaFerramenta::class, ['conversa_id' => $this->conversaId, 'texto' => 'Cliente pediu retorno na sexta']);

        self::assertSame('gravada', $resposta->dados['estado']);
        $nota = $this->em()->find(MensagemDoWhatsapp::class, $resposta->dados['nota_id']);
        self::assertNotNull($nota);
        self::assertSame('Cliente pediu retorno na sexta', $nota->getTexto());
        self::assertSame($this->conversaId, $nota->getConversa()->getId());
        self::assertSame($this->pessoaId, $nota->getAutor()?->getId());
        self::assertSame($saidas, $this->mensagensNoBanco($this->conversaId, 'saida'), 'a nota não vai ao cliente');
        self::assertCount(0, static::getContainer()->get('messenger.transport.whatsapp')->getSent());
    }

    #[TestDox('registrar_nota_interna: sem o escopo de escrita, sem permissão; texto vazio, entrada inválida')]
    public function testRegistrarNotaRecusas(): void
    {
        try {
            static::getContainer()->get(RegistrarNotaInternaFerramenta::class)->executar(['conversa_id' => $this->conversaId, 'texto' => 'Oi'], $this->chamadaDe($this->pessoaId, ['mcp:leitura']));
            self::fail('deveria recusar sem mcp:escrita');
        } catch (ErroDaFerramenta $e) {
            self::assertSame(ErroDaFerramenta::MOTIVO_SEM_PERMISSAO, $e->motivo);
        }
        $this->assertRecusa(RegistrarNotaInternaFerramenta::class, ['conversa_id' => $this->conversaId, 'texto' => '  '], ErroDaFerramenta::MOTIVO_ENTRADA_INVALIDA);
        $this->assertRecusa(RegistrarNotaInternaFerramenta::class, ['conversa_id' => 999999999, 'texto' => 'Oi'], ErroDaFerramenta::MOTIVO_NAO_ENCONTRADO);
    }

    #[TestDox('registrar_nota_interna e enviar_mensagem: conversa de outro responsável (vista pela pasta) recusa com a mensagem fixa')]
    public function testDeOutroResponsavel(): void
    {
        $this->mudarConversa($this->conversaId, 'pasta_id', $this->pastaDoCenario()->getId());
        $this->mudarConversa($this->conversaId, 'responsavel_id', $this->colegaDoCenario()->getId());
        $notas = $this->mensagensNoBanco($this->conversaId, 'nota');

        foreach ([RegistrarNotaInternaFerramenta::class, EnviarMensagemFerramenta::class] as $ferramenta) {
            $this->assertRecusa($ferramenta, ['conversa_id' => $this->conversaId, 'texto' => 'Oi'], ErroDaFerramenta::MOTIVO_RECUSADA, ConversasDoWhatsappNoConector::DE_OUTRO_RESPONSAVEL);
        }
        self::assertSame($notas, $this->mensagensNoBanco($this->conversaId, 'nota'));
    }

    #[TestDox('B4, outro escritório e segredo de justiça: as duas ferramentas recusam sem gravar')]
    public function testForaDoAlcance(): void
    {
        $alheia = $this->outraConversa($this->escritorio('Outro'), 'Joana Alheia', '5561977776666');
        foreach ([RegistrarNotaInternaFerramenta::class, EnviarMensagemFerramenta::class] as $ferramenta) {
            $this->assertRecusa($ferramenta, ['conversa_id' => (int) $alheia->getId(), 'texto' => 'Oi'], ErroDaFerramenta::MOTIVO_NAO_ENCONTRADO);
        }

        $this->mudarConversa($this->conversaId, 'pasta_id', $this->pastaDoCenario(1)->getId());
        foreach ([RegistrarNotaInternaFerramenta::class, EnviarMensagemFerramenta::class] as $ferramenta) {
            $this->assertRecusa($ferramenta, ['conversa_id' => $this->conversaId, 'texto' => 'Oi'], ErroDaFerramenta::MOTIVO_EM_SEGREDO);
        }

        $this->mudarConversa($this->conversaId, 'pasta_id', null);
        $this->mudarConversa($this->conversaId, 'responsavel_id', $this->colegaDoCenario()->getId());
        foreach ([RegistrarNotaInternaFerramenta::class, EnviarMensagemFerramenta::class] as $ferramenta) {
            $this->assertRecusa($ferramenta, ['conversa_id' => $this->conversaId, 'texto' => 'Oi'], ErroDaFerramenta::MOTIVO_NAO_ENCONTRADO);
        }
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM conector_ia_proposta'));
    }

    #[TestDox('enviar_mensagem: devolve a proposta com o primeiro nome e o texto mascarado, sem gravar mensagem')]
    public function testEnviarPropoe(): void
    {
        $saidas = $this->mensagensNoBanco($this->conversaId, 'saida');

        $resposta = $this->executar(EnviarMensagemFerramenta::class, ['conversa_id' => $this->conversaId, 'texto' => 'Maria, o CPF 529.982.247-25 está certo?']);

        self::assertSame('aguardando_confirmacao', $resposta->dados['estado']);
        $resumo = $resposta->dados['proposta']['resumo'];
        self::assertStringStartsWith('DESTINO: Maria, conversa ' . $this->conversaId . '.', $resumo, 'M1: o destino abre o resumo, em destaque');
        self::assertStringContainsString('Maria (conversa ' . $this->conversaId . ')', $resumo);
        self::assertStringNotContainsString('Silva', $resumo);
        self::assertStringNotContainsString('529.982.247-25', $resumo, 'o resumo mascara o texto');
        self::assertSame($saidas, $this->mensagensNoBanco($this->conversaId, 'saida'), 'a proposta não grava mensagem');
        self::assertCount(0, static::getContainer()->get('messenger.transport.whatsapp')->getSent());
    }

    #[TestDox('B10: enviar_mensagem tem limite próprio por pessoa: a 21ª proposta no minuto recusa com a frase fixa e não grava, e a colega do mesmo escritório continua enviando')]
    public function testLimiteDeEnvioPorPessoa(): void
    {
        $colegaId = (int) $this->colegaDoCenario()->getId();
        $daColega = $this->chamadaDe($colegaId);
        // A última chamadaDe: o reset dos serviços também zera o armazenamento do limitador.
        $chamada = $this->chamadaDe($this->pessoaId);
        $ferramenta = static::getContainer()->get(EnviarMensagemFerramenta::class);
        $argumentos = ['conversa_id' => $this->conversaId, 'texto' => 'Oi'];
        for ($i = 0; $i < 20; ++$i) {
            self::assertSame('aguardando_confirmacao', $ferramenta->executar($argumentos, $chamada)->dados['estado']);
        }

        $this->assertLimiteDeEnvio(fn () => $ferramenta->executar($argumentos, $chamada));
        self::assertSame(20, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM conector_ia_proposta'), 'a recusa não grava proposta');
        self::assertSame('aguardando_confirmacao', $ferramenta->executar($argumentos, $daColega)->dados['estado'], 'o limite é da pessoa, não do escritório');
    }

    #[TestDox('B10: o limite de envio do escritório inteiro (soma das pessoas e dos apps) recusa quem ainda não enviou nada, sem gravar')]
    public function testLimiteDeEnvioPorEscritorio(): void
    {
        $chamada = $this->chamadaDe($this->pessoaId);
        // As colegas do escritório já gastaram a cota do minuto pelo conector.
        static::getContainer()->get('limiter.conector_chamada')->create('whatsapp-envio-' . $this->escritorioId)->consume(120);

        $this->assertLimiteDeEnvio(fn () => static::getContainer()->get(EnviarMensagemFerramenta::class)->executar(['conversa_id' => $this->conversaId, 'texto' => 'Oi'], $chamada));
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM conector_ia_proposta'));
    }

    #[TestDox('enviar_mensagem confirmada pelo confirmar_acao: grava a mensagem pendente e a põe na fila do WhatsApp')]
    public function testEnviarConfirmado(): void
    {
        $saidas = $this->mensagensNoBanco($this->conversaId, 'saida');
        $proposta = $this->executar(EnviarMensagemFerramenta::class, ['conversa_id' => $this->conversaId, 'texto' => 'A segunda via vai hoje.']);

        $resposta = $this->confirmar($proposta);

        self::assertSame('confirmada', $resposta->dados['estado']);
        $resultado = $resposta->dados['resultado'];
        self::assertSame('na_fila', $resultado['estado']);
        self::assertSame(EnviarMensagemFerramenta::NA_FILA, $resultado['aviso']);
        self::assertSame($saidas + 1, $this->mensagensNoBanco($this->conversaId, 'saida'));
        $mensagem = $this->em()->find(MensagemDoWhatsapp::class, $resultado['mensagem_id']);
        self::assertNotNull($mensagem);
        self::assertSame('A segunda via vai hoje.', $mensagem->getTexto());
        self::assertSame('pendente', $mensagem->getSituacao()?->value);
        self::assertSame($this->pessoaId, $mensagem->getAutor()?->getId());
        $fila = static::getContainer()->get('messenger.transport.whatsapp')->getSent();
        self::assertCount(1, $fila);
        $envio = $fila[0]->getMessage();
        self::assertInstanceOf(EnviarMensagemDoWhatsapp::class, $envio);
        self::assertSame($resultado['mensagem_id'], $envio->mensagemId);
    }

    #[TestDox('enviar_mensagem: a janela de 24 horas fechou entre a proposta e a confirmação, a reconferência recusa e nada vai à fila')]
    public function testReconferirComJanelaFechada(): void
    {
        $saidas = $this->mensagensNoBanco($this->conversaId, 'saida');
        $proposta = $this->executar(EnviarMensagemFerramenta::class, ['conversa_id' => $this->conversaId, 'texto' => 'A segunda via vai hoje.']);
        $this->mudarConversa($this->conversaId, 'ultima_do_cliente_em', new \DateTimeImmutable('-30 hours'));

        try {
            $this->confirmar($proposta);
            self::fail('deveria recusar com a janela fechada');
        } catch (ErroDaFerramenta $e) {
            self::assertSame(ErroDaFerramenta::MOTIVO_RECUSADA, $e->motivo);
            self::assertSame(MotivoDaRecusaDoEnvio::ForaDaJanela->texto(), $e->getMessage());
        }
        self::assertSame($saidas, $this->mensagensNoBanco($this->conversaId, 'saida'));
        self::assertCount(0, static::getContainer()->get('messenger.transport.whatsapp')->getSent());
    }

    #[TestDox('enviar_mensagem: com a janela já fechada, recusa na hora e nem propõe')]
    public function testEnviarComJanelaFechada(): void
    {
        $this->mudarConversa($this->conversaId, 'ultima_do_cliente_em', new \DateTimeImmutable('-30 hours'));

        $this->assertRecusa(EnviarMensagemFerramenta::class, ['conversa_id' => $this->conversaId, 'texto' => 'Oi'], ErroDaFerramenta::MOTIVO_RECUSADA, MotivoDaRecusaDoEnvio::ForaDaJanela->texto());
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM conector_ia_proposta'));
    }

    #[TestDox('enviar_mensagem: a chave whatsapp desligada depois da proposta barra a confirmação')]
    public function testChaveDesligadaAntesDeConfirmar(): void
    {
        $proposta = $this->executar(EnviarMensagemFerramenta::class, ['conversa_id' => $this->conversaId, 'texto' => 'Oi']);
        $this->desligarAChave();
        // A confirmação chega numa requisição nova do /mcp: sem requisição, o RecursosDoSistema guarda as chaves
        // da primeira leitura (cache de console) e não veria a chave desligada depois da proposta.
        $requisicoes = static::getContainer()->get('request_stack');
        $requisicoes->push(new Request());

        try {
            $this->confirmar($proposta);
            self::fail('deveria recusar com a chave desligada');
        } catch (ErroDaFerramenta $e) {
            self::assertSame(ErroDaFerramenta::MOTIVO_FUNCAO_DESLIGADA, $e->motivo);
        } finally {
            $requisicoes->pop();
        }
        self::assertCount(0, static::getContainer()->get('messenger.transport.whatsapp')->getSent());
    }

    #[TestDox('enviar_mensagem: sem o escopo de escrita, sem permissão e nada é proposto')]
    public function testEnviarSemEscopoDeEscrita(): void
    {
        try {
            static::getContainer()->get(EnviarMensagemFerramenta::class)->executar(['conversa_id' => $this->conversaId, 'texto' => 'Oi'], $this->chamadaDe($this->pessoaId, ['mcp:leitura']));
            self::fail('deveria recusar sem mcp:escrita');
        } catch (ErroDaFerramenta $e) {
            self::assertSame(ErroDaFerramenta::MOTIVO_SEM_PERMISSAO, $e->motivo);
        }
        $this->assertNadaGravado();
    }

    /** @return iterable<string, array{class-string<FerramentaDoConector>}> */
    public static function ferramentasDeGravacao(): iterable
    {
        yield 'registrar_nota_interna' => [RegistrarNotaInternaFerramenta::class];
        yield 'enviar_mensagem' => [EnviarMensagemFerramenta::class];
    }

    /** @param class-string<FerramentaDoConector> $ferramenta */
    #[DataProvider('ferramentasDeGravacao')]
    #[TestDox('$_dataName: sem o módulo whatsapp, sem permissão e nada é gravado')]
    public function testGravacaoSemOModulo(string $ferramenta): void
    {
        $semWhatsapp = $this->colegaDoCenario(['modules.pastas.view']);

        $this->assertRecusa($ferramenta, $this->argumentosValidos(), ErroDaFerramenta::MOTIVO_SEM_PERMISSAO, pessoaId: (int) $semWhatsapp->getId());
        $this->assertNadaGravado();
    }

    /** @param class-string<FerramentaDoConector> $ferramenta */
    #[DataProvider('ferramentasDeGravacao')]
    #[TestDox('$_dataName: a chave whatsapp do Master desligada, função desligada e nada é gravado')]
    public function testGravacaoChaveDesligada(string $ferramenta): void
    {
        $this->desligarAChave();

        $this->assertRecusa($ferramenta, $this->argumentosValidos(), ErroDaFerramenta::MOTIVO_FUNCAO_DESLIGADA);
        $this->assertNadaGravado();
    }

    /** @param class-string<FerramentaDoConector> $ferramenta */
    #[DataProvider('ferramentasDeGravacao')]
    #[TestDox('$_dataName: escritório não liberado pelo Master, recusa sem dizer se a conversa existe e nada é gravado')]
    public function testGravacaoEscritorioNaoLiberado(string $ferramenta): void
    {
        $this->bloquearOEscritorio();

        $this->assertRecusa($ferramenta, $this->argumentosValidos(), ErroDaFerramenta::MOTIVO_RECUSADA, ConversasDoWhatsappNoConector::FORA_DO_ALCANCE);
        $this->assertNadaGravado();
    }

    /** @param class-string<FerramentaDoConector> $ferramenta */
    #[DataProvider('ferramentasDeGravacao')]
    #[TestDox('$_dataName: o Master de fora do escritório (B5), mesmo com o escopo de escrita, é recusado e nada é gravado')]
    public function testGravacaoMasterDeFora(string $ferramenta): void
    {
        $chamada = $this->chamadaDoMasterDeFora(['mcp:leitura', 'mcp:escrita']);

        try {
            static::getContainer()->get($ferramenta)->executar($this->argumentosValidos(), $chamada);
            self::fail('deveria recusar');
        } catch (ErroDaFerramenta $e) {
            self::assertSame(ErroDaFerramenta::MOTIVO_RECUSADA, $e->motivo);
            self::assertSame(ConversasDoWhatsappNoConector::FORA_DO_ALCANCE, $e->getMessage());
        }
        $this->assertNadaGravado();
    }

    /**
     * 6.10, regra 2, e 6.3, item 2: pelo conector o primário não tem o passe. Na conversa que outra pessoa conduz, sem
     * pasta que ele veja, é "não encontrado"; vista pela pasta, recusa como a de qualquer colaborador (aviso V4). Fora
     * do conector, o primário pode escrever nela.
     */
    #[TestDox('o primário do escritório, pelo conector, não escreve na conversa de outro responsável')]
    public function testPrimarioNaoEscreveNaConversaDeOutro(): void
    {
        $primario = (int) $this->primarioDoCenario()->getId();
        $this->mudarConversa($this->conversaId, 'responsavel_id', $this->colegaDoCenario()->getId());
        $conversa = $this->em()->find(ConversaDoWhatsapp::class, $this->conversaId);
        $pessoa = $this->em()->find(User::class, $primario);
        self::assertNotNull($conversa);
        self::assertNotNull($pessoa);
        self::assertFalse(static::getContainer()->get(VisibilidadeDasConversas::class)->ehDeOutro($pessoa, $this->escritorioDoCenario(), $conversa), 'fora do conector, o primário escreve');

        foreach ([RegistrarNotaInternaFerramenta::class, EnviarMensagemFerramenta::class] as $ferramenta) {
            $this->assertRecusa($ferramenta, $this->argumentosValidos(), ErroDaFerramenta::MOTIVO_NAO_ENCONTRADO, pessoaId: $primario);
        }

        $this->mudarConversa($this->conversaId, 'pasta_id', $this->pastaDoCenario()->getId());
        foreach ([RegistrarNotaInternaFerramenta::class, EnviarMensagemFerramenta::class] as $ferramenta) {
            $this->assertRecusa($ferramenta, $this->argumentosValidos(), ErroDaFerramenta::MOTIVO_RECUSADA, ConversasDoWhatsappNoConector::DE_OUTRO_RESPONSAVEL, $primario);
        }
        $this->assertNadaGravado();
    }

    /** @return iterable<string, array{string, string, ?string}> */
    public static function mudancasAntesDeConfirmar(): iterable
    {
        yield 'a conversa passou a estar ligada a pasta em segredo de justiça' => ['segredo', ErroDaFerramenta::MOTIVO_EM_SEGREDO, null];
        yield 'outra pessoa assumiu a conversa (sem pasta, a pessoa deixa de vê-la)' => ['outro_sem_pasta', ErroDaFerramenta::MOTIVO_NAO_ENCONTRADO, null];
        yield 'outra pessoa assumiu a conversa (vista pela pasta)' => ['outro_com_pasta', ErroDaFerramenta::MOTIVO_RECUSADA, ConversasDoWhatsappNoConector::DE_OUTRO_RESPONSAVEL];
        yield 'o contato foi bloqueado (guarda de envio)' => ['bloqueado', ErroDaFerramenta::MOTIVO_RECUSADA, MotivoDaRecusaDoEnvio::Bloqueado->texto()];
        yield 'o escritório deixou de estar liberado pelo Master' => ['nao_liberado', ErroDaFerramenta::MOTIVO_RECUSADA, ConversasDoWhatsappNoConector::FORA_DO_ALCANCE];
    }

    #[DataProvider('mudancasAntesDeConfirmar')]
    #[TestDox('enviar_mensagem: $_dataName entre a proposta e a confirmação, a reconferência recusa e nada vai à fila')]
    public function testReconferirDepoisDeMudar(string $mudanca, string $motivo, ?string $mensagem): void
    {
        $saidas = $this->mensagensNoBanco($this->conversaId, 'saida');
        $proposta = $this->executar(EnviarMensagemFerramenta::class, ['conversa_id' => $this->conversaId, 'texto' => 'A segunda via vai hoje.']);
        $this->mudarAntesDeConfirmar($mudanca);

        try {
            $this->confirmar($proposta);
            self::fail('deveria recusar na reconferência');
        } catch (ErroDaFerramenta $e) {
            self::assertSame($motivo, $e->motivo, $e->getMessage());
            if ($mensagem !== null) {
                self::assertSame($mensagem, $e->getMessage());
            }
        }
        self::assertSame($saidas, $this->mensagensNoBanco($this->conversaId, 'saida'));
        self::assertCount(0, static::getContainer()->get('messenger.transport.whatsapp')->getSent());
    }

    private function mudarAntesDeConfirmar(string $mudanca): void
    {
        switch ($mudanca) {
            case 'segredo':
                $this->mudarConversa($this->conversaId, 'pasta_id', $this->pastaDoCenario(1)->getId());
                break;
            case 'outro_sem_pasta':
                $this->mudarConversa($this->conversaId, 'responsavel_id', $this->colegaDoCenario()->getId());
                break;
            case 'outro_com_pasta':
                $this->mudarConversa($this->conversaId, 'pasta_id', $this->pastaDoCenario()->getId());
                $this->mudarConversa($this->conversaId, 'responsavel_id', $this->colegaDoCenario()->getId());
                break;
            case 'bloqueado':
                $this->bloquearOContato($this->conversaId);
                break;
            case 'nao_liberado':
                $this->bloquearOEscritorio();
                break;
            default:
                self::fail('mudança desconhecida: ' . $mudanca);
        }
    }

    /** @return array{conversa_id: int, texto: string} */
    private function argumentosValidos(): array
    {
        return ['conversa_id' => $this->conversaId, 'texto' => 'Oi'];
    }

    /** Nenhuma nota nova, nenhuma saída, nenhuma proposta e nada na fila do WhatsApp. */
    private function assertNadaGravado(): void
    {
        self::assertSame(1, $this->mensagensNoBanco($this->conversaId, 'nota'), 'só a nota do cenário');
        self::assertSame(1, $this->mensagensNoBanco($this->conversaId, 'saida'), 'só a enviada do cenário');
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM conector_ia_proposta'));
        self::assertCount(0, static::getContainer()->get('messenger.transport.whatsapp')->getSent());
    }

    private function assertLimiteDeEnvio(callable $envio): void
    {
        try {
            $envio();
            self::fail('o envio devia recusar pelo limite');
        } catch (ErroDaFerramenta $e) {
            self::assertSame(EnviarMensagemFerramenta::MOTIVO_LIMITE, $e->motivo);
            self::assertSame(EnviarMensagemFerramenta::LIMITE, $e->getMessage());
        }
    }

    private function confirmar(RespostaDaFerramenta $proposta): RespostaDaFerramenta
    {
        $dados = $proposta->dados['proposta'];

        return $this->executar(ConfirmarAcaoFerramenta::class, ['proposta_id' => $dados['proposta_id'], 'resumo' => $dados['resumo']]);
    }
}
