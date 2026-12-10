<?php

declare(strict_types=1);

namespace App\Expediente\Service;

use App\Cliente\Entity\Cliente;
use App\Cliente\Repository\ClienteRepository;
use App\Entity\Auth\User;
use App\Entity\Permission\AccessRequest;
use App\Entity\Tenant\Tenant;
use App\Expediente\Exception\ClienteForaDoAlcanceException;
use App\Expediente\Exception\MuitasConferenciasException;
use App\Pasta\Service\EscopoDePastas;
use App\Service\PermissionChecker;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * O cliente que a pessoa escolhe na Nova Pasta (M1): quem pode alcançá-lo e a conferência dos 3 últimos dígitos do
 * documento. O documento inteiro nunca vai ao navegador; a pessoa digita o final e o servidor compara, com limite de
 * tentativas (`nova_pasta_conferencia`) para ninguém descobrir o documento por força bruta.
 */
final class ClienteDaNovaPasta
{
    public function __construct(
        private readonly ClienteRepository $clientes,
        private readonly EscopoDePastas $escopo,
        private readonly PermissionChecker $permissoes,
        private readonly RateLimiterFactoryInterface $novaPastaConferenciaLimiter,
    ) {
    }

    /** @throws ClienteForaDoAlcanceException quando é de outro escritório, fora do escopo do restrito ou a pessoa não o vê */
    public function doEscritorio(int $id, User $pessoa, Tenant $escritorio): Cliente
    {
        $cliente = $this->clientes->find($id);
        if (
            $cliente === null
            || $cliente->getTenant()?->getId() !== $escritorio->getId()
            || $this->escopo->clienteForaDoEscopo($pessoa, $escritorio, $id)
            || !$this->permissoes->canAccessResource($pessoa, $escritorio, AccessRequest::RESOURCE_CLIENTE, $id, AccessRequest::ACTION_VIEW)
        ) {
            throw new ClienteForaDoAlcanceException();
        }

        return $cliente;
    }

    /**
     * Os 3 últimos dígitos digitados batem com o final do documento do cliente? Cada chamada gasta uma tentativa.
     *
     * @throws MuitasConferenciasException quando as tentativas acabaram
     */
    public function conferir(Cliente $cliente, string $digitos, User $pessoa, Tenant $escritorio): bool
    {
        // Só a tentativa errada gasta ficha: quem confere certo várias vezes seguidas (várias pastas, o reenvio do
        // aviso de duplicada, o pasta_new que confere de novo) nunca bate no limite.
        $limite = $this->novaPastaConferenciaLimiter->create($escritorio->getId() . ':' . $pessoa->getId());
        if ($limite->consume(0)->getRemainingTokens() === 0) {
            throw new MuitasConferenciasException();
        }

        $documento = (string) $cliente->getDocumento();
        $informado = (string) preg_replace('/\D/', '', $digitos);
        $confere = $documento !== '' && \strlen($informado) === 3 && hash_equals(substr($documento, -3), $informado);
        if (!$confere) {
            $limite->consume();
        }

        return $confere;
    }
}
