<?php

declare(strict_types=1);

namespace App\Tests\Voto\Integration;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Voto\DTO\IncluirParticipanteInput;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\OpcaoDaPauta;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Enum\PesoDoVoto;
use App\Voto\Service\TokenDaUnidade;
use App\Voto\UseCase\IncluirParticipanteUseCase;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A mesa encerra uma pauta no mesmo instante em que a Administração inclui um participante (spec
 * voto-incluir-participante-1612). São duas conexões de verdade: a inclusão leu a pauta aberta, espera a trava e tem de
 * decidir com o estado já encerrado, senão a unidade nova entraria no quórum de uma votação terminada.
 */
#[CoversNothing]
#[Group('voto')]
final class InclusaoContraEncerramentoTest extends KernelTestCase
{
    /** @var array<string, mixed> */
    private array $parametros = [];

    protected function setUp(): void
    {
        self::bootKernel();
    }

    #[TestDox('Encerramento em curso: a inclusão espera e a pauta recém-encerrada fica sem a unidade nova')]
    public function testEsperaOEncerramento(): void
    {
        $cenario = $this->cenarioConfirmadoPorFora();
        $conexao = $this->em()->getConnection();
        $conexao->beginTransaction();
        try {
            $conexao->executeStatement("SET LOCAL lock_timeout = '15s'");
            $mesa = $this->encerrarEmOutroProcesso($cenario + ['pid' => (int) $conexao->fetchOne('SELECT pg_backend_pid()')], $canais);
            try {
                self::assertSame('pauta', trim((string) fgets($canais[1])), 'a mesa travou a pauta');
                $this->incluir($cenario);
            } finally {
                $fim = trim((string) stream_get_contents($canais[1]) . (string) stream_get_contents($canais[2]));
                proc_close($mesa);
            }

            self::assertSame('confirmou', $fim);
            $versoes = $conexao->fetchFirstColumn('SELECT versao_da_lista FROM voto.assembleia_pauta WHERE assembleia_id = ? ORDER BY ordem', [$cenario['assembleiaId']]);
            self::assertSame([1, null], $versoes, 'a pauta encerrada durante a espera fica na lista da abertura');
            self::assertSame(2, (int) $conexao->fetchOne('SELECT max(versao_da_lista) FROM voto.assembleia_unidade WHERE assembleia_id = ?', [$cenario['assembleiaId']]));
        } finally {
            // Desfaz o savepoint para soltar as linhas: o DAMA só desfaz a transação dele no fim da execução inteira.
            try {
                $conexao->rollBack();
            } finally {
                $this->apagarPorFora($cenario['tenantId']);
            }
        }
    }

    /** @param array{assembleiaId: int, pautaId: int, tenantId: int} $cenario */
    private function incluir(array $cenario): void
    {
        $tenant = $this->em()->find(Tenant::class, $cenario['tenantId']);
        self::assertInstanceOf(Tenant::class, $tenant);
        $master = (new User())->setEmail('master@exemplo.com')->setRoles(['ROLE_SUPER_ADMIN']);

        static::getContainer()->get(IncluirParticipanteUseCase::class)
            ->executar($tenant, $cenario['assembleiaId'], new IncluirParticipanteInput('201', motivo: 'Faltou na planilha'), $master, 'Master');
    }

    /**
     * @param array<string, mixed>      $cenario
     * @param array<int, resource>|null $canais
     *
     * @return resource
     */
    private function encerrarEmOutroProcesso(array $cenario, ?array &$canais)
    {
        $mesa = proc_open(
            [\PHP_BINARY, __DIR__ . '/../Support/encerramento_concorrente.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $canais,
            null,
            array_merge(getenv(), ['VOTO_TRAVA' => json_encode($this->parametros + $cenario, \JSON_THROW_ON_ERROR)]),
        );
        self::assertIsResource($mesa);

        return $mesa;
    }

    /** @return array{assembleiaId: int, pautaId: int, tenantId: int} */
    private function cenarioConfirmadoPorFora(): array
    {
        $doTeste = $this->em();
        $this->parametros = array_intersect_key($doTeste->getConnection()->getParams(), array_flip(['driver', 'host', 'port', 'dbname', 'user', 'password', 'charset', 'serverVersion']));
        $conexao = DriverManager::getConnection($this->parametros);
        $em = new EntityManager($conexao, $doTeste->getConfiguration());

        $tokens = static::getContainer()->get(TokenDaUnidade::class);
        $semente = $tokens->novaSemente();
        $tenant = (new Tenant())->setName('Escritório da inclusão ' . uniqid())->setIsActive(true);
        $assembleia = new Assembleia($tenant, 'Assembleia da inclusão', PesoDoVoto::Unidade, 'Gestor');
        $entidades = [$tenant, $assembleia];
        foreach ([1, 2] as $ordem) {
            $pauta = new PautaDaAssembleia($assembleia, $ordem, 'Pauta ' . $ordem);
            $entidades = [...$entidades, $pauta, new OpcaoDaPauta($pauta, 1, 'Sim', false), new OpcaoDaPauta($pauta, 2, 'Não', false)];
        }
        $entidades[] = new UnidadeDaAssembleia($assembleia, '101', $semente, $tokens->hash($tokens->token($semente)), 'A');
        $assembleia->publicar(new \DateTimeImmutable('-1 hour'));
        foreach ($assembleia->getPautas() as $pauta) {
            $pauta->abrir('Mesa', 1, null);
        }
        foreach ($entidades as $entidade) {
            $em->persist($entidade);
        }
        $em->flush();
        $conexao->close();

        return ['assembleiaId' => (int) $assembleia->getId(), 'pautaId' => (int) $assembleia->getPautas()->first()->getId(), 'tenantId' => (int) $tenant->getId()];
    }

    /** O resto do cenário cai em cascata com o escritório. */
    private function apagarPorFora(int $tenantId): void
    {
        $conexao = DriverManager::getConnection($this->parametros);
        $conexao->executeStatement('DELETE FROM tenant WHERE id = ?', [$tenantId]);
        $conexao->close();
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
