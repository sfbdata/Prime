<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Integration;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\DTO\AssinarFolhaInput;
use App\Ponto\DTO\ConteudoDaFolha;
use App\Ponto\DTO\DadosDaFolhaEmitida;
use App\Ponto\DTO\DadosDoAceiteDaFolha;
use App\Ponto\Entity\AceiteDaFolhaDoPonto;
use App\Ponto\Enum\SituacaoDoAceiteDaFolha;
use App\Ponto\Service\EstadoDoAceiteDaFolha;
use App\Ponto\Service\LinhasDaFolhaImpressa;
use App\Ponto\UseCase\EmitirFolhaDoPontoUseCase;
use App\Ponto\UseCase\ValidarCodigoDoPontoUseCase;
use App\Tests\Ponto\Support\CenarioDaFolhaDoMesTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Folha limpa (16/12/2026; spec ponto-desenho-0811, decisão 31 da E16): a folha nova sai sem "Registro incompleto",
 * "Horário fora de sequência: revisar" e "<Batida> ajustada em ..."; a que leva um aceite sai no formato da folha que a
 * pessoa assinou. O PDF é redesenhado a cada download, então é o número do formato no texto selado que decide.
 *
 * Outubro da Maria: os dias 5 e 6 completos e o 7 só com a entrada, que é o "Registro incompleto".
 */
#[Group('ponto')]
#[CoversClass(EmitirFolhaDoPontoUseCase::class)]
#[CoversClass(EstadoDoAceiteDaFolha::class)]
#[CoversClass(ConteudoDaFolha::class)]
#[CoversClass(DadosDaFolhaEmitida::class)]
final class FolhaLimpaNoFormatoAssinadoTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use CenarioDaFolhaDoMesTrait;

    private Tenant $escritorio;
    private User $maria;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(new \DateTimeImmutable('2026-11-09 10:15:30', new \DateTimeZone(date_default_timezone_get())));
        $this->segredo('segredo-de-teste-da-folha-limpa');
        $this->escritorio = $this->escritorio('Escritório da folha limpa');
        $this->maria = $this->pessoaComOutubro($this->escritorio);
        $this->registrarBatida($this->maria, $this->escritorio, 'entrada', new \DateTimeImmutable('2026-10-07 08:00:00'));
    }

    #[TestDox('Folha nova, sem aceite: sai limpa e selada no formato 2; o "Registro incompleto" continua nos dados assinados')]
    public function testFolhaNovaSaiLimpa(): void
    {
        $folha = $this->emitirFolha()->executar($this->escritorio, $this->maria, 2026, 10, $this->maria);

        self::assertSame('', self::observacaoDoDia7($folha));
        self::assertSame(LinhasDaFolhaImpressa::INCOMPLETO, $folha->linhas[6]->observacao);
        $selados = $this->ultimosDados();
        self::assertSame(DadosDaFolhaEmitida::FORMATO, $selados->formato);
        self::assertSame(LinhasDaFolhaImpressa::INCOMPLETO, $selados->resumo['dias'][6]['observacao']);
    }

    #[TestDox('Folha assinada no formato 1: o aceite continua valendo, e a emitida pela pessoa e depois pelo responsável (que ainda vai assinar) sai com as anotações, o carimbo e o código válido')]
    public function testFolhaAssinadaNoFormatoUmFicaComoFoiAssinada(): void
    {
        $vista = $this->assinadaNoFormatoUm();

        $estado = $this->estadoDoAceite()->daCompetencia($this->escritorio, $this->maria, 2026, 10);
        self::assertSame([false, false, 'Assinada em 09/11/2026'], [$estado->alterada, $estado->podeAssinar, $estado->textoDoSelo()], 'nenhum aceite cai');

        foreach ([$this->maria, $this->pessoa('Responsável do escritório')] as $quemEmite) {
            $folha = $this->emitirFolha()->executar($this->escritorio, $this->maria, 2026, 10, $quemEmite);

            self::assertSame(LinhasDaFolhaImpressa::INCOMPLETO, self::observacaoDoDia7($folha), 'o papel que a pessoa assinou');
            self::assertEquals($folha->linhas, $folha->linhasDoDesenho(), 'o desenho inteiro, com as cores');
            self::assertSame('Aceite eletrônico em 09/11/2026, 10:15:30', $folha->carimbo?->texto());
            self::assertSame(DadosDaFolhaEmitida::FORMATO_COM_ANOTACOES, $this->ultimosDados()->formato);
            self::assertNotNull($this->validar((string) $folha->validacao?->codigo), 'o código da nova emissão confere');
        }
        self::assertNotNull($this->validar($vista), 'o código da folha assinada continua conferindo');
    }

    #[TestDox('Folha assinada já limpa: sai limpa, com o carimbo, para quem quer que a emita')]
    public function testFolhaAssinadaLimpaFicaLimpa(): void
    {
        $this->assinarFolha()->executar(new AssinarFolhaInput(2026, 10, 'concordo', '', null, null), $this->maria, $this->escritorio);

        $folha = $this->emitirFolha()->executar($this->escritorio, $this->maria, 2026, 10, $this->pessoa('Responsável do escritório'));

        self::assertSame(['', 'Aceite eletrônico em 09/11/2026, 10:15:30'], [self::observacaoDoDia7($folha), $folha->carimbo?->texto()]);
        self::assertSame(DadosDaFolhaEmitida::FORMATO, $this->ultimosDados()->formato);
    }

    #[TestDox('Assinada no formato 1 e alterada depois: o aceite antigo não carimba; a nova assinatura é da folha limpa')]
    public function testAlteradaDepoisEAssinadaDeNovo(): void
    {
        $this->assinadaNoFormatoUm();
        $this->registrarBatida($this->maria, $this->escritorio, 'saida', new \DateTimeImmutable('2026-10-07 17:00:00'));
        $this->em()->flush();

        self::assertTrue($this->estadoDoAceite()->daCompetencia($this->escritorio, $this->maria, 2026, 10)->alterada, 'controle');
        $this->assinarFolha()->executar(new AssinarFolhaInput(2026, 10, 'concordo', '', null, null), $this->maria, $this->escritorio);
        $folha = $this->emitirFolha()->executar($this->escritorio, $this->maria, 2026, 10, $this->maria);

        self::assertNotNull($folha->carimbo);
        self::assertSame(DadosDaFolhaEmitida::FORMATO, $folha->formato);
    }

    #[TestDox('Formato ausente ou desconhecido na folha assinada, com o selo conferindo: a tela acusa "alterada", o aceite não carimba a folha limpa e o código dela não valida')]
    public function testFormatoDesconhecidoNaoPassaCalado(): void
    {
        $codigo = $this->assinadaNoFormatoUm();
        $original = (string) $this->folhasNoBanco($this->escritorio, $this->maria)[0]['dados_assinados'];

        foreach (['"formato":9,', ''] as $formato) {
            $texto = str_replace('"formato":1,', $formato, $original);
            $selo = $this->seloDaFolha()->selar($texto);
            $this->em()->getConnection()->executeStatement('UPDATE ponto_folha_emitida SET dados_assinados = :t, hmac = :h WHERE codigo = :c', ['t' => $texto, 'h' => $selo['hmac'], 'c' => $codigo]);
            $this->em()->clear();
            [$escritorio, $maria] = [$this->em()->find(Tenant::class, $this->escritorio->getId()), $this->em()->find(User::class, $this->maria->getId())];
            self::assertNotNull($escritorio);
            self::assertNotNull($maria);

            self::assertTrue($this->estadoDoAceite()->daCompetencia($escritorio, $maria, 2026, 10)->alterada);
            self::assertNull($this->emitirFolha()->executar($escritorio, $maria, 2026, 10, $maria)->carimbo);
            self::assertNull($this->validar($codigo));
        }
    }

    /** O aceite de antes da folha limpa: a folha vista e o aceite selados como o sistema selava. Devolve o código da vista. */
    private function assinadaNoFormatoUm(): string
    {
        $agora = $this->relogioDaFolha()->agora();
        $conteudo = $this->conteudoDaFolhaDoMes()->montar($this->escritorio, $this->maria, 2026, 10, $agora)->noFormato(DadosDaFolhaEmitida::FORMATO_COM_ANOTACOES);
        $vista = $this->emissaoDaFolha()->emitir($conteudo, $this->escritorio, $this->maria, $this->maria, $agora, null);
        $selado = DadosDoAceiteDaFolha::daAssinatura($vista, 1, SituacaoDoAceiteDaFolha::Concordo, null, $agora, null, null)->canonico();
        $selo = $this->seloDaFolha()->selar($selado);
        $this->em()->persist(new AceiteDaFolhaDoPonto($vista, 1, SituacaoDoAceiteDaFolha::Concordo, null, $agora, null, null, $selo['hmac'], $selo['versao'], $selado));
        $this->em()->flush();

        return $vista->getCodigo();
    }

    private static function observacaoDoDia7(ConteudoDaFolha $folha): string
    {
        return $folha->linhasDoDesenho()[6]->observacao;
    }

    private function ultimosDados(): DadosDaFolhaEmitida
    {
        $folhas = $this->folhasNoBanco($this->escritorio, $this->maria);

        return DadosDaFolhaEmitida::deCanonico((string) $folhas[array_key_last($folhas)]['dados_assinados']);
    }

    private function validar(string $codigo): ?string
    {
        return static::getContainer()->get(ValidarCodigoDoPontoUseCase::class)->executar($codigo);
    }
}
