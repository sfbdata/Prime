<?php

declare(strict_types=1);

namespace App\Inteligencia\DTO;

/**
 * O que o WhatsApp entrega à BlueJus IA para o "Perguntar ao Claude" (PR 2.7, spec whatsapp-api-oficial-1812, B12): a
 * conversa ABERTA na tela, já conferida pelo domínio do WhatsApp (escritório, quem pode ver, Master, segredo de justiça).
 *
 * Só o primeiro nome do contato (nunca telefone) e o texto das mensagens recebidas e enviadas; as notas internas e o
 * conteúdo dos anexos ficam de fora (o anexo aparece só como "[imagem]", "[documento]"...). O texto chega cru: quem
 * monta o prompt neutraliza e mascara pela preferência do escritório.
 */
final readonly class ConversaDoWhatsappParaAIa
{
    /**
     * @param list<array{de: 'contato'|'escritorio', quando: string, texto: string}> $mensagens da mais antiga para a mais nova
     */
    public function __construct(
        public int $conversaId,
        public string $primeiroNomeDoContato,
        public array $mensagens,
        public ?int $pastaId = null,
    ) {
    }

    /** O texto que vai ao provedor, para o hash do contexto (o texto em si nunca é gravado). */
    public function impressao(): string
    {
        $linhas = [$this->conversaId . '|' . $this->primeiroNomeDoContato];
        foreach ($this->mensagens as $mensagem) {
            $linhas[] = $mensagem['de'] . '|' . $mensagem['quando'] . '|' . $mensagem['texto'];
        }

        return implode("\n", $linhas);
    }
}
