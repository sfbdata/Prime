<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\Auth\User;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\AccessMapInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * A aba que ficou aberta numa conta não grava em nome de outra (spec protecao-das-abas-na-troca-de-conta). O navegador
 * tem uma sessão só: quem entra com a conta 2 numa aba muda, sem querer, o autor dos envios das abas da conta 1. O
 * token `submit` dos formulários do Symfony não segura isso, porque vale pela origem do pedido e não pela sessão.
 *
 * A página diz de qual conta é (`conta-da-pagina.js`): no cabeçalho, quando o envio é por script, e no campo, quando é
 * formulário. Conta diferente da sessão: 409, antes do controller. Pedido sem a conta da página passa, porque pode vir
 * de uma aba aberta antes desta regra. A conta da página só recusa; não autoriza nada.
 *
 * Roda depois do firewall (8) e da expiração da sessão (7), que respondem primeiro, e do idioma (7), que o aviso usa.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 6)]
final class ContaDaPaginaListener
{
    public const CABECALHO = 'X-Conta-Da-Pagina';
    public const CAMPO = '_conta_da_pagina';

    /** Diz ao script da página que este 409 é a troca de conta, e não um conflito da própria tela. */
    public const CABECALHO_DA_RECUSA = 'X-Conta-Trocada';

    /** O `codigo` do JSON, para a tela que trata 409 à sua maneira (Chat I.A., checklist da pasta). */
    public const CODIGO = 'conta_trocada';

    public function __construct(
        private readonly TokenStorageInterface $tokenStorage,
        private readonly TranslatorInterface $translator,
        private readonly Environment $twig,
        #[Autowire(service: 'security.access_map')]
        private readonly AccessMapInterface $accessMap,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || $request->isMethodSafe()) {
            return;
        }

        $contaDaPagina = $this->retirarContaDaPagina($request);
        // A rota `_stateless` sai antes de tocar o token: ler a sessão ali lança `UnexpectedSessionUsageException`.
        if ($contaDaPagina === '' || $request->attributes->getBoolean('_stateless') || $this->ePublica($request)) {
            return;
        }

        $user = $this->tokenStorage->getToken()?->getUser();
        if (!$user instanceof User || $contaDaPagina === (string) $user->getId()) {
            return;
        }

        $event->setResponse($this->recusa($request, $user));
    }

    /** A conta que a página declarou, ou '' se não declarou. O campo sai do corpo: nenhum controller precisa saber dele. */
    private function retirarContaDaPagina(Request $request): string
    {
        $doCampo = $request->request->all()[self::CAMPO] ?? null;
        $request->request->remove(self::CAMPO);

        return (string) ($request->headers->get(self::CABECALHO) ?? (is_string($doCampo) ? $doCampo : ''));
    }

    private function recusa(Request $request, User $user): Response
    {
        $cabecalhos = [self::CABECALHO_DA_RECUSA => '1', 'Cache-Control' => 'no-store'];
        if (PedidoDeNavegacao::eNavegacao($request) || PedidoDeNavegacao::eQuadroInterno($request)) {
            $pagina = $this->twig->render('security/conta_trocada.html.twig', ['email' => $user->getEmail()]);

            return new Response($pagina, Response::HTTP_CONFLICT, $cabecalhos);
        }

        $mensagem = $this->translator->trans('entrada.conta_trocada.dados');

        // Cada tela lê a mensagem por um nome: `erro` na maioria, `mensagem` no Trabalho Externo e na I.A. da pasta,
        // `message` no Ponto, `error` nos envios de arquivo.
        return new JsonResponse(
            ['erro' => $mensagem, 'mensagem' => $mensagem, 'message' => $mensagem, 'error' => $mensagem, 'codigo' => self::CODIGO],
            Response::HTTP_CONFLICT,
            $cabecalhos,
        );
    }

    private function ePublica(Request $request): bool
    {
        return in_array('PUBLIC_ACCESS', $this->accessMap->getPatterns($request)[0] ?? [], true);
    }
}
