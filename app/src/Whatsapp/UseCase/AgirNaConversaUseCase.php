<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\DTO\ConversaNoAtendimentoOutput;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Enum\AcaoNaConversa;
use App\Whatsapp\Exception\AtendimentoDeOutraPessoaException;
use App\Whatsapp\Exception\ConversaJaAssumida;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\Exception\DadoInvalidoNoWhatsappException;
use App\Whatsapp\Repository\ConversaDoWhatsappRepository;
use App\Whatsapp\Service\ConversaVisivel;
use App\Whatsapp\Service\PapelNaTrilha;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * As ações de um clique do botão direito da conversa (PR 2.3, spec whatsapp-api-oficial-1812 §5): fixar, lida e não
 * lida, assumir, deixar sem responsável, finalizar e reabrir o atendimento, arquivar e desarquivar.
 *
 * 1. A conversa tem de ser do escritório e visível para a pessoa (B4); senão, "não encontrada". Assumir, deixar sem
 *    responsável, finalizar e arquivar a conversa aberta de outra pessoa: só o primário (aviso V4).
 * 2. A regra de cada ação mora na entidade (não finaliza duas vezes; reabrir mantém o protocolo) e é aplicada antes da
 *    transação, para a recusa não fechar o EntityManager.
 * 3. A trilha registra a ação, sem texto de mensagem, na mesma transação; lida e não lida não vão para a trilha.
 * 4. Assumir a conversa sem responsável passa pelo UPDATE condicional do repositório (PR 2.2): entre duas pessoas
 *    clicando ao mesmo tempo, a segunda recebe "já assumida" (409) e nada dela é gravado.
 */
final readonly class AgirNaConversaUseCase
{
    public function __construct(
        private EntityManagerInterface $em,
        private ConversaDoWhatsappRepository $conversas,
        private ConversaVisivel $conversaVisivel,
        private TrilhaDoWhatsapp $trilha,
        private PapelNaTrilha $papel,
        private ClockInterface $relogio,
    ) {
    }

    /**
     * @throws ConversaNaoEncontrada
     * @throws AtendimentoDeOutraPessoaException a conversa aberta é de outra pessoa e quem pede não é o primário
     * @throws DadoInvalidoNoWhatsappException a ação não cabe no estado da conversa
     * @throws ConversaJaAssumida               outra pessoa assumiu a conversa livre ao mesmo tempo
     */
    public function executar(User $usuario, Tenant $tenant, int $conversaId, AcaoNaConversa $acao): ConversaNoAtendimentoOutput
    {
        $conversa = $acao->mexeNoAtendimento()
            ? $this->conversaVisivel->buscarParaMudarOAtendimento($usuario, $tenant, $conversaId)
            : $this->conversaVisivel->buscar($usuario, $tenant, $conversaId);
        // A recusa da entidade vem antes da transação: dentro dela, a exceção fecharia o EntityManager.
        $dados = $this->aplicar($acao, $conversa, $usuario);

        return $this->em->wrapInTransaction(function () use ($usuario, $tenant, $conversa, $acao, $dados): ConversaNoAtendimentoOutput {
            $this->exigirQueSeguiaLivre($acao, $dados, $conversa, $usuario);
            $this->em->flush();
            $this->registrarNaTrilha($acao, $dados, $usuario, $tenant, $conversa);

            return ConversaNoAtendimentoOutput::daConversa($conversa);
        });
    }

    /**
     * Muda a conversa e devolve os dados do fato para a trilha (ids e o protocolo; nunca texto).
     *
     * @return array<string, int|string|null>
     */
    private function aplicar(AcaoNaConversa $acao, ConversaDoWhatsapp $conversa, User $usuario): array
    {
        $agora = \DateTimeImmutable::createFromInterface($this->relogio->now());
        $responsavelAntes = $conversa->getResponsavel()?->getId();
        $mudar = match ($acao) {
            AcaoNaConversa::Fixar => $conversa->fixar(...),
            AcaoNaConversa::Desafixar => $conversa->desafixar(...),
            AcaoNaConversa::Lida => $conversa->marcarLida(...),
            AcaoNaConversa::NaoLida => $conversa->marcarNaoLida(...),
            AcaoNaConversa::Assumir => static fn () => $conversa->assumir($usuario, $agora),
            AcaoNaConversa::Liberar => $conversa->liberar(...),
            AcaoNaConversa::Finalizar => static fn () => $conversa->finalizar($usuario, $agora),
            AcaoNaConversa::Reabrir => $conversa->reabrir(...),
            AcaoNaConversa::Arquivar => $conversa->arquivar(...),
            AcaoNaConversa::Desarquivar => $conversa->desarquivar(...),
        };
        $mudar();

        return match ($acao) {
            AcaoNaConversa::Assumir, AcaoNaConversa::Liberar => ['responsavel_antes_id' => $responsavelAntes],
            AcaoNaConversa::Finalizar, AcaoNaConversa::Reabrir => $this->dadosDoAtendimento($conversa),
            default => [],
        };
    }

    /**
     * Quem assume a conversa que estava sem responsável só fica com ela se ninguém a assumiu entre a leitura e agora.
     * O UPDATE condicional espera a transação da outra pessoa terminar e reavalia o "sem responsável".
     *
     * @param array<string, int|string|null> $dados
     *
     * @throws ConversaJaAssumida
     */
    private function exigirQueSeguiaLivre(AcaoNaConversa $acao, array $dados, ConversaDoWhatsapp $conversa, User $usuario): void
    {
        if (AcaoNaConversa::Assumir !== $acao || null !== $dados['responsavel_antes_id']) {
            return;
        }
        if (!$this->conversas->assumirSeLivre($conversa, $usuario)) {
            throw new ConversaJaAssumida();
        }
    }

    /** @return array<string, int|string|null> */
    private function dadosDoAtendimento(ConversaDoWhatsapp $conversa): array
    {
        $atendimento = $conversa->getAtendimentoAtual();

        return ['atendimento_id' => $atendimento?->getId(), 'protocolo' => $atendimento?->getProtocolo()];
    }

    /** @param array<string, int|string|null> $dados */
    private function registrarNaTrilha(AcaoNaConversa $acao, array $dados, User $usuario, Tenant $tenant, ConversaDoWhatsapp $conversa): void
    {
        $categoria = $acao->categoriaNaTrilha();
        if (null === $categoria) {
            return;
        }
        $this->trilha->acrescentar($tenant, $categoria, $acao->codigoNaTrilha(), $dados, $usuario, $this->papel->de($usuario, $tenant), $conversa->getId());
        $this->em->flush();
    }
}
