<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Enum\ResultadoDoCodigo;
use App\Whatsapp\Exception\LimiteDeConferenciasDoCodigo;
use App\Whatsapp\Service\CodigoDoDia;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * "Verificar" do modal de segurança (F120): a equipe escreve o código que o cliente recebeu de quem cobrou em nome do
 * escritório, e o sistema diz se é o de hoje, o de ontem ou falso.
 *
 * 1. Cada usuário tem um limite de conferências por hora (`whatsapp_codigo_do_dia`), contra quem tenta adivinhar o
 *    código de hoje. Passou do limite: recusa, sem conferir e sem registrar.
 * 2. Confere no fuso do escritório (CodigoDoDia).
 * 3. Registra na trilha do WhatsApp quem conferiu e o resultado, nunca o código digitado.
 */
final readonly class ConferirCodigoDoDiaUseCase
{
    public function __construct(
        private CodigoDoDia $codigo,
        private TrilhaDoWhatsapp $trilha,
        private EntityManagerInterface $em,
        private RateLimiterFactoryInterface $whatsappCodigoDoDiaLimiter,
    ) {
    }

    public function executar(User $usuario, Tenant $tenant, string $informado): ResultadoDoCodigo
    {
        if (!$this->whatsappCodigoDoDiaLimiter->create('usuario-' . $usuario->getId())->consume()->isAccepted()) {
            throw new LimiteDeConferenciasDoCodigo();
        }

        $resultado = $this->codigo->conferir($tenant, $informado);
        $this->em->wrapInTransaction(fn () => $this->trilha->acrescentar(
            $tenant,
            CategoriaDaTrilha::Geral,
            'codigo_conferido',
            ['resultado' => $resultado->value],
            $usuario,
        ));

        return $resultado;
    }
}
