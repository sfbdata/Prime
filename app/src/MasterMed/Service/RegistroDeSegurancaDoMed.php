<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * O registro de segurança das recusas da API 1 (spec master-med 7.0 e 8), no canal `audit`: assinatura inválida (401)
 * e fato fora da lista fechada (422). Leva o status, o motivo, a chave e o identificador da mensagem só quando estão no
 * formato, e o endereço. NUNCA o corpo, a assinatura recebida, valor de campo ou segredo. Também registra as respostas
 * estranhas do Med às ordens da API 2 ({@see self::anomaliaNaOrdem()}) e as conferências diárias abandonadas ou
 * recusadas pelo Med ({@see self::conferenciaAbandonada()}, {@see self::conferenciaRecusadaPeloMed()}).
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

    /**
     * Uma resposta estranha do Med a uma ordem da API 2 (spec master-med 7.3): 401 (chave ou relógio errado), 422, 200
     * fora do formato ou `dados` que não abrem. Leva o status, o motivo, o tipo e o identificador da ordem. NUNCA o corpo
     * enviado ou recebido, a assinatura, o segredo nem os dados da ordem.
     */
    public function anomaliaNaOrdem(?int $status, string $motivo, string $idDaOrdem, string $tipo): void
    {
        $this->logger->warning('med_api.ordem_anomalia', array_filter([
            'status' => $status,
            'motivo' => mb_substr($motivo, 0, 60),
            'idDaOrdem' => $this->noFormato($idDaOrdem, VerificacaoDaAssinaturaDoMed::PADRAO_DA_MENSAGEM),
            'tipo' => $this->noFormato($tipo, '/^[a-z_]{1,20}\.[a-z_]{1,25}$/D'),
        ], static fn (mixed $valor): bool => $valor !== null));
    }

    /**
     * A conferência diária abandonada porque o Med respondeu fora do contrato (spec master-med 7.2(a)): o motivo curto
     * (código, com no máximo o NOME de um campo) e, na trava `remocoes_demais`, só as contagens (quantas contas e
     * quantos usuários sairiam e quantos há no espelho). NUNCA id, nome, valor de campo, corpo, assinatura ou segredo.
     *
     * @param array<string, int> $numeros
     */
    public function conferenciaAbandonada(string $motivo, array $numeros = []): void
    {
        $contagens = array_filter($numeros, static fn (string $chave): bool => preg_match('/^[a-zA-Z]{1,30}$/D', $chave) === 1, \ARRAY_FILTER_USE_KEY);
        $this->logger->warning('med_api.conferencia_abandonada', ['motivo' => mb_substr($motivo, 0, 60)] + $contagens);
    }

    /** O Med recusou a assinatura do pedido do retrato (401: chave ou relógio errado). Só o status. */
    public function conferenciaRecusadaPeloMed(int $status): void
    {
        $this->logger->warning('med_api.conferencia_recusada', ['status' => $status]);
    }

    private function noFormato(?string $valor, string $padrao): ?string
    {
        return $valor !== null && preg_match($padrao, $valor) === 1 ? $valor : null;
    }
}
