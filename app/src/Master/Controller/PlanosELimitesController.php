<?php

declare(strict_types=1);

namespace App\Master\Controller;

use App\Contribua\DTO\AlterarPlanoInput;
use App\Contribua\UseCase\AlterarPlanoUseCase;
use App\Contribua\UseCase\ConfigurarCompraDeEspacoUseCase;
use App\Contribua\UseCase\ConfigurarFaixasDoEspacoUseCase;
use App\Entity\Auth\User;
use App\Master\DTO\EspacoDaContaOutput;
use App\Master\DTO\LimiteDaContaInput;
use App\Master\Exception\ContaNaoEncontrada;
use App\Master\UseCase\AlterarConvenioAtivoUseCase;
use App\Master\UseCase\DefinirLimiteDaContaUseCase;
use App\Shared\Audit\EscopoDeAuditoriaDePlataforma;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Escritas de "Planos e limites" do Painel do Master (spec docs/specs/perfis-1.2-planos-e-limites.md P2, P4
 * e P6; desenho 05 - Perfis 1.2): limite de armazenamento e de usuários de uma conta, edição de um plano
 * do catálogo e faixas de alerta com a chave do bloqueio. Exclusivo do Master (ROLE_SUPER_ADMIN).
 *
 * As regras moram na Contribua (contrato da spec perfis-1.2-contas §7); as recusas chegam como
 * \DomainException, com o texto do desenho, e voltam em JSON 422 para o modal mostrar. A auditoria é
 * deste lado: limites no escopo da conta alvo ({@see DefinirLimiteDaContaUseCase}), plano e faixas no
 * escopo de plataforma (sem escritório).
 *
 * CSRF: o limite usa o token da conta (`master_conta_<id>`, o mesmo de suspender e reativar, que vem em
 * /master/dados/contas); o plano, `master_plano_<código>`; as faixas, `master_faixas`; a chave geral do Convênio
 * OAB, `master_convenio` (os três vêm em /master/dados/planos); a compra de espaço, `master_compra_de_espaco` (na caixa
 * "Compra de espaço" do Financeiro).
 *
 * Idioma (spec idioma-do-sistema, P2b): a resposta e as recusas do próprio controller saem do catálogo
 * (master.planos.*; a sessão expirada é master.contas.sessao_expirada) no idioma da requisição. A recusa da Contribua
 * (\DomainException) e a ContaNaoEncontrada vão como estão, em português (spec §8).
 */
#[IsGranted('ROLE_SUPER_ADMIN')]
final class PlanosELimitesController extends AbstractController
{
    public const PREFIXO_CSRF_PLANO = 'master_plano_';
    public const CSRF_FAIXAS = 'master_faixas';
    public const CSRF_CONVENIO = 'master_convenio';
    public const CSRF_COMPRA_DE_ESPACO = 'master_compra_de_espaco';

    public function __construct(
        private readonly EscopoDeAuditoriaDePlataforma $escopoDePlataforma,
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    #[Route('/master/contas/{id}/limite-armazenamento', name: 'master_conta_limite_armazenamento', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function limiteDeArmazenamento(int $id, Request $request, DefinirLimiteDaContaUseCase $definir): JsonResponse
    {
        return $this->definirLimite($id, $request, LimiteDaContaInput::ARMAZENAMENTO, $definir);
    }

    #[Route('/master/contas/{id}/limite-usuarios', name: 'master_conta_limite_usuarios', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function limiteDeUsuarios(int $id, Request $request, DefinirLimiteDaContaUseCase $definir): JsonResponse
    {
        return $this->definirLimite($id, $request, LimiteDaContaInput::USUARIOS, $definir);
    }

    #[Route('/master/planos/{codigo}', name: 'master_plano_alterar', requirements: ['codigo' => '[a-z0-9_-]+'], methods: ['POST'])]
    public function alterarPlano(string $codigo, Request $request, AlterarPlanoUseCase $alterar): JsonResponse
    {
        if (!$this->isCsrfTokenValid(self::PREFIXO_CSRF_PLANO . $codigo, $request->request->getString('_token'))) {
            return $this->sessaoExpirada();
        }
        $cotaGb = self::inteiro($request->request->getString('cotaGb'));
        $precoCentavos = self::inteiro($request->request->getString('precoCentavos'));
        if ($cotaGb === null || $precoCentavos === null) {
            return $this->json(['erro' => $this->tradutor->trans('master.planos.informe_espaco_e_preco')], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $input = new AlterarPlanoInput(
            $codigo,
            $request->request->getString('nome'),
            $cotaGb,
            $precoCentavos,
            self::inteiro($request->request->getString('limiteUsuarios')),
            $request->request->getString('descricao'),
            $request->request->getBoolean('ativo'),
        );

        return $this->naPlataforma(static fn () => $alterar->executar($input), $this->tradutor->trans('master.planos.plano_atualizado', ['nome' => trim($input->nome)]));
    }

    #[Route('/master/faixas', name: 'master_faixas_configurar', methods: ['POST'])]
    public function configurarFaixas(Request $request, ConfigurarFaixasDoEspacoUseCase $configurar): JsonResponse
    {
        if (!$this->isCsrfTokenValid(self::CSRF_FAIXAS, $request->request->getString('_token'))) {
            return $this->sessaoExpirada();
        }
        // Valor que não é inteiro vira 0, e a Contribua recusa com "As faixas precisam crescer em ordem, de 1% a 100%."
        [$atencao, $alerta, $critico, $bloqueio] = array_map(
            static fn (string $campo): int => self::inteiro($request->request->getString($campo)) ?? 0,
            ['atencao', 'alerta', 'critico', 'bloqueio'],
        );
        $ligado = $request->request->getBoolean('bloqueioAtivo');

        return $this->naPlataforma(static fn () => $configurar->executar($atencao, $alerta, $critico, $bloqueio, $ligado), $this->tradutor->trans('master.planos.faixas_atualizadas'));
    }

    /**
     * Caixa "Compra de espaço" (versão 136): `liberacaoAutomatica` = 1 liga, 0 desliga (outro valor ou nenhum, 400) e
     * `horas` de 1 a 720; `pixRecorrente` opcional (1 liga, 0 desliga, ausente mantém). O JS manda os três a cada mudança. A troca entra na Trilha, no escopo de plataforma.
     */
    #[Route('/master/compra-de-espaco', name: 'master_compra_de_espaco', methods: ['POST'])]
    public function configurarCompraDeEspaco(Request $request, ConfigurarCompraDeEspacoUseCase $configurar): JsonResponse
    {
        if (!$this->isCsrfTokenValid(self::CSRF_COMPRA_DE_ESPACO, $request->request->getString('_token'))) {
            return $this->sessaoExpirada();
        }
        // Sem o campo, nada muda: getBoolean leria "falta" como desligar a liberação automática.
        if (!\in_array($request->request->getString('liberacaoAutomatica'), ['0', '1'], true)) {
            return $this->json(['erro' => $this->tradutor->trans('master.planos.compra_informe')], Response::HTTP_BAD_REQUEST);
        }
        $automatica = $request->request->getString('liberacaoAutomatica') === '1';
        // Valor que não é inteiro vira 0, e a Contribua recusa com "Informe de 1 a 720 horas de exibição."
        $horas = self::inteiro($request->request->getString('horas')) ?? 0;
        // `pixRecorrente` é opcional: ausente mantém o valor gravado; presente, só 1 (liga) ou 0 (desliga).
        $pix = $request->request->has('pixRecorrente') ? $request->request->getString('pixRecorrente') : null;
        if ($pix !== null && !\in_array($pix, ['0', '1'], true)) {
            return $this->json(['erro' => $this->tradutor->trans('master.planos.compra_pix_informe')], Response::HTTP_BAD_REQUEST);
        }
        $pixRecorrente = $pix === null ? null : $pix === '1';

        return $this->naPlataforma(static fn () => $configurar->executar($automatica, $horas, $pixRecorrente), $this->tradutor->trans('master.planos.compra_atualizada'));
    }

    /**
     * Chave geral do Convênio OAB (pedido do Farlei M2.1, 24/11/2026): `ativo` = 1 liga, 0 desliga; outro valor ou nenhum, 400. Desligada, somem a
     * faixa e a tag do Free do painel e os selos do Contribua; a cobrança não muda. A troca entra na Trilha.
     */
    #[Route('/master/convenio', name: 'master_convenio_alterar', methods: ['POST'])]
    public function alterarConvenio(Request $request, AlterarConvenioAtivoUseCase $alterar): JsonResponse
    {
        if (!$this->isCsrfTokenValid(self::CSRF_CONVENIO, $request->request->getString('_token'))) {
            return $this->sessaoExpirada();
        }
        // Sem o campo, nada muda: getBoolean leria "falta" como desligar o convênio da plataforma inteira.
        if (!\in_array($request->request->getString('ativo'), ['0', '1'], true)) {
            return $this->json(['erro' => $this->tradutor->trans('master.planos.convenio_informe')], Response::HTTP_BAD_REQUEST);
        }
        $ativo = $alterar->executar($request->request->getString('ativo') === '1', $this->ator());

        return $this->json([
            'mensagem' => $this->tradutor->trans($ativo ? 'master.planos.convenio_ligado' : 'master.planos.convenio_desligado'),
            'convenioAtivo' => $ativo,
        ]);
    }

    private function definirLimite(int $id, Request $request, string $tipo, DefinirLimiteDaContaUseCase $definir): JsonResponse
    {
        if (!$this->isCsrfTokenValid(ContasDoSistemaController::PREFIXO_CSRF . $id, $request->request->getString('_token'))) {
            return $this->sessaoExpirada();
        }

        try {
            $retrato = $definir->executar(new LimiteDaContaInput(
                $this->ator(),
                $id,
                $tipo,
                self::inteiro($request->request->getString('valor')),
                $tipo === LimiteDaContaInput::ARMAZENAMENTO && $request->request->getBoolean('semLimite'),
                $request->request->getString('justificativa'),
            ));
        } catch (ContaNaoEncontrada $e) {
            return $this->json(['erro' => $e->getMessage()], Response::HTTP_NOT_FOUND);
        } catch (\DomainException $e) {
            return $this->json(['erro' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $mensagem = $this->tradutor->trans($tipo === LimiteDaContaInput::ARMAZENAMENTO ? 'master.planos.limite_arm_atualizado' : 'master.planos.limite_usu_atualizado');

        return $this->json(['mensagem' => $mensagem, 'conta' => ['id' => $id, 'espaco' => EspacoDaContaOutput::doRetrato($retrato)->paraArray()]]);
    }

    /** Plano e faixas valem para todos os escritórios: a linha da auditoria fica sem escritório. */
    private function naPlataforma(callable $acao, string $mensagem): JsonResponse
    {
        try {
            $this->escopoDePlataforma->executar($acao);
        } catch (\DomainException $e) {
            return $this->json(['erro' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json(['mensagem' => $mensagem]);
    }

    private function sessaoExpirada(): JsonResponse
    {
        return $this->json(['erro' => $this->tradutor->trans('master.contas.sessao_expirada')], Response::HTTP_FORBIDDEN);
    }

    /** "25" vira 25; vazio, decimal ou texto viram nulo (quem chama decide a mensagem). */
    private static function inteiro(string $valor): ?int
    {
        $valor = trim($valor);

        return preg_match('/^-?\d{1,9}$/', $valor) === 1 ? (int) $valor : null;
    }

    private function ator(): User
    {
        $ator = $this->getUser();
        if (!$ator instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $ator;
    }
}
