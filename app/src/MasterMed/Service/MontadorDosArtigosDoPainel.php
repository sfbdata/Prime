<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use App\MasterMed\DTO\Painel\ArtigoDoPainel;
use App\MasterMed\DTO\Painel\PedidoDaContaDoPainel;
use App\MasterMed\Entity\MedArtigo;
use App\MasterMed\Enum\AcaoSobreOArtigo;
use App\MasterMed\Enum\EstadoDaOrdem;
use App\MasterMed\Enum\MotivoDoBloqueioDoArtigo;
use App\MasterMed\Enum\ResultadoDaConferenciaDoArtigo;
use App\MasterMed\Enum\SituacaoDoArtigo;
use App\MasterMed\Repository\MedArtigoRepository;

/**
 * Monta, só para leitura, o que a aba Artigos e conteúdo mostra (spec master-med 4 regra 15). Universo: artigo de conta
 * "viva" (ativa, em teste ou suspensa), sem os rascunhos. Uma consulta só, sem N+1: o artigo já traz a conta e o último
 * pedido do Master.
 *
 * O título e o autor são os únicos textos que chegam do Med; vão para a tela com o escape normal do Twig e nunca para log
 * nem para a trilha de auditoria.
 */
final class MontadorDosArtigosDoPainel
{
    public function __construct(
        private readonly MedArtigoRepository $artigos,
        private readonly TradutorDosMotivosDaOrdem $motivosDaOrdem,
    ) {
    }

    /**
     * Os artigos de conta viva que aparecem na tela, do mais novo para o mais antigo.
     *
     * @return list<ArtigoDoPainel>
     */
    public function artigos(\DateTimeImmutable $agora): array
    {
        return array_map(fn (MedArtigo $artigo): ArtigoDoPainel => $this->linhaDoArtigo($artigo, $agora), $this->artigos->deContasVivasNaTela());
    }

    private function linhaDoArtigo(MedArtigo $artigo, \DateTimeImmutable $agora): ArtigoDoPainel
    {
        $nome = $artigo->getConta()->getNomeDoMedico();

        return new ArtigoDoPainel(
            idNoMed: $artigo->getIdNoMed(),
            titulo: $artigo->getTitulo(),
            autor: $artigo->getAutor(),
            nomeDoMedico: $nome,
            data: $artigo->getData(),
            situacao: $artigo->getSituacao()->value,
            analise: self::analiseDo($artigo),
            avisoAoLiberar: $artigo->resultado()?->pedeAvisoAoLiberar() === true,
            acoes: array_values(array_map(
                static fn (AcaoSobreOArtigo $acao): string => $acao->value,
                array_filter(AcaoSobreOArtigo::cases(), static fn (AcaoSobreOArtigo $acao): bool => $acao->cabeEm($artigo)),
            )),
            pedido: $this->pedidoDoArtigo($artigo, $agora),
            busca: mb_strtolower(implode(' ', array_filter([$artigo->getTitulo(), $artigo->getAutor(), $nome], static fn (?string $p): bool => $p !== null && $p !== ''))),
        );
    }

    /**
     * A chave do texto da coluna Análise: bloqueado com motivo mostra o texto do motivo; senão o resultado da conferência
     * ("Conforme", "A revisar", "Não conforme") ou "-" sem resultado. Código que o painel não conhece vira texto neutro,
     * nunca o código cru.
     */
    private static function analiseDo(MedArtigo $artigo): string
    {
        $motivo = $artigo->getMotivo();
        if ($artigo->getSituacao() === SituacaoDoArtigo::Bloqueado && $motivo !== null) {
            return MotivoDoBloqueioDoArtigo::tryFrom($motivo) !== null ? 'motivo.' . $motivo : 'motivo_desconhecido';
        }
        if ($artigo->getResultadoDaConferencia() === null) {
            return 'sem_analise';
        }

        return match ($artigo->resultado()) {
            ResultadoDaConferenciaDoArtigo::Aprovado => 'aprovado',
            ResultadoDaConferenciaDoArtigo::ARevisar => 'a_revisar',
            ResultadoDaConferenciaDoArtigo::Reprovado => 'reprovado',
            null => 'desconhecida',
        };
    }

    /**
     * O estado do último pedido do Master sobre o artigo, pela mesma regra do chamado: enquanto ele segura o artigo
     * ({@see \App\MasterMed\Entity\MedOrdem::seguraOArtigo()}) é "aguardando"; recusado e sem resposta (expirou) aparecem até
     * o próximo pedido ou até a ação já não caber no artigo; confirmado e já no espelho não mostra nada.
     */
    private function pedidoDoArtigo(MedArtigo $artigo, \DateTimeImmutable $agora): PedidoDaContaDoPainel
    {
        $ordem = $artigo->getUltimaOrdem();
        if ($ordem === null) {
            return new PedidoDaContaDoPainel();
        }
        if ($ordem->seguraOArtigo($artigo, $agora)) {
            return new PedidoDaContaDoPainel(PedidoDaContaDoPainel::AGUARDANDO);
        }
        $acao = AcaoSobreOArtigo::doTipoDaOrdem($ordem->getTipo());
        if ($acao === null || !$acao->cabeEm($artigo)) {
            return new PedidoDaContaDoPainel();
        }

        return match ($ordem->getEstado()) {
            EstadoDaOrdem::Recusada => new PedidoDaContaDoPainel(PedidoDaContaDoPainel::RECUSADO, $this->motivosDaOrdem->traduzir($ordem->getMotivoDaRecusa(), doArtigo: true)),
            EstadoDaOrdem::Confirmada => new PedidoDaContaDoPainel(),
            default => new PedidoDaContaDoPainel(PedidoDaContaDoPainel::SEM_RESPOSTA),
        };
    }
}
