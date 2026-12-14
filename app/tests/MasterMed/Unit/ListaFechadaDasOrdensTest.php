<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Unit;

use App\MasterMed\Exception\OrdemInvalida;
use App\MasterMed\Service\ListaFechadaDasOrdens;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * A lista fechada das ordens da API 2 (spec master-med 7.3): um caso válido por tipo, e as recusas (chave a mais e a
 * menos, tamanho, "\n" no fim de código, conta onde não cabe, teto de 8192 bytes). A recusa leva o código e o nome do
 * campo, nunca o valor.
 */
#[CoversClass(ListaFechadaDasOrdens::class)]
#[CoversClass(OrdemInvalida::class)]
final class ListaFechadaDasOrdensTest extends TestCase
{
    /** @return iterable<string, array{string, ?int, array<string, mixed>, string}> tipo, conta, dados, JSON esperado */
    public static function validas(): iterable
    {
        yield 'conta.suspender' => ['conta.suspender', 12, ['motivo' => 'inadimplencia'], '{"motivo":"inadimplencia"}'];
        yield 'conta.reativar' => ['conta.reativar', 12, [], '{}'];
        yield 'conta.definir_limite' => ['conta.definir_limite', 12, ['usuarios' => 50], '{"usuarios":50}'];
        yield 'site.reter' => ['site.reter', 12, ['motivo' => 'master'], '{"motivo":"master"}'];
        yield 'site.liberar' => ['site.liberar', 12, [], '{}'];
        yield 'aviso.publicar para todas' => ['aviso.publicar', null, ['titulo' => 'Manutenção', 'texto' => "Hoje à noite.\nObrigado.", 'expiraEm' => '2026-12-20T03:00:00Z'], "{\"titulo\":\"Manutenção\",\"texto\":\"Hoje à noite.\\nObrigado.\",\"expiraEm\":\"2026-12-20T03:00:00Z\"}"];
        yield 'aviso.publicar para uma conta, sem prazo' => ['aviso.publicar', 12, ['titulo' => 'Oi', 'texto' => 'Olá', 'expiraEm' => null], '{"titulo":"Oi","texto":"Olá","expiraEm":null}'];
        yield 'conta.excluir' => ['conta.excluir', 12, [], '{}'];
        yield 'chamado.responder' => ['chamado.responder', 12, ['chamado' => 7, 'texto' => "Linha 1\nLinha 2"], "{\"chamado\":7,\"texto\":\"Linha 1\\nLinha 2\"}"];
        yield 'chamado.orcar' => ['chamado.orcar', 12, ['chamado' => 7, 'minutos' => 90, 'valorDaHoraCentavos' => 25000], '{"chamado":7,"minutos":90,"valorDaHoraCentavos":25000}'];
        yield 'chamado.concluir' => ['chamado.concluir', 12, ['chamado' => 7], '{"chamado":7}'];
        yield 'artigo.liberar' => ['artigo.liberar', 12, ['artigo' => 3], '{"artigo":3}'];
        yield 'artigo.bloquear' => ['artigo.bloquear', 12, ['artigo' => 3, 'motivo' => 'publicidade_proibida'], '{"artigo":3,"motivo":"publicidade_proibida"}'];
        yield 'patrocinio.publicar' => ['patrocinio.publicar', null, ['id' => 4, 'patrocinador' => 'Lab X', 'segmento' => 'Exames', 'peca' => 'https://cdn/x.png', 'inicio' => '2026-12-01', 'fim' => null, 'ufs' => ['SP', 'RJ']], '{"id":4,"patrocinador":"Lab X","segmento":"Exames","peca":"https://cdn/x.png","inicio":"2026-12-01","fim":null,"ufs":["SP","RJ"]}'];
        yield 'patrocinio.publicar nacional' => ['patrocinio.publicar', null, ['id' => 4, 'patrocinador' => 'Lab X', 'segmento' => 'Exames', 'peca' => 'Banner', 'inicio' => '2026-12-01', 'fim' => '2026-12-31', 'ufs' => null], '{"id":4,"patrocinador":"Lab X","segmento":"Exames","peca":"Banner","inicio":"2026-12-01","fim":"2026-12-31","ufs":null}'];
        yield 'patrocinio.pausar' => ['patrocinio.pausar', null, ['id' => 4], '{"id":4}'];
        yield 'recompensa.conceder' => ['recompensa.conceder', 12, ['recompensa' => 'fila_prioritaria'], '{"recompensa":"fila_prioritaria"}'];
        yield 'configuracao.definir (proposta do BlueJus, P7b)' => ['configuracao.definir', null, self::configuracaoValida(), '{"dominio":"bluejus.com.br","modelo":"fabrica","armazenamentoPadraoBytes":2147483648,"usuariosPorConta":3,"agendaPadrao":"fechada","exigeQuestionario":true,"exigeConferenciaDeCrm":false}'];
    }

    /** @return array<string, mixed> */
    private static function configuracaoValida(): array
    {
        return ['dominio' => 'bluejus.com.br', 'modelo' => 'fabrica', 'armazenamentoPadraoBytes' => 2147483648, 'usuariosPorConta' => 3, 'agendaPadrao' => 'fechada', 'exigeQuestionario' => true, 'exigeConferenciaDeCrm' => false];
    }

    /** @param array<string, mixed> $dados */
    #[DataProvider('validas')]
    #[TestDox('Ordem válida $tipo: aceita e devolve os dados em JSON (objeto, {} quando vazio)')]
    public function testValida(string $tipo, ?int $conta, array $dados, string $json): void
    {
        $lista = new ListaFechadaDasOrdens();

        self::assertTrue($lista->conhece($tipo));
        self::assertSame($json, $lista->validar($tipo, $conta, $dados));
    }

    #[TestDox('Os 15 tipos da tabela 7.3 estão na lista, mais configuracao.definir (P7b); conta.criar segue de fora')]
    public function testTiposDaTabela(): void
    {
        $tipos = array_unique(array_map(static fn (array $caso): string => $caso[0], iterator_to_array(self::validas())));

        self::assertCount(16, $tipos);
        self::assertTrue((new ListaFechadaDasOrdens())->conhece('configuracao.definir'), 'chaves propostas pelo BlueJus, a confirmar com o PR do Med');
        self::assertFalse((new ListaFechadaDasOrdens())->conhece('conta.criar'), 'tipo sem chaves fechadas na v1');
    }

    /** @return iterable<string, array{string, ?int, array<array-key, mixed>, string, string}> tipo, conta, dados, código, campo */
    public static function recusadas(): iterable
    {
        yield 'tipo desconhecido' => ['conta.criar', 12, [], OrdemInvalida::TIPO_DESCONHECIDO, 'tipo'];
        yield 'chave a mais' => ['conta.suspender', 12, ['motivo' => 'x', 'cpf' => '123'], OrdemInvalida::CAMPO_DESCONHECIDO, 'cpf'];
        yield 'chave a mais em tipo vazio' => ['conta.reativar', 12, ['motivo' => 'x'], OrdemInvalida::CAMPO_DESCONHECIDO, 'motivo'];
        yield 'lista no lugar do objeto' => ['conta.suspender', 12, ['x'], OrdemInvalida::CAMPO_DESCONHECIDO, '0'];
        yield 'chave a menos' => ['chamado.orcar', 12, ['chamado' => 7, 'minutos' => 90], OrdemInvalida::CAMPO_AUSENTE, 'valorDaHoraCentavos'];
        yield 'conta faltando' => ['conta.suspender', null, ['motivo' => 'x'], OrdemInvalida::CONTA_OBRIGATORIA, 'conta'];
        yield 'conta em patrocínio' => ['patrocinio.pausar', 12, ['id' => 4], OrdemInvalida::CONTA_PROIBIDA, 'conta'];
        yield 'conta zero' => ['conta.reativar', 0, [], OrdemInvalida::VALOR_INVALIDO, 'conta'];
        yield '"\n" no fim do código' => ['conta.suspender', 12, ['motivo' => "inadimplencia\n"], OrdemInvalida::VALOR_INVALIDO, 'motivo'];
        yield 'código com maiúscula' => ['site.reter', 12, ['motivo' => 'Master'], OrdemInvalida::VALOR_INVALIDO, 'motivo'];
        yield 'código de 61' => ['site.reter', 12, ['motivo' => str_repeat('a', 61)], OrdemInvalida::VALOR_INVALIDO, 'motivo'];
        yield 'código nulo' => ['site.reter', 12, ['motivo' => null], OrdemInvalida::VALOR_INVALIDO, 'motivo'];
        yield 'configuracao com conta' => ['configuracao.definir', 12, self::configuracaoValida(), OrdemInvalida::CONTA_PROIBIDA, 'conta'];
        yield 'configuracao sem uma chave' => ['configuracao.definir', null, array_diff_key(self::configuracaoValida(), ['agendaPadrao' => 1]), OrdemInvalida::CAMPO_AUSENTE, 'agendaPadrao'];
        yield 'configuracao com chave a mais' => ['configuracao.definir', null, self::configuracaoValida() + ['cpf' => '1'], OrdemInvalida::CAMPO_DESCONHECIDO, 'cpf'];
        yield 'configuracao com domínio de esquema' => ['configuracao.definir', null, ['dominio' => 'https://bluejus.com.br'] + self::configuracaoValida(), OrdemInvalida::VALOR_INVALIDO, 'dominio'];
        yield 'configuracao com domínio em maiúsculas' => ['configuracao.definir', null, ['dominio' => 'BlueJus.com.br'] + self::configuracaoValida(), OrdemInvalida::VALOR_INVALIDO, 'dominio'];
        yield 'configuracao com modelo fora da lista' => ['configuracao.definir', null, ['modelo' => 'outro'] + self::configuracaoValida(), OrdemInvalida::VALOR_INVALIDO, 'modelo'];
        yield 'configuracao com travas em texto' => ['configuracao.definir', null, ['exigeQuestionario' => 'sim'] + self::configuracaoValida(), OrdemInvalida::VALOR_INVALIDO, 'exigeQuestionario'];
        yield 'configuracao com usuários zero' => ['configuracao.definir', null, ['usuariosPorConta' => 0] + self::configuracaoValida(), OrdemInvalida::VALOR_INVALIDO, 'usuariosPorConta'];
        yield 'limite 51' => ['conta.definir_limite', 12, ['usuarios' => 51], OrdemInvalida::VALOR_INVALIDO, 'usuarios'];
        yield 'limite 0' => ['conta.definir_limite', 12, ['usuarios' => 0], OrdemInvalida::VALOR_INVALIDO, 'usuarios'];
        yield 'limite em texto' => ['conta.definir_limite', 12, ['usuarios' => '5'], OrdemInvalida::VALOR_INVALIDO, 'usuarios'];
        yield 'título de 81' => ['aviso.publicar', null, ['titulo' => str_repeat('á', 81), 'texto' => 'x', 'expiraEm' => null], OrdemInvalida::VALOR_INVALIDO, 'titulo'];
        yield 'título vazio' => ['aviso.publicar', null, ['titulo' => '', 'texto' => 'x', 'expiraEm' => null], OrdemInvalida::VALOR_INVALIDO, 'titulo'];
        yield 'quebra de linha no título' => ['aviso.publicar', null, ['titulo' => "a\nb", 'texto' => 'x', 'expiraEm' => null], OrdemInvalida::VALOR_INVALIDO, 'titulo'];
        yield 'texto do aviso de 501' => ['aviso.publicar', null, ['titulo' => 'a', 'texto' => str_repeat('é', 501), 'expiraEm' => null], OrdemInvalida::VALOR_INVALIDO, 'texto'];
        yield 'tabulação no texto' => ['aviso.publicar', null, ['titulo' => 'a', 'texto' => "a\tb", 'expiraEm' => null], OrdemInvalida::VALOR_INVALIDO, 'texto'];
        yield 'expiraEm com fração' => ['aviso.publicar', null, ['titulo' => 'a', 'texto' => 'b', 'expiraEm' => '2026-12-20T03:00:00.5Z'], OrdemInvalida::VALOR_INVALIDO, 'expiraEm'];
        yield 'expiraEm com "\n"' => ['aviso.publicar', null, ['titulo' => 'a', 'texto' => 'b', 'expiraEm' => "2026-12-20T03:00:00Z\n"], OrdemInvalida::VALOR_INVALIDO, 'expiraEm'];
        yield 'resposta de 2001' => ['chamado.responder', 12, ['chamado' => 7, 'texto' => str_repeat('a', 2001)], OrdemInvalida::VALOR_INVALIDO, 'texto'];
        yield 'UTF-8 quebrado' => ['chamado.responder', 12, ['chamado' => 7, 'texto' => "a\xC3"], OrdemInvalida::VALOR_INVALIDO, 'texto'];
        yield 'chamado zero' => ['chamado.concluir', 12, ['chamado' => 0], OrdemInvalida::VALOR_INVALIDO, 'chamado'];
        yield 'chamado como objeto' => ['chamado.concluir', 12, ['chamado' => ['id' => 7]], OrdemInvalida::VALOR_INVALIDO, 'chamado'];
        yield 'patrocinador de 81' => ['patrocinio.publicar', null, self::patrocinio(['patrocinador' => str_repeat('p', 81)]), OrdemInvalida::VALOR_INVALIDO, 'patrocinador'];
        yield 'segmento de 61' => ['patrocinio.publicar', null, self::patrocinio(['segmento' => str_repeat('s', 61)]), OrdemInvalida::VALOR_INVALIDO, 'segmento'];
        yield 'peça de 161' => ['patrocinio.publicar', null, self::patrocinio(['peca' => str_repeat('p', 161)]), OrdemInvalida::VALOR_INVALIDO, 'peca'];
        yield 'início que não existe' => ['patrocinio.publicar', null, self::patrocinio(['inicio' => '2026-02-31']), OrdemInvalida::VALOR_INVALIDO, 'inicio'];
        yield 'UF repetida' => ['patrocinio.publicar', null, self::patrocinio(['ufs' => ['SP', 'SP']]), OrdemInvalida::VALOR_INVALIDO, 'ufs'];
        yield 'UF minúscula' => ['patrocinio.publicar', null, self::patrocinio(['ufs' => ['sp']]), OrdemInvalida::VALOR_INVALIDO, 'ufs'];
        yield 'UF com "\n"' => ['patrocinio.publicar', null, self::patrocinio(['ufs' => ["SP\n"]]), OrdemInvalida::VALOR_INVALIDO, 'ufs'];
        yield 'UFs vazia' => ['patrocinio.publicar', null, self::patrocinio(['ufs' => []]), OrdemInvalida::VALOR_INVALIDO, 'ufs'];
        yield '28 UFs' => ['patrocinio.publicar', null, self::patrocinio(['ufs' => self::ufs(28)]), OrdemInvalida::VALOR_INVALIDO, 'ufs'];
        yield 'recompensa fora da lista' => ['recompensa.conceder', 12, ['recompensa' => 'dinheiro'], OrdemInvalida::VALOR_INVALIDO, 'recompensa'];
    }

    /** @param array<array-key, mixed> $dados */
    #[DataProvider('recusadas')]
    #[TestDox('Ordem recusada: $codigo em $campo')]
    public function testRecusada(string $tipo, ?int $conta, array $dados, string $codigo, string $campo): void
    {
        try {
            (new ListaFechadaDasOrdens())->validar($tipo, $conta, $dados);
            self::fail('a ordem devia ser recusada');
        } catch (OrdemInvalida $recusa) {
            self::assertSame([$codigo, $campo], [$recusa->codigo, $recusa->campo]);
            self::assertStringNotContainsString('123', $recusa->getMessage(), 'a mensagem nunca leva valor');
        }
    }

    #[TestDox('27 UFs diferentes passam')]
    public function testVinteESeteUfs(): void
    {
        $json = (new ListaFechadaDasOrdens())->validar('patrocinio.publicar', null, self::patrocinio(['ufs' => self::ufs(27)]));

        self::assertStringContainsString('"ufs":["', $json);
    }

    #[TestDox('Teto: o padrão é 8192 bytes; a resposta de 2000 caracteres de 4 bytes cabe; acima do teto, dados_grandes')]
    public function testTeto(): void
    {
        self::assertSame(8192, ListaFechadaDasOrdens::TETO_DOS_DADOS);
        $resposta = ['chamado' => 7, 'texto' => str_repeat("\u{1F600}", 2000)];
        self::assertLessThanOrEqual(8192, \strlen((new ListaFechadaDasOrdens())->validar('chamado.responder', 12, $resposta)));

        $this->expectExceptionObject(new OrdemInvalida(OrdemInvalida::DADOS_GRANDES, 'dados'));
        (new ListaFechadaDasOrdens(100))->validar('chamado.responder', 12, ['chamado' => 7, 'texto' => str_repeat('a', 100)]);
    }

    #[TestDox('Envelope interno: a conta do pedido e os dados; o teto vale só sobre os dados')]
    public function testEnvelope(): void
    {
        $dados = (new ListaFechadaDasOrdens())->validar('aviso.publicar', 12, ['titulo' => 'a', 'texto' => 'b', 'expiraEm' => null]);

        self::assertSame('{"contaNoMed":12,"dados":{"titulo":"a","texto":"b","expiraEm":null}}', ListaFechadaDasOrdens::envelope(12, $dados));
        self::assertSame('{"contaNoMed":null,"dados":{}}', ListaFechadaDasOrdens::envelope(null, '{}'));
        self::assertNotNull(json_decode(ListaFechadaDasOrdens::envelope(2147483647, $dados)));
    }

    #[TestDox('O nome de campo inventado não vaza: campoSeguro devolve ilegivel')]
    public function testCampoSeguro(): void
    {
        self::assertSame('motivo', (new OrdemInvalida(OrdemInvalida::VALOR_INVALIDO, 'motivo'))->campoSeguro());
        self::assertSame('ilegivel', (new OrdemInvalida(OrdemInvalida::CAMPO_DESCONHECIDO, 'Fulano de Tal, CPF 123'))->campoSeguro());
    }

    /**
     * @param array<string, mixed> $troca
     *
     * @return array<string, mixed>
     */
    private static function patrocinio(array $troca): array
    {
        return array_replace(['id' => 4, 'patrocinador' => 'Lab X', 'segmento' => 'Exames', 'peca' => 'Banner', 'inicio' => '2026-12-01', 'fim' => null, 'ufs' => null], $troca);
    }

    /** @return list<string> */
    private static function ufs(int $quantas): array
    {
        $todas = ['AC', 'AL', 'AP', 'AM', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MT', 'MS', 'MG', 'PA', 'PB', 'PR', 'PE', 'PI', 'RJ', 'RN', 'RS', 'RO', 'RR', 'SC', 'SP', 'SE', 'TO', 'XX'];

        return \array_slice($todas, 0, $quantas);
    }
}
