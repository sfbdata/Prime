<?php

declare(strict_types=1);

namespace App\Whatsapp\Meta;

/**
 * A Graph API respondeu erro ou não respondeu. `codigo` é o `error.code` da Meta (ex.: 131047 fora da janela, 130429
 * vazão, 190 token inválido) ou 0 sem resposta. Os códigos negativos são nossos, nunca vêm da Meta: mídia acima do
 * limite e app da Meta sem configuração, que tentar de novo não resolve. A mensagem é a da Meta, sem token: pode ir
 * para o log.
 */
final class FalhaNaMeta extends \RuntimeException
{
    public const SEM_RESPOSTA = 0;
    public const TOKEN_INVALIDO = 190;
    public const MIDIA_GRANDE_DEMAIS = -1;
    public const SEM_CONFIGURACAO = -2;

    public function __construct(
        public readonly int $codigo,
        string $mensagem,
        public readonly ?int $status = null,
        ?\Throwable $anterior = null,
    ) {
        parent::__construct($mensagem, $codigo, $anterior);
    }

    /**
     * A frase para a tela e para `whatsapp_mensagem.erro_texto` (spec §3.2): os erros de envio mais comuns em linguagem
     * simples; os outros, com o código, para o suporte achar.
     */
    public function textoSimples(): string
    {
        return match ($this->codigo) {
            131047 => 'Passaram 24 horas desde a última mensagem do cliente. Fora dessa janela, só um modelo aprovado inicia a conversa.',
            131048 => 'A Meta limitou os envios deste número por causa da qualidade. Tente mais tarde.',
            131056 => 'Muitas mensagens para a mesma pessoa em pouco tempo. Aguarde um pouco e tente de novo.',
            130429 => 'A Meta está recebendo envios demais deste número agora. Tente de novo em instantes.',
            131049 => 'A Meta segurou esta mensagem de marketing para não cansar o contato. Tente outro dia.',
            131026 => 'Não foi possível entregar: o número pode não ter WhatsApp ou não aceitou a mensagem.',
            self::TOKEN_INVALIDO => 'A conexão com a Meta expirou. O usuário primário precisa conectar o WhatsApp de novo.',
            self::SEM_RESPOSTA => 'A Meta não respondeu. Tente de novo em instantes.',
            default => \sprintf('A Meta recusou a mensagem (código %d).', $this->codigo),
        };
    }

    /** Erro que pode passar sozinho (rede, vazão, 5xx): a fila tenta de novo. */
    public function passageira(): bool
    {
        return self::SEM_RESPOSTA === $this->codigo || 130429 === $this->codigo || ($this->status ?? 0) >= 500;
    }
}
