<?php

declare(strict_types=1);

namespace App\Expediente\Service;

use App\Cliente\Entity\Cliente;
use App\Cliente\Repository\ClienteRepository;
use App\Entity\Auth\User;
use App\Entity\Permission\AccessRequest;
use App\Entity\Tenant\Tenant;
use App\Expediente\Exception\ClienteForaDoAlcanceException;
use App\Service\PermissionChecker;

/**
 * O cliente que a pessoa escolhe na Nova Pasta e no Importar em lote (M1): quem pode alcançá-lo e a conferência dos 3
 * últimos dígitos do documento. O documento inteiro nunca vai ao navegador; a pessoa digita o final e o servidor compara.
 *
 * Regra do dono (11/12/2026): quem cria pasta é funcionário do escritório e pode ligar a pasta nova a um cliente que já
 * existe, mesmo que as pastas antigas dele estejam com cadeado ou fora do acesso restrito da pessoa (é um novo contrato).
 * Por isso aqui o cliente passa pela permissão de ver cliente SEM o teto do acesso restrito
 * ({@see PermissionChecker::canAccessResourceIgnoringPastaLock()}); o cadeado e o escopo seguem protegendo as PASTAS
 * (número, conteúdo) e a ficha do cliente. A conferência não tem limite de tentativas: o funcionário pode ver o documento
 * do cliente, e o dono decidiu não limitar o trabalho dele.
 */
final class ClienteDaNovaPasta
{
    public function __construct(
        private readonly ClienteRepository $clientes,
        private readonly PermissionChecker $permissoes,
    ) {
    }

    /** @throws ClienteForaDoAlcanceException quando é de outro escritório ou a pessoa não tem permissão de ver o cliente */
    public function doEscritorio(int $id, User $pessoa, Tenant $escritorio): Cliente
    {
        $cliente = $this->clientes->find($id);
        if ($cliente === null || $cliente->getTenant()?->getId() !== $escritorio->getId() || !$this->alcanca($cliente, $pessoa, $escritorio)) {
            throw new ClienteForaDoAlcanceException();
        }

        return $cliente;
    }

    /**
     * A pessoa pode escolher este cliente na Nova Pasta ou no lote: a permissão de ver cliente, sem o escopo do acesso
     * restrito. O escritório quem confere é quem chama.
     */
    public function alcanca(Cliente $cliente, User $pessoa, Tenant $escritorio): bool
    {
        return $this->permissoes->canAccessResourceIgnoringPastaLock($pessoa, $escritorio, AccessRequest::RESOURCE_CLIENTE, (int) $cliente->getId(), AccessRequest::ACTION_VIEW);
    }

    /** Os 3 últimos dígitos digitados batem com o final do documento do cliente? */
    public function conferir(Cliente $cliente, string $digitos): bool
    {
        $documento = (string) $cliente->getDocumento();
        $informado = (string) preg_replace('/\D/', '', $digitos);

        return $documento !== '' && \strlen($informado) === 3 && hash_equals(substr($documento, -3), $informado);
    }
}
