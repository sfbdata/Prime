<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Inteligencia\DTO\RespostaSobreConversaOutput;
use App\Inteligencia\Entity\AnaliseDeInteligencia;
use App\Inteligencia\UseCase\PerguntarSobreConversaDoWhatsappUseCase;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Service\ConversaParaAIa;
use App\Whatsapp\Service\PapelNaTrilha;
use App\Whatsapp\Service\PortaoDasConversasParaAIa;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use Doctrine\ORM\EntityManagerInterface;

/**
 * "Perguntar ao Claude" na conversa aberta (PR 2.7, spec whatsapp-api-oficial-1812, B12): o lado do WhatsApp.
 *
 * Na ordem: as travas do WhatsApp sem passe de Master e a conversa que a pessoa vê ({@see PortaoDasConversasParaAIa}, B4 e
 * B5), o segredo de justiça da pasta ligada e o recorte do que pode sair ({@see ConversaParaAIa}); depois a cadeia da IA
 * que já existe ({@see PerguntarSobreConversaDoWhatsappUseCase}: disponibilidade, aceite novo, uma por vez, limitador e
 * cota). A trilha registra que a IA foi consultada, com o id da análise e sem texto, junto com a gravação da análise.
 *
 * Perguntar não é responder: vale também na conversa que está com outra pessoa, desde que quem pergunta a veja.
 */
final readonly class PerguntarAIaSobreAConversaUseCase
{
    public const ACAO_NA_TRILHA = 'ia_consultada';

    public function __construct(
        private PortaoDasConversasParaAIa $portao,
        private ConversaParaAIa $conversaParaAIa,
        private PerguntarSobreConversaDoWhatsappUseCase $perguntar,
        private TrilhaDoWhatsapp $trilha,
        private PapelNaTrilha $papel,
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * @param callable|null $antesDeCriar o limitador de quem pede
     *
     * @throws \App\Whatsapp\Exception\WhatsappForaDoAlcance
     * @throws \App\Whatsapp\Exception\ConversaNaoEncontrada
     * @throws \App\Whatsapp\Exception\ConversaComSegredoDeJustica
     */
    public function executar(User $usuario, Tenant $tenant, int $conversaId, string $pergunta, ?callable $antesDeCriar = null): RespostaSobreConversaOutput
    {
        $conversa = $this->portao->conversa($usuario, $tenant, $conversaId);
        // A trilha entra na mesma transação que grava a análise, antes de o texto sair para o provedor: a consulta fica
        // registrada também quando o provedor falha, e uma falha da trilha não perde uma resposta já paga.
        $naTrilha = function (AnaliseDeInteligencia $analise, int $mensagens) use ($usuario, $tenant, $conversaId): void {
            $this->trilha->acrescentar(
                $tenant,
                CategoriaDaTrilha::Geral,
                self::ACAO_NA_TRILHA,
                ['analise_id' => (int) $analise->getId(), 'mensagens' => $mensagens],
                $usuario,
                $this->papel->de($usuario, $tenant),
                $conversaId,
            );
            $this->em->flush();
        };

        return $this->perguntar->executar($usuario, $tenant, $this->conversaParaAIa->montar($conversa), $pergunta, $antesDeCriar, $naTrilha);
    }
}
