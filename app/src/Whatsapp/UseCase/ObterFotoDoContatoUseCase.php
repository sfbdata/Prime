<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Shared\Armazenamento\ChaveDeArquivo;
use App\Whatsapp\Armazenamento\ChavesDeWhatsapp;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\Repository\ContatoDoWhatsappRepository;
use App\Whatsapp\Repository\ConversaDoWhatsappRepository;
use App\Whatsapp\Service\VisibilidadeDasConversas;

/**
 * A foto do contato para a lista, o cabeçalho e o painel (PR 2.4b): só do escritório e só de contato cuja conversa a
 * pessoa vê (B4). A autorização vem antes da chave (INV-5); quem entrega é o controller.
 */
final readonly class ObterFotoDoContatoUseCase
{
    public function __construct(
        private ContatoDoWhatsappRepository $contatos,
        private ConversaDoWhatsappRepository $conversas,
        private VisibilidadeDasConversas $visibilidade,
    ) {
    }

    /** @throws ConversaNaoEncontrada contato inexistente, de outro escritório, sem foto ou de conversa que a pessoa não vê */
    public function executar(User $usuario, Tenant $tenant, int $contatoId): ChaveDeArquivo
    {
        $contato = $this->contatos->findOneBy(['id' => $contatoId, 'tenant' => $tenant]);
        $conversa = $contato instanceof ContatoDoWhatsapp ? $this->conversas->doContato($contato) : null;
        $chave = $contato instanceof ContatoDoWhatsapp ? ChavesDeWhatsapp::fotoDoContato($contato) : null;
        if (null === $conversa || null === $chave || !$this->visibilidade->podeVer($usuario, $tenant, $conversa)) {
            throw new ConversaNaoEncontrada();
        }

        return $chave;
    }
}
