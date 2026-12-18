<?php

declare(strict_types=1);

namespace App\Whatsapp\Controller;

use App\Cliente\Exception\CadastroInvalidoException;
use App\Cliente\Exception\SemPermissaoParaEditarClienteException;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Exception\ConversaDeOutroResponsavel;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\Exception\EnvioRecusado;
use App\Whatsapp\Exception\MensagemNaoEncontrada;
use App\Whatsapp\Exception\SoOPrimarioApagaAsMensagens;
use App\Whatsapp\Repository\MensagemDoWhatsappRepository;
use App\Whatsapp\Service\AcessoACentral;
use App\Whatsapp\Service\ApresentacaoDaCentral;
use App\Whatsapp\Service\PrimarioDoWhatsapp;
use App\Whatsapp\UseCase\ApagarMensagemDaCentralUseCase;
use App\Whatsapp\UseCase\ApagarMensagensDoContatoUseCase;
use App\Whatsapp\UseCase\EncaminharMensagensDaCentralUseCase;
use App\Whatsapp\UseCase\EnviarArquivosDaCentralUseCase;
use App\Whatsapp\UseCase\EnviarContatoDaCentralUseCase;
use App\Whatsapp\UseCase\MarcarMensagemDaCentralUseCase;
use App\Whatsapp\UseCase\SalvarContatoRecebidoUseCase;
use Doctrine\ORM\ORMInvalidArgumentException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * As ações da mensagem na central (PR 2.4a, spec whatsapp-api-oficial-1812 §8 linha 2.4): enviar arquivo (um ou até
 * cinco em fila), enviar contato, encaminhar, importante, destacar, "Apagar aqui, para a equipe", apagar o arquivo e
 * apagar as mensagens de um contato a pedido dele (B6). Tudo em JSON, com o mesmo token da central
 * ({@see CentralDoWhatsappController::CSRF}) e as mesmas travas ({@see AcessoACentral}).
 */
#[Route('/whatsapp/central')]
final class MensagensDaCentralController extends AbstractController
{
    public function __construct(
        private readonly AcessoACentral $acesso,
        private readonly ApresentacaoDaCentral $apresentacao,
        private readonly MensagemDoWhatsappRepository $mensagens,
        private readonly TranslatorInterface $tradutor,
        private readonly PrimarioDoWhatsapp $primario,
    ) {
    }

    #[Route('/conversas/{id}/arquivos', name: 'whatsapp_central_arquivos', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function arquivos(int $id, Request $request, EnviarArquivosDaCentralUseCase $enviar): JsonResponse
    {
        [$usuario, $tenant] = $this->acesso->exigir();
        if (self::passouDoLimiteDoServidor($request)) {
            return self::erro('O arquivo passa do limite de 60 MB.', Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }
        if (!$this->isCsrfTokenValid(CentralDoWhatsappController::CSRF, $request->request->getString('_token'))) {
            return $this->sessaoExpirada();
        }
        $enviados = $request->files->all()['arquivos'] ?? [];
        $arquivos = array_values(array_filter(
            \is_array($enviados) ? $enviados : [$enviados],
            static fn (mixed $arquivo): bool => $arquivo instanceof UploadedFile,
        ));
        $legenda = $request->request->getString('legenda');

        return $this->responder($tenant, static fn (): array => $enviar->executar($usuario, $tenant, $id, $arquivos, '' === $legenda ? null : $legenda));
    }

    #[Route('/conversas/{id}/contato', name: 'whatsapp_central_enviar_contato', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function contato(int $id, Request $request, EnviarContatoDaCentralUseCase $enviar): JsonResponse
    {
        [$usuario, $tenant] = $this->acesso->exigir();
        $corpo = $this->corpo($request);
        if (null === $corpo) {
            return $this->sessaoExpirada();
        }
        $doContato = (int) ($corpo['conversaDoContato'] ?? 0);

        return $this->responder($tenant, static fn (): array => [$enviar->executar($usuario, $tenant, $id, $doContato)]);
    }

    #[Route('/conversas/{id}/encaminhar', name: 'whatsapp_central_encaminhar', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function encaminhar(int $id, Request $request, EncaminharMensagensDaCentralUseCase $encaminhar): JsonResponse
    {
        [$usuario, $tenant] = $this->acesso->exigir();
        $corpo = $this->corpo($request);
        if (null === $corpo) {
            return $this->sessaoExpirada();
        }
        $ids = \is_array($corpo['mensagens'] ?? null) ? array_values(array_map('intval', array_filter($corpo['mensagens'], 'is_numeric'))) : [];

        return $this->responder($tenant, static fn (): array => $encaminhar->executar($usuario, $tenant, $ids, $id));
    }

    #[Route('/mensagens/{id}/importante', name: 'whatsapp_central_importante', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function importante(int $id, Request $request, MarcarMensagemDaCentralUseCase $marcar): JsonResponse
    {
        [$usuario, $tenant] = $this->acesso->exigir();
        $corpo = $this->corpo($request);
        if (null === $corpo) {
            return $this->sessaoExpirada();
        }
        $valor = true === ($corpo['valor'] ?? false);

        return $this->responder($tenant, static fn (): array => [$marcar->importante($usuario, $tenant, $id, $valor)]);
    }

    #[Route('/mensagens/{id}/destaque', name: 'whatsapp_central_destaque', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function destaque(int $id, Request $request, MarcarMensagemDaCentralUseCase $marcar): JsonResponse
    {
        [$usuario, $tenant] = $this->acesso->exigir();
        $corpo = $this->corpo($request);
        if (null === $corpo) {
            return $this->sessaoExpirada();
        }
        $valor = true === ($corpo['valor'] ?? false);

        return $this->responder($tenant, static fn (): array => [$marcar->destacar($usuario, $tenant, $id, $valor)]);
    }

    #[Route('/mensagens/{id}/apagar', name: 'whatsapp_central_apagar_mensagem', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function apagar(int $id, Request $request, ApagarMensagemDaCentralUseCase $apagar): JsonResponse
    {
        [$usuario, $tenant] = $this->acesso->exigir();
        if (null === $this->corpo($request)) {
            return $this->sessaoExpirada();
        }

        return $this->responder($tenant, static fn (): array => [$apagar->mensagem($usuario, $tenant, $id)]);
    }

    /** "Salvar no sistema" do cartão de contato recebido (F63): a pessoa do cartão vira cliente do escritório. */
    #[Route('/mensagens/{id}/salvar-contato', name: 'whatsapp_central_salvar_contato', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function salvarContato(int $id, Request $request, SalvarContatoRecebidoUseCase $salvar): JsonResponse
    {
        [$usuario, $tenant] = $this->acesso->exigir();
        $corpo = $this->corpo($request);
        if (null === $corpo) {
            return $this->sessaoExpirada();
        }

        try {
            $cliente = $salvar->executar($usuario, $tenant, $id, (int) ($corpo['cartao'] ?? 0));
        } catch (MensagemNaoEncontrada $e) {
            return self::erro($e->getMessage(), Response::HTTP_NOT_FOUND);
        } catch (ConversaDeOutroResponsavel|SemPermissaoParaEditarClienteException $e) {
            return self::erro($e->getMessage(), Response::HTTP_FORBIDDEN);
        } catch (CadastroInvalidoException|\InvalidArgumentException $e) {
            if ($e instanceof ORMInvalidArgumentException) {
                throw $e;
            }

            return self::erro($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return new JsonResponse(['ok' => true, 'cliente' => [
            'id' => $cliente->getId(),
            'nome' => $cliente->getNomeExibicao(),
            'url' => $this->generateUrl('cliente_cadastro', ['id' => $cliente->getId()]),
        ]]);
    }

    #[Route('/mensagens/{id}/apagar-arquivo', name: 'whatsapp_central_apagar_arquivo', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function apagarArquivo(int $id, Request $request, ApagarMensagemDaCentralUseCase $apagar): JsonResponse
    {
        [$usuario, $tenant] = $this->acesso->exigir();
        if (null === $this->corpo($request)) {
            return $this->sessaoExpirada();
        }

        return $this->responder($tenant, static fn (): array => [$apagar->arquivo($usuario, $tenant, $id)]);
    }

    #[Route('/conversas/{id}/apagar-mensagens-do-contato', name: 'whatsapp_central_apagar_do_contato', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function apagarDoContato(int $id, Request $request, ApagarMensagensDoContatoUseCase $apagar): JsonResponse
    {
        [$usuario, $tenant] = $this->acesso->exigir();
        if (!$this->primario->ehPrimario($usuario, $tenant)) {
            // A ação do primário é conferida aqui, no caso de uso e na regra (spec §5); antes de saber se a conversa existe.
            return self::erro((new SoOPrimarioApagaAsMensagens())->getMessage(), Response::HTTP_FORBIDDEN);
        }
        if (null === $this->corpo($request)) {
            return $this->sessaoExpirada();
        }

        try {
            $apagadas = $apagar->executar($usuario, $tenant, $id);
        } catch (ConversaNaoEncontrada $e) {
            return self::erro($e->getMessage(), Response::HTTP_NOT_FOUND);
        } catch (SoOPrimarioApagaAsMensagens $e) {
            return self::erro($e->getMessage(), Response::HTTP_FORBIDDEN);
        }

        return new JsonResponse(['ok' => true] + $apagadas);
    }

    /**
     * Roda a ação e devolve as mensagens como a central as mostra (com o arquivo de cada uma).
     *
     * @param callable(): list<MensagemDoWhatsapp> $acao
     */
    private function responder(Tenant $tenant, callable $acao): JsonResponse
    {
        try {
            $mensagens = $acao();
        } catch (ConversaNaoEncontrada|MensagemNaoEncontrada $e) {
            return self::erro($e->getMessage(), Response::HTTP_NOT_FOUND);
        } catch (ConversaDeOutroResponsavel $e) {
            return self::erro($e->getMessage(), Response::HTTP_FORBIDDEN);
        } catch (EnvioRecusado|\InvalidArgumentException $e) {
            if ($e instanceof ORMInvalidArgumentException) {
                throw $e;
            }

            return self::erro($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $anexos = $this->mensagens->anexosDas($tenant, array_map(static fn (MensagemDoWhatsapp $m): int => (int) $m->getId(), $mensagens));

        return new JsonResponse([
            'ok' => true,
            'mensagens' => array_map(
                fn (MensagemDoWhatsapp $m): array => $this->apresentacao->mensagem($m, $anexos[(int) $m->getId()] ?? null, null, true),
                $mensagens,
            ),
        ]);
    }

    /**
     * O corpo JSON do POST, com o token CSRF conferido; `null` quando o token não vale.
     *
     * @return array<string, mixed>|null
     */
    private function corpo(Request $request): ?array
    {
        try {
            $corpo = $request->toArray();
        } catch (\Throwable) {
            $corpo = $request->request->all();
        }

        return $this->isCsrfTokenValid(CentralDoWhatsappController::CSRF, (string) ($corpo['_token'] ?? '')) ? $corpo : null;
    }

    /**
     * O pedido maior que o `post_max_size` do PHP chega vazio (sem campos nem arquivos, nem o token): a pessoa recebe o
     * limite, não "sessão expirada".
     */
    private static function passouDoLimiteDoServidor(Request $request): bool
    {
        return (int) $request->server->get('CONTENT_LENGTH', 0) > 0
            && 0 === $request->request->count()
            && 0 === $request->files->count();
    }

    private function sessaoExpirada(): JsonResponse
    {
        return self::erro($this->tradutor->trans('whatsapp.recusa.sessao_expirada'), Response::HTTP_FORBIDDEN);
    }

    private static function erro(string $mensagem, int $status): JsonResponse
    {
        return new JsonResponse(['ok' => false, 'erro' => $mensagem], $status);
    }
}
