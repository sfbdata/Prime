<?php

declare(strict_types=1);

namespace App\Whatsapp\Meta;

use App\Shared\Telefone\TelefoneE164;
use App\Whatsapp\Entity\ContatoDoWhatsapp;

/**
 * Para quem vai o envio ou o bloqueio: o telefone (só dígitos, com o país) quando o BlueJus o tem, senão o
 * identificador de usuário da Meta (BSUID), que a Meta aceita desde 2026 (pesquisa 1812, seções A e D).
 */
final readonly class DestinoNaMeta
{
    private function __construct(
        public ?string $telefone,
        public ?string $bsuid,
    ) {
    }

    public static function doContato(ContatoDoWhatsapp $contato): self
    {
        $telefone = $contato->getTelefoneE164();

        return null !== $telefone ? new self($telefone, null) : new self(null, $contato->getBsuid());
    }

    /** Um número avulso, sem contato: o envio de teste da aba Envios vai para o celular de quem testa. */
    public static function doTelefone(TelefoneE164 $telefone): self
    {
        return new self($telefone->digitos, null);
    }

    /** O identificador para log e para o falso dos testes, nunca para a tela. */
    public function identificador(): string
    {
        return $this->telefone ?? (string) $this->bsuid;
    }
}
