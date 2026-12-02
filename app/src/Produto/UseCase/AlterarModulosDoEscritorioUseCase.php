<?php

declare(strict_types=1);

namespace App\Produto\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Produto\Entity\ModuloDoEscritorio;
use App\Produto\Exception\ModuloDoEscritorioInvalidoException;
use App\Produto\Exception\SemPermissaoParaAlterarModulosException;
use App\Produto\Repository\ModuloDoEscritorioRepository;
use App\Produto\Service\ModulosDoEscritorio;
use Psr\Clock\ClockInterface;

/**
 * Liga ou desliga um módulo para o escritório inteiro (Configurações > Módulos do escritório). Quem: o usuário
 * primário do escritório ou o Master ({@see ModulosDoEscritorio::podeAlterar}); outra pessoa recebe
 * {@see SemPermissaoParaAlterarModulosException} e nada muda. Só os módulos que o escritório tem podem ser alterados
 * ({@see ModulosDoEscritorio::disponiveis}): a regra só esconde, nunca libera.
 *
 * `religarTodos` é o "Restaurar padrão" do modal usado pelo primário (como no desenho): volta todos a ligado.
 * Cada mudança grava quem e quando na linha e vai ao registro de auditoria (a entidade é Auditável).
 */
final class AlterarModulosDoEscritorioUseCase
{
    public function __construct(
        private readonly ModuloDoEscritorioRepository $repositorio,
        private readonly ModulosDoEscritorio $modulos,
        private readonly ClockInterface $relogio,
    ) {
    }

    /** @return list<string> os módulos desligados depois da mudança */
    public function alternar(Tenant $tenant, User $usuario, mixed $modulo, mixed $ligado): array
    {
        $this->exigirPermissao($tenant, $usuario);
        if (!is_string($modulo) || !is_bool($ligado) || !in_array($modulo, $this->modulos->disponiveis($tenant), true)) {
            throw new ModuloDoEscritorioInvalidoException();
        }

        $linha = $this->repositorio->doEscritorio($tenant, $modulo) ?? new ModuloDoEscritorio($tenant, $modulo);
        $linha->alterar($ligado, $usuario, $this->relogio->now());
        $this->repositorio->salvar($linha);
        $this->modulos->reset();

        return $this->modulos->desligados($tenant);
    }

    /** @return list<string> sempre vazia: todos ligados */
    public function religarTodos(Tenant $tenant, User $usuario): array
    {
        $this->exigirPermissao($tenant, $usuario);
        $agora = $this->relogio->now();
        foreach ($this->repositorio->todosDoEscritorio($tenant) as $linha) {
            if (!$linha->estaLigado()) {
                $linha->alterar(true, $usuario, $agora);
                $this->repositorio->salvar($linha);
            }
        }
        $this->modulos->reset();

        return [];
    }

    private function exigirPermissao(Tenant $tenant, User $usuario): void
    {
        if (!$this->modulos->podeAlterar($usuario, $tenant)) {
            throw new SemPermissaoParaAlterarModulosException();
        }
    }
}
