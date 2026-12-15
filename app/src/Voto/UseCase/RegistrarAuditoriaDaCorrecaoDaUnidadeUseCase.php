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
 * Trilha da correção do cadastro de uma unidade com a votação aberta, no molde de
 * {@see RegistrarAuditoriaDasAvaliacoesUseCase}: quem (ator no log), quando (data do log), a assembleia, a unidade e os
 * NOMES dos campos que mudaram. Nunca o valor: nenhum CPF, e-mail, telefone ou nome vai para o log.
 *
 * Só persiste: quem chama faz o flush, na mesma transação da correção.
 */
final class RegistrarAuditoriaDaCorrecaoDaUnidadeUseCase
{
    public const ACAO = 'voto_corri';
    public const EVENTO = 'Cadastro da unidade corrigido';

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /** @param list<string> $campos nomes dos campos que mudaram (responsavel, email, telefone, cpf) */
    public function corrigiu(Tenant $tenant, User $ator, Assembleia $assembleia, UnidadeDaAssembleia $unidade, array $campos): void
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
                'campos' => $campos,
            ]);

        $this->em->persist($log);
    }
}
