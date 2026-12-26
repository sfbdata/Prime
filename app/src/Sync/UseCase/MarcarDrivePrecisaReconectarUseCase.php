<?php

declare(strict_types=1);

namespace App\Sync\UseCase;

use App\Entity\Tenant\Tenant;
use App\Entity\Auth\User;
use App\Repository\UserTenantRepository;
use App\Service\NotificacaoService;
use App\Shared\Scheduler\Repository\FalhaAgendadaRepository;
use App\Sync\Exception\TokenDoDriveRecusadoException;
use App\Sync\Repository\TenantDriveConexaoRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * O Google recusou o token do Drive de um escritório na rodada do agendador (falha de 23/12: um token morto
 * fazia o `app:sync:reconciliar` sair com 1 a cada hora, com um alerta e um e-mail ao Master por hora).
 *
 * História: a conexão para de ser tentada (fica "precisa reconectar", sem apagar a pasta-raiz); quem conectou
 * o Drive (ou, se saiu do escritório, os administradores) recebe UM aviso com o link da tela do Drive; o Master recebe UM alerta na Central (a falha da tarefa,
 * com o escritório no comando). Só na primeira recusa: enquanto o escritório não reconecta, a conexão está
 * inativa, a rodada nem a tenta e nada se repete. Reconectar ({@see ConectarDriveUseCase}) reativa.
 */
final class MarcarDrivePrecisaReconectarUseCase
{
    public const TIPO_NOTIFICACAO = 'drive_precisa_reconectar';
    public const COMANDO = 'app:sync:reconciliar';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TenantDriveConexaoRepository $conexoes,
        private readonly UserTenantRepository $vinculos,
        private readonly NotificacaoService $notificacoes,
        private readonly FalhaAgendadaRepository $falhas,
        private readonly UrlGeneratorInterface $urls,
        private readonly TranslatorInterface $tradutor,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** Devolve true quando marcou agora (primeira recusa); false se já estava marcada ou não há conexão. */
    public function executar(Tenant $tenant, TokenDoDriveRecusadoException $recusa): bool
    {
        $conexao = $this->conexoes->findDoTenant($tenant);
        if ($conexao === null || !$conexao->marcarPrecisaReconectar()) {
            return false;
        }

        $this->logger->warning('Drive do tenant {tenant} precisa reconectar: {erro}', [
            'tenant' => $tenant->getId(),
            'erro' => $recusa->getMessage(),
        ]);

        foreach ($this->destinatarios($conexao->getConectadoPor(), $tenant) as $usuario) {
            $this->notificacoes->prepararNotificacao(
                $usuario,
                $tenant,
                self::TIPO_NOTIFICACAO,
                $this->tradutor->trans('sync.drive.aviso_reconectar'),
                $this->urls->generate('app_sync_drive_conexao'),
                $this->tradutor->trans('sync.drive.aviso_reconectar_texto'),
            );
        }
        $this->em->flush();

        $this->alertarOMaster($tenant);

        return true;
    }

    /**
     * Alerta único ao Master: a mesma linha que o agendador grava numa falha, mas sem o e-mail por hora.
     * A marcação já foi gravada: se o alerta falhar, vira log e a rodada segue.
     */
    private function alertarOMaster(Tenant $tenant): void
    {
        try {
            $this->falhas->registrar(
                self::COMANDO . ' --tenant-id=' . $tenant->getId(),
                new \DateTimeImmutable(),
                TokenDoDriveRecusadoException::class,
                null,
            );
        } catch (\Throwable $e) {
            $this->logger->error('Alerta do Drive a reconectar não gravado (tenant {tenant}): {erro}', [
                'tenant' => $tenant->getId(),
                'erro' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Quem conectou o Drive, se ainda está no escritório; senão, os administradores ativos (alguém precisa
     * saber que o envio parou).
     *
     * @return User[]
     */
    private function destinatarios(?User $quemConectou, Tenant $tenant): array
    {
        if ($quemConectou !== null && $this->vinculos->existeVinculoAtivo($quemConectou, $tenant)) {
            return [$quemConectou];
        }

        return $this->vinculos->findUsuariosAdminsAtivos($tenant);
    }
}
