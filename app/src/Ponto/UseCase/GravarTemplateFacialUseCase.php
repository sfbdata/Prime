<?php

declare(strict_types=1);

namespace App\Ponto\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\DTO\SituacaoFacialOutput;
use App\Ponto\Entity\CadastroFacialDoPonto;
use App\Ponto\Exception\CadastroFacialRecusadoException;
use App\Ponto\Facial\CofreDoTemplateFacial;
use App\Ponto\Facial\ResultadoFacial;
use App\Ponto\Repository\CadastroFacialDoPontoRepository;
use App\Ponto\Service\AcessoAoCadastroFacial;
use App\Ponto\Service\TrilhaDoPonto;

/**
 * Grava o template facial da pessoa: a primeira passagem pela câmera depois do aceite (ou uma nova captura, que o
 * substitui) (M19.1, spec facial-sem-fornecedor-m19-1, seções 4 e 5). Quem chama é a batida com facial (PR 4), com o
 * resultado aprovado do {@see \App\Ponto\Facial\MotorFacial}.
 *
 * Quem: a própria pessoa, no escritório da sessão.
 * Para quê: guardar o vetor do rosto (nunca a foto), cifrado, para conferir as batidas seguintes.
 * Pré-condições: o módulo do ponto e a facial valendo no escritório; o cofre com a `PONTO_FACIAL_CHAVE`; a autorização
 * da pessoa já gravada; o resultado aprovado (com o vetor).
 * Fluxo: trava o cadastro, confere a autorização, cifra o vetor com o escritório e a pessoa nos dados associados e
 * grava com a versão da chave e do modelo. Sem evento na trilha (o desenho registra só o aceite, a recusa e a
 * exclusão). Nada do vetor vai para log.
 * Recusas (nada muda): sem o módulo (403), cofre sem chave (503), facial desligada e sem autorização (422). A falta de
 * autorização aparece dentro da transação (depois da trava), sem nenhuma gravação antes, e não fecha o EntityManager.
 */
final class GravarTemplateFacialUseCase
{
    public function __construct(
        private readonly AcessoAoCadastroFacial $acesso,
        private readonly CadastroFacialDoPontoRepository $cadastros,
        private readonly CofreDoTemplateFacial $cofre,
        private readonly TrilhaDoPonto $trilha,
    ) {
    }

    /**
     * @throws CadastroFacialRecusadoException
     * @throws \InvalidArgumentException resultado não aprovado (erro de quem chama)
     */
    public function executar(User $pessoa, Tenant $escritorio, ResultadoFacial $resultado): SituacaoFacialOutput
    {
        if (!$resultado->ok) {
            throw new \InvalidArgumentException('Só o resultado aprovado do motor facial vira template.');
        }
        $this->acesso->exigir($pessoa, $escritorio);
        if (!$this->cofre->configurado()) {
            throw CadastroFacialRecusadoException::indisponivel();
        }

        $cadastro = $this->trilha->emTransacao(fn (): CadastroFacialDoPonto => $this->gravar($pessoa, $escritorio, $resultado->vetor));

        return SituacaoFacialOutput::doCadastro($cadastro);
    }

    /** @param list<float> $vetor */
    private function gravar(User $pessoa, Tenant $escritorio, #[\SensitiveParameter] array $vetor): CadastroFacialDoPonto
    {
        $cadastro = $this->cadastros->daPessoaTravado($escritorio, $pessoa);
        if ($cadastro === null || !$cadastro->estaAutorizado()) {
            throw CadastroFacialRecusadoException::semAutorizacao();
        }

        $cadastro->gravarTemplate($this->cofre->cifrar($vetor, $escritorio, $pessoa), $this->cofre->versaoDaChave(), CadastroFacialDoPonto::MODELO_SFACE);
        $this->cadastros->salvar($cadastro, flush: true);

        return $cadastro;
    }
}
