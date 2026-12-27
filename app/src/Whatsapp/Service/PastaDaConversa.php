<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Pasta\Entity\Pasta;
use App\Pasta\Repository\PastaRepository;
use App\Pasta\Service\AcessoAPasta;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Exception\PastaRecusadaNaConversa;

/**
 * A pasta que a conversa usa (PR 2.4b), pelas regras da própria Pasta: do escritório, fora da lixeira e liberada pelo
 * {@see AcessoAPasta} (permissão de pastas e cadeado). Vincular, registrar e guardar escrevem na pasta, então pedem
 * "movimentar" (editar, ou recebida compartilhada com "Abrir e movimentar").
 */
final readonly class PastaDaConversa
{
    public function __construct(
        private PastaRepository $pastas,
        private AcessoAPasta $acessoAPasta,
        private ApresentacaoDaCentral $apresentacao,
    ) {
    }

    /** @throws PastaRecusadaNaConversa */
    public function paraVincular(User $usuario, Tenant $tenant, int $pastaId): Pasta
    {
        $pasta = $this->pastas->findOneBy(['id' => $pastaId, 'tenant' => $tenant, 'excluidaEm' => null]);
        if (!$pasta instanceof Pasta) {
            throw PastaRecusadaNaConversa::naoEncontrada();
        }

        return $this->exigirMovimentar($usuario, $pasta);
    }

    /** A pasta já vinculada, para registrar ou guardar nela. @throws PastaRecusadaNaConversa */
    public function vinculadaParaMovimentar(User $usuario, ConversaDoWhatsapp $conversa): Pasta
    {
        $pasta = $conversa->getPasta();
        if (null === $pasta || null !== $pasta->getExcluidaEm()) {
            throw PastaRecusadaNaConversa::semPasta();
        }

        return $this->exigirMovimentar($usuario, $pasta);
    }

    public function podeVer(User $usuario, Pasta $pasta): bool
    {
        return null === $pasta->getExcluidaEm() && $this->acessoAPasta->podeVer($usuario, $pasta);
    }

    /** Como o desenho mostra a pasta: "1361 · Indenizatória" (número e ação). */
    public static function texto(Pasta $pasta): string
    {
        $partes = array_filter([trim((string) $pasta->getNup()), trim((string) $pasta->getNomeAcao())], static fn (string $p): bool => '' !== $p);

        return [] === $partes ? 'Pasta ' . $pasta->getId() : implode(' · ', $partes);
    }

    /** Quem é o contato no texto que vai para a pasta: "Maria Souza (+55 61 98256-9322)", ou só o telefone. */
    public function quem(ContatoDoWhatsapp $contato): string
    {
        $telefone = $this->apresentacao->telefone($contato->getTelefoneE164());
        $nome = trim((string) ($contato->getNome() ?? $contato->getNomeNoWhatsapp()));
        if ('' === $nome) {
            return '' === $telefone ? 'contato sem telefone' : $telefone;
        }

        return '' === $telefone ? $nome : $nome . ' (' . $telefone . ')';
    }

    private function exigirMovimentar(User $usuario, Pasta $pasta): Pasta
    {
        if (!$this->acessoAPasta->podeVer($usuario, $pasta)) {
            throw PastaRecusadaNaConversa::naoEncontrada();
        }
        if (!$this->acessoAPasta->podeMovimentar($usuario, $pasta)) {
            throw PastaRecusadaNaConversa::semMovimentar();
        }

        return $pasta;
    }
}
