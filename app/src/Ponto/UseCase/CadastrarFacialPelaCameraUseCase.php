<?php

declare(strict_types=1);

namespace App\Ponto\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\DTO\CapturaFacialInput;
use App\Ponto\DTO\CapturaFacialOutput;
use App\Ponto\DTO\SituacaoFacialOutput;
use App\Ponto\Entity\CadastroFacialDoPonto;
use App\Ponto\Exception\CadastroFacialRecusadoException;
use App\Ponto\Facial\CofreDoTemplateFacial;
use App\Ponto\Facial\MotorFacial;
use App\Ponto\Facial\ResultadoFacial;
use App\Ponto\Repository\CadastroFacialDoPontoRepository;
use App\Ponto\Service\AcessoAoCadastroFacial;
use App\Ponto\Service\TrilhaDoPonto;

/**
 * O cadastro facial pela câmera: a primeira passagem depois do aceite (M19.1, spec facial-sem-fornecedor-m19-1,
 * seções 2 e 5). Manda os quadros ao {@see MotorFacial} com o lado do desafio (que o servidor sorteou) e, se a prova de
 * vida passar, grava o template pelo {@see GravarTemplateFacialUseCase}. A batida que vem depois é do front.
 *
 * Quem: a própria pessoa, no escritório da sessão. Para quê: criar o template (o vetor cifrado, nunca a foto).
 * Pré-condições: o módulo do ponto e a facial valendo; o motor e o cofre configurados; a autorização gravada e nenhum
 * template ainda. Quem já tem template não recaptura.
 * Fluxo: confere tudo ANTES de chamar o motor (a chamada leva até 5 s e não segura transação nem trava), chama o motor,
 * e soma as tentativas no cadastro: acerto zera as falhas seguidas, recusa da prova de vida soma falha e falha seguida.
 * No acerto, o cadastro é travado e conferido de novo (autorização e template) e o template e a tentativa entram no
 * mesmo commit (o {@see GravarTemplateFacialUseCase} roda dentro da mesma transação).
 * Motor fora do ar NÃO conta como falha da pessoa e a batida segue pelo sistema (P2).
 * Recusas (nada muda): sem o módulo (403), cofre ou motor sem configuração e motor fora do ar (503), facial desligada,
 * sem autorização e template já gravado (422). A recusa da prova de vida não é exceção: volta no resultado, com o motivo.
 * Os quadros e o vetor nunca vão para log nem para disco.
 */
final class CadastrarFacialPelaCameraUseCase
{
    public function __construct(
        private readonly AcessoAoCadastroFacial $acesso,
        private readonly CadastroFacialDoPontoRepository $cadastros,
        private readonly CofreDoTemplateFacial $cofre,
        private readonly MotorFacial $motor,
        private readonly GravarTemplateFacialUseCase $gravar,
        private readonly TrilhaDoPonto $trilha,
    ) {
    }

    /** @throws CadastroFacialRecusadoException */
    public function executar(CapturaFacialInput $input): CapturaFacialOutput
    {
        $this->acesso->exigir($input->pessoa, $input->escritorio);
        if (!$this->cofre->configurado() || !$this->motor->configurado()) {
            throw CadastroFacialRecusadoException::indisponivel();
        }
        $cadastro = $this->cadastros->daPessoa($input->escritorio, $input->pessoa);
        if ($cadastro === null || !$cadastro->estaAutorizado()) {
            throw CadastroFacialRecusadoException::semAutorizacao();
        }
        if ($cadastro->temTemplate()) {
            throw CadastroFacialRecusadoException::jaCadastrado();
        }

        $resultado = $this->motor->analisar($input->lado, $input->quadrosJpeg);
        if ($resultado->estaIndisponivel()) {
            throw CadastroFacialRecusadoException::indisponivel();
        }
        if (!$resultado->ok) {
            $falhasSeguidas = $this->somarTentativa($input->pessoa, $input->escritorio, false);

            return CapturaFacialOutput::recusado((string) $resultado->motivo, $falhasSeguidas, SituacaoFacialOutput::doCadastro($cadastro));
        }

        return CapturaFacialOutput::gravado(0, $this->gravarComATentativa($input, $resultado));
    }

    /**
     * A conferência de antes foi sem trava (o motor leva até 5 s): dentro da transação, o cadastro travado é conferido de
     * novo (outra aba pode ter gravado o template nesse meio tempo), e o template e a tentativa de sucesso entram no mesmo
     * commit.
     *
     * @throws CadastroFacialRecusadoException
     */
    private function gravarComATentativa(CapturaFacialInput $input, ResultadoFacial $resultado): SituacaoFacialOutput
    {
        return $this->trilha->emTransacao(function () use ($input, $resultado): SituacaoFacialOutput {
            $travado = $this->cadastros->daPessoaTravado($input->escritorio, $input->pessoa);
            if ($travado === null || !$travado->estaAutorizado()) {
                throw CadastroFacialRecusadoException::semAutorizacao();
            }
            if ($travado->temTemplate()) {
                throw CadastroFacialRecusadoException::jaCadastrado();
            }
            $situacao = $this->gravar->executar($input->pessoa, $input->escritorio, $resultado);
            $travado->registrarTentativa(true);
            $this->cadastros->salvar($travado, flush: true);

            return $situacao;
        });
    }

    /** Soma a tentativa no cadastro, travado; devolve as falhas seguidas que ficaram. */
    private function somarTentativa(User $pessoa, Tenant $escritorio, bool $conferiu): int
    {
        return $this->trilha->emTransacao(function () use ($pessoa, $escritorio, $conferiu): int {
            $cadastro = $this->cadastros->daPessoaTravado($escritorio, $pessoa);
            if (!$cadastro instanceof CadastroFacialDoPonto) {
                return 0;
            }
            $cadastro->registrarTentativa($conferiu);
            $this->cadastros->salvar($cadastro, flush: true);

            return $cadastro->getFalhasSeguidas();
        });
    }
}
