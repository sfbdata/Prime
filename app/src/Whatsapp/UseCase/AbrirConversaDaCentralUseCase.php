<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\SituacaoDaConversa;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\Repository\ConfiguracaoDoWhatsappRepository;
use App\Whatsapp\Repository\ConversaDoWhatsappRepository;
use App\Whatsapp\Repository\MensagemDoWhatsappRepository;
use App\Whatsapp\Service\ApresentacaoDaCentral;
use App\Whatsapp\Service\DigitandoNaCentral;
use App\Whatsapp\Service\GuardaDeEnvioDoWhatsapp;
use App\Whatsapp\Service\VisibilidadeDasConversas;
use Psr\Clock\ClockInterface;

/**
 * A conversa aberta na central (PR 2.2): o cabeçalho, as 200 últimas mensagens (com anexo e reação) e o que o
 * compositor pode fazer. O `bloqueio` diz qual aviso a tela mostra, na ordem do desenho: contato bloqueado, conversa
 * de outro responsável (só para o colaborador) e janela de 24 horas fechada. O descadastro não trava a conversa (B15).
 */
final readonly class AbrirConversaDaCentralUseCase
{
    public const LIMITE_DE_MENSAGENS = 200;

    public function __construct(
        private ConversaDoWhatsappRepository $conversas,
        private MensagemDoWhatsappRepository $mensagens,
        private VisibilidadeDasConversas $visibilidade,
        private GuardaDeEnvioDoWhatsapp $guarda,
        private ApresentacaoDaCentral $apresentacao,
        private ClockInterface $relogio,
        private ConfiguracaoDoWhatsappRepository $configuracoes,
        private DigitandoNaCentral $digitando,
    ) {
    }

    /**
     * @return array{conversa: array<string, mixed>, mensagens: list<array<string, mixed>>}
     *
     * @throws ConversaNaoEncontrada
     */
    public function executar(User $usuario, Tenant $tenant, int $conversaId): array
    {
        $conversa = $this->conversas->doEscritorio($tenant, $conversaId);
        if (null === $conversa || !$this->visibilidade->podeVer($usuario, $tenant, $conversa)) {
            throw new ConversaNaoEncontrada();
        }
        $id = (int) $conversa->getId();
        $mensagens = $this->mensagens->ultimasDaConversa($conversa, self::LIMITE_DE_MENSAGENS);
        $anexos = $this->mensagens->anexosDas($tenant, array_map(static fn (MensagemDoWhatsapp $m): int => (int) $m->getId(), $mensagens));
        $reacoes = $this->mensagens->reacoesDaConversa($conversa);
        $naoLidas = $conversa->isLida() ? [] : $this->mensagens->naoLidasPorConversa($tenant, [$id]);
        $ultima = $this->mensagens->direcaoDaUltima($tenant, [$id])[$id] ?? null;

        return [
            'conversa' => $this->apresentacao->item($conversa, $usuario, $ultima, $naoLidas[$id] ?? 0)
                + ['digitando' => $this->digitando->porConversa($tenant, $usuario)[$id] ?? null]
                + $this->compositor($usuario, $tenant, $conversa),
            'mensagens' => array_map(fn (MensagemDoWhatsapp $m): array => $this->apresentacao->mensagem(
                $m,
                $anexos[(int) $m->getId()] ?? null,
                null === $m->getWamid() ? null : ($reacoes[$m->getWamid()] ?? null),
                $conversa->isLida(),
            ), $mensagens),
        ];
    }

    /**
     * @return array{janelaAberta: bool, horasDesdeCliente: ?int, podeEnviar: bool, bloqueio: ?string, trava: ?array{responsavel: string}, foraDoHorario: bool}
     */
    private function compositor(User $usuario, Tenant $tenant, ConversaDoWhatsapp $conversa): array
    {
        $janelaAberta = $this->guarda->janelaAberta($conversa);
        $doCliente = $conversa->getUltimaDoClienteEm();
        $responsavel = $conversa->getResponsavel();
        $bloqueio = match (true) {
            $conversa->getContato()->estaBloqueado() => 'bloqueado',
            $this->visibilidade->ehDeOutro($usuario, $tenant, $conversa) => 'outro',
            !$janelaAberta => 'janela',
            default => null,
        };
        $deOutro = null !== $responsavel && $responsavel->getId() !== $usuario->getId() && SituacaoDaConversa::Aberta === $conversa->getSituacao();

        return [
            'janelaAberta' => $janelaAberta,
            'horasDesdeCliente' => null === $doCliente ? null : intdiv(max(0, $this->relogio->now()->getTimestamp() - $doCliente->getTimestamp()), 3600),
            'podeEnviar' => null === $bloqueio,
            'bloqueio' => $bloqueio,
            'trava' => $deOutro ? ['responsavel' => (string) $responsavel->getFullName()] : null,
            'foraDoHorario' => $this->foraDoHorario($tenant),
        ];
    }

    /** Aviso V5, só informativo: aviso de ausência ligado e agora fora do horário de atendimento do escritório. */
    private function foraDoHorario(Tenant $tenant): bool
    {
        $configuracao = $this->configuracoes->doEscritorio($tenant);

        return null !== $configuracao
            && $configuracao->isAusenciaLigada()
            && !$configuracao->estaNoHorario(\DateTimeImmutable::createFromInterface($this->relogio->now()));
    }
}
