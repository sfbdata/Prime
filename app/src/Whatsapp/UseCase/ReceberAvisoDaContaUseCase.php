<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Enum\SituacaoDaConexao;
use App\Whatsapp\Exception\TokenIlegivel;
use App\Whatsapp\Exception\WhatsappSemChave;
use App\Whatsapp\Meta\ClienteDaMeta;
use App\Whatsapp\Meta\FalhaNaMeta;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use App\Whatsapp\Repository\EventoRecebidoDoWhatsappRepository;
use App\Whatsapp\Service\CofreDoWhatsapp;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use App\Whatsapp\Webhook\MudancaDeLimite;
use App\Whatsapp\Webhook\MudancaNaConta;
use App\Whatsapp\Webhook\MudancaNoModelo;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Grava o que a Meta avisou sobre a conta do escritório (spec whatsapp-api-oficial-1812, PR 4.1). Roda no worker, sem
 * sessão: o escritório sai da conexão achada pelo `waba_id` do aviso, nunca de outro lugar.
 *
 * 1. Só conta conexão conectada ou suspensa. A desconectada pelo escritório e a que ainda está conectando não recebem
 *    nada; conta desconhecida só deixa um aviso no log.
 * 2. Limite de envio: grava o número novo e, no aviso do número (`phone_number_quality_update`), lê a qualidade na Meta
 *    ANTES da transação (a qualidade do número não vem por aviso). Falha na leitura não impede o limite.
 * 3. Conta: travada (DISABLED_UPDATE com DISABLE, ou ACCOUNT_DELETED) suspende a conexão; reativada (REINSTATE) volta a
 *    conectada. Pela regra da M1 ({@see ConexaoWhatsapp::aplicarAvisoDaMeta()}): o aviso mais velho que o último
 *    aplicado (pela hora do aviso) é descartado. Restrição, violação e trava agendada só entram na trilha.
 * 4. Modelos: a situação, a qualidade e a categoria entram na trilha. A tabela dos modelos é do PR 2.5, que passa a
 *    gravar ali também.
 *
 * Cada aviso é gravado uma vez por escritório: a impressão do aviso entra nos avisos recebidos na mesma transação, e o
 * reenvio da Meta (ou a nova tentativa da fila) não repete a trilha. Tudo que muda vai para a trilha do escritório,
 * sem token e sem texto de mensagem.
 */
final readonly class ReceberAvisoDaContaUseCase
{
    private const AVISOS_SO_NA_TRILHA = ['ACCOUNT_RESTRICTION', 'ACCOUNT_VIOLATION'];

    public function __construct(
        private EntityManagerInterface $em,
        private ConexaoWhatsappRepository $conexoes,
        private EventoRecebidoDoWhatsappRepository $avisos,
        private TrilhaDoWhatsapp $trilha,
        private ClienteDaMeta $meta,
        private CofreDoWhatsapp $cofre,
        private LoggerInterface $logger,
        private ClockInterface $relogio,
    ) {
    }

    public function executar(MudancaDeLimite|MudancaNaConta|MudancaNoModelo $mudanca): void
    {
        $conexoes = array_filter(
            $this->conexoes->daContaNaMeta($mudanca->wabaId),
            static fn (ConexaoWhatsapp $c): bool => \in_array($c->getSituacao(), [SituacaoDaConexao::Conectada, SituacaoDaConexao::Suspensa], true),
        );
        if ([] === $conexoes) {
            $this->logger->notice('Aviso da conta do WhatsApp sem conexão ativa.', ['tipo' => $mudanca::class]);

            return;
        }

        foreach ($conexoes as $conexao) {
            match (true) {
                $mudanca instanceof MudancaDeLimite => $this->limite($conexao, $mudanca),
                $mudanca instanceof MudancaNaConta => $this->conta($conexao, $mudanca),
                default => $this->modelo($conexao, $mudanca),
            };
        }
    }

    private function limite(ConexaoWhatsapp $conexao, MudancaDeLimite $mudanca): void
    {
        $qualidade = 'phone_number_quality_update' === $mudanca->campo ? $this->qualidadeNaMeta($conexao) : null;

        $this->umaVez($conexao, $mudanca->idDoAviso, function () use ($conexao, $mudanca, $qualidade): void {
            $tenant = $conexao->getTenant();
            $aviso = $mudanca->evento ?? $mudanca->campo;
            if (null !== $mudanca->limite && $mudanca->limite !== $conexao->getLimiteDeDestinatarios()) {
                $conexao->registrarLimite($mudanca->limite);
                $this->trilha->acrescentar($tenant, CategoriaDaTrilha::Configuracao, 'limite_de_envio', ['limite' => $mudanca->limite, 'aviso' => $aviso]);
            }
            if (null !== $qualidade && $qualidade !== $conexao->getQualidade()) {
                $conexao->registrarQualidade($qualidade);
                $this->trilha->acrescentar($tenant, CategoriaDaTrilha::Configuracao, 'qualidade_do_numero', ['qualidade' => $qualidade, 'aviso' => $aviso]);
            }
        });
    }

    private function conta(ConexaoWhatsapp $conexao, MudancaNaConta $mudanca): void
    {
        $travada = 'ACCOUNT_DELETED' === $mudanca->evento
            || ('DISABLED_UPDATE' === $mudanca->evento && MudancaNaConta::TRAVADA === $mudanca->estadoDoBanimento);
        $reativada = 'DISABLED_UPDATE' === $mudanca->evento && MudancaNaConta::REATIVADA === $mudanca->estadoDoBanimento;
        $soNaTrilha = \in_array($mudanca->evento, self::AVISOS_SO_NA_TRILHA, true)
            || ('DISABLED_UPDATE' === $mudanca->evento && MudancaNaConta::TRAVA_AGENDADA === $mudanca->estadoDoBanimento);
        if (!$travada && !$reativada && !$soNaTrilha) {
            return;
        }

        $this->umaVez($conexao, $mudanca->idDoAviso, function () use ($conexao, $mudanca, $travada, $reativada): void {
            $dados = array_filter([
                'aviso' => $mudanca->evento,
                'estado' => $mudanca->estadoDoBanimento,
                'restricoes' => $mudanca->restricoes,
                'violacao' => $mudanca->violacao,
            ], static fn (mixed $v): bool => null !== $v && [] !== $v);
            $acao = 'aviso_da_meta';
            $antes = $conexao->getSituacao();
            if (($travada || $reativada) && $conexao->aplicarAvisoDaMeta($travada, $mudanca->avisoEm ?? $this->relogio->now()) && $antes !== $conexao->getSituacao()) {
                $acao = $travada ? 'conta_travada_pela_meta' : 'conta_reativada_pela_meta';
            }
            $this->trilha->acrescentar($conexao->getTenant(), CategoriaDaTrilha::Configuracao, $acao, $dados);
        });
        $this->logger->warning('A Meta avisou mudança na conta do WhatsApp.', ['escritorio' => $conexao->getTenant()->getId(), 'aviso' => $mudanca->evento]);
    }

    private function modelo(ConexaoWhatsapp $conexao, MudancaNoModelo $mudanca): void
    {
        $tipo = match ($mudanca->campo) {
            MudancaNoModelo::QUALIDADE => 'qualidade',
            MudancaNoModelo::CATEGORIA => 'categoria',
            default => 'situacao',
        };
        $dados = array_filter([
            $tipo => $mudanca->valor,
            'detalhe' => $mudanca->detalhe,
            'modelo' => $mudanca->nome,
            'idioma' => $mudanca->idioma,
            'modelo_na_meta' => $mudanca->idDoModelo,
        ], static fn (?string $v): bool => null !== $v);

        $this->umaVez($conexao, $mudanca->idDoAviso, function () use ($conexao, $dados): void {
            $this->trilha->acrescentar($conexao->getTenant(), CategoriaDaTrilha::Configuracao, 'modelo_na_meta', $dados);
        });
    }

    /**
     * Roda `$gravar` numa transação aberta pelo registro do aviso neste escritório; aviso já visto não faz nada. Uma
     * falha desfaz o registro junto, para a nova tentativa da fila refazer.
     */
    private function umaVez(ConexaoWhatsapp $conexao, string $idDoAviso, \Closure $gravar): void
    {
        $tenantId = (int) $conexao->getTenant()->getId();
        $this->em->wrapInTransaction(function () use ($tenantId, $idDoAviso, $gravar): void {
            if (!$this->avisos->registrarSeNovo('conta:' . $tenantId . ':' . $idDoAviso, $tenantId, \DateTimeImmutable::createFromInterface($this->relogio->now()))) {
                return;
            }
            $gravar();
            $this->em->flush();
        });
    }

    /** A qualidade do número (`GET /{phone_number_id}`); qualquer falha devolve nulo e só deixa o aviso no log. */
    private function qualidadeNaMeta(ConexaoWhatsapp $conexao): ?string
    {
        if (!$conexao->estaConectada()) {
            return null;
        }
        try {
            return $this->meta->lerNumero($this->cofre->acessoDe($conexao))->qualidade;
        } catch (FalhaNaMeta|TokenIlegivel|WhatsappSemChave $falha) {
            $this->logger->warning('Qualidade do número do WhatsApp não lida.', ['escritorio' => $conexao->getTenant()->getId(), 'erro' => $falha::class]);

            return null;
        }
    }
}
