<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Service\PermissionChecker;
use App\Whatsapp\Entity\AnexoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Enum\DirecaoDaMensagem;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\Repository\MensagemDoWhatsappRepository;
use App\Whatsapp\Service\ApresentacaoDaCentral;
use App\Whatsapp\Service\ConversaDoPainelDoContato;
use App\Whatsapp\Service\PastaDaConversa;
use App\Whatsapp\Service\VisibilidadeDasConversas;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * O painel "Dados do contato" (desenho 22, L432-485; F76 a F84; PR 2.4b): nome, telefone, foto, "Primeiro contato em",
 * protocolo, a pasta vinculada, as observações internas e os 9 arquivos mais recentes da conversa. Só de conversa que a
 * pessoa vê (B4). `podeMudar` diz se a pessoa edita (aviso V4) e `podePasta`, se ela usa pastas.
 */
final readonly class ObterPainelDoContatoUseCase
{
    public const ARQUIVOS_NO_PAINEL = 9;

    public function __construct(
        private ConversaDoPainelDoContato $conversaDoPainel,
        private MensagemDoWhatsappRepository $mensagens,
        private ApresentacaoDaCentral $apresentacao,
        private VisibilidadeDasConversas $visibilidade,
        private PastaDaConversa $pastaDaConversa,
        private PermissionChecker $permissionChecker,
        private UrlGeneratorInterface $urls,
    ) {
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ConversaNaoEncontrada
     */
    public function executar(User $usuario, Tenant $tenant, int $conversaId): array
    {
        $conversa = $this->conversaDoPainel->paraVer($usuario, $tenant, $conversaId);
        $contato = $this->contato($conversa, $usuario);
        $arquivo = fn (AnexoDoWhatsapp $anexo): array => $this->arquivo($anexo, (string) $contato['nome']);

        return [
            'conversaId' => $conversa->getId(),
            'contato' => $contato,
            'pasta' => $this->pasta($conversa, $usuario),
            'podePasta' => $this->permissionChecker->canAccessModule($usuario, $tenant, 'pastas'),
            'podeMudar' => !$this->visibilidade->ehDeOutro($usuario, $tenant, $conversa),
            'arquivos' => [
                'total' => $this->mensagens->contarAnexosDoPainel($conversa),
                'itens' => array_map($arquivo, $this->mensagens->anexosDoPainel($conversa, self::ARQUIVOS_NO_PAINEL)),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function contato(ConversaDoWhatsapp $conversa, User $usuario): array
    {
        $contato = $conversa->getContato();
        $item = $this->apresentacao->item($conversa, $usuario, null, 0);

        return [
            'id' => $contato->getId(),
            'nome' => $item['nome'],
            'nomeDado' => $contato->getNome() ?? '',
            'semNome' => $item['semNome'],
            'telefone' => $item['telefone'],
            'iniciais' => $item['iniciais'],
            'cor' => $item['cor'],
            'foto' => $item['foto'],
            'desde' => $contato->getCriadoEm()->format('d/m/Y'),
            'protocolo' => $conversa->getAtendimentoAtual()?->getProtocolo(),
            'observacoes' => $contato->getObservacoes() ?? '',
        ];
    }

    /**
     * A pasta vinculada. Se o cadeado a esconde de quem abre o painel, nem o número aparece.
     *
     * @return array{id: ?int, texto: string, url: ?string}|null
     */
    private function pasta(ConversaDoWhatsapp $conversa, User $usuario): ?array
    {
        $pasta = $conversa->getPasta();
        if (null === $pasta || null !== $pasta->getExcluidaEm()) {
            return null;
        }
        if (!$this->pastaDaConversa->podeVer($usuario, $pasta)) {
            return ['id' => null, 'numero' => null, 'texto' => 'Vinculada a uma pasta que você não acessa', 'url' => null];
        }

        $nup = trim((string) $pasta->getNup());

        return ['id' => $pasta->getId(), 'numero' => '' === $nup ? null : $nup, 'texto' => PastaDaConversa::texto($pasta), 'url' => $this->urls->generate('pasta_show', ['id' => $pasta->getId()])];
    }

    /** @return array<string, mixed> */
    private function arquivo(AnexoDoWhatsapp $anexo, string $nomeDoContato): array
    {
        $mensagem = $anexo->getMensagem();
        $recebido = DirecaoDaMensagem::Entrada === $mensagem->getDirecao();

        return [
            'id' => $anexo->getId(),
            'mensagemId' => $mensagem->getId(),
            'nome' => $anexo->getNomeOriginal() ?? 'arquivo',
            'mime' => $anexo->getMime(),
            'url' => $this->urls->generate('whatsapp_central_anexo', ['id' => $anexo->getId()]),
            'quando' => $mensagem->getMomento()->format(\DATE_ATOM),
            'quem' => $recebido ? $nomeDoContato : ($mensagem->getAutor()?->getFullName() ?? 'Escritório'),
            'recebido' => $recebido,
        ];
    }
}
