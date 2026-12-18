<?php

declare(strict_types=1);

namespace App\Whatsapp\Webhook;

use App\Whatsapp\Enum\TipoDeMensagem;

/**
 * O que uma mensagem recebida traz, conforme o tipo: o texto, o arquivo, os cartões de contato, o lugar ou a mensagem
 * a que a reação se refere. Só o leitor do aviso monta; quem usa é a `MensagemRecebida`.
 */
final readonly class ConteudoDaMensagem
{
    /**
     * @param list<array{nome: string, telefones: list<string>}>|null                              $contatos
     * @param array{latitude: float, longitude: float, nome: ?string, endereco: ?string}|null $localizacao
     */
    public function __construct(
        public TipoDeMensagem $tipo,
        public ?string $texto = null,
        public ?MidiaRecebida $midia = null,
        public ?array $contatos = null,
        public ?array $localizacao = null,
        public ?string $reageAWamid = null,
    ) {
    }
}
