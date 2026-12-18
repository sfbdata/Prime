<?php

declare(strict_types=1);

namespace App\Whatsapp\DTO;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;

/**
 * O que a tela "Conectar WhatsApp" manda (F11 a F13, C02): o número como a pessoa digitou, as declarações marcadas
 * (as chaves de {@see \App\Whatsapp\UseCase\AceitarTermosDoWhatsappUseCase::TERMOS}) e de onde veio o aceite.
 *
 * O número ainda não vai para nenhuma coluna: a conexão só guarda `numero_e164` quando a Meta confirma o número
 * (`ConexaoWhatsapp::concluir()`, PR 1.2). Aqui ele serve para conferir o mínimo de dígitos.
 */
final readonly class AceitarTermosDoWhatsappInput
{
    /**
     * @param list<string> $termosAceitos
     */
    public function __construct(
        public User $usuario,
        public Tenant $tenant,
        public string $numero,
        public array $termosAceitos,
        public string $ip,
        public ?string $userAgent = null,
    ) {
    }

    /** Só os dígitos do número informado. */
    public function digitosDoNumero(): string
    {
        return (string) preg_replace('/\D/', '', $this->numero);
    }
}
