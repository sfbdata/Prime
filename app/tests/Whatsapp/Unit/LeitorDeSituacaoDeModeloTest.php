<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Whatsapp\Webhook\LeitorDoAvisoDaMeta;
use App\Whatsapp\Webhook\SituacaoDeModeloRecebida;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversClass(LeitorDoAvisoDaMeta::class)]
#[CoversClass(SituacaoDeModeloRecebida::class)]
final class LeitorDeSituacaoDeModeloTest extends TestCase
{
    #[TestDox('Lê a avaliação do modelo com a conta (entry.id), o id do modelo, o evento e o motivo')]
    public function testLeAvaliacao(): void
    {
        $corpo = self::corpo([
            ['field' => 'message_template_status_update', 'value' => ['event' => 'rejected', 'message_template_id' => 555, 'message_template_name' => 'aviso', 'message_template_language' => 'pt_BR', 'reason' => 'INVALID_FORMAT']],
            ['field' => 'messages', 'value' => ['messaging_product' => 'whatsapp']],
        ]);

        $situacoes = (new LeitorDoAvisoDaMeta())->lerSituacoesDeModelo($corpo);

        self::assertCount(1, $situacoes);
        self::assertSame('WABA1', $situacoes[0]->wabaId);
        self::assertSame('555', $situacoes[0]->metaId);
        self::assertSame('REJECTED', $situacoes[0]->evento);
        self::assertSame('INVALID_FORMAT', $situacoes[0]->motivo);
        self::assertSame(1766059200, $situacoes[0]->momento?->getTimestamp(), 'o time da entrada ordena os avisos');
    }

    #[TestDox('Corpo quebrado, de outro objeto ou sem id do modelo não gera nada')]
    public function testIgnoraOQueNaoServe(): void
    {
        $leitor = new LeitorDoAvisoDaMeta();

        self::assertSame([], $leitor->lerSituacoesDeModelo('{quebrado'));
        self::assertSame([], $leitor->lerSituacoesDeModelo((string) json_encode(['object' => 'page', 'entry' => []])));
        self::assertSame([], $leitor->lerSituacoesDeModelo(self::corpo([['field' => 'message_template_status_update', 'value' => ['event' => 'APPROVED']]])));
    }

    /** @param list<array<string, mixed>> $mudancas */
    private static function corpo(array $mudancas): string
    {
        return (string) json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => 'WABA1', 'time' => 1766059200, 'changes' => $mudancas]]]);
    }
}
