<?php

declare(strict_types=1);

namespace App\Conector\Ferramenta;

use App\Conector\DTO\ChamadaDoConector;
use App\Conector\DTO\ResultadoDaConfirmacao;

/**
 * O executor das propostas da `enviar_mensagem` (PR 2.8): a resposta ao cliente pelo WhatsApp, depois do "sim" da pessoa.
 * Classe à parte porque a ferramenta não pode implementar as duas interfaces (as duas declaram `TAG`); a regra mora
 * toda na {@see EnviarMensagemFerramenta}, e aqui só se repassa.
 */
final class EnviarMensagemExecutor implements ExecutorDeProposta
{
    public function __construct(private readonly EnviarMensagemFerramenta $ferramenta)
    {
    }

    public function ferramenta(): string
    {
        return EnviarMensagemFerramenta::NOME;
    }

    public function reconferir(string $acao, array $dados, ChamadaDoConector $chamada): void
    {
        $this->ferramenta->reconferir($acao, $dados, $chamada);
    }

    public function executarConfirmada(string $acao, array $dados, ChamadaDoConector $chamada): ResultadoDaConfirmacao
    {
        return $this->ferramenta->executarConfirmada($acao, $dados, $chamada);
    }
}
