<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Entity\Audit\AuditLog;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A trilha da inclusão de participante com a assembleia iniciada: quem, quando, a unidade (pelo id), a versão e o hash da
 * lista. Sem nome, contato, identificação nem o texto do motivo, que é livre e pode trazer dado pessoal. Sobrevive à
 * exclusão do histórico. Só persiste: o flush é o da transação de quem chama.
 */
final class RegistrarAuditoriaDaInclusaoDeParticipanteUseCase
{
    public const ACAO = 'voto_inclu';
    public const EVENTO = 'Participante incluído com a assembleia iniciada';

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    public function incluiu(Tenant $tenant, User $ator, Assembleia $assembleia, UnidadeDaAssembleia $unidade): void
    {
        $log = (new AuditLog())
            ->setAction(self::ACAO)
            ->setEntityClass(Assembleia::class)
            ->setEntityId((string) $assembleia->getId())
            ->setTenantId($tenant->getId())
            ->setActorUserId($ator->getId())
            ->setActorEmail($ator->getEmail())
            ->setChanges([
                'evento' => self::EVENTO,
                'assembleia_id' => $assembleia->getId(),
                'unidade_id' => $unidade->getId(),
                'versao_da_lista' => $unidade->getVersaoDaLista(),
                'hash_da_lista' => $unidade->getInclusaoHash(),
            ]);

        $this->em->persist($log);
    }
}
