<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Voto\DTO\ListaDePresencaValidada;
use App\Voto\Repository\AssembleiaRepository;
use App\Voto\Service\CodigoDaListaDePresenca;
use App\Voto\Service\PresentesDaAssembleia;

/**
 * Conferência pública do código da lista de presença (pedido M6, 14/12/2026): a assinatura prova que foi o BlueJus que
 * gerou; o resumo, refeito com a lista de hoje, diz se ela mudou depois. Só leitura, sem login; não devolve nome, CPF nem
 * voto. A assembleia só é buscada depois da assinatura conferida, então o código não serve para varrer ids.
 */
final class ValidarListaDePresencaUseCase
{
    public function __construct(
        private readonly CodigoDaListaDePresenca $codigo,
        private readonly AssembleiaRepository $assembleias,
        private readonly PresentesDaAssembleia $presentes,
    ) {
    }

    /** null: o código não foi emitido pelo BlueJus. */
    public function executar(string $codigo): ?ListaDePresencaValidada
    {
        $dados = $this->codigo->abrir($codigo);
        if (null === $dados) {
            return null;
        }
        $assembleia = $this->assembleias->buscarPublicadaComHistorico($dados->assembleiaId);
        if (null === $assembleia) {
            return new ListaDePresencaValidada($dados->geradaEm, $dados->parcial, $dados->participantes);
        }
        $inicio = PresentesDaAssembleia::primeiraAberta($assembleia)?->getAbertaEm();
        $hoje = $this->codigo->resumir($assembleia->getTitulo(), (string) $assembleia->getEntidadeNome(), $inicio, $this->presentes->listar($assembleia), $this->presentes->porPauta($assembleia));

        return new ListaDePresencaValidada(
            $dados->geradaEm,
            $dados->parcial,
            $dados->participantes,
            $assembleia->getTitulo(),
            trim((string) $assembleia->getEntidadeNome()),
            $inicio,
            $assembleia->isSimulacao(),
            $hoje !== $dados->resumo,
        );
    }
}
