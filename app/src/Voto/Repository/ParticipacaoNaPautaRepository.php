<?php

declare(strict_types=1);

namespace App\Voto\Repository;

use App\Voto\Entity\Assembleia;
use App\Voto\Entity\ParticipacaoNaPauta;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Quem votou em cada pauta (unidade, pauta, hora). Nada aqui diz em quê: a opção nunca está ligada à participação
 * (spec voto-assembleia-condominio, seção 2). Toda consulta filtra pelo escritório da assembleia/pauta, por escrito.
 *
 * @extends ServiceEntityRepository<ParticipacaoNaPauta>
 */
// Não-final: os testes de UseCase do Voto o substituem por mock.
class ParticipacaoNaPautaRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ParticipacaoNaPauta::class);
    }

    public function salvar(ParticipacaoNaPauta $entidade, bool $flush = false): void
    {
        $this->getEntityManager()->persist($entidade);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Por pauta da assembleia (todas, inclusive as sem voto): unidades que votaram e a soma do peso delas, com 6 casas
     * em string (fração da unidade, 0 se faltar, ou 1 por unidade). Chave: id da pauta.
     *
     * @return array<int, array{unidades: int, peso: string}>
     */
    public function contarPorPauta(Assembleia $assembleia): array
    {
        $linhas = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            "SELECT p.id AS pauta_id, COUNT(pp.id) AS unidades,
                    COALESCE(SUM(CASE WHEN a.peso = 'unidade' THEN 1 ELSE COALESCE(u.fracao, 0) END), 0) AS peso
               FROM voto.assembleia_pauta p
               JOIN voto.assembleia a ON a.id = p.assembleia_id AND a.tenant_id = p.tenant_id
          LEFT JOIN voto.assembleia_participacao pp ON pp.pauta_id = p.id AND pp.tenant_id = p.tenant_id
          LEFT JOIN voto.assembleia_unidade u ON u.id = pp.unidade_id AND u.tenant_id = p.tenant_id
              WHERE p.assembleia_id = :assembleia AND p.tenant_id = :tenant
           GROUP BY p.id",
            ['assembleia' => $assembleia->getId(), 'tenant' => $assembleia->getTenant()->getId()],
        );
        $contagem = [];
        foreach ($linhas as $linha) {
            $contagem[(int) $linha['pauta_id']] = [
                'unidades' => (int) $linha['unidades'],
                'peso' => bcadd((string) $linha['peso'], '0', 6),
            ];
        }

        return $contagem;
    }

    /**
     * Por pauta da assembleia, numa consulta só: quantas unidades APTAS já votaram (mesmo filtro de `totaisAptos`, para
     * nunca passar do total apto). Só contagem de unidades; sem peso e sem opção. Chave: id da pauta (só as com voto).
     *
     * @return array<int, int>
     */
    public function contarAptasPorPauta(Assembleia $assembleia): array
    {
        $linhas = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT pp.pauta_id AS pauta_id, COUNT(pp.id) AS unidades
               FROM voto.assembleia_participacao pp
               JOIN voto.assembleia_pauta p ON p.id = pp.pauta_id AND p.tenant_id = pp.tenant_id
               JOIN voto.assembleia_unidade u ON u.id = pp.unidade_id AND u.tenant_id = pp.tenant_id AND u.apta = TRUE
              WHERE p.assembleia_id = :assembleia AND p.tenant_id = :tenant
           GROUP BY pp.pauta_id',
            ['assembleia' => $assembleia->getId(), 'tenant' => $assembleia->getTenant()->getId()],
        );
        $contagem = [];
        foreach ($linhas as $linha) {
            $contagem[(int) $linha['pauta_id']] = (int) $linha['unidades'];
        }

        return $contagem;
    }

    /**
     * Lista nominal de quem votou na pauta, por bloco e identificação, com a unidade junto. Só quem e quando; nunca o
     * voto.
     *
     * @return list<ParticipacaoNaPauta>
     */
    public function listarNominalDaPauta(PautaDaAssembleia $pauta): array
    {
        /** @var list<ParticipacaoNaPauta> $participacoes */
        $participacoes = $this->createQueryBuilder('pp')
            ->addSelect('u')
            ->innerJoin('pp.unidade', 'u')
            ->andWhere('pp.pauta = :pauta')
            ->andWhere('pp.tenant = :tenant')
            ->setParameter('pauta', $pauta)
            ->setParameter('tenant', $pauta->getTenant())
            ->orderBy('u.bloco', 'ASC')
            ->addOrderBy('u.identificacao', 'ASC')
            ->addOrderBy('u.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $participacoes;
    }

    /**
     * Participações da assembleia para conferir um comprovante: unidade, pauta, título da pauta e hora (nunca a opção,
     * que a participação não guarda).
     *
     * @return list<array{unidadeId: int, pautaId: int, pauta: string, registradaEm: \DateTimeImmutable}>
     */
    public function paraConferencia(Assembleia $assembleia): array
    {
        /** @var list<array{unidadeId: int|string, pautaId: int|string, pauta: string, registradaEm: \DateTimeImmutable}> $linhas */
        $linhas = $this->createQueryBuilder('p')
            ->select('IDENTITY(p.unidade) AS unidadeId', 'pa.id AS pautaId', 'pa.titulo AS pauta', 'p.registradaEm AS registradaEm')
            ->join('p.pauta', 'pa')
            ->where('pa.assembleia = :assembleia')
            ->setParameter('assembleia', $assembleia)
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $l): array => [
            'unidadeId' => (int) $l['unidadeId'],
            'pautaId' => (int) $l['pautaId'],
            'pauta' => $l['pauta'],
            'registradaEm' => $l['registradaEm'],
        ], $linhas);
    }

    public function jaVotou(UnidadeDaAssembleia $unidade, PautaDaAssembleia $pauta): bool
    {
        return null !== $this->findOneBy(['unidade' => $unidade, 'pauta' => $pauta, 'tenant' => $unidade->getTenant()]);
    }

    /**
     * Trava a linha da unidade (SELECT ... FOR UPDATE) e a recarrega do banco, DENTRO da transação do voto e SEMPRE depois de
     * travar a pauta. A ordem é pauta e depois unidade. Ocorrência e mensagem à mesa pelo link travam a unidade e, ao gravar,
     * tocam a pauta pela chave estrangeira: no mesmo instante e na MESMA unidade, o PostgreSQL pode recusar um dos dois (já
     * era assim antes deste bloqueio, pela chave da participação). Só a linha da unidade vai ao bloqueio: duas unidades votam ao mesmo tempo. A correção do contato
     * ({@see \App\Voto\UseCase\CorrigirContatoDaUnidadeUseCase}) trava a mesma linha antes de olhar a participação.
     */
    public function travarUnidade(UnidadeDaAssembleia $unidade): void
    {
        $this->getEntityManager()->refresh($unidade, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
    }

    /** A unidade já tem participação em alguma pauta (voto dela ou registrado pela mesa). Só o fato, nunca a escolha. */
    public function unidadeJaParticipou(UnidadeDaAssembleia $unidade): bool
    {
        return null !== $this->findOneBy(['unidade' => $unidade, 'tenant' => $unidade->getTenant()]);
    }

    /**
     * Quando a unidade votou em cada pauta ("Você já votou nesta pauta." com a hora). Chave: id da pauta.
     *
     * @return array<int, \DateTimeImmutable>
     */
    public function horariosDaUnidade(UnidadeDaAssembleia $unidade): array
    {
        $horarios = [];
        foreach ($this->findBy(['unidade' => $unidade, 'tenant' => $unidade->getTenant()]) as $participacao) {
            $horarios[(int) $participacao->getPauta()->getId()] = $participacao->getRegistradaEm();
        }

        return $horarios;
    }

    /**
     * Pautas em que o comprovante da unidade já saiu sozinho para o e-mail cadastrado, com a hora do envio. Chave: id
     * da pauta. Só a hora do envio: nada sobre a escolha.
     *
     * @return array<int, \DateTimeImmutable>
     */
    public function comprovantesEnviadosDaUnidade(UnidadeDaAssembleia $unidade): array
    {
        $enviados = [];
        foreach ($this->findBy(['unidade' => $unidade, 'tenant' => $unidade->getTenant()]) as $participacao) {
            if (null !== $participacao->getComprovanteEnviadoEm()) {
                $enviados[(int) $participacao->getPauta()->getId()] = $participacao->getComprovanteEnviadoEm();
            }
        }

        return $enviados;
    }

    /**
     * Claim atômico do envio automático do comprovante: marca a hora só se ninguém marcou antes. Devolve true para quem
     * ganhou (e deve enviar); false se outra entrega da mesma mensagem já enviou ou está enviando.
     */
    public function reservarEnvioDoComprovante(ParticipacaoNaPauta $participacao, \DateTimeImmutable $agora): bool
    {
        return 1 === $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE voto.assembleia_participacao SET comprovante_enviado_em = :agora
                WHERE id = :id AND tenant_id = :tenant AND comprovante_enviado_em IS NULL',
            ['agora' => $agora->format('Y-m-d H:i:s'), 'id' => $participacao->getId(), 'tenant' => $participacao->getTenant()->getId()],
        );
    }

    /** O envio falhou: devolve o claim, para a próxima tentativa da fila poder enviar. */
    public function liberarEnvioDoComprovante(ParticipacaoNaPauta $participacao): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE voto.assembleia_participacao SET comprovante_enviado_em = NULL WHERE id = :id AND tenant_id = :tenant',
            ['id' => $participacao->getId(), 'tenant' => $participacao->getTenant()->getId()],
        );
    }

    /** Reiniciar ou apagar a simulação: apaga as participações da assembleia do escritório (SQL direto, na transação do UseCase). */
    public function apagarDaAssembleia(Assembleia $assembleia): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM voto.assembleia_participacao WHERE tenant_id = :tenant
                AND pauta_id IN (SELECT p.id FROM voto.assembleia_pauta p JOIN voto.assembleia a ON a.id = p.assembleia_id
                    WHERE p.assembleia_id = :assembleia AND p.tenant_id = :tenant AND a.simulacao = true)',
            ['tenant' => $assembleia->getTenant()->getId(), 'assembleia' => $assembleia->getId()],
        );
    }
}
