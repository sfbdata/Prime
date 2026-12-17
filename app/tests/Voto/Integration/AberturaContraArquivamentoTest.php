<?php

declare(strict_types=1);

namespace App\Tests\Voto\Integration;

use App\Entity\Tenant\Tenant;
use App\Tests\Voto\Support\ComOutraMesa;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Enum\OrdemDasCandidaturas;
use App\Voto\Enum\SigiloDoVoto;
use App\Voto\UseCase\AbrirPautaUseCase;
use App\Voto\UseCase\ArquivarAssembleiaUseCase;
use App\Voto\UseCase\CancelarPautaUseCase;
use App\Voto\UseCase\DevolverPautaUseCase;
use App\Voto\UseCase\ExecutarProgramacaoDasPautasUseCase;
use App\Voto\UseCase\RetirarPautaDaOrdemDoDiaUseCase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A assembleia é arquivada no mesmo instante em que uma pauta dela abre, volta à ordem do dia, é retirada ou cancelada,
 * ou em que outra mesa também arquiva. São duas conexões de verdade: esta leu a assembleia ainda ativa, espera a trava da
 * pauta e tem de decidir com a assembleia já arquivada, senão a votação ficaria aberta numa assembleia que ninguém mais
 * conduz.
 */
#[CoversNothing]
#[Group('voto')]
final class AberturaContraArquivamentoTest extends KernelTestCase
{
    use ComOutraMesa;

    protected function setUp(): void
    {
        self::bootKernel();
    }

    #[TestDox('A mesa abre a pauta durante o arquivamento: a abertura é recusada')]
    public function testAberturaPelaMesa(): void
    {
        $cenario = $this->cenarioConfirmadoPorFora();

        self::assertSame(['estado' => 'aguardando', 'retirada' => false], $this->duranteAOutraMesa($cenario, ['acao' => 'arquivar'], fn (Tenant $tenant) => $this->recusa(
            'Votação arquivada: desarquive antes de abrir.',
            static fn () => static::getContainer()->get(AbrirPautaUseCase::class)->executar($tenant, $cenario['assembleiaId'], $cenario['pautaId'], 1, null, 'Mesa'),
        )));
    }

    #[TestDox('O horário programado chega durante o arquivamento: a pauta não abre')]
    public function testAberturaPorProgramacao(): void
    {
        $cenario = $this->cenarioConfirmadoPorFora(static fn (PautaDaAssembleia $pauta) => $pauta->definirParticipacao(
            new \DateTimeImmutable('-1 hour'),
            new \DateTimeImmutable('+1 hour'),
            [],
            OrdemDasCandidaturas::cases()[0],
            SigiloDoVoto::cases()[0],
        ));

        self::assertSame(['estado' => 'aguardando', 'retirada' => false], $this->duranteAOutraMesa($cenario, ['acao' => 'arquivar'], static function (): void {
            static::getContainer()->get(ExecutarProgramacaoDasPautasUseCase::class)->executar();
        }));
    }

    #[TestDox('A mesa devolve uma pauta retirada durante o arquivamento: a devolução é recusada')]
    public function testDevolucao(): void
    {
        $cenario = $this->cenarioConfirmadoPorFora(null, static fn (PautaDaAssembleia $pauta) => $pauta->retirarDePauta('Falta de documento', 'Mesa'));

        self::assertSame(['estado' => 'aguardando', 'retirada' => true], $this->duranteAOutraMesa($cenario, ['acao' => 'arquivar'], fn (Tenant $tenant) => $this->recusa(
            'Votação arquivada: desarquive antes de devolver a pauta.',
            static fn () => static::getContainer()->get(DevolverPautaUseCase::class)->executar($tenant, $cenario['assembleiaId'], $cenario['pautaId'], 'Mesa'),
        )));
    }

    #[TestDox('A mesa retira ou cancela a pauta durante o arquivamento: recusa e a pauta fica como estava')]
    #[DataProvider('retiradas')]
    public function testRetiradaECancelamento(string $caso): void
    {
        $cenario = $this->cenarioConfirmadoPorFora();

        self::assertSame(['estado' => 'aguardando', 'retirada' => false], $this->duranteAOutraMesa($cenario, ['acao' => 'arquivar'], fn (Tenant $tenant) => $this->recusa(
            'Votação arquivada: desarquive antes de retirar a pauta.',
            static fn () => static::getContainer()->get($caso)->executar($tenant, $cenario['assembleiaId'], $cenario['pautaId'], 'Falta de documento', 'Mesa'),
        )));
    }

    /** @return iterable<string, array{class-string}> */
    public static function retiradas(): iterable
    {
        yield 'retirar' => [RetirarPautaDaOrdemDoDiaUseCase::class];
        yield 'cancelar' => [CancelarPautaUseCase::class];
    }

    #[TestDox('Duas mesas arquivam ao mesmo tempo: a segunda é recusada e o motivo da primeira fica')]
    public function testDoisArquivamentos(): void
    {
        $cenario = $this->cenarioConfirmadoPorFora();

        $this->duranteAOutraMesa(
            $cenario,
            ['acao' => 'arquivar'],
            fn (Tenant $tenant) => $this->recusa(
                'Votação já arquivada.',
                static fn () => static::getContainer()->get(ArquivarAssembleiaUseCase::class)->executar($tenant, $cenario['assembleiaId'], 'Outro motivo', 'Segunda mesa'),
            ),
            static fn (Connection $conexao) => self::assertSame(
                ['arquivada_motivo' => 'Criada em duplicidade', 'arquivada_por_nome' => 'Mesa'],
                $conexao->fetchAssociative('SELECT arquivada_motivo, arquivada_por_nome FROM voto.assembleia WHERE id = ?', [$cenario['assembleiaId']]),
            ),
        );
    }
}
