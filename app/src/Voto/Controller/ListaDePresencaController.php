<?php

declare(strict_types=1);

namespace App\Voto\Controller;

use App\Entity\Auth\User;
use App\Voto\Enum\FormatoDaMinuta;
use App\Voto\Exception\AssembleiaNaoEncontradaException;
use App\Voto\Exception\ModeloDeAtaInvalidoException;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Exception\SemPermissaoParaVerAsUnidadesException;
use App\Voto\Service\GuardaDaEquipeDoVoto;
use App\Voto\Service\PapelTimbradoEnviado;
use App\Voto\UseCase\GerarListaDePresencaUseCase;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Lista de presença da assembleia em Word e PDF, gerada na hora e devolvida como download, sem gravar arquivo. POST por
 * causa do papel timbrado e do token da assembleia. `com_cpf` (a caixa "Incluir CPF") decide se a coluna CPF entra.
 *
 * Recusa que a pessoa resolve (ninguém votou, modelo ruim, sessão) responde 422 em texto, e não redirecionamento: a
 * janela continua aberta, na aba em que estava, e voto-minuta.js mostra o aviso.
 */
#[Route('/voto/assembleias/{id}/lista-de-presenca', requirements: ['id' => '\d+'])]
final class ListaDePresencaController extends AbstractController
{
    public function __construct(
        private readonly GuardaDaEquipeDoVoto $guarda,
        private readonly GerarListaDePresencaUseCase $gerar,
        private readonly PapelTimbradoEnviado $timbre,
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    #[Route('/{formato}', name: 'voto_assembleia_lista_de_presenca', requirements: ['formato' => 'docx|pdf'], methods: ['POST'])]
    public function baixar(int $id, string $formato, Request $request): Response
    {
        $tenant = $this->guarda->exigir();
        $pessoa = $this->getUser();
        if (!$pessoa instanceof User) {
            throw $this->createAccessDeniedException();
        }
        if (!$this->isCsrfTokenValid('voto_assembleia_' . $id, (string) $request->request->get('_token'))) {
            return $this->recusa($this->tradutor->trans('voto.assembleia.gestor.aviso.sessao_expirada'));
        }
        $formato = FormatoDaMinuta::from($formato);

        try {
            $lista = $this->gerar->executar(
                $tenant,
                $id,
                $pessoa,
                $request->request->getBoolean('com_cpf'),
                $formato,
                FormatoDaMinuta::Docx === $formato ? $this->timbre->ler($request) : null,
            );
        } catch (AssembleiaNaoEncontradaException) {
            throw $this->createNotFoundException();
        } catch (SemPermissaoParaVerAsUnidadesException) {
            throw $this->createAccessDeniedException();
        } catch (OperacaoInvalidaNaAssembleiaException|ModeloDeAtaInvalidoException $e) {
            return $this->recusa($e->getMessage());
        }

        return $this->semGuardar(new Response($lista->conteudo, 200, [
            'Content-Type' => $lista->formato->tipoDeConteudo(),
            'Content-Disposition' => 'attachment; filename="' . $lista->nomeDoArquivo . '"',
        ]));
    }

    private function recusa(string $aviso): Response
    {
        return $this->semGuardar(new Response($aviso, Response::HTTP_UNPROCESSABLE_ENTITY, ['Content-Type' => 'text/plain; charset=UTF-8']));
    }

    private function semGuardar(Response $resposta): Response
    {
        $resposta->headers->add([
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex',
        ]);

        return $resposta;
    }
}
