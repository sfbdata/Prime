<?php

declare(strict_types=1);

namespace App\Tests\Voto\Functional;

use App\Entity\Tenant\Tenant;
use App\Tests\Factory\Tenant\TenantFactory;
use App\Tests\Factory\Voto\AssembleiaFactory;
use App\Tests\Factory\Voto\PautaDaAssembleiaFactory;
use App\Tests\Factory\Voto\UnidadeDaAssembleiaFactory;
use App\Voto\DTO\ComprovanteDeParticipacao;
use App\Voto\DTO\RegistrarVotoInput;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\LiberacaoDoVoto;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Message\EnviarComprovanteDoVoto;
use App\Voto\MessageHandler\EnviarComprovanteDoVotoHandler;
use App\Voto\Repository\ParticipacaoNaPautaRepository;
use App\Voto\Service\CorreioDoComprovante;
use App\Voto\UseCase\EnviarComprovanteDoVotoUseCase;
use App\Voto\UseCase\RegistrarVotoUseCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Zenstruck\Foundry\Test\Factories;

/**
 * Envio automático do comprovante (desenho "18 - Voto - VS 09.12.26", bloco 1), contra o banco: o voto pede o envio
 * pela fila `comercial`; o handler envia uma vez só (claim atômico em `comprovante_enviado_em`), não envia sem e-mail nem
 * na simulação, e a falha do envio devolve o claim para a próxima tentativa.
 */
#[CoversClass(EnviarComprovanteDoVotoUseCase::class)]
#[CoversClass(EnviarComprovanteDoVotoHandler::class)]
#[CoversClass(ParticipacaoNaPautaRepository::class)]
#[Group('voto')]
final class EnviarComprovanteDoVotoNoBancoTest extends KernelTestCase
{
    use Factories;

    private EntityManagerInterface $em;
    /** @var list<array{string, ComprovanteDeParticipacao}> */
    private array $enviados = [];
    private ?\Throwable $falhaDoCorreio = null;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $teste = $this;
        static::getContainer()->set(CorreioDoComprovante::class, new class ($teste) implements CorreioDoComprovante {
            public function __construct(private readonly EnviarComprovanteDoVotoNoBancoTest $teste)
            {
            }

            public function enviar(string $destinatario, ComprovanteDeParticipacao $comprovante): void
            {
                $this->teste->anotarEnvio($destinatario, $comprovante);
            }
        });
    }

    /** @internal o correio falso do setUp anota aqui (ou falha, se o teste pediu) */
    public function anotarEnvio(string $destinatario, ComprovanteDeParticipacao $comprovante): void
    {
        if (null !== $this->falhaDoCorreio) {
            throw $this->falhaDoCorreio;
        }
        $this->enviados[] = [$destinatario, $comprovante];
    }

    #[TestDox('O voto pede o envio pela fila comercial; duas entregas da mesma mensagem enviam uma vez só')]
    public function testVotoPedeEEnviaUmaVezSo(): void
    {
        [$unidade, $pauta] = $this->unidadeComPautaAberta('morador@example.invalid');

        $this->votar($unidade, $pauta);

        $fila = static::getContainer()->get('messenger.transport.comercial');
        self::assertInstanceOf(InMemoryTransport::class, $fila);
        $mensagens = array_values(array_filter(
            array_map(static fn ($envelope): object => $envelope->getMessage(), $fila->getSent()),
            static fn (object $m): bool => $m instanceof EnviarComprovanteDoVoto,
        ));
        self::assertCount(1, $mensagens);
        $handler = static::getContainer()->get(EnviarComprovanteDoVotoHandler::class);
        $handler($mensagens[0]);
        $handler($mensagens[0]);

        self::assertCount(1, $this->enviados, 'a segunda entrega perde o claim');
        self::assertSame('morador@example.invalid', $this->enviados[0][0]);
        self::assertSame($pauta->getTitulo(), $this->enviados[0][1]->pauta);
        self::assertStringStartsWith('BJV-', $this->enviados[0][1]->codigo);
        self::assertNotNull($this->enviadoEm($mensagens[0]->participacaoId));
    }

    #[TestDox('Unidade sem e-mail: o voto não pede envio e o handler sai sem marcar')]
    public function testSemEmailNaoEnvia(): void
    {
        [$unidade, $pauta] = $this->unidadeComPautaAberta(null);
        $this->votar($unidade, $pauta);
        $id = $this->participacaoId($unidade, $pauta);

        static::getContainer()->get(EnviarComprovanteDoVotoHandler::class)(new EnviarComprovanteDoVoto($id));

        self::assertSame([], $this->enviados);
        self::assertNull($this->enviadoEm($id));
    }

    #[TestDox('Simulação: o handler não envia nem marca, mesmo com e-mail')]
    public function testSimulacaoNaoEnvia(): void
    {
        [$unidade, $pauta] = $this->unidadeComPautaAberta('morador@example.invalid');
        $this->votar($unidade, $pauta);
        $id = $this->participacaoId($unidade, $pauta);
        $this->em->getConnection()->executeStatement('UPDATE voto.assembleia SET simulacao = true WHERE id = ?', [$unidade->getAssembleia()->getId()]);
        $this->em->clear();

        static::getContainer()->get(EnviarComprovanteDoVotoHandler::class)(new EnviarComprovanteDoVoto($id));

        self::assertSame([], $this->enviados);
        self::assertNull($this->enviadoEm($id));
    }

    #[TestDox('Falha do SMTP: devolve o claim e relança (a fila tenta de novo); a próxima entrega envia')]
    public function testFalhaDevolveOClaim(): void
    {
        [$unidade, $pauta] = $this->unidadeComPautaAberta('morador@example.invalid');
        $this->votar($unidade, $pauta);
        $id = $this->participacaoId($unidade, $pauta);
        $handler = static::getContainer()->get(EnviarComprovanteDoVotoHandler::class);
        $this->falhaDoCorreio = new TransportException('SMTP fora do ar');

        try {
            $handler(new EnviarComprovanteDoVoto($id));
            self::fail('A falha do envio devia voltar para a fila.');
        } catch (TransportException) {
            self::assertNull($this->enviadoEm($id), 'o claim volta a NULL');
        }

        $this->falhaDoCorreio = null;
        $handler(new EnviarComprovanteDoVoto($id));
        self::assertCount(1, $this->enviados);
        self::assertNotNull($this->enviadoEm($id));
    }

    #[TestDox('Participação que sumiu (simulação reiniciada): sai sem enviar')]
    public function testParticipacaoInexistenteNaoEnvia(): void
    {
        static::getContainer()->get(EnviarComprovanteDoVotoHandler::class)(new EnviarComprovanteDoVoto(999999999));

        self::assertSame([], $this->enviados);
    }

    /** @return array{UnidadeDaAssembleia, PautaDaAssembleia} */
    private function unidadeComPautaAberta(?string $email): array
    {
        $tenant = TenantFactory::createOne()->_real();
        $this->liberar($tenant);
        $assembleia = AssembleiaFactory::new()->publicada()->create(['tenant' => $tenant])->_real();
        self::assertInstanceOf(Assembleia::class, $assembleia);
        $pauta = PautaDaAssembleiaFactory::new()->comOpcoesPadrao()->aberta()->create(['assembleia' => $assembleia])->_real();
        $unidade = UnidadeDaAssembleiaFactory::createOne(['assembleia' => $assembleia, 'email' => $email])->_real();

        return [$unidade, $pauta];
    }

    private function votar(UnidadeDaAssembleia $unidade, PautaDaAssembleia $pauta): void
    {
        $opcao = $pauta->getOpcoesDeVoto()[0];
        static::getContainer()->get(RegistrarVotoUseCase::class)->executar(
            RegistrarVotoInput::deUma(UnidadeDaAssembleiaFactory::tokenDe($unidade), (int) $pauta->getId(), (int) $opcao->getId()),
        );
    }

    private function participacaoId(UnidadeDaAssembleia $unidade, PautaDaAssembleia $pauta): int
    {
        return (int) $this->em->getConnection()->fetchOne(
            'SELECT id FROM voto.assembleia_participacao WHERE unidade_id = ? AND pauta_id = ?',
            [$unidade->getId(), $pauta->getId()],
        );
    }

    private function enviadoEm(int $participacaoId): ?string
    {
        $valor = $this->em->getConnection()->fetchOne('SELECT comprovante_enviado_em FROM voto.assembleia_participacao WHERE id = ?', [$participacaoId]);

        return false === $valor ? null : $valor;
    }

    private function liberar(Tenant $tenant): void
    {
        $liberacao = new LiberacaoDoVoto($tenant);
        $liberacao->liberar();
        $this->em->persist($liberacao);
        $this->em->flush();
    }
}
