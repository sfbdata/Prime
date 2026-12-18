<?php

declare(strict_types=1);

namespace App\Whatsapp\MessageHandler;

use App\Whatsapp\Message\ProcessarAvisoDaMeta;
use App\Whatsapp\UseCase\AtualizarSituacaoDoModeloUseCase;
use App\Whatsapp\UseCase\ReceberAvisoDaMetaUseCase;
use App\Whatsapp\Webhook\LeitorDoAvisoDaMeta;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class ProcessarAvisoDaMetaHandler
{
    public function __construct(
        private LeitorDoAvisoDaMeta $leitor,
        private ReceberAvisoDaMetaUseCase $receber,
        private AtualizarSituacaoDoModeloUseCase $situacaoDoModelo,
    ) {
    }

    public function __invoke(ProcessarAvisoDaMeta $mensagem): void
    {
        foreach ($this->leitor->ler($mensagem->corpo) as $entrada) {
            $this->receber->executar($entrada);
        }
        foreach ($this->leitor->lerSituacoesDeModelo($mensagem->corpo) as $situacao) {
            $this->situacaoDoModelo->executar($situacao);
        }
    }
}
