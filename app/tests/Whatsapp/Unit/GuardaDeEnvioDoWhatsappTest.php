<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Entity\Tenant\Tenant;
use App\Shared\Telefone\TelefoneE164;
use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Enum\MotivoDaRecusaDoEnvio;
use App\Whatsapp\Enum\OrigemDaConexao;
use App\Whatsapp\Enum\SituacaoDoModelo;
use App\Whatsapp\Enum\TipoDeConsentimento;
use App\Whatsapp\Exception\EnvioRecusado;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use App\Whatsapp\Repository\MensagemDoWhatsappRepository;
use App\Whatsapp\Service\GuardaDeEnvioDoWhatsapp;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

#[CoversClass(GuardaDeEnvioDoWhatsapp::class)]
#[CoversClass(MotivoDaRecusaDoEnvio::class)]
#[CoversClass(SituacaoDoModelo::class)]
final class GuardaDeEnvioDoWhatsappTest extends TestCase
{
    private const AGORA = '2026-12-18 15:00:00';

    private Tenant $tenant;
    private ContatoDoWhatsapp $contato;
    private ConversaDoWhatsapp $conversa;

    protected function setUp(): void
    {
        $this->tenant = new Tenant();
        $this->contato = new ContatoDoWhatsapp($this->tenant, TelefoneE164::deDigitos('5561999998888'), null, new \DateTimeImmutable(self::AGORA));
        $this->conversa = new ConversaDoWhatsapp($this->tenant, $this->contato);
    }

    public function testTextoSoComAJanelaAberta(): void
    {
        $guarda = $this->guarda();
        self::assertSame(MotivoDaRecusaDoEnvio::ForaDaJanela, $guarda->motivoParaTexto($this->conversa), 'cliente nunca escreveu');
        self::assertNull($guarda->janelaFechaEm($this->conversa));

        $this->clienteEscreveu('-23 hours -59 minutes');
        self::assertNull($guarda->motivoParaTexto($this->conversa));
        self::assertTrue($guarda->janelaAberta($this->conversa));

        $this->setUp();
        $this->clienteEscreveu('-24 hours');
        self::assertSame(MotivoDaRecusaDoEnvio::ForaDaJanela, $guarda->motivoParaTexto($this->conversa), 'com 24 horas exatas a janela já fechou');
        self::assertEquals(new \DateTimeImmutable(self::AGORA), $guarda->janelaFechaEm($this->conversa));
    }

    public function testBloqueadoNadaSaiNemNaJanela(): void
    {
        $this->clienteEscreveu('-1 hour');
        $this->contato->mudarConsentimento(TipoDeConsentimento::Concedido);
        $this->contato->bloquear(null, new \DateTimeImmutable(self::AGORA));

        self::assertSame(MotivoDaRecusaDoEnvio::Bloqueado, $this->guarda()->motivoParaTexto($this->conversa));
        self::assertSame(MotivoDaRecusaDoEnvio::Bloqueado, $this->guarda()->motivoParaModelo($this->conversa, SituacaoDoModelo::Aprovado));

        $this->contato->desbloquear();
        self::assertNull($this->guarda()->motivoParaTexto($this->conversa));
    }

    public function testDescadastradoNadaSaiNemNaJanela(): void
    {
        $this->clienteEscreveu('-1 hour');
        $this->contato->mudarConsentimento(TipoDeConsentimento::Retirado);

        self::assertSame(MotivoDaRecusaDoEnvio::Descadastrado, $this->guarda()->motivoParaTexto($this->conversa));
        self::assertSame(MotivoDaRecusaDoEnvio::Descadastrado, $this->guarda()->motivoParaModelo($this->conversa, SituacaoDoModelo::Aprovado));
    }

    /** @return iterable<string, array{SituacaoDoModelo}> */
    public static function naoAprovados(): iterable
    {
        foreach ([SituacaoDoModelo::Pendente, SituacaoDoModelo::Rejeitado, SituacaoDoModelo::Pausado, SituacaoDoModelo::Desativado] as $s) {
            yield $s->value => [$s];
        }
    }

    #[DataProvider('naoAprovados')]
    public function testModeloSoAprovadoMesmoNaJanela(SituacaoDoModelo $situacao): void
    {
        $this->clienteEscreveu('-1 hour');
        self::assertSame(MotivoDaRecusaDoEnvio::ModeloNaoAprovado, $this->guarda()->motivoParaModelo($this->conversa, $situacao));
    }

    public function testModeloNaJanelaNaoPedeConsentimentoNemVaga(): void
    {
        $this->clienteEscreveu('-1 hour');
        self::assertNull($this->guarda(limite: 1, ocupadas: 5)->motivoParaModelo($this->conversa, SituacaoDoModelo::Aprovado));
    }

    public function testModeloForaDaJanelaPedeConsentimento(): void
    {
        $this->clienteEscreveu('-3 days');
        self::assertSame(MotivoDaRecusaDoEnvio::SemConsentimento, $this->guarda()->motivoParaModelo($this->conversa, SituacaoDoModelo::Aprovado));

        $this->contato->mudarConsentimento(TipoDeConsentimento::Concedido);
        self::assertNull($this->guarda()->motivoParaModelo($this->conversa, SituacaoDoModelo::Aprovado));
    }

    public function testModeloForaDaJanelaRespeitaOLimiteDeDestinatarios(): void
    {
        $this->contato->mudarConsentimento(TipoDeConsentimento::Concedido);

        self::assertNull($this->guarda(limite: 250, ocupadas: 249)->motivoParaModelo($this->conversa, SituacaoDoModelo::Aprovado));
        self::assertSame(
            MotivoDaRecusaDoEnvio::CotaEsgotada,
            $this->guarda(limite: 250, ocupadas: 250)->motivoParaModelo($this->conversa, SituacaoDoModelo::Aprovado),
        );
        self::assertNull(
            $this->guarda(limite: 250, ocupadas: 250, jaRecebeu: true)->motivoParaModelo($this->conversa, SituacaoDoModelo::Aprovado),
            'quem já recebeu modelo nas 24 horas não ocupa vaga nova',
        );
        self::assertNull(
            $this->guarda(limite: null, ocupadas: 99999)->motivoParaModelo($this->conversa, SituacaoDoModelo::Aprovado),
            'sem o limite lido da Meta, a Meta é quem recusa',
        );
    }

    public function testExigirLancaComOMotivoEOTexto(): void
    {
        try {
            $this->guarda()->exigirTexto($this->conversa);
            self::fail('Deveria recusar fora da janela.');
        } catch (EnvioRecusado $e) {
            self::assertSame(MotivoDaRecusaDoEnvio::ForaDaJanela, $e->motivo);
            self::assertSame(MotivoDaRecusaDoEnvio::ForaDaJanela->texto(), $e->getMessage());
        }

        $this->expectException(EnvioRecusado::class);
        $this->guarda()->exigirModelo($this->conversa, SituacaoDoModelo::Pendente);
    }

    public function testTextosSemTravessao(): void
    {
        foreach (MotivoDaRecusaDoEnvio::cases() as $motivo) {
            self::assertDoesNotMatchRegularExpression('/[—–]/u', $motivo->texto());
        }
    }

    public function testSituacaoDoModeloPeloNomeDaMeta(): void
    {
        self::assertSame(SituacaoDoModelo::Aprovado, SituacaoDoModelo::daMeta('APPROVED'));
        self::assertSame(SituacaoDoModelo::Pendente, SituacaoDoModelo::daMeta('in_appeal'));
        self::assertSame(SituacaoDoModelo::Rejeitado, SituacaoDoModelo::daMeta('REJECTED'));
        self::assertSame(SituacaoDoModelo::Pausado, SituacaoDoModelo::daMeta('PAUSED'));
        self::assertSame(SituacaoDoModelo::Desativado, SituacaoDoModelo::daMeta('PENDING_DELETION'));
        self::assertSame(SituacaoDoModelo::Desativado, SituacaoDoModelo::daMeta('qualquer'));
        self::assertTrue(SituacaoDoModelo::Aprovado->podeSerEnviado());
        self::assertFalse(SituacaoDoModelo::Pausado->podeSerEnviado());
    }

    private function clienteEscreveu(string $haQuanto): void
    {
        $this->conversa->receberDoCliente((new \DateTimeImmutable(self::AGORA))->modify($haQuanto), 'oi');
    }

    private function guarda(?int $limite = null, int $ocupadas = 0, bool $jaRecebeu = false): GuardaDeEnvioDoWhatsapp
    {
        $mensagens = $this->createStub(MensagemDoWhatsappRepository::class);
        $mensagens->method('conversasComModeloDesde')->willReturn($ocupadas);
        $mensagens->method('conversaRecebeuModeloDesde')->willReturn($jaRecebeu);

        $conexao = new ConexaoWhatsapp($this->tenant, OrigemDaConexao::Manual, null, null);
        $conexao->atualizarDaMeta(null, null, $limite, false);
        $conexoes = $this->createStub(ConexaoWhatsappRepository::class);
        $conexoes->method('doEscritorio')->willReturn($conexao);

        return new GuardaDeEnvioDoWhatsapp($mensagens, $conexoes, new MockClock(new \DateTimeImmutable(self::AGORA)));
    }
}
