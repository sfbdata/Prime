<?php

declare(strict_types=1);

namespace App\Produto\EventListener;

use App\Entity\Auth\User;
use App\Master\Service\RegraDosMasters;
use App\Produto\Service\CatalogoDeModulos;
use App\Produto\Service\CatalogoDeProdutos;
use App\Produto\Service\ModulosDoEscritorio;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * Bloqueia a rota de um módulo desligado pelo usuário primário (Configurações > Módulos do escritório, spec
 * configuracoes-m8-secoes-e-finblue §3): sem isso um link salvo abriria a tela que saiu do menu. Responde 403, com a
 * página {@see 'recurso/modulo_desligado.html.twig'} ou JSON (chamada que não é GET, que pede JSON ou XHR).
 *
 * Passam: o Master; quem não tem escritório na sessão; rota pública, de núcleo ou de plataforma
 * ({@see CatalogoDeProdutos::classificar}), como a cédula do Voto e o link de assinatura de quem assina de fora.
 * Mesma prioridade das outras duas travas (produto e Telas e recursos).
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 3)]
final class BloqueioDeModuloDesligado
{
    public function __construct(
        private readonly ModulosDoEscritorio $modulos,
        private readonly Security $security,
        private readonly RegraDosMasters $regraDosMasters,
        private readonly Environment $twig,
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $rota = (string) $request->attributes->get('_route', '');
        $modulo = CatalogoDeModulos::moduloDaRota($rota);
        if ($modulo === null || !CatalogoDeProdutos::classificar($rota)->exigeProduto() || $this->modulos->estaLigado($modulo)) {
            return;
        }
        $usuario = $this->security->getUser();
        if ($usuario instanceof User && $this->regraDosMasters->ehMaster($usuario)) {
            return;
        }

        $event->setResponse($this->resposta($request, $modulo));
    }

    private function resposta(Request $request, string $modulo): Response
    {
        if (!$request->isMethodSafe()
            || str_contains((string) $request->headers->get('Accept', ''), 'application/json')
            || $request->isXmlHttpRequest()) {
            $nome = $this->tradutor->trans('menu.usuario.configuracoes.modulo.' . $modulo);

            return new JsonResponse(
                ['erro' => $this->tradutor->trans('recurso.modulo_desligado.titulo', ['modulo' => $nome]) . '. ' . $this->tradutor->trans('recurso.modulo_desligado.texto')],
                Response::HTTP_FORBIDDEN,
            );
        }

        return new Response($this->twig->render('recurso/modulo_desligado.html.twig', ['modulo' => $modulo]), Response::HTTP_FORBIDDEN);
    }
}
