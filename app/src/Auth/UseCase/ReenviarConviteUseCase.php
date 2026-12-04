<?php

declare(strict_types=1);

namespace App\Auth\UseCase;

use App\Auth\DTO\ConviteEmitido;
use App\Auth\DTO\ReenviarConviteInput;
use App\Entity\Auth\Invitation;
use App\Repository\InvitationRepository;
use Doctrine\ORM\EntityManagerInterface;

final class ReenviarConviteUseCase
{
    public function __construct(
        private readonly InvitationRepository $invitationRepository,
        private readonly EntityManagerInterface $em,
    ) {}

    public function executar(ReenviarConviteInput $input): ConviteEmitido
    {
        if (!$input->reenviadoPor->isEmailConfirmado()) {
            throw new \DomainException(CriarConviteEscritorioUseCase::RECUSA_EMAIL_A_CONFIRMAR);
        }

        $invitation = $this->invitationRepository->find($input->conviteId);

        // O convite precisa ser do escritório informado (o de plataforma não tem escritório); senão, é como se não existisse.
        if ($invitation === null || $invitation->getTenant()?->getId() !== $input->tenant?->getId()) {
            throw new \DomainException('Convite não encontrado.');
        }

        if ($invitation->getStatus() !== 'pending') {
            throw new \DomainException('Apenas convites pendentes podem ser reenviados.');
        }

        if ($invitation->isExpired()) {
            throw new \DomainException('Convite expirado. Crie um novo convite.');
        }

        if (!$invitation->podeReenviar()) {
            throw new \DomainException('Limite de reenvios atingido. Crie um novo convite.');
        }

        // O banco só tem o hash, então reenviar é gerar um link novo: o anterior deixa de valer (raiz B).
        $token = Invitation::gerarToken();
        $invitation->trocarToken(Invitation::hashDoToken($token));
        $invitation->incrementarReenvio();
        $this->em->flush();

        return new ConviteEmitido($invitation, $token);
    }
}
