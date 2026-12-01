<?php

declare(strict_types=1);

namespace App\Master\Controller;

use App\Entity\Auth\User;
use App\Indicacao\DTO\AlterarLimitesDeIndicacaoInput;
use App\Indicacao\DTO\IndicadorOutput;
use App\Indicacao\DTO\LimitesDeIndicacaoOutput;
use App\Indicacao\Service\TextoDoConvite;
use App\Indicacao\UseCase\AlterarLimitesDeIndicacaoUseCase;
use App\Indicacao\UseCase\AlterarTextoDoConviteUseCase;
use App\Indicacao\UseCase\ObterPainelDeIndicacoesUseCase;
use App\Indicacao\UseCase\PausarIndicacoesParaTodosUseCase;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Seção "Indicações do BlueJus" do Painel do Master (desenho docs/design/perfis-1.2/vs-21-10-26/05 - Perfis 1.2 -
 * VS 21.10.26.dc.html, marcação L234-242 e lógica L683-689; spec docs/specs/indicar-bluejus.md, contrato com a 5d).
 * Só o Master: ROLE_SUPER_ADMIN na classe (os UseCases conferem de novo, pela GuardaDoMaster).
 *
 * JSON. Os POST levam o token CSRF `master_indicacoes` no header `X-CSRF-Token` (o padrão das outras seções do
 * /master) e respondem o mesmo corpo do GET, já com o estado novo; recusa em 422 com `{erro}`.
 * O desenho de 21/10 tirou a tabela por pessoa e a lista de alertas: o corpo leva só o cabeçalho e os limites. A
 * tabela "Quem indica" voltou por pedido do dono (25/11), em rota própria (GET /master/indicacoes/quem-indica).
 *
 * Idioma (spec idioma-do-sistema, P3 da b5): as recusas próprias saem do catálogo (master.indicacoes.*) no idioma da
 * requisição. A do validador e a do UseCase (domínio Indicacao, compartilhado com o lado do usuário) vão como estão.
 */
#[IsGranted('ROLE_SUPER_ADMIN')]
final class IndicacoesDoMasterController extends AbstractController
{
    public const TOKEN = 'master_indicacoes';
    private const CSRF_INVALIDO = 'master.indicacoes.token_invalido';

    public function __construct(
        private readonly ObterPainelDeIndicacoesUseCase $painel,
        private readonly TranslatorInterface $tradutor,
        private readonly AlterarTextoDoConviteUseCase $textoDoConvite,
    ) {
    }

    #[Route('/master/indicacoes', name: 'master_indicacoes_dados', methods: ['GET'])]
    public function dados(): JsonResponse
    {
        return $this->json($this->resumo());
    }

    /**
     * A tabela "Quem indica" (estatísticas por pessoa, só do Master). Query: `q` (nome ou escritório, mínimo 2 letras,
     * no servidor) e `pagina`. Corpo: `{total, pagina, porPagina, itens: [{nome, escritorio, enviadas, viraramConta, ultimoEnvio}]}`.
     * Sem e-mail nem dado de quem foi indicado.
     */
    #[Route('/master/indicacoes/quem-indica', name: 'master_indicacoes_quem_indica', methods: ['GET'])]
    public function quemIndica(Request $request): JsonResponse
    {
        $saida = $this->painel->quemIndica((string) $request->query->get('q', ''), max(1, $request->query->getInt('pagina', 1)));

        return $this->json([
            'total' => $saida->total,
            'pagina' => $saida->pagina,
            'porPagina' => $saida->porPagina,
            'itens' => array_map(static fn (IndicadorOutput $i): array => [
                'nome' => $i->nome,
                'escritorio' => $i->escritorio,
                'enviadas' => $i->total,
                'viraramConta' => $i->contasCriadas,
                'ultimoEnvio' => $i->ultimaEm?->format('c'),
            ], $saida->indicadores),
        ]);
    }

    /** A chave "Convites liberados" / "Convites pausados para todos" (dc L236). Corpo `{pausar: bool}`. */
    #[Route('/master/indicacoes/pausa', name: 'master_indicacoes_pausa', methods: ['POST'])]
    public function pausa(Request $request, PausarIndicacoesParaTodosUseCase $pausar): JsonResponse
    {
        if (!$this->tokenValido($request)) {
            return $this->recusa(self::CSRF_INVALIDO, Response::HTTP_FORBIDDEN);
        }
        $corpo = self::corpo($request);
        if (!is_bool($corpo['pausar'] ?? null)) {
            return $this->recusa('master.indicacoes.informe_pausa', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $pausar->executar($corpo['pausar'], $this->master());

        return $this->json($this->resumo());
    }

    /** Os três limites (dc L237). Corpo `{porDia, porMes, alertaEm24h}`, inteiros de pelo menos 1. */
    #[Route('/master/indicacoes/limites', name: 'master_indicacoes_limites', methods: ['POST'])]
    public function limites(Request $request, AlterarLimitesDeIndicacaoUseCase $alterar, ValidatorInterface $validador): JsonResponse
    {
        if (!$this->tokenValido($request)) {
            return $this->recusa(self::CSRF_INVALIDO, Response::HTTP_FORBIDDEN);
        }
        $corpo = self::corpo($request);
        $valores = array_map(self::inteiro(...), [$corpo['porDia'] ?? null, $corpo['porMes'] ?? null, $corpo['alertaEm24h'] ?? null]);
        if (in_array(null, $valores, true)) {
            return $this->recusa('master.indicacoes.informe_inteiros', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        /** @var array{int, int, int} $valores */
        $input = new AlterarLimitesDeIndicacaoInput(...$valores);
        $violacoes = $validador->validate($input);
        if (count($violacoes) > 0) {
            return $this->json(['erro' => (string) $violacoes->get(0)->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        try {
            $alterar->executar($input, $this->master());
        } catch (\InvalidArgumentException $e) {
            return $this->json(['erro' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json($this->resumo());
    }

    /**
     * O texto fixo do e-mail de convite "Convidar Amigos" (decisão do Samuel, 01/12/2026: quem convida não escreve
     * texto livre; o Master troca o texto padrão). Corpo `{texto: string}`; vazio volta ao padrão.
     */
    #[Route('/master/indicacoes/texto-do-convite', name: 'master_indicacoes_texto_do_convite', methods: ['POST'])]
    public function textoDoConvite(Request $request): JsonResponse
    {
        if (!$this->tokenValido($request)) {
            return $this->recusa(self::CSRF_INVALIDO, Response::HTTP_FORBIDDEN);
        }
        $texto = self::corpo($request)['texto'] ?? null;
        if (!is_string($texto)) {
            return $this->recusa('master.indicacoes.texto.informe', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        try {
            $this->textoDoConvite->executar($texto, $this->master());
        } catch (\InvalidArgumentException) {
            // A única recusa do UseCase é o tamanho; sai do catálogo, no idioma da requisição.
            return $this->json(['erro' => $this->tradutor->trans('master.indicacoes.texto.longo_demais', ['limite' => (string) TextoDoConvite::LIMITE])], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json($this->resumo());
    }

    /**
     * O cabeçalho "N enviadas · N hoje · N viraram conta" e os limites (dc L686-687), pelo resumo do UseCase, que não
     * consulta a tabela por pessoa nem os alertas (a tela de 21/10 não os mostra).
     *
     * Leva também o texto do e-mail de convite (`textoDoConvite`).
     *
     * @return array{enviadas: int, hoje: int, viraramConta: int, limites: array{pausadoParaTodos: bool, porDia: int, porMes: int, alertaEm24h: int}, textoDoConvite: array{texto: string, padrao: string, personalizado: bool, limite: int}}
     */
    private function resumo(): array
    {
        $saida = $this->painel->resumo();

        return [
            'enviadas' => $saida->enviadas, 'hoje' => $saida->ultimas24h, 'viraramConta' => $saida->viraramConta,
            'limites' => self::limitesEmJson($saida->limites), 'textoDoConvite' => $this->textoDoConvite->consultar()->paraJson(),
        ];
    }

    /** @return array{pausadoParaTodos: bool, porDia: int, porMes: int, alertaEm24h: int} */
    private static function limitesEmJson(LimitesDeIndicacaoOutput $l): array
    {
        return ['pausadoParaTodos' => $l->pausadoParaTodos, 'porDia' => $l->porDia, 'porMes' => $l->porMes, 'alertaEm24h' => $l->alertaEm24h];
    }

    private function recusa(string $chave, int $status): JsonResponse
    {
        return $this->json(['erro' => $this->tradutor->trans($chave)], $status);
    }

    private function tokenValido(Request $request): bool
    {
        return $this->isCsrfTokenValid(self::TOKEN, (string) $request->headers->get('X-CSRF-Token', ''));
    }

    private function master(): User
    {
        $usuario = $this->getUser();
        if (!$usuario instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $usuario;
    }

    /** @return array<mixed> */
    private static function corpo(Request $request): array
    {
        try {
            $dados = json_decode($request->getContent(), true, 8, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return is_array($dados) ? $dados : [];
    }

    /** Inteiro do JSON, ou texto só com dígitos (o valor do campo numérico); o resto é recusado. */
    private static function inteiro(mixed $valor): ?int
    {
        if (is_int($valor)) {
            return $valor;
        }
        if (is_string($valor) && preg_match('/^-?\d{1,9}$/', trim($valor)) === 1) {
            return (int) trim($valor);
        }

        return null;
    }
}
