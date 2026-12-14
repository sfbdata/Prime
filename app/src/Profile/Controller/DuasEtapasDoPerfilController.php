<?php

declare(strict_types=1);

namespace App\Profile\Controller;

use App\Auth\DoisFatores\CodigoRecusado;
use App\Auth\DoisFatores\ConferenciaDoCodigo;
use App\Auth\DoisFatores\ForaDeOrdem;
use App\Auth\DoisFatores\TentativasDemais;
use App\Auth\UseCase\ConfirmarAtivacaoDoisFatoresUseCase;
use App\Auth\UseCase\DesativarDoisFatoresUseCase;
use App\Auth\UseCase\GerarCodigosDeRecuperacaoUseCase;
use App\Auth\UseCase\IniciarAtivacaoDoisFatoresUseCase;
use App\Entity\Auth\User;
use App\Security\SessaoEncerradaEmTodosOsAparelhosListener;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Verificação em duas etapas nas Configurações (spec duas-etapas, "Rotas"), em JSON para a janela do PR3. Vale para a
 * pessoa logada, na própria conta (sem escritório: a verificação é da conta). O CSRF vem no cabeçalho X-CSRF-Token,
 * com o token 'ajax' do base, como nas outras rotas do modal Configurações.
 *
 * Desativar e gerar códigos pedem o código atual do aplicativo (corpo `{"codigo"}`) ou um de recuperação
 * (`{"recuperacao"}`), como na janela da entrada. Ativar e desativar derrubam as
 * outras sessões e o "Manter conectado"; esta sessão fica marcada logo depois do corte e continua.
 */
#[Route('/perfil/seguranca/duas-etapas', name: 'app_profile_duas_etapas')]
final class DuasEtapasDoPerfilController extends AbstractController
{
    public function __construct(
        private readonly TranslatorInterface $tradutor,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** Passo 1: segredo novo em curso; devolve `{chave, endereco, nomeDaConta}`. */
    #[Route('/ativacao', name: '_ativacao', methods: ['POST'])]
    public function iniciarAtivacao(Request $request, IniciarAtivacaoDoisFatoresUseCase $useCase): JsonResponse
    {
        return $this->responder($request, function (User $usuario) use ($useCase): JsonResponse {
            $ativacao = $useCase->executar($usuario);

            return new JsonResponse(['chave' => $ativacao->chave, 'endereco' => $ativacao->endereco, 'nomeDaConta' => $ativacao->nomeDaConta]);
        });
    }

    /** Passo 2: o primeiro código liga a verificação; devolve os oito códigos de recuperação, uma vez só. */
    #[Route('/ativacao/confirmar', name: '_ativacao_confirmar', methods: ['POST'])]
    public function confirmarAtivacao(Request $request, ConfirmarAtivacaoDoisFatoresUseCase $useCase): JsonResponse
    {
        return $this->responder($request, function (User $usuario) use ($useCase, $request): JsonResponse {
            $saida = $useCase->executar($usuario, (string) self::texto($request, 'codigo'));
            self::manterEstaSessao($request, $usuario, $saida->corte);

            return new JsonResponse(['ok' => true, 'codigosDeRecuperacao' => $saida->codigos]);
        });
    }

    #[Route('/desativar', name: '_desativar', methods: ['POST'])]
    public function desativar(Request $request, DesativarDoisFatoresUseCase $useCase): JsonResponse
    {
        return $this->responder($request, function (User $usuario) use ($useCase, $request): JsonResponse {
            self::manterEstaSessao($request, $usuario, $useCase->executar($usuario, ...self::codigoOuRecuperacao($request)));

            return new JsonResponse(['ok' => true]);
        });
    }

    /** Códigos novos (os anteriores deixam de valer); devolve os oito, uma vez só. */
    #[Route('/codigos', name: '_codigos', methods: ['POST'])]
    public function gerarCodigos(Request $request, GerarCodigosDeRecuperacaoUseCase $useCase): JsonResponse
    {
        return $this->responder($request, function (User $usuario) use ($useCase, $request): JsonResponse {
            return new JsonResponse(['ok' => true, 'codigosDeRecuperacao' => $useCase->executar($usuario, ...self::codigoOuRecuperacao($request))->codigos]);
        });
    }

    /**
     * CSRF e as recusas comuns às quatro rotas, traduzidas.
     *
     * @param callable(User): JsonResponse $acao
     */
    private function responder(Request $request, callable $acao): JsonResponse
    {
        $usuario = $this->getUser();
        if (!$this->isCsrfTokenValid('ajax', (string) $request->headers->get('X-CSRF-Token')) || !$usuario instanceof User) {
            return $this->erro($this->tradutor->trans('perfil.configuracoes_usuario.erro_token'), Response::HTTP_FORBIDDEN);
        }

        try {
            return $acao($usuario);
        } catch (CodigoRecusado) {
            return $this->erro($this->tradutor->trans(self::codigoOuRecuperacao($request)[1] ? 'entrada.duas_etapas.recuperacao_errada' : 'entrada.duas_etapas.codigo_errado'), Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (TentativasDemais $e) {
            return $this->erro($this->tradutor->trans('perfil.duas_etapas.tentativas', ['minutos' => $e->minutos]), Response::HTTP_TOO_MANY_REQUESTS);
        } catch (ForaDeOrdem $e) {
            // A tela estava atrasada (outra aba, resposta perdida): com o estado de agora, o cartão se corrige.
            return new JsonResponse(['erro' => $this->mensagemForaDeOrdem($e), 'estado' => [
                'ativa' => $usuario->temDoisFatores(),
                'ativadaEm' => $usuario->getDoisFatoresAtivadoEm()?->format(\DATE_ATOM),
                'restantes' => $usuario->quantosCodigosDeRecuperacao(),
            ]], Response::HTTP_CONFLICT);
        } catch (\RuntimeException $e) {
            // A chave do servidor faltou ou não abriu o segredo: falha fechada, nada mudou.
            $this->logger->error('Verificação em duas etapas indisponível.', ['exception' => $e]);

            return $this->erro($this->tradutor->trans('perfil.duas_etapas.indisponivel'), Response::HTTP_SERVICE_UNAVAILABLE);
        }
    }

    private function mensagemForaDeOrdem(ForaDeOrdem $e): string
    {
        return match ($e->motivo) {
            ForaDeOrdem::JA_ATIVA => $this->tradutor->trans('perfil.duas_etapas.ja_ativa'),
            ForaDeOrdem::NAO_ATIVA => $this->tradutor->trans('perfil.duas_etapas.nao_ativa'),
            default => $this->tradutor->trans('perfil.duas_etapas.sem_ativacao'),
        };
    }

    private function erro(string $mensagem, int $status): JsonResponse
    {
        return new JsonResponse(['erro' => $mensagem], $status);
    }

    /** As outras sessões caíram no corte; esta fica marcada logo depois dele (como no "Sair de todos os aparelhos"). */
    private static function manterEstaSessao(Request $request, User $usuario, ?\DateTimeImmutable $corte): void
    {
        if (null !== $corte) {
            $request->getSession()->set(SessaoEncerradaEmTodosOsAparelhosListener::ENTROU_EM, $corte->getTimestamp() + 1);
            $request->getSession()->set(SessaoEncerradaEmTodosOsAparelhosListener::DUAS_ETAPAS_VISTAS, SessaoEncerradaEmTodosOsAparelhosListener::ativacaoDe($usuario));
        }
    }

    /** @return array{string, bool} o código e se é de recuperação */
    private static function codigoOuRecuperacao(Request $request): array
    {
        return ConferenciaDoCodigo::escolher(self::texto($request, 'codigo'), self::texto($request, 'recuperacao'));
    }

    private static function texto(Request $request, string $campo): ?string
    {
        $corpo = json_decode($request->getContent(), true);
        $valor = \is_array($corpo) ? ($corpo[$campo] ?? null) : $request->request->get($campo);

        return \is_string($valor) ? trim(mb_substr($valor, 0, 64)) : null;
    }
}
