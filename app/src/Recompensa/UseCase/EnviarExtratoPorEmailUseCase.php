<?php

declare(strict_types=1);

namespace App\Recompensa\UseCase;

use App\Entity\Auth\User;
use App\Recompensa\Exception\IndicadorNaoEncontrado;
use App\Recompensa\Exception\RecompensaRecusada;
use App\Recompensa\Service\AuditoriaDeAvisosDeRecompensa;
use App\Recompensa\Service\EmailsDeRecompensa;

/**
 * "Enviar extrato por e-mail" do menu ⋮ do indicador (F7; desenho 05 Perfis 1.2 VS 03.11.26, L1046). Risco BAIXO.
 *
 * Quem dispara: o Master (ROLE_SUPER_ADMIN no controller). Dado de plataforma, sem tenant: o id vem da URL e é conferido
 * contra o painel (quem nunca indicou ou foi apagado da lista dá 404). Manda ao indicador o saldo e os lançamentos mais
 * recentes do extrato dele (os mesmos 60 da tela), pela fila do Carteiro (cota de envio respeitada). Sem e-mail
 * cadastrado (ou inválido), recusa com {@see self::SEM_EMAIL}. Auditoria: uma linha no `audit_log` (plataforma), sem o endereço.
 */
final class EnviarExtratoPorEmailUseCase
{
    public const SEM_EMAIL = 'Este indicador não tem e-mail.';
    public const EMAIL_INVALIDO = 'O e-mail deste indicador é inválido.';

    public function __construct(
        private readonly ConsultarPainelDeRecompensasUseCase $painel,
        private readonly ConsultarExtratoDeRecompensasUseCase $extrato,
        private readonly EmailsDeRecompensa $emails,
        private readonly AuditoriaDeAvisosDeRecompensa $auditoria,
    ) {
    }

    /**
     * @return string o e-mail para onde o extrato foi
     *
     * @throws IndicadorNaoEncontrado
     * @throws RecompensaRecusada
     */
    public function executar(int $userId, ?User $ator): string
    {
        $indicador = $this->painel->doIndicador($userId) ?? throw new IndicadorNaoEncontrado('Indicador não encontrado.');
        $email = trim($indicador->email);
        if ($email === '') {
            throw new RecompensaRecusada(self::SEM_EMAIL);
        }
        $enfileirado = $this->emails->extrato($indicador->nome, $email, $indicador->saldoCentavos, $this->extrato->recentes($userId));
        if (!$enfileirado) {
            throw new RecompensaRecusada(self::EMAIL_INVALIDO);
        }
        $this->auditoria->registrar(AuditoriaDeAvisosDeRecompensa::EXTRATO_POR_EMAIL, (string) $userId, ['enfileirado' => true], $ator);

        return $email;
    }
}
