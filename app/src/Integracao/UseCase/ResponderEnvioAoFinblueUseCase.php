<?php

declare(strict_types=1);

namespace App\Integracao\UseCase;

use App\Entity\Auth\User;
use App\Entity\Permission\AccessRequest;
use App\Entity\Tenant\Tenant;
use App\Integracao\Entity\TipoDeDocumentoDoFinblue;
use App\Integracao\Exception\RespostaAoFinblueRecusadaException;
use App\Integracao\Repository\IntegracaoFinblueRepository;
use App\Integracao\Service\PerguntasDeEnvioAoFinblue;
use App\Pasta\Entity\PastaDocumento;
use App\Pasta\Exception\PastaDeOutroEscritorioException;
use App\Pasta\Exception\SemPermissaoParaEditarPastaException;
use App\Pasta\Repository\PastaDocumentoRepository;
use App\Service\PermissionChecker;
use Psr\Clock\ClockInterface;

/**
 * A resposta a "Enviar ao FinBlue?" na aba Documentos da pasta (D1).
 *
 * História: o estagiário anexou "Contrato de honorários assinado.pdf" como "Demais documentos". O BlueJus não tem certeza do
 * que é, então não envia e pergunta. "Sim": o documento entra nas três rotas do FinBlue com o tipo que a pergunta mostrou.
 * "Não": fica de fora e a tela não pergunta mais. Respondeu "Sim" por engano: "Não enviar mais ao FinBlue" grava o "Não".
 *
 * Guardas: documento deste escritório (404), permissão de EDITAR a pasta (403, a mesma de renomear e categorizar) e a
 * pergunta aberta neste instante com aquele tipo (422): o que a tela mostrou pode ter mudado desde que abriu. A linha do
 * vínculo fica travada, para a resposta não cruzar com um vínculo novo, que apaga todas. Depois dela, a linha do documento também é travada e relida: duas respostas ao mesmo tempo,
 * ou uma troca de categoria no meio, não passam as duas.
 */
final class ResponderEnvioAoFinblueUseCase
{
    public function __construct(
        private readonly IntegracaoFinblueRepository $integracoes,
        private readonly PerguntasDeEnvioAoFinblue $perguntas,
        private readonly PastaDocumentoRepository $documentos,
        private readonly PermissionChecker $permissionChecker,
        private readonly ClockInterface $relogio,
    ) {
    }

    /**
     * @param TipoDeDocumentoDoFinblue $tipo o que a tela mostrou a quem respondeu
     *
     * @throws PastaDeOutroEscritorioException
     * @throws SemPermissaoParaEditarPastaException
     * @throws RespostaAoFinblueRecusadaException
     */
    public function executar(PastaDocumento $documento, TipoDeDocumentoDoFinblue $tipo, bool $enviar, User $usuario, Tenant $tenant): void
    {
        $this->conferir($documento, $usuario, $tenant);

        $this->integracoes->emTransacao(function () use ($documento, $tipo, $enviar, $usuario, $tenant): void {
            $integracao = $this->integracoes->doEscritorioParaResponder($tenant);
            // Sempre nesta ordem (vínculo, depois documento): é a do vínculo novo, que trava o vínculo e só então apaga as
            // respostas dos documentos. Com o documento relido sob trava, resposta já dada, categoria nova e lixeira
            // valem pelo que está no banco agora.
            if (!$this->documentos->travarERecarregar($documento, $tenant)) {
                throw new RespostaAoFinblueRecusadaException();
            }
            $desfazendo = !$enviar && PerguntasDeEnvioAoFinblue::tipoConfirmado($documento) === $tipo;
            if (!$desfazendo && $this->perguntas->perguntaAberta($documento, $integracao) !== $tipo) {
                throw new RespostaAoFinblueRecusadaException();
            }
            $documento->responderEnvioAoFinblue($enviar, $tipo, $usuario, $this->relogio->now());
            $this->documentos->salvar();
        });
    }

    private function conferir(PastaDocumento $documento, User $usuario, Tenant $tenant): void
    {
        $pasta = $documento->getPasta();
        if ($documento->getTenant() !== $tenant || $pasta === null || $pasta->getTenant() !== $tenant) {
            throw new PastaDeOutroEscritorioException();
        }
        if (!$this->permissionChecker->canAccessResource($usuario, $tenant, AccessRequest::RESOURCE_PASTA, (int) $pasta->getId(), AccessRequest::ACTION_EDIT)) {
            throw new SemPermissaoParaEditarPastaException();
        }
    }
}
