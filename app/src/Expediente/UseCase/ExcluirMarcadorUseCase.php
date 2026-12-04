<?php

namespace App\Expediente\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Expediente\Entity\Marcador;
use App\Expediente\Repository\MarcadorRepository;
use App\Tenant\Service\RegraDosPrimarios;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

class ExcluirMarcadorUseCase
{
    public const RECUSA = 'Só o usuário primário e os administradores do escritório apagam marcadores.';

    public function __construct(
        private readonly MarcadorRepository $repository,
        private readonly EntityManagerInterface $em,
        private readonly RegraDosPrimarios $regraDosPrimarios,
    ) {}

    /** Só o primário e os administradores do escritório (e o Master) apagam marcador e submarcador. */
    public function podeExcluir(User $usuario, Tenant $tenant): bool
    {
        return $this->regraDosPrimarios->podeGerirPrimarios($usuario, $tenant);
    }

    /**
     * @throws AccessDeniedException quem não é primário nem administrador do escritório
     * @throws \DomainException marcador inexistente (ou de outro escritório)
     */
    public function executar(int $id, Tenant $tenant, User $usuario): Marcador
    {
        if (!$this->podeExcluir($usuario, $tenant)) {
            throw new AccessDeniedException(self::RECUSA);
        }

        return $this->apagar($id, $tenant);
    }

    /**
     * Apaga sem conferir o perfil de quem pede. Só a tela e a rota do Expediente conferem (`executar`);
     * o Conector segue como era, até a decisão sobre ele.
     *
     * @throws \DomainException marcador inexistente (ou de outro escritório)
     */
    public function apagar(int $id, Tenant $tenant): Marcador
    {
        $marcador = $this->repository->findPorTenant($id, $tenant);

        if ($marcador === null) {
            throw new \DomainException('Marcador não encontrado.');
        }

        $this->em->remove($marcador);
        $this->em->flush();

        return $marcador;
    }
}
