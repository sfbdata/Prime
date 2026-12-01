<?php

declare(strict_types=1);

namespace App\Recompensa\UseCase;

use App\Entity\Auth\User;
use App\Recompensa\Enum\TipoDeAvisoDeRecompensa;
use App\Recompensa\Service\AuditoriaDeAvisosDeRecompensa;
use App\Recompensa\Service\DestinatariosDoAvisoDoMes;
use App\Recompensa\Service\EmailsDeRecompensa;

/**
 * Os botões "Avisar saldo que aumentou" e "Avisar sem indicação no mês" do extrato de recompensas (F7; desenho 05 Perfis
 * 1.2 VS 03.11.26, L443 e L1074-1075). Risco BAIXO: manda e-mail, não mexe em dinheiro.
 *
 * Quem dispara: o Master (ROLE_SUPER_ADMIN no controller). Dado de plataforma, sem tenant.
 * Fluxo: {@see self::contar()} é a prévia (quantos recebem, para o Master confirmar); {@see self::executar()} manda a cada
 * destinatário, calculado de novo no servidor ({@see DestinatariosDoAvisoDoMes}: mês corrente, só quem tem e-mail). Os
 * e-mails vão para a fila do Carteiro, que respeita a cota diária de envio: nada sai dentro da requisição. Quem se
 * descadastrou da lista `recompensas` não recebe e não entra na contagem do que foi enviado.
 * Auditoria: UMA linha no `audit_log` (plataforma) com o tipo, o total de destinatários e o de e-mails enfileirados.
 */
final class AvisarIndicadoresDoMesUseCase
{
    public function __construct(
        private readonly DestinatariosDoAvisoDoMes $destinatarios,
        private readonly EmailsDeRecompensa $emails,
        private readonly AuditoriaDeAvisosDeRecompensa $auditoria,
    ) {
    }

    public function contar(TipoDeAvisoDeRecompensa $tipo): int
    {
        return count($this->destinatarios->de($tipo));
    }

    /** @return int quantos e-mails entraram na fila de envio */
    public function executar(TipoDeAvisoDeRecompensa $tipo, ?User $ator): int
    {
        $lista = $this->destinatarios->de($tipo);
        $enfileirados = 0;
        foreach ($lista as $indicador) {
            if ($this->emails->aviso($tipo, $indicador->nome, $indicador->email, $indicador->saldoCentavos)) {
                ++$enfileirados;
            }
        }
        $this->auditoria->registrar(AuditoriaDeAvisosDeRecompensa::AVISO_EM_MASSA, null, ['tipo' => $tipo->value, 'destinatarios' => count($lista), 'enfileirados' => $enfileirados], $ator);

        return $enfileirados;
    }
}
