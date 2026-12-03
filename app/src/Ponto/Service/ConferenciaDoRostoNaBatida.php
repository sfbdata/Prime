<?php

declare(strict_types=1);

namespace App\Ponto\Service;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\DTO\ConferenciaFacialOutput;
use App\Ponto\Entity\CadastroFacialDoPonto;
use App\Ponto\Exception\CadastroFacialRecusadoException;
use App\Ponto\Exception\TemplateFacialIlegivelException;
use App\Ponto\Facial\AjustesDaFacial;
use App\Ponto\Facial\CofreDoTemplateFacial;
use App\Ponto\Facial\ComparacaoFacial;
use App\Ponto\Facial\DesafioDaFacial;
use App\Ponto\Facial\MotorFacial;
use App\Ponto\Facial\QuadrosDaCaptura;
use App\Ponto\Facial\ResultadoFacial;
use App\Ponto\Repository\CadastroFacialDoPontoRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * A conferência do rosto na batida (M19.1, spec facial-sem-fornecedor-m19-1, seção 6; PR 4), com o campo `facial:
 * {desafio, quadros}` do `POST /ponto/batida`. Roda depois da cerca e do alerta e ANTES de a batida existir: não gasta o
 * motor nem conta falha numa batida que a cerca ou o alerta recusariam.
 *
 * Ordem: a facial vale para a pessoa (módulo, Master e escritório), o motor e o cofre configurados, o cadastro autorizado
 * com template e os quadros na forma (senão a facial não se aplica e a tela volta à batida de sempre); o desafio de uso
 * único da sessão; o limite de tentativas (o mesmo da captura do cadastro, 5 a cada 10 minutos); o motor; a comparação
 * com o template decifrado ({@see ComparacaoFacial}), no limiar que o Master definiu ({@see AjustesDaFacial}).
 *
 * - Motor fora do ar ou template ilegível: indisponível, sem contar falha (P2); a batida segue pelo sistema.
 * - Recusa do motor ou rosto diferente (`rostos_diferentes`): a falha é contada já, num COMMIT próprio com o cadastro
 *   travado, e a batida não grava.
 * - Acerto: "conferido", SEM gravar; o acerto entra no COMMIT da batida ({@see \App\Ponto\UseCase\RegistrarFacialDaBatidaUseCase}).
 *
 * A pessoa e o escritório são SEMPRE os da sessão: o cadastro e o contador de outro escritório nunca entram. Quadros,
 * vetor e template não vão para log nem para disco aqui; no acerto, o primeiro quadro segue na saída para a foto da
 * batida, que só é guardada cifrada, depois do COMMIT e com a opção do escritório ({@see FotoDaBatidaFacial}).
 */
final class ConferenciaDoRostoNaBatida
{
    public function __construct(
        private readonly AcessoAoCadastroFacial $acesso,
        private readonly CadastroFacialDoPontoRepository $cadastros,
        private readonly MotorFacial $motor,
        private readonly CofreDoTemplateFacial $cofre,
        private readonly DesafioDaFacial $desafios,
        private readonly RateLimiterFactoryInterface $pontoFacialTentativasLimiter,
        private readonly AjustesDaFacial $ajustes,
        private readonly TrilhaDoPonto $trilha,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** @param mixed $pedido o campo `facial` do pedido: `{desafio: string, quadros: string[]}` */
    public function conferir(User $pessoa, Tenant $escritorio, SessionInterface $sessao, mixed $pedido): ConferenciaFacialOutput
    {
        $cadastro = $this->cadastroQueConfere($pessoa, $escritorio);
        if ($cadastro instanceof ConferenciaFacialOutput) {
            return $cadastro;
        }
        $quadros = QuadrosDaCaptura::doPedido(\is_array($pedido) ? ($pedido['quadros'] ?? null) : null);
        if ($quadros === null) {
            return ConferenciaFacialOutput::falha(ResultadoFacial::MOTIVO_QUADROS_INVALIDOS, $cadastro->getFalhasSeguidas());
        }
        $idDoDesafio = \is_array($pedido) && \is_string($pedido['desafio'] ?? null) ? $pedido['desafio'] : '';
        $lado = $this->desafios->consumir($sessao, $idDoDesafio, (int) $escritorio->getId());
        if ($lado === null) {
            return ConferenciaFacialOutput::desafioVencido($cadastro->getFalhasSeguidas());
        }
        if (!$this->pontoFacialTentativasLimiter->create(\sprintf('ponto_facial_%d_%d', $escritorio->getId(), $pessoa->getId()))->consume()->isAccepted()) {
            return ConferenciaFacialOutput::limite($cadastro->getFalhasSeguidas());
        }

        return $this->compararComOTemplate($pessoa, $escritorio, $cadastro, $this->motor->analisar($lado, $quadros), $quadros[0]);
    }

    /** O cadastro que confere na batida, ou a recusa de "a facial não se aplica" (nada grava, a tela volta à de sempre). */
    private function cadastroQueConfere(User $pessoa, Tenant $escritorio): CadastroFacialDoPonto|ConferenciaFacialOutput
    {
        try {
            $this->acesso->exigir($pessoa, $escritorio);
        } catch (CadastroFacialRecusadoException $e) {
            return ConferenciaFacialOutput::naoSeAplica($e->motivo, $e->chave());
        }
        if (!$this->motor->configurado() || !$this->cofre->configurado()) {
            $indisponivel = CadastroFacialRecusadoException::indisponivel();

            return ConferenciaFacialOutput::naoSeAplica($indisponivel->motivo, $indisponivel->chave());
        }
        $cadastro = $this->cadastros->daPessoa($escritorio, $pessoa);

        return $cadastro !== null && AcessoAoCadastroFacial::confereNaBatida($cadastro)
            ? $cadastro
            : ConferenciaFacialOutput::naoSeAplica(ConferenciaFacialOutput::MOTIVO_SEM_CADASTRO, 'ponto_servidor.facial.erro.sem_cadastro');
    }

    private function compararComOTemplate(User $pessoa, Tenant $escritorio, CadastroFacialDoPonto $cadastro, ResultadoFacial $resultado, string $primeiroQuadro): ConferenciaFacialOutput
    {
        if ($resultado->estaIndisponivel()) {
            return ConferenciaFacialOutput::indisponivel();
        }
        if (!$resultado->ok) {
            return ConferenciaFacialOutput::falha((string) $resultado->motivo, $this->somarFalha($pessoa, $escritorio));
        }
        try {
            $template = $this->cofre->decifrar((string) $cadastro->templateCifrado(), $escritorio, $pessoa);
        } catch (TemplateFacialIlegivelException) {
            $this->logger->warning('Facial do Ponto: template ilegível na conferência; a batida segue pelo sistema.', ['escritorio' => $escritorio->getId(), 'cadastro' => $cadastro->getId()]);

            return ConferenciaFacialOutput::indisponivel();
        }
        if (!(new ComparacaoFacial($this->ajustes->limiar()))->confere($resultado->vetor, $template)) {
            return ConferenciaFacialOutput::falha(ResultadoFacial::MOTIVO_ROSTOS_DIFERENTES, $this->somarFalha($pessoa, $escritorio));
        }

        return ConferenciaFacialOutput::conferido($primeiroQuadro);
    }

    /** A falha da conferência, com o cadastro travado e COMMIT próprio (a batida não grava); devolve as falhas seguidas. */
    private function somarFalha(User $pessoa, Tenant $escritorio): int
    {
        return $this->trilha->emTransacao(function () use ($pessoa, $escritorio): int {
            $cadastro = $this->cadastros->daPessoaTravado($escritorio, $pessoa);
            if ($cadastro === null) {
                return 0;
            }
            $cadastro->registrarTentativa(false);
            $this->cadastros->salvar($cadastro, flush: true);

            return $cadastro->getFalhasSeguidas();
        });
    }
}
