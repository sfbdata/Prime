<?php

declare(strict_types=1);

namespace App\Integracao\Service;

use App\Entity\Audit\AuditLog;
use App\Entity\Tenant\Tenant;
use App\Pasta\Entity\PastaDocumento;
use App\Repository\AuditLogRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Cada arquivo entregue ao FinBlue entra no registro de auditoria do escritório: qual documento, de qual pasta e quando.
 * Nunca o nome do arquivo, o tipo ou o conteúdo (contrato e documento de identidade são dado pessoal). Sem pessoa:
 * quem leu foi o servidor do FinBlue.
 *
 * Gravado à mão porque nenhuma entidade muda na leitura. Fica só na auditoria: a linha do tempo da pasta não o mostra
 * ({@see AuditLogRepository::findForPastaTimeline()}), senão as aberturas tomariam o lugar dos acontecimentos da pasta.
 */
final class AuditoriaDaLeituraPeloFinblue
{
    /** A coluna `action` é VARCHAR(10). */
    public const ACAO = 'finblue';

    public function __construct(
        private readonly AuditLogRepository $auditoria,
        private readonly EntityManagerInterface $em,
        private readonly RequestStack $requestStack,
    ) {
    }

    public function registrar(Tenant $tenant, int $documentoId, int $pastaId): void
    {
        $requisicao = $this->requestStack->getCurrentRequest();
        $rota = $requisicao?->attributes->get('_route');
        $this->auditoria->registrar((new AuditLog())
            ->setAction(self::ACAO)
            ->setEntityClass(PastaDocumento::class)
            ->setEntityId((string) $documentoId)
            ->setTenantId($tenant->getId())
            ->setIpAddress($requisicao?->getClientIp())
            ->setRoute(is_string($rota) ? $rota : null)
            ->setChanges(['evento' => 'documento_lido_pelo_finblue', 'pasta_id' => $pastaId]));
        $this->em->flush();
    }
}
