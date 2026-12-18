<?php

declare(strict_types=1);

namespace App\Tests\Voto\Support;

use App\Entity\Tenant\Tenant;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\OpcaoDaPauta;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Enum\PesoDoVoto;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Service\TokenDaUnidade;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;

/** Duas mesas em duas conexões de verdade: a outra é o processo encerramento_concorrente.php, que confirma enquanto esta espera. */
trait ComOutraMesa
{
    /** @var array<string, mixed> */
    private array $parametros = [];

    /**
     * Faz a `$acao` enquanto a outra mesa segura a trava da pauta e devolve a pauta gravada (null se foi apagada).
     *
     * @param array{assembleiaId: int, pautaId: int, tenantId: int} $cenario
     * @param array{acao: string, primeira?: bool}                  $outraMesa
     * @param callable(Tenant): void                                $acao
     * @param (callable(Connection): void)|null                     $conferir roda antes de desfazer tudo
     *
     * @return array{estado: string, retirada: bool}|null
     */
    private function duranteAOutraMesa(array $cenario, array $outraMesa, callable $acao, ?callable $conferir = null): ?array
    {
        $conexao = $this->em()->getConnection();
        $conexao->beginTransaction();
        try {
            $conexao->executeStatement("SET LOCAL lock_timeout = '15s'");
            $tenant = $this->em()->find(Tenant::class, $cenario['tenantId']);
            self::assertInstanceOf(Tenant::class, $tenant);
            $mesa = $this->outroProcesso($outraMesa + $cenario + ['pid' => (int) $conexao->fetchOne('SELECT pg_backend_pid()')], $canais);
            try {
                self::assertSame('pauta', trim((string) fgets($canais[1])), 'a outra mesa travou a pauta');
                $acao($tenant);
            } finally {
                $fim = trim((string) stream_get_contents($canais[1]) . (string) stream_get_contents($canais[2]));
                proc_close($mesa);
            }

            self::assertSame('confirmou', $fim);
            if (null !== $conferir) {
                $conferir($conexao);
            }

            return $conexao->fetchAssociative('SELECT estado, retirada_em IS NOT NULL AS retirada FROM voto.assembleia_pauta WHERE id = ?', [$cenario['pautaId']]) ?: null;
        } finally {
            // Desfaz o savepoint para soltar as linhas antes do DELETE: o DAMA só desfaz a transação dele depois deste teste.
            try {
                $conexao->rollBack();
            } finally {
                $this->apagarPorFora($cenario['tenantId']);
            }
        }
    }

    private function recusa(string $mensagem, callable $acao): void
    {
        try {
            $acao();
        } catch (OperacaoInvalidaNaAssembleiaException $recusa) {
            self::assertSame($mensagem, $recusa->getMessage());

            return;
        }
        self::fail('A ação passou sem ver o que a outra mesa confirmou.');
    }

    /**
     * @param array<string, mixed>      $dados
     * @param array<int, resource>|null $canais
     *
     * @return resource
     */
    private function outroProcesso(array $dados, ?array &$canais)
    {
        $mesa = proc_open(
            [\PHP_BINARY, __DIR__ . '/encerramento_concorrente.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $canais,
            null,
            array_merge(getenv(), ['VOTO_TRAVA' => json_encode($this->parametros + $dados, \JSON_THROW_ON_ERROR)]),
        );
        self::assertIsResource($mesa);

        return $mesa;
    }

    /**
     * Uma assembleia publicada com uma pauta aguardando, gravada por outra conexão para o outro processo enxergar.
     *
     * @param (callable(PautaDaAssembleia): void)|null $emRascunho
     * @param (callable(PautaDaAssembleia): void)|null $publicada
     *
     * @return array{assembleiaId: int, pautaId: int, tenantId: int}
     */
    private function cenarioConfirmadoPorFora(?callable $emRascunho = null, ?callable $publicada = null): array
    {
        $doTeste = $this->em();
        $this->parametros = array_intersect_key($doTeste->getConnection()->getParams(), array_flip(['driver', 'host', 'port', 'dbname', 'user', 'password', 'charset', 'serverVersion']));
        $conexao = DriverManager::getConnection($this->parametros);
        $em = new EntityManager($conexao, $doTeste->getConfiguration());

        $tokens = static::getContainer()->get(TokenDaUnidade::class);
        $semente = $tokens->novaSemente();
        $tenant = (new Tenant())->setName('Escritório de duas mesas ' . uniqid())->setIsActive(true);
        $assembleia = new Assembleia($tenant, 'Assembleia de duas mesas', PesoDoVoto::Unidade, 'Gestor');
        $pauta = new PautaDaAssembleia($assembleia, 1, 'Pauta');
        $entidades = [$tenant, $assembleia, $pauta, new OpcaoDaPauta($pauta, 1, 'Sim', false), new OpcaoDaPauta($pauta, 2, 'Não', false)];
        $entidades[] = new UnidadeDaAssembleia($assembleia, '101', $semente, $tokens->hash($tokens->token($semente)), 'A');
        if (null !== $emRascunho) {
            $emRascunho($pauta);
        }
        $assembleia->publicar(new \DateTimeImmutable('-2 hours'));
        if (null !== $publicada) {
            $publicada($pauta);
        }
        foreach ($entidades as $entidade) {
            $em->persist($entidade);
        }
        $em->flush();
        $conexao->close();

        return ['assembleiaId' => (int) $assembleia->getId(), 'pautaId' => (int) $pauta->getId(), 'tenantId' => (int) $tenant->getId()];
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
