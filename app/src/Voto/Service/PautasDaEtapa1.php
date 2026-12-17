<?php

declare(strict_types=1);

namespace App\Voto\Service;

use App\Shared\Armazenamento\ChaveDeArquivo;
use App\Voto\DTO\PautaInput;
use App\Voto\DTO\PautasDaEtapa1Input;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Repository\PautaDaAssembleiaRepository;
use App\Voto\UseCase\AdicionarPautaUseCase;

/**
 * Leva à assembleia em rascunho as pautas da etapa 1 do assistente: troca o nome das gravadas, tira as marcadas e cria as
 * novas no fim da ordem. Cada pauta nova nasce com as opções e as regras da categoria (como um atalho do passo Cargos) e
 * com o horário, os grupos e o sigilo da 1ª pauta. Não grava: quem chama é dono da trava e do flush.
 *
 * Nada aqui mexe nas opções, no quórum nem no critério de uma pauta que já existe.
 */
final class PautasDaEtapa1
{
    public function __construct(
        private readonly AdicionarPautaUseCase $adicionar,
        private readonly PautaDaAssembleiaRepository $pautas,
    ) {
    }

    /** @return list<ChaveDeArquivo> as fotos das pautas removidas, para descartar depois de gravar */
    public function aplicar(Assembleia $assembleia, PautasDaEtapa1Input $input): array
    {
        $fotos = [];
        foreach ($assembleia->getPautas()->toArray() as $pauta) {
            $id = (int) $pauta->getId();
            if (\in_array($id, $input->remover, true)) {
                $fotos = [...$fotos, ...FotosDasCandidaturas::chavesDaPauta($pauta)];
                $assembleia->getPautas()->removeElement($pauta);
                $this->pautas->remover($pauta);
            } elseif (isset($input->titulos[$id]) && trim($input->titulos[$id]) !== $pauta->getTitulo()) {
                $pauta->editar($input->titulos[$id], $pauta->getDescricao());
            }
        }

        $primeira = $assembleia->getPautas()->first();
        if ($primeira instanceof PautaDaAssembleia) {
            if (null !== $input->descricao && self::descricao($input) !== $primeira->getDescricao()) {
                $primeira->editar($primeira->getTitulo(), self::descricao($input));
            }
            // A descrição já foi para a 1ª pauta: as novas nascem sem descrição.
            $input = new PautasDaEtapa1Input($input->novas);
        }

        $this->criar($assembleia, $input);

        return $fotos;
    }

    /** Só cria as pautas novas, no fim da ordem; as que existem não mudam. A descrição digitada vai só para a primeira criada. */
    public function criar(Assembleia $assembleia, PautasDaEtapa1Input $input): void
    {
        $descricao = self::descricao($input);
        foreach ($this->nomesACriar($assembleia, $input) as $nome) {
            $modelo = ModelosDePautas::pauta($assembleia->getCenario()->value, $nome);
            $this->adicionar->montarNa($assembleia, new PautaInput($modelo->titulo, $descricao, $modelo->opcoes, $modelo->regras, $modelo->tipo), herdar: true);
            $descricao = null;
        }
    }

    private static function descricao(PautasDaEtapa1Input $input): ?string
    {
        $descricao = trim((string) $input->descricao);

        return '' === $descricao ? null : $descricao;
    }

    /** @return list<string> no Voto simples é uma pergunta só: cria a primeira, e nenhuma se o rascunho já tem pauta */
    private function nomesACriar(Assembleia $assembleia, PautasDaEtapa1Input $input): array
    {
        $nomes = $input->novasPreenchidas();

        return $assembleia->getCenario()->simples() ? \array_slice($nomes, 0, $assembleia->getPautas()->isEmpty() ? 1 : 0) : $nomes;
    }
}
