<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Exception\WhatsappDesconectado;
use App\Whatsapp\Meta\AcessoAMeta;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;

/** A conexão conectada do escritório e as credenciais para uma chamada à Meta em nome dele. */
final readonly class ConexaoAtivaDoWhatsapp
{
    public function __construct(
        private ConexaoWhatsappRepository $conexoes,
        private CofreDoWhatsapp $cofre,
    ) {
    }

    /** @throws WhatsappDesconectado */
    public function doEscritorio(Tenant $tenant): ConexaoWhatsapp
    {
        $conexao = $this->conexoes->doEscritorio($tenant);
        if (null === $conexao || !$conexao->estaConectada()) {
            throw new WhatsappDesconectado();
        }

        return $conexao;
    }

    /** @throws WhatsappDesconectado */
    public function acessoDe(Tenant $tenant): AcessoAMeta
    {
        return $this->cofre->acessoDe($this->doEscritorio($tenant));
    }
}
