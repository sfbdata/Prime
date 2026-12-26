<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\DTO\RespostaRapidaOutput;
use App\Whatsapp\Entity\RespostaRapidaDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Exception\DadoInvalidoNoWhatsappException;
use App\Whatsapp\Exception\ItemNaoEncontradoNoWhatsapp;
use App\Whatsapp\Exception\SoOPrimarioEditaException;
use App\Whatsapp\Repository\RespostaRapidaDoWhatsappRepository;
use App\Whatsapp\Service\PapelNaTrilha;
use App\Whatsapp\Service\PrimarioDoWhatsapp;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Editar resposta rápida no modal (B9): só o primário, com as mesmas regras de criar; o atalho pode continuar o mesmo,
 * mas não pode ser o de outra resposta. A edição vai para a trilha, na categoria de configuração, sem o texto.
 */
final readonly class EditarRespostaRapidaUseCase
{
    public function __construct(
        private EntityManagerInterface $em,
        private RespostaRapidaDoWhatsappRepository $respostas,
        private PrimarioDoWhatsapp $primario,
        private TrilhaDoWhatsapp $trilha,
        private PapelNaTrilha $papel,
        private ClockInterface $relogio,
    ) {
    }

    /**
     * @throws SoOPrimarioEditaException
     * @throws ItemNaoEncontradoNoWhatsapp a resposta não é do escritório
     * @throws DadoInvalidoNoWhatsappException
     */
    public function executar(User $usuario, Tenant $tenant, int $respostaId, string $atalho, string $titulo, string $texto): RespostaRapidaOutput
    {
        if (!$this->primario->ehPrimario($usuario, $tenant)) {
            throw new SoOPrimarioEditaException();
        }
        $resposta = $this->respostaDoEscritorio($tenant, $respostaId);
        if ($this->respostas->atalhoEmUso($tenant, RespostaRapidaDoWhatsapp::normalizarAtalho($atalho), $resposta)) {
            throw new DadoInvalidoNoWhatsappException('whatsapp.recusa.resposta_atalho_repetido');
        }

        // A recusa da entidade vem antes da transação: dentro dela, a exceção fecharia o EntityManager.
        $resposta->editar($atalho, $titulo, $texto, $usuario, \DateTimeImmutable::createFromInterface($this->relogio->now()));

        try {
            return $this->em->wrapInTransaction(function () use ($usuario, $tenant, $resposta): RespostaRapidaOutput {
                $this->em->flush();
                $this->trilha->acrescentar(
                    $tenant,
                    CategoriaDaTrilha::Configuracao,
                    'resposta_rapida_editada',
                    ['resposta_id' => $resposta->getId(), 'atalho' => $resposta->getAtalho()],
                    $usuario,
                    $this->papel->de($usuario, $tenant),
                );
                $this->em->flush();

                return RespostaRapidaOutput::daResposta($resposta);
            });
        } catch (UniqueConstraintViolationException $e) {
            // Outra tela gravou o mesmo atalho entre a consulta e a gravação: o índice único decide, sem erro 500.
            throw new DadoInvalidoNoWhatsappException('whatsapp.recusa.resposta_atalho_repetido', $e);
        }
    }

    private function respostaDoEscritorio(Tenant $tenant, int $respostaId): RespostaRapidaDoWhatsapp
    {
        return ($respostaId > 0 ? $this->respostas->doEscritorio($tenant, $respostaId) : null)
            ?? throw new ItemNaoEncontradoNoWhatsapp();
    }
}
