<?php

declare(strict_types=1);

namespace App\Ponto\Service;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\DTO\ConferenciaFacialOutput;
use App\Ponto\DTO\FacialDaBatida;
use App\Ponto\Exception\CadastroFacialRecusadoException;
use App\Ponto\Facial\CadastroFacialRecemFeito;
use App\Ponto\Facial\CofreDoTemplateFacial;
use App\Ponto\Facial\MotorFacial;
use App\Ponto\Repository\CadastroFacialDoPontoRepository;
use App\Ponto\Repository\ConfiguracaoDoPontoRepository;
use App\Ponto\UseCase\ConferirRegistroSemFacialUseCase;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * O que a facial faz com o `POST /ponto/batida` (M19.1, spec facial-sem-fornecedor-m19-1, seção 6 e decisão P2; PR 4),
 * decidido depois da cerca e do alerta e antes de a batida existir ({@see FacialDaBatida}):
 *
 * - `facial: {desafio, quadros}`: a conferência do rosto ({@see ConferenciaDoRostoNaBatida}). Conferiu: método facial;
 *   motor fora do ar ou template ilegível: pelo sistema, com o evento "Facial não conferida" (`indisponivel`) ligado;
 *   qualquer recusa: nada grava.
 * - `semFacial: {motivo}` (`falhas`, `sem_camera`, `recusa` ou `sem_internet`): pelo sistema, com o evento ligado. O
 *   `falhas` ("Registrar sem facial") é conferido antes, sem trava, para a recusa sair limpa (o COMMIT confere de novo).
 * - A batida guardada sem internet nunca confere rosto (os quadros não vão para a fila): com a facial obrigatória para
 *   a pessoa, entra como `sem_internet` mesmo sem o campo.
 * - Nada disso: com a facial obrigatória para a pessoa, recusa (`obrigatoria`); senão, a batida de sempre. A exceção é a
 *   batida logo depois do cadastro facial (decisão (c)): com a marca do cadastro recém-feito na sessão
 *   ({@see CadastroFacialRecemFeito}, uso único, 90 s, a mesma pessoa e o mesmo escritório), ela sai "Registro no
 *   sistema", sem evento.
 *
 * A obrigatória só vale para quem autorizou e tem o template, com a facial valendo, o motor e o cofre configurados (P2):
 * quem não tem cadastro, recusou ou ainda não tem template bate como sempre. Nunca trava sem saída: sem câmera, com a
 * recusa do servidor ou depois das falhas, o `semFacial` passa, sempre com o evento ligado.
 */
final class FacialDaBatidaNoPedido
{
    public const CAMPO_FACIAL = 'facial';
    public const CAMPO_SEM_FACIAL = 'semFacial';

    public function __construct(
        private readonly ConferenciaDoRostoNaBatida $conferencia,
        private readonly ConferirRegistroSemFacialUseCase $semFacialVale,
        private readonly AcessoAoCadastroFacial $acesso,
        private readonly CadastroFacialDoPontoRepository $cadastros,
        private readonly ConfiguracaoDoPontoRepository $configuracoes,
        private readonly MotorFacial $motor,
        private readonly CofreDoTemplateFacial $cofre,
        private readonly CadastroFacialRecemFeito $cadastroRecemFeito,
    ) {
    }

    /** @param array<mixed> $dados o corpo do pedido da batida */
    public function decidir(User $pessoa, Tenant $escritorio, SessionInterface $sessao, array $dados, bool $semInternet): FacialDaBatida
    {
        $motivo = self::motivoSemFacial($dados);
        if (!$semInternet && $motivo === null && \array_key_exists(self::CAMPO_FACIAL, $dados)) {
            return $this->daConferencia($this->conferencia->conferir($pessoa, $escritorio, $sessao, $dados[self::CAMPO_FACIAL]));
        }
        if ($motivo === FacialDaBatida::MOTIVO_FALHAS) {
            return $this->doRegistroSemFacial($pessoa, $escritorio);
        }
        if ($motivo !== null) {
            return FacialDaBatida::semFacial($motivo);
        }
        if (!$this->obrigatoriaPara($pessoa, $escritorio)) {
            return FacialDaBatida::nenhuma();
        }

        if ($semInternet) {
            return FacialDaBatida::semFacial(FacialDaBatida::MOTIVO_SEM_INTERNET);
        }
        // Decisão (c): a primeira batida depois do cadastro sai pelo sistema, sem evento; a marca é de uso único.
        if ($this->cadastroRecemFeito->consumir($sessao, (int) $escritorio->getId(), (int) $pessoa->getId())) {
            return FacialDaBatida::nenhuma();
        }

        return FacialDaBatida::recusada(ConferenciaFacialOutput::obrigatoria());
    }

    /**
     * O motivo do `semFacial` do pedido, só se for um da lista; qualquer outra coisa é ignorada.
     *
     * @param array<mixed> $dados
     */
    private static function motivoSemFacial(array $dados): ?string
    {
        $semFacial = $dados[self::CAMPO_SEM_FACIAL] ?? null;
        $motivo = \is_array($semFacial) ? ($semFacial['motivo'] ?? null) : null;

        return \is_string($motivo) && \in_array($motivo, FacialDaBatida::MOTIVOS_DO_PEDIDO, true) ? $motivo : null;
    }

    private function daConferencia(ConferenciaFacialOutput $resultado): FacialDaBatida
    {
        return match (true) {
            $resultado->conferiu()          => FacialDaBatida::conferida($resultado->primeiroQuadro),
            $resultado->estaIndisponivel()  => FacialDaBatida::semFacial(FacialDaBatida::MOTIVO_INDISPONIVEL),
            default                         => FacialDaBatida::recusada($resultado),
        };
    }

    /** "Registrar sem facial" (P2): só com as falhas seguidas; com a facial desligada, a batida é a de sempre. */
    private function doRegistroSemFacial(User $pessoa, Tenant $escritorio): FacialDaBatida
    {
        if (!$this->acesso->vale($pessoa, $escritorio)) {
            return FacialDaBatida::nenhuma();
        }
        try {
            $this->semFacialVale->executar($pessoa, $escritorio);
        } catch (CadastroFacialRecusadoException) {
            return FacialDaBatida::recusada(ConferenciaFacialOutput::semFalhas($this->cadastros->daPessoa($escritorio, $pessoa)?->getFalhasSeguidas() ?? 0));
        }

        return FacialDaBatida::semFacial(FacialDaBatida::MOTIVO_FALHAS);
    }

    /** A facial obrigatória vale para a pessoa: opção do escritório, facial valendo, motor e cofre, autorizada com template. */
    private function obrigatoriaPara(User $pessoa, Tenant $escritorio): bool
    {
        if (!($this->configuracoes->doTenant($escritorio)?->facialObrigatoria() ?? false)) {
            return false;
        }

        return $this->motor->configurado() && $this->cofre->configurado() && $this->acesso->vale($pessoa, $escritorio)
            && AcessoAoCadastroFacial::confereNaBatida($this->cadastros->daPessoa($escritorio, $pessoa));
    }
}
