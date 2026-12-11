<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Unit;

use App\MasterMed\DTO\FatoDoMed;
use App\MasterMed\Exception\FatoRecusado;
use App\MasterMed\Service\InstanteDoMed;
use App\MasterMed\Service\LeitorDoFatoDoMed;
use App\MasterMed\Service\ListaFechadaDosFatos;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * O envelope do fato (spec master-med 7.1): exatamente `versao`, `id`, `tipo`, `aconteceuEm` e `dados`; versão 1; id
 * igual ao cabeçalho; instante no formato; dados objeto e na lista fechada.
 */
#[CoversClass(LeitorDoFatoDoMed::class)]
#[CoversClass(FatoDoMed::class)]
#[CoversClass(InstanteDoMed::class)]
final class LeitorDoFatoDoMedTest extends TestCase
{
    private const ID = '0b7c2e9a-1f3d-4c5e-8a6b-9d0e1f2a3b4c';
    private const CORPO_DO_VETOR = '{"versao":1,"id":"0b7c2e9a-1f3d-4c5e-8a6b-9d0e1f2a3b4c","tipo":"usuario.criado","aconteceuEm":"2026-12-08T11:59:58Z","dados":{"id":34,"conta":12,"nome":"Ana Exemplo","papel":"secretaria","situacao":"ativo"}}';

    #[TestDox('o corpo do vetor da spec é lido inteiro')]
    public function testLeOCorpoDoVetor(): void
    {
        $fato = $this->leitor()->ler(self::CORPO_DO_VETOR, self::ID);

        self::assertSame('usuario.criado', $fato->tipo);
        self::assertSame('usuario', $fato->familia());
        self::assertSame(1, $fato->versao);
        self::assertSame('2026-12-08T11:59:58+00:00', $fato->aconteceuEm->format(\DATE_ATOM));
        self::assertSame(['id' => 34, 'conta' => 12, 'nome' => 'Ana Exemplo', 'papel' => 'secretaria', 'situacao' => 'ativo'], $fato->dados);
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function envelopesRuins(): array
    {
        $base = json_decode(self::CORPO_DO_VETOR, true);
        $troca = static fn (array $mudanca): string => (string) json_encode(array_merge($base, $mudanca));
        $sem = static function (string $chave) use ($base): string {
            unset($base[$chave]);

            return (string) json_encode($base);
        };

        return [
            'não é JSON' => ['{"versao":1', 'corpo_invalido', 'corpo'],
            'lista em vez de objeto' => ['[1,2]', 'corpo_invalido', 'corpo'],
            'chave a mais no envelope' => [$troca(['cpf' => '1']), 'corpo_invalido', 'cpf'],
            'chave a menos no envelope' => [$sem('aconteceuEm'), 'corpo_invalido', 'aconteceuEm'],
            'versão 2' => [$troca(['versao' => 2]), 'versao_invalida', 'versao'],
            'versão como texto' => [$troca(['versao' => '1']), 'versao_invalida', 'versao'],
            'id diferente do cabeçalho' => [$troca(['id' => 'a7c2e9a0-1f3d-4c5e-8a6b-9d0e1f2a3b4c']), 'corpo_invalido', 'id'],
            'tipo desconhecido' => [$troca(['tipo' => 'inscricao.atualizada']), 'tipo_desconhecido', 'tipo'],
            'aconteceuEm sem Z' => [$troca(['aconteceuEm' => '2026-12-08T11:59:58']), 'corpo_invalido', 'aconteceuEm'],
            'dados como lista' => [$troca(['dados' => [1]]), 'corpo_invalido', 'dados'],
            'campo proibido nos dados' => [$troca(['dados' => $base['dados'] + ['telefone' => '82999999999']]), 'campo_proibido', 'telefone'],
        ];
    }

    #[DataProvider('envelopesRuins')]
    #[TestDox('$_dataName: $codigo:$campo')]
    public function testEnvelopeRuim(string $corpo, string $codigo, string $campo): void
    {
        try {
            $this->leitor()->ler($corpo, self::ID);
            self::fail('Devia recusar.');
        } catch (FatoRecusado $recusa) {
            self::assertSame([$codigo, $campo], [$recusa->codigo, $recusa->campo]);
        }
    }

    #[TestDox('para o recibo da recusa: tipo e instante legíveis, ou desconhecido e nulo')]
    public function testLegivelParaORecibo(): void
    {
        $leitor = $this->leitor();

        [$tipo, $aconteceuEm] = $leitor->legivelParaORecibo(self::CORPO_DO_VETOR);
        self::assertSame('usuario.criado', $tipo);
        self::assertSame('2026-12-08 11:59:58', $aconteceuEm?->format('Y-m-d H:i:s'));
        self::assertSame(['desconhecido', null], $leitor->legivelParaORecibo('não é json'));
        self::assertSame(['desconhecido', null], $leitor->legivelParaORecibo('{"tipo":"Tipo Com Espaço"}'));
        self::assertSame(str_repeat('a', 40), $leitor->legivelParaORecibo('{"tipo":"' . str_repeat('a', 50) . '"}')[0]);
    }

    private function leitor(): LeitorDoFatoDoMed
    {
        return new LeitorDoFatoDoMed(new ListaFechadaDosFatos());
    }
}
