<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * O registro de segurança das recusas da API 1 (spec master-med 7.0 e 8), no canal `audit`: assinatura inválida (401)
 * e fato fora da lista fechada (422). Leva o status, o motivo, a chave e o identificador da mensagem só quando estão no
 * formato, e o endereço. NUNCA o corpo, a assinatura recebida, valor de campo ou segredo.
 */
final class RegistroDeSegurancaDoMed
{
    public function __construct(
        /** Canal `audit`: o padrão passa pelo `fingers_crossed` da produção e descartaria o aviso. */
        #[Autowire(service: 'monolog.logger.audit')]
        private readonly LoggerInterface $logger,
    ) {
    }

    public function recusa(int $status, string $motivo, ?string $idDaChave, ?string $ip, ?string $idDaMensagem): void
    {
        $this->logger->warning('med_api.fato_recusado', array_filter([
            'status' => $status,
            'motivo' => mb_substr($motivo, 0, 60),
            'idDaChave' => $this->noFormato($idDaChave, VerificacaoDaAssinaturaDoMed::PADRAO_DA_CHAVE),
            'ip' => $ip,
            'idDaMensagem' => $this->noFormato($idDaMensagem, VerificacaoDaAssinaturaDoMed::PADRAO_DA_MENSAGEM),
        ], static fn (mixed $valor): bool => $valor !== null));
    }

    private function noFormato(?string $valor, string $padrao): ?string
    {
        return $valor !== null && preg_match($padrao, $valor) === 1 ? $valor : null;
    }
}
