<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Voto\DTO\RascunhoParaNovaPauta;
use App\Voto\Entity\Assembleia;
use App\Voto\Repository\AssembleiaRepository;
use App\Voto\Service\AcessoAAssembleia;

/**
 * Os rascunhos que a pessoa pode escolher no campo "Assembleia" da etapa 1, em ordem alfabética. Só rascunho (a publicada
 * não recebe pauta) e só os que a pessoa EDITA: a rota da criação não passa pela barreira da equipe, então é aqui que o
 * rascunho de outra equipe fica de fora. O Voto simples que já tem a pergunta também sai: é uma pergunta só.
 */
final class ListarRascunhosParaNovaPautaUseCase
{
    public function __construct(
        private readonly AssembleiaRepository $assembleias,
        private readonly AcessoAAssembleia $acesso,
    ) {
    }

    /** @return list<RascunhoParaNovaPauta> */
    public function executar(Tenant $tenant, User $pessoa): array
    {
        $rascunhos = array_filter(
            $this->assembleias->rascunhosDoEscritorio($tenant),
            static fn (Assembleia $a): bool => !$a->getCenario()->simples() || $a->getPautas()->isEmpty(),
        );
        $podem = $this->acesso->idsQueEdita($pessoa, $tenant, array_map(static fn (Assembleia $a): int => (int) $a->getId(), array_values($rascunhos)));
        $lista = [];
        foreach ($rascunhos as $a) {
            if (\in_array((int) $a->getId(), $podem, true)) {
                $lista[] = new RascunhoParaNovaPauta((int) $a->getId(), $a->getTitulo(), (string) $a->getEntidadeNome(), $a->getCenario());
            }
        }
        usort($lista, static fn (RascunhoParaNovaPauta $x, RascunhoParaNovaPauta $y): int => strcoll(mb_strtolower($x->titulo), mb_strtolower($y->titulo)) ?: $x->id <=> $y->id);

        return $lista;
    }
}
