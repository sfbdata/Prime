<?php

declare(strict_types=1);

namespace App\Integracao\Service;

use App\Entity\Tenant\Tenant;
use App\Integracao\DTO\EnvioAoFinblueNaTela;
use App\Integracao\Entity\IntegracaoFinblue;
use App\Integracao\Entity\TipoDeDocumentoDoFinblue;
use App\Integracao\Repository\DocumentosParaOFinblueRepository;
use App\Integracao\Repository\IntegracaoFinblueRepository;
use App\Pasta\Entity\PastaDocumento;

/**
 * Em quais documentos a aba Documentos pergunta "Enviar ao FinBlue?" (D1) e em quais oferece "Não enviar mais". A regra é
 * uma só para a tela e para quem grava a resposta ({@see \App\Integracao\UseCase\ResponderEnvioAoFinblueUseCase}).
 *
 * Pergunta: ninguém respondeu, a categoria não é a exata, o nome parece um dos dois tipos, o vínculo está ativo com a chave
 * daquele tipo ligada, e nada na pasta impede o envio (cadeado, segredo, excluída, lixeira).
 *
 * Quem chama confere antes se a pessoa pode EDITAR a pasta: quem só vê não recebe a pergunta.
 *
 * O selo "Envio ao FinBlue confirmado" segue a condição de saída da API: só aparece no documento que de fato sai, com a
 * chave do tipo ligada e sem cadeado, segredo, pasta excluída nem lixeira ({@see DocumentosParaOFinblueRepository::semImpedimento()}).
 *
 * Custo: a triagem é em memória, pelo nome. Pasta sem candidato nem confirmado não faz consulta nenhuma; com algum, uma (o
 * vínculo) e, só com vínculo ativo e tipo de chave ligada, mais uma para todos os documentos juntos (selos e perguntas).
 */
final class PerguntasDeEnvioAoFinblue
{
    public function __construct(
        private readonly IntegracaoFinblueRepository $integracoes,
        private readonly DocumentosParaOFinblueRepository $documentos,
    ) {
    }

    /**
     * @param iterable<PastaDocumento> $documentos do mesmo escritório
     *
     * @return array<int, EnvioAoFinblueNaTela> id do documento => o que mostrar nele; quem não está aqui não mostra nada
     */
    public function nosDocumentos(iterable $documentos, Tenant $tenant): array
    {
        $confirmados = [];
        $palpites = [];
        foreach ($documentos as $documento) {
            $id = (int) $documento->getId();
            $tipo = self::tipoConfirmado($documento);
            if ($tipo !== null) {
                $confirmados[$id] = EnvioAoFinblueNaTela::confirmado($tipo);
            } elseif ($documento->getEnviarAoFinblue() === null) {
                $palpites[$id] = ReconhecedorDeDocumentoDoFinblue::tipoPeloNome($documento);
            }
        }
        $palpites = array_filter($palpites);
        if ($confirmados === [] && $palpites === []) {
            return [];
        }
        $integracao = $this->integracoes->doEscritorio($tenant);

        if ($integracao === null || !$integracao->estaVinculada()) {
            return [];
        }
        $livres = $this->livres(array_map(static fn (EnvioAoFinblueNaTela $c): TipoDeDocumentoDoFinblue => $c->tipo, $confirmados) + $palpites, $integracao);

        return array_intersect_key($confirmados, $livres)
            + array_map(EnvioAoFinblueNaTela::pergunta(...), array_intersect_key($palpites, $livres));
    }

    /** O tipo que a pergunta deste documento mostra agora, ou nulo se ele não está esperando resposta. */
    public function perguntaAberta(PastaDocumento $documento, ?IntegracaoFinblue $integracao): ?TipoDeDocumentoDoFinblue
    {
        $tipo = $documento->getEnviarAoFinblue() === null ? ReconhecedorDeDocumentoDoFinblue::tipoPeloNome($documento) : null;
        if ($tipo === null || $integracao === null || !$integracao->estaVinculada()) {
            return null;
        }

        $id = (int) $documento->getId();

        return isset($this->livres([$id => $tipo], $integracao)[$id]) ? $tipo : null;
    }

    /** O tipo do "Sim" que ainda vale: a categoria exata dada depois dispensa a resposta. */
    public static function tipoConfirmado(PastaDocumento $documento): ?TipoDeDocumentoDoFinblue
    {
        return $documento->getEnviarAoFinblue() === true && TipoDeDocumentoDoFinblue::daCategoria($documento->getCategoria()) === null
            ? $documento->getTipoNoFinblue()
            : null;
    }

    /**
     * Dos documentos pedidos, os de tipo com chave ligada e sem impedimento na pasta: uma consulta só.
     *
     * @param array<int, TipoDeDocumentoDoFinblue> $tipos id do documento => tipo
     *
     * @return array<int, true> os ids que passam (chave do id)
     */
    private function livres(array $tipos, IntegracaoFinblue $integracao): array
    {
        $ligados = $integracao->tiposDeDocumentoLigados();
        $tipos = array_filter($tipos, static fn (TipoDeDocumentoDoFinblue $tipo): bool => in_array($tipo, $ligados, true));
        if ($tipos === []) {
            return [];
        }

        return array_fill_keys($this->documentos->semImpedimento($integracao->getTenant(), array_keys($tipos)), true);
    }
}
