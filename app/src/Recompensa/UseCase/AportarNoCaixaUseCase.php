<?php

declare(strict_types=1);

namespace App\Recompensa\UseCase;

use App\Recompensa\DTO\AportarNoCaixaInput;
use App\Recompensa\Entity\MovimentoDoCaixa;
use App\Recompensa\Exception\RecompensaRecusada;
use App\Recompensa\Repository\MovimentoDoCaixaRepository;
use App\Shared\Audit\EscopoDeAuditoriaDePlataforma;
use Psr\Clock\ClockInterface;

/**
 * "Aporte" no caixa de recompensas (pedido M10.3, 01/12/2026; desenho 05 Perfis 1.2 VS 03.11.26). Risco ALTO: dinheiro.
 * O Master coloca dinheiro no caixa de onde saem os pagamentos das recompensas; o BlueJus não movimenta dinheiro, só
 * registra. Quem dispara: o Master (ROLE_SUPER_ADMIN no controller). Dado de plataforma, sem tenant.
 *
 * Fluxo: grava uma entrada `aporte` (valor positivo, descrição opcional; vazia vale "Aporte do Master") dentro do escopo
 * de auditoria de plataforma: MovimentoDoCaixa é Auditavel e a trilha do Master registra quem aportou e quanto.
 * Regras (422, nada gravado): valor maior que zero e até R$ 9.999.999,99, descrição com até 255 caracteres.
 */
final class AportarNoCaixaUseCase
{
    public function __construct(
        private readonly MovimentoDoCaixaRepository $movimentos,
        private readonly EscopoDeAuditoriaDePlataforma $escopoDePlataforma,
        private readonly ClockInterface $relogio,
    ) {
    }

    /** @throws RecompensaRecusada */
    public function executar(AportarNoCaixaInput $input): void
    {
        $movimento = MovimentoDoCaixa::aporte($input->valorCentavos, $input->descricao, $input->ator, $this->relogio->now());
        $this->escopoDePlataforma->executar(fn () => $this->movimentos->salvar($movimento, flush: true));
    }
}
