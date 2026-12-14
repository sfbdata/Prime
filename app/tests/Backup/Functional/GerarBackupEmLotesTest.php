<?php

declare(strict_types=1);

namespace App\Tests\Backup\Functional;

use App\Backup\Armazenamento\ChavesDeBackup;
use App\Backup\Coletor\ColetorDeCalculos;
use App\Backup\Coletor\ColetorDePastas;
use App\Backup\Coletor\ColetorDoBackup;
use App\Backup\Entity\PedidoDeBackup;
use App\Backup\Enum\SituacaoDoBackup;
use App\Backup\Message\GerarBackup;
use App\Backup\MessageHandler\GerarBackupHandler;
use App\Backup\Service\DadosDaPastaParaBackup;
use App\Backup\Service\DonoDoEscritorio;
use App\Backup\Service\GuardaDoZip;
use App\Backup\Service\ZipDoBackup;
use App\Backup\UseCase\BaixarBackupUseCase;
use App\Backup\UseCase\MontarBackupUseCase;
use App\Calculo\Entity\CalculoEmitido;
use App\Entity\Auth\User;
use App\Entity\Notificacao;
use App\Entity\Tenant\Tenant;
use App\Pasta\Service\AcessoAPasta;
use App\Pasta\Service\EscopoDePastas;
use App\Pasta\Service\VisibilidadeDasAbasDaPasta;
use App\Service\NotificacaoService;
use App\Service\PermissionChecker;
use App\Shared\Armazenamento\CategoriaComIsolamentoFisico;
use App\Shared\Armazenamento\EscopoDeArquivo;
use App\Shared\Armazenamento\RemocaoAposTransacao;
use App\Tests\Shared\Doubles\DepositoNoR2Simulado;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * O handler com coletores de verdade, lote 1: o EntityManager é solto no meio da montagem, como em todo escritório com
 * mais de um lote de dados. O pedido carregado antes da montagem fica destacado, e mesmo assim tem que terminar.
 */
#[CoversClass(GerarBackupHandler::class)]
final class GerarBackupEmLotesTest extends KernelTestCase
{
    use MontaBackupDeTesteTrait;

    private const AGORA = '2026-11-23 10:00:00';

    private Tenant $tenant;
    private User $dono;
    private int $pedidoId;

    protected function setUp(): void
    {
        $this->iniciarBackupDeTeste();
        [$this->dono, $this->tenant] = $this->criarEscritorio();
        $this->tenant->setCriadoPor($this->dono);
        foreach (['PASTA UM', 'PASTA DOIS', 'PASTA TRES'] as $cliente) {
            $this->criarPasta($this->tenant, $cliente)->setResponsavel($this->dono);
        }
        foreach (['CALC-UM', 'CALC-DOIS'] as $numero) {
            $this->em()->persist(new CalculoEmitido($this->tenant, $this->dono, $numero, new \DateTimeImmutable('2026-11-01'), new \DateTimeImmutable('2026-10-31'), '10.00', hash('sha256', $numero)));
        }
        $pedido = new PedidoDeBackup($this->tenant, $this->dono, new \DateTimeImmutable(self::AGORA));
        $this->em()->persist($pedido);
        $this->em()->flush();
        $this->pedidoId = (int) $pedido->getId();
    }

    /** @return list<ColetorDoBackup> */
    private function coletores(int $lote): array
    {
        $c         = static::getContainer();
        $permissao = $c->get(PermissionChecker::class);

        return [
            new ColetorDePastas($permissao, $c->get(AcessoAPasta::class), $c->get(EscopoDePastas::class), $c->get(VisibilidadeDasAbasDaPasta::class), new DadosDaPastaParaBackup($this->em()), $this->em(), $lote),
            new ColetorDeCalculos($permissao, $this->em(), $lote),
        ];
    }

    private function guarda(): GuardaDoZip
    {
        return new GuardaDoZip($this->duble->memoria, new RemocaoAposTransacao($this->duble->memoria, new NullLogger()), DepositoNoR2Simulado::desligado(), new NullLogger());
    }

    /** @param list<ColetorDoBackup> $depois coletores que rodam depois dos de verdade */
    private function gerar(array $depois = [], ?NotificacaoService $sino = null): void
    {
        $c       = static::getContainer();
        $relogio = new MockClock(self::AGORA);
        $montar  = new MontarBackupUseCase($this->duble->memoria, $this->guarda(), $relogio, [...$this->coletores(1), ...$depois], $this->em());

        (new GerarBackupHandler(
            $this->em()->getRepository(PedidoDeBackup::class),
            $montar,
            $this->guarda(),
            $sino ?? $c->get(NotificacaoService::class),
            $this->em(),
            $c->get('doctrine'),
            $relogio,
            new NullLogger(),
            new DonoDoEscritorio(),
        ))(new GerarBackup($this->pedidoId));
    }

    private function pedidoNoBanco(): PedidoDeBackup
    {
        $this->em()->clear();

        return $this->em()->find(PedidoDeBackup::class, $this->pedidoId) ?? self::fail('O pedido sumiu.');
    }

    private function sinos(string $tipo): int
    {
        return $this->em()->getRepository(Notificacao::class)->count(['usuario' => $this->dono->getId(), 'tenant' => $this->tenant->getId(), 'tipo' => $tipo]);
    }

    private function zipsGuardados(): int
    {
        return iterator_count($this->duble->memoria->listar(EscopoDeArquivo::deTenant((int) $this->tenant->getId()), CategoriaComIsolamentoFisico::BACKUP_ZIP));
    }

    #[TestDox('EntityManager limpo no meio da montagem: o pedido fica pronto, com chave, tamanho, aviso no sino e download')]
    public function testTerminaProntoComEntityManagerLimpoNoMeio(): void
    {
        $this->gerar();

        $pedido = $this->pedidoNoBanco();
        self::assertSame(SituacaoDoBackup::Pronto, $pedido->getSituacao());
        self::assertNotNull($pedido->getChaveArquivo());
        self::assertEquals(new \DateTimeImmutable('2026-11-30 10:00:00'), $pedido->getExpiraEm());
        self::assertSame(1, $this->sinos(GerarBackupHandler::TIPO_PRONTO));
        self::assertSame(0, $this->sinos(GerarBackupHandler::TIPO_FALHOU));

        $baixar = new BaixarBackupUseCase($this->em()->getRepository(PedidoDeBackup::class), $this->guarda(), $this->em(), new MockClock(self::AGORA), new DonoDoEscritorio());
        $backup = $baixar->executar($this->pedidoId, $pedido->getUsuario(), $pedido->getTenant());
        $bytes  = $this->duble->memoria->ler($backup->chave);
        self::assertSame($pedido->getTamanhoBytes(), \strlen($bytes));
        self::assertSame($pedido->getSha256(), hash('sha256', $bytes));
        $conteudo = self::tudo($this->abrirZip($bytes));
        foreach (['PASTA UM', 'PASTA DOIS', 'PASTA TRES', 'CALC-UM', 'CALC-DOIS'] as $esperado) {
            self::assertStringContainsString($esperado, $conteudo);
        }
    }

    #[TestDox('O sino falha: o backup continua pronto, com o ZIP guardado, e a próxima gravação funciona')]
    public function testFalhaNoSinoNaoPerdeOBackup(): void
    {
        // Como um erro de verdade: o aviso entra no EntityManager e a gravação dele é recusada.
        $sino = $this->createStub(NotificacaoService::class);
        $sino->method('criarNotificacao')->willReturnCallback(function (): never {
            $this->em()->persist((new Notificacao())->setTipo('sem dono'));

            throw new \RuntimeException('sino fora do ar');
        });

        $this->gerar(sino: $sino);
        $this->em()->flush(); // o aviso recusado não ficou na fila de gravação

        $pedido = $this->pedidoNoBanco();
        self::assertSame(SituacaoDoBackup::Pronto, $pedido->getSituacao());
        self::assertTrue($this->duble->memoria->existe(ChavesDeBackup::zip($pedido)));
        self::assertSame(0, $this->sinos(GerarBackupHandler::TIPO_FALHOU));
    }

    #[TestDox('Erro depois de soltar o EntityManager, com gravação inválida na fila: o pedido termina falhou, com aviso')]
    public function testErroDepoisDoClearTerminaFalhou(): void
    {
        $this->gerar([$this->coletorQue(function (): never {
            $this->em()->persist((new Notificacao())->setTipo('sem dono'));

            throw new \RuntimeException('quebrou no meio');
        })]);

        self::assertSame(SituacaoDoBackup::Falhou, $this->pedidoNoBanco()->getSituacao());
        self::assertSame(1, $this->sinos(GerarBackupHandler::TIPO_FALHOU));
        self::assertSame(0, $this->zipsGuardados());
    }

    #[TestDox('O pedido passou a ser de outra pessoa durante a montagem: falhou, e o ZIP da primeira não fica')]
    public function testPedidoDeOutraPessoaDepoisDaMontagem(): void
    {
        $outra = $this->criarColaborador($this->tenant);
        $this->em()->flush();
        $outraId = (int) $outra->getId();

        $this->gerar([$this->coletorQue(function () use ($outraId): void {
            $this->em()->getConnection()->executeStatement('UPDATE pedido_de_backup SET usuario_id = ? WHERE id = ?', [$outraId, $this->pedidoId]);
        })]);

        $pedido = $this->pedidoNoBanco();
        self::assertSame(SituacaoDoBackup::Falhou, $pedido->getSituacao());
        self::assertNull($pedido->getChaveArquivo());
        self::assertSame(0, $this->zipsGuardados());
        self::assertSame(0, $this->sinos(GerarBackupHandler::TIPO_PRONTO));
    }

    private function coletorQue(\Closure $acao): ColetorDoBackup
    {
        return new class ($acao) implements ColetorDoBackup {
            public function __construct(private readonly \Closure $acao)
            {
            }

            public function coletar(User $usuario, Tenant $tenant, ZipDoBackup $zip): void
            {
                ($this->acao)();
            }
        };
    }
}
