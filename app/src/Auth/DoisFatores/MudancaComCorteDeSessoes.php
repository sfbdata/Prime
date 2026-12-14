<?php

declare(strict_types=1);

namespace App\Auth\DoisFatores;

use App\Entity\Auth\User;
use App\Shared\Contract\ManterConectadoDoUsuario;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Ativar, desativar ou zerar a verificação derruba as outras sessões do usuário e as séries de "Manter conectado"
 * (spec duas-etapas, "Sessões ao ativar ou desativar"): o mesmo corte do "Sair de todos os aparelhos"
 * (`SairDeTodosOsAparelhosUseCase`), na mesma transação da mudança. A sessão de quem fez a mudança continua: o
 * controller a marca como entrada logo depois do corte devolvido.
 *
 * A linha do usuário é relida com lock pessimista antes da mudança. Exceção dentro da mudança desfaz tudo, inclusive
 * o DELETE das séries.
 */
final class MudancaComCorteDeSessoes
{
    public function __construct(
        private readonly ManterConectadoDoUsuario $manterConectado,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $relogio,
    ) {
    }

    /**
     * @template T
     *
     * @param callable(User): T $mudanca
     *
     * @return array{0: T, 1: \DateTimeImmutable} o que a mudança devolveu e o instante do corte
     */
    public function aplicar(User $usuario, callable $mudanca): array
    {
        return $this->manterConectado->encerrarJunto($usuario->getUserIdentifier(), function () use ($usuario, $mudanca): array {
            TravaDoUsuario::travarERecarregar($this->em, $usuario);
            $resultado = $mudanca($usuario);
            // Lido depois do DELETE das séries, como no "Sair de todos os aparelhos": quem voltou por um cookie antes
            // dele entrou num segundo menor ou igual ao do corte e cai.
            $corte = self::emSegundosInteiros($this->relogio->now());
            $usuario->encerrarSessoes($corte);
            $this->em->flush();

            return [$resultado, $corte];
        });
    }

    /** As colunas guardam só segundos: sem a fração, o usuário em memória fica igual ao do banco. */
    public static function emSegundosInteiros(\DateTimeImmutable $instante): \DateTimeImmutable
    {
        return $instante->setTime((int) $instante->format('H'), (int) $instante->format('i'), (int) $instante->format('s'));
    }
}
