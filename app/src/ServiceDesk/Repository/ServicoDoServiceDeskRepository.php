<?php

declare(strict_types=1);

namespace App\ServiceDesk\Repository;

use App\ServiceDesk\Entity\ServicoDoServiceDesk;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Catálogo global (sem tenant) dos serviços do Service Desk; só o Master o lê e escreve.
 *
 * @extends ServiceEntityRepository<ServicoDoServiceDesk>
 */
class ServicoDoServiceDeskRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ServicoDoServiceDesk::class);
    }

    /** @return list<ServicoDoServiceDesk> na ordem da tela */
    public function listar(): array
    {
        return $this->findBy([], ['ordem' => 'ASC', 'id' => 'ASC']);
    }

    public function buscar(int $id): ?ServicoDoServiceDesk
    {
        return $this->find($id);
    }

    /** A posição do próximo serviço: depois de todos. */
    public function proximaOrdem(): int
    {
        $maior = $this->createQueryBuilder('s')->select('MAX(s.ordem)')->getQuery()->getSingleScalarResult();

        return null === $maior ? 1 : (int) $maior + 1;
    }

    public function salvar(ServicoDoServiceDesk $servico, bool $flush = false): void
    {
        $this->getEntityManager()->persist($servico);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function remover(ServicoDoServiceDesk $servico, bool $flush = false): void
    {
        $this->getEntityManager()->remove($servico);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }
}
