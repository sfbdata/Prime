<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Shared\Telefone\TelefoneE164;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Meta\AcessoAMeta;
use App\Whatsapp\Meta\ClienteDaMetaHttp;
use App\Whatsapp\Meta\DestinoNaMeta;
use App\Whatsapp\Meta\FalhaNaMeta;
use App\Whatsapp\Meta\PedidoDeModelo;
use App\Entity\Tenant\Tenant;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Os pedidos de modelo e de bloqueio que vão à Graph API: caminho, corpo, paginação e as falhas que a Meta devolve com
 * status 200.
 */
#[CoversClass(ClienteDaMetaHttp::class)]
#[CoversClass(DestinoNaMeta::class)]
#[CoversClass(PedidoDeModelo::class)]
final class ClienteDaMetaHttpModelosTest extends TestCase
{
    /** @var list<array{metodo: string, url: string, corpo: mixed, autorizacao: string}> */
    private array $pedidos = [];

    #[TestDox('Lista os modelos seguindo o cursor da Meta até a última página')]
    public function testListaComPaginacao(): void
    {
        $cliente = $this->cliente([
            ['data' => [self::bruto('1', 'aviso'), ['id' => '2']], 'paging' => ['cursors' => ['after' => 'C1'], 'next' => 'https://x']],
            ['data' => [self::bruto('3', 'lembrete', 'REJECTED', 'INVALID_FORMAT')], 'paging' => ['cursors' => ['after' => 'C2']]],
        ]);

        $modelos = $cliente->listarModelos(self::acesso());

        self::assertSame(['1', '3'], array_map(static fn ($m): string => $m->metaId, $modelos));
        self::assertSame('Olá, {{1}}.', $modelos[0]->corpo);
        self::assertSame('GREEN', $modelos[0]->qualidade);
        self::assertSame('INVALID_FORMAT', $modelos[1]->motivoDaRejeicao);
        self::assertStringContainsString('/WABA/message_templates', $this->pedidos[0]['url']);
        self::assertStringNotContainsString('after=', $this->pedidos[0]['url']);
        self::assertStringContainsString('after=C1', $this->pedidos[1]['url']);
        self::assertSame('Bearer token-x', $this->pedidos[0]['autorizacao']);
        self::assertStringNotContainsString('token-x', $this->pedidos[0]['url']);
    }

    #[TestDox('Lista pela metade (há próxima página sem cursor) falha, para a sincronização não apagar o que não veio')]
    public function testListaSemCursorFalha(): void
    {
        $cliente = $this->cliente([['data' => [self::bruto('1', 'aviso')], 'paging' => ['next' => 'https://x']]]);

        $this->expectException(FalhaNaMeta::class);
        $cliente->listarModelos(self::acesso());
    }

    #[TestDox('Cria o modelo com o corpo e os exemplos e devolve o id da Meta')]
    public function testCriarModelo(): void
    {
        $cliente = $this->cliente([['id' => '555', 'status' => 'PENDING', 'category' => 'UTILITY']]);

        $criado = $cliente->criarModelo(self::acesso(), new PedidoDeModelo('aviso', 'pt_BR', 'UTILITY', 'Olá, {{1}}.', ['Ana']));

        self::assertSame('555', $criado->metaId);
        self::assertSame('POST', $this->pedidos[0]['metodo']);
        self::assertSame([
            'name' => 'aviso',
            'language' => 'pt_BR',
            'category' => 'UTILITY',
            'components' => [['type' => 'BODY', 'text' => 'Olá, {{1}}.', 'example' => ['body_text' => [['Ana']]]]],
        ], $this->pedidos[0]['corpo']);
    }

    #[TestDox('Exclui pelo id e pelo nome, como a Meta pede')]
    public function testExcluirModelo(): void
    {
        $this->cliente([['success' => true]])->excluirModelo(self::acesso(), '555', 'aviso');

        self::assertSame('DELETE', $this->pedidos[0]['metodo']);
        self::assertStringContainsString('/WABA/message_templates?hsm_id=555&name=aviso', $this->pedidos[0]['url']);
    }

    #[TestDox('Envia o modelo pelo número de quem tem telefone, com os valores no corpo, e devolve o wamid')]
    public function testEnviarModeloPeloTelefone(): void
    {
        $cliente = $this->cliente([['messages' => [['id' => 'wamid.X']]]]);
        $destino = DestinoNaMeta::doContato(self::contato('5561999990000', null));

        self::assertSame('wamid.X', $cliente->enviarModelo(self::acesso(), $destino, 'aviso', 'pt_BR', ['Ana']));
        self::assertStringEndsWith('/PN/messages', $this->pedidos[0]['url']);
        self::assertSame([
            'messaging_product' => 'whatsapp',
            'to' => '5561999990000',
            'type' => 'template',
            'template' => ['name' => 'aviso', 'language' => ['code' => 'pt_BR'], 'components' => [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'Ana']]]]],
        ], $this->pedidos[0]['corpo']);
    }

    #[TestDox('Sem telefone, o envio vai pelo identificador do WhatsApp (recipient)')]
    public function testEnviarModeloPeloBsuid(): void
    {
        $cliente = $this->cliente([['messages' => [['id' => 'wamid.Y']]]]);

        $cliente->enviarModelo(self::acesso(), DestinoNaMeta::doContato(self::contato(null, 'BR.123')), 'aviso', 'pt_BR', []);

        $corpo = $this->pedidos[0]['corpo'];
        self::assertIsArray($corpo);
        self::assertSame('BR.123', $corpo['recipient']);
        self::assertArrayNotHasKey('to', $corpo);
        self::assertArrayNotHasKey('components', $corpo['template']);
    }

    #[TestDox('Erro da Meta vira FalhaNaMeta com o código dela')]
    public function testErroDaMeta(): void
    {
        $cliente = $this->cliente([['error' => ['code' => 131026, 'message' => 'Message undeliverable']]], 400);

        try {
            $cliente->enviarModelo(self::acesso(), DestinoNaMeta::doContato(self::contato('5561999990000', null)), 'aviso', 'pt_BR', []);
            self::fail('Deveria falhar.');
        } catch (FalhaNaMeta $e) {
            self::assertSame(131026, $e->codigo);
            self::assertSame(400, $e->status);
        }
    }

    #[TestDox('Bloqueio: o número que falhou vem com status 200 em failed_users e vira FalhaNaMeta')]
    public function testBloqueioComFalhaDentroDo200(): void
    {
        $cliente = $this->cliente([['messaging_product' => 'whatsapp', 'block_users' => ['failed_users' => [['input' => '5561999990000', 'errors' => [['code' => 139100, 'message' => 'Failed to block']]]]]]]);

        try {
            $cliente->bloquearUsuario(self::acesso(), DestinoNaMeta::doContato(self::contato('5561999990000', null)));
            self::fail('Deveria falhar.');
        } catch (FalhaNaMeta $e) {
            self::assertSame(139100, $e->codigo);
        }
        self::assertSame(['messaging_product' => 'whatsapp', 'block_users' => [['user' => '5561999990000']]], $this->pedidos[0]['corpo']);
    }

    #[TestDox('Desbloqueio usa DELETE no mesmo caminho; pelo identificador, o campo é user_id')]
    public function testDesbloqueioPeloBsuid(): void
    {
        $this->cliente([['block_users' => ['removed_users' => [['input' => 'BR.123']]]]])
            ->desbloquearUsuario(self::acesso(), DestinoNaMeta::doContato(self::contato(null, 'BR.123')));

        self::assertSame('DELETE', $this->pedidos[0]['metodo']);
        self::assertStringEndsWith('/PN/block_users', $this->pedidos[0]['url']);
        self::assertSame([['user_id' => 'BR.123']], \is_array($this->pedidos[0]['corpo']) ? $this->pedidos[0]['corpo']['block_users'] : null);
    }

    /** @param list<array<mixed>> $respostas */
    private function cliente(array $respostas, int $status = 200): ClienteDaMetaHttp
    {
        $fila = $respostas;
        $http = new MockHttpClient(function (string $metodo, string $url, array $opcoes) use (&$fila, $status): MockResponse {
            $cabecalhos = $opcoes['normalized_headers']['authorization'][0] ?? '';
            $this->pedidos[] = [
                'metodo' => $metodo,
                'url' => $url,
                'corpo' => isset($opcoes['body']) && \is_string($opcoes['body']) && '' !== $opcoes['body'] ? json_decode($opcoes['body'], true) : null,
                'autorizacao' => (string) preg_replace('/^Authorization:\s*/i', '', (string) $cabecalhos),
            ];

            return new MockResponse((string) json_encode(array_shift($fila) ?? []), ['http_code' => $status]);
        });

        return new ClienteDaMetaHttp($http, 'app', 'segredo');
    }

    private static function acesso(): AcessoAMeta
    {
        return new AcessoAMeta('PN', 'WABA', 'token-x');
    }

    private static function contato(?string $telefone, ?string $bsuid): ContatoDoWhatsapp
    {
        return new ContatoDoWhatsapp(new Tenant(), null !== $telefone ? TelefoneE164::deDigitos($telefone) : null, $bsuid, new \DateTimeImmutable());
    }

    /** @return array<string, mixed> */
    private static function bruto(string $id, string $nome, string $situacao = 'APPROVED', ?string $motivo = null): array
    {
        return [
            'id' => $id,
            'name' => $nome,
            'language' => 'pt_BR',
            'status' => $situacao,
            'category' => 'UTILITY',
            'quality_score' => ['score' => 'GREEN'],
            'components' => [['type' => 'BODY', 'text' => 'Olá, {{1}}.']],
            'rejected_reason' => $motivo,
        ];
    }
}
