<?php

declare(strict_types=1);

namespace App\Shared\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * Trabalho que roda logo depois de a resposta sair (`kernel.terminate`), no mesmo processo: a tela responde sem esperar o
 * e-mail, e o e-mail sai em seguida, sem fila nem worker (funciona igual em dev e nos testes). Mesmo modelo do aviso de
 * acesso novo (`AvisosPendentesDoLogin`).
 *
 * Só para trabalho curto e que a resposta não precisa conhecer: erro aqui vai para o log, a pessoa já recebeu a tela. O
 * trabalho não pode ler nem gravar a sessão, que já foi fechada.
 */
final class DepoisDaResposta
{
    /** @var list<\Closure(): void> */
    private array $trabalhos = [];

    public function __construct(
        private readonly LocaleSwitcher $idioma,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** @param \Closure(): void $trabalho */
    public function executar(\Closure $trabalho): void
    {
        $this->trabalhos[] = $trabalho;
    }

    /** No idioma da requisição, que o Symfony já desfez neste ponto. Nunca lança. */
    #[AsEventListener(event: KernelEvents::TERMINATE)]
    public function aoTerminar(TerminateEvent $event): void
    {
        $trabalhos = $this->trabalhos;
        $this->trabalhos = [];
        foreach ($trabalhos as $trabalho) {
            try {
                $this->idioma->runWithLocale($event->getRequest()->getLocale(), static fn () => $trabalho());
            } catch (\Throwable $e) {
                $this->logger->error('Falha no trabalho feito depois da resposta.', ['exception' => $e]);
            }
        }
    }
}
