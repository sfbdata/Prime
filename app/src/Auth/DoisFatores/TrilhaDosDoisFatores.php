<?php

declare(strict_types=1);

namespace App\Auth\DoisFatores;

use App\Entity\Audit\AuditLog;
use App\Entity\Auth\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * As linhas da verificação em duas etapas no `audit_log` (spec duas-etapas, "Dados"): só o fato (ativou, desativou,
 * gerou códigos, usou código de recuperação, zerado pelo suporte), nunca o segredo, o passo ou os resumos, que ficam
 * fora da trilha automática (AuditLogSubscriber). A ação tem até 10 caracteres (coluna `action`).
 *
 * Só persiste: o flush é do caso de uso, na mesma transação da mudança.
 */
final class TrilhaDosDoisFatores
{
    public const ATIVOU = 'df_ativou';
    public const DESATIVOU = 'df_desat';
    public const CODIGOS_NOVOS = 'df_codigos';
    public const RECUPERACAO_USADA = 'df_recup';
    public const ZERADO_PELO_SUPORTE = 'df_zerado';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly RequestStack $requestStack,
    ) {
    }

    /**
     * Pela tela, quem age é o próprio usuário; pelo console (o suporte), a linha fica sem ator.
     *
     * @param array<string, int|string> $dados
     */
    public function registrar(string $acao, User $usuario, array $dados = [], bool $peloConsole = false): void
    {
        $pedido = $this->requestStack->getMainRequest();
        $rota = $pedido?->attributes->get('_route');

        $this->em->persist((new AuditLog())
            ->setAction($acao)
            ->setEntityClass(User::class)
            ->setEntityId((string) $usuario->getId())
            ->setActorUserId($peloConsole ? null : $usuario->getId())
            ->setActorEmail($peloConsole ? null : $usuario->getEmail())
            ->setIpAddress($pedido?->getClientIp())
            ->setRoute(\is_string($rota) ? $rota : null)
            ->setChanges($dados + ['origem' => $peloConsole ? 'console' : 'web']));
    }
}
