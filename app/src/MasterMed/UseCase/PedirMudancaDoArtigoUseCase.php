<?php

declare(strict_types=1);

namespace App\MasterMed\UseCase;

use App\MasterMed\DTO\OrdemPedidaOutput;
use App\MasterMed\DTO\PedidoDeMudancaDoArtigoInput;
use App\MasterMed\DTO\PedidoDeOrdemInput;
use App\MasterMed\Entity\MedArtigo;
use App\MasterMed\Enum\AcaoSobreOArtigo;
use App\MasterMed\Enum\MotivoDoBloqueioDoArtigo;
use App\MasterMed\Exception\MudancaDoArtigoRecusada;
use App\MasterMed\Repository\MedArtigoRepository;
use App\MasterMed\Repository\MedContaRepository;
use App\MasterMed\Service\ConexaoComOMed;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;

/**
 * O Master libera ou bloqueia um artigo na aba Artigos e conteúdo, e o BlueJus PEDE ao Med (spec master-med 4 regra 15 e
 * 7.3: `artigo.liberar` e `artigo.bloquear`). O espelho não muda aqui: só o fato do Med ou a conferência diária mudam o
 * artigo.
 *
 * Quem dispara: o Master do BlueJus ou o Master Med, pelo POST da tela. Objetivo: uma ordem no Med, sem duplicar.
 * Pré-condições: o Med está conectado; o artigo existe, não é rascunho e é de conta viva; a ação cabe nele
 * ({@see AcaoSobreOArtigo::cabeEm()}); ao bloquear, o motivo é um dos da lista ({@see MotivoDoBloqueioDoArtigo}); nenhum
 * pedido anterior ainda segura o artigo ({@see \App\MasterMed\Entity\MedOrdem::seguraOArtigo()}).
 * Fluxo principal: pega a trava do artigo, lê o artigo e o último pedido já dentro dela e entrega o pedido (com a conta do
 * artigo) ao {@see PedirOrdemAoMedUseCase}, que grava a ordem pendente e a liga ao artigo no mesmo flush, e tenta mandar
 * na hora. Liberar um artigo com análise "a revisar" ou "não conforme" é permitido: o aviso é da janela, a decisão é do
 * Master.
 * Fluxos alternativos: qualquer pré-condição falsa é {@see MudancaDoArtigoRecusada} e nada é gravado. Dois cliques ao mesmo
 * tempo: o segundo não pega a trava (ou a pega depois e vê o pedido aberto) e é recusado como `pedido_aberto`.
 * Pós-condições: uma ordem aberta ligada ao artigo; a linha mostra "Pedido enviado, aguardando o Med". O título do artigo
 * nunca vai para a trilha nem para o log.
 */
final class PedirMudancaDoArtigoUseCase
{
    public const TRAVA = 'master-med-artigo-';

    /** Folga sobre o envio na hora (teto de 15 s do envio); a trava é solta no fim. */
    public const VIDA_DA_TRAVA = 60.0;

    public function __construct(
        private readonly ConexaoComOMed $conexao,
        private readonly MedArtigoRepository $artigos,
        private readonly PedirOrdemAoMedUseCase $pedirOrdem,
        #[Autowire(service: 'lock.med_ordens.factory')]
        private readonly LockFactory $travas,
        private readonly ClockInterface $relogio,
    ) {
    }

    public function executar(PedidoDeMudancaDoArtigoInput $input): OrdemPedidaOutput
    {
        $this->exigirMedConectado();
        $trava = $this->travas->createLock(self::TRAVA . $input->idNoMed, self::VIDA_DA_TRAVA);
        if (!$trava->acquire(false)) {
            throw new MudancaDoArtigoRecusada(MudancaDoArtigoRecusada::PEDIDO_ABERTO);
        }
        try {
            $artigo = $this->artigoQueAceita($input);
            $this->exigirSemPedidoAberto($artigo);

            return $this->pedirOrdem->executar(new PedidoDeOrdemInput(
                $input->acao->tipoDaOrdem(),
                $artigo->getConta()->getIdNoMed(),
                $this->dados($input),
                $input->pedidaPor,
                artigo: $artigo,
            ));
        } finally {
            $trava->release();
        }
    }

    private function exigirMedConectado(): void
    {
        if (!$this->conexao->configurada()) {
            throw new MudancaDoArtigoRecusada(MudancaDoArtigoRecusada::MED_NAO_CONECTADO);
        }
    }

    private function artigoQueAceita(PedidoDeMudancaDoArtigoInput $input): MedArtigo
    {
        $artigo = $this->artigos->porIdNoMed($input->idNoMed);
        if ($artigo === null || !$artigo->getSituacao()->apareceNaTela() || !\in_array($artigo->getConta()->getSituacao()->value, MedContaRepository::SITUACOES_VIVAS, true)) {
            throw new MudancaDoArtigoRecusada(MudancaDoArtigoRecusada::ARTIGO_DESCONHECIDO);
        }
        if (!$input->acao->cabeEm($artigo)) {
            throw new MudancaDoArtigoRecusada(MudancaDoArtigoRecusada::SITUACAO_NAO_PERMITE);
        }
        // O motivo só é lido depois de o artigo aceitar a ação: um motivo ruim nunca chega a gravar nada.
        if ($input->acao === AcaoSobreOArtigo::Bloquear && MotivoDoBloqueioDoArtigo::tryFrom($input->motivo) === null) {
            throw new MudancaDoArtigoRecusada(MudancaDoArtigoRecusada::MOTIVO_INVALIDO);
        }

        return $artigo;
    }

    private function exigirSemPedidoAberto(MedArtigo $artigo): void
    {
        $ultima = $artigo->getUltimaOrdem();
        if ($ultima !== null && $ultima->seguraOArtigo($artigo, \DateTimeImmutable::createFromInterface($this->relogio->now()))) {
            throw new MudancaDoArtigoRecusada(MudancaDoArtigoRecusada::PEDIDO_ABERTO);
        }
    }

    /** @return array<string, int|string> os `dados` da ordem */
    private function dados(PedidoDeMudancaDoArtigoInput $input): array
    {
        $dados = ['artigo' => $input->idNoMed];

        return $input->acao === AcaoSobreOArtigo::Bloquear ? $dados + ['motivo' => $input->motivo] : $dados;
    }
}
