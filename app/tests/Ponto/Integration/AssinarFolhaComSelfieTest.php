<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Integration;

use App\AssinaturaEletronica\Service\CofreDaSelfie;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\DTO\AssinarFolhaInput;
use App\Ponto\DTO\DadosDoAceiteDaFolha;
use App\Ponto\Entity\AceiteDaFolhaDoPonto;
use App\Ponto\Exception\AssinaturaDaFolhaRecusadaException;
use App\Ponto\Repository\JornadaColaboradorRepository;
use App\Ponto\Service\AssinaturaComSelfie;
use App\Ponto\Service\SelfieDoAceiteNaFolha;
use App\Ponto\UseCase\AssinarFolhaDoPontoUseCase;
use App\Shared\Armazenamento\ArmazenamentoDeArquivos;
use App\Shared\Armazenamento\CategoriaDeArquivo;
use App\Shared\Armazenamento\ChaveDeArquivo;
use App\Shared\Armazenamento\EscopoDeArquivo;
use App\Shared\Armazenamento\ResolvedorDeCaminhoLocal;
use App\Tests\Ponto\Support\CenarioDaFolhaDoMesTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * A assinatura da folha com selfie e localização (spec ponto-folha-code128-e-selfie, M16.1, §3 a §5): exigindo, grava
 * as colunas, o arquivo cifrado e o selo formato 2 com o sha256 da selfie; faltando um dos dois, recusa sem gravar
 * nada; sem exigir, ignora o que vier. A chave do escritório nasce desligada, a da pessoa vence a do escritório, e a
 * folha emitida depois leva a localização no carimbo e a selfie aberta para a miniatura.
 */
#[Group('ponto')]
#[CoversClass(AssinarFolhaDoPontoUseCase::class)]
#[CoversClass(AssinaturaComSelfie::class)]
#[CoversClass(SelfieDoAceiteNaFolha::class)]
final class AssinarFolhaComSelfieTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use CenarioDaFolhaDoMesTrait;

    private const SEGREDO = 'segredo-de-teste-do-aceite';
    private const CHAVE_DA_SELFIE = '000102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f';
    private const OUTRA_CHAVE = 'ffeeddccbbaa99887766554433221100ffeeddccbbaa99887766554433221100';

    private Tenant $escritorio;
    private User $maria;
    private CofreDaSelfie $cofre;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(new \DateTimeImmutable('2026-11-09 10:15:30', new \DateTimeZone(date_default_timezone_get())));
        $this->segredo(self::SEGREDO);
        $this->cofre = new CofreDaSelfie(self::CHAVE_DA_SELFIE);
        $this->escritorio = $this->escritorio('Escritório da selfie');
        $this->maria = $this->pessoaComOutubro($this->escritorio);
    }

    /** Os arquivos ficam fora do banco (o rollback do DAMA não os leva): a pasta do escritório do teste é limpa. */
    protected function tearDown(): void
    {
        if (isset($this->escritorio) && $this->escritorio->getId() !== null) {
            array_map('unlink', $this->arquivosDeSelfie());
        }
        parent::tearDown();
    }

    #[TestDox('Exigindo, com os dois: colunas, arquivo cifrado que abre só com o contexto do aceite, selo formato 2 com o sha256 da selfie, selo da tela "com selfie e localização"')]
    public function testComSelfieELocalizacaoGrava(): void
    {
        $this->ligarSelfieNoEscritorio($this->escritorio, $this->maria);

        $saida = $this->assinarFolha(cofre: $this->cofre)->executar($this->pedido(), $this->maria, $this->escritorio);

        $aceite = $this->aceiteRelido();
        self::assertSame(['-23.55052000', '-46.63330800', '12.50', '2026-11-09 10:15:00'], [$aceite->getLatitude(), $aceite->getLongitude(), $aceite->getPrecisao(), $aceite->getLocalizacaoEm()?->format('Y-m-d H:i:s')]);
        $chave = new ChaveDeArquivo(EscopoDeArquivo::deTenant((int) $this->escritorio->getId()), CategoriaDeArquivo::PONTO_SELFIE_DO_ACEITE, (string) $aceite->getSelfieChave());
        $arquivo = $this->armazenamento()->ler($chave);
        self::assertSame('BJSELFIE', substr($arquivo, 0, 8), 'o arquivo é o cifrado, nunca o JPEG');
        self::assertCount(1, $this->arquivosDeSelfie(), 'um arquivo na pasta do escritório');
        $jpeg = $this->cofre->decifrarComContexto($arquivo, DadosDoAceiteDaFolha::contextoDaSelfieDo($aceite));
        self::assertSame("\xFF\xD8", substr($jpeg, 0, 2));
        $selado = DadosDoAceiteDaFolha::deCanonico($aceite->getDadosAssinados());
        self::assertSame([2, hash('sha256', $jpeg), '-23.55052000'], [$selado->formato, $selado->selfieSha256, $selado->localizacao?->latitude]);
        self::assertTrue($this->seloDaFolha()->conferir($aceite->getDadosAssinados(), $aceite->getHmac(), $aceite->getVersaoChave()));
        self::assertSame('Assinada em 09/11/2026, com selfie e localização', $saida->textoDoSelo());
        $estado = $this->estadoDoAceite()->daCompetencia($this->escritorio, $this->maria, 2026, 10);
        self::assertSame([false, 'Assinada em 09/11/2026, com selfie e localização'], [$estado->alterada, $estado->textoDoSelo()], 'relida do banco, a linha confere com o selo');
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function envioIncompleto(): iterable
    {
        $sem = AssinaturaDaFolhaRecusadaException::SEM_SELFIE_E_LOCALIZACAO;

        yield 'sem a selfie' => ['', 'localização', $sem];
        yield 'sem a localização' => ['selfie', '', $sem];
        yield 'sem os dois' => ['', '', $sem];
        yield 'selfie que não é imagem' => ['data:image/jpeg;base64,' . base64_encode('não é imagem'), 'localização', AssinaturaDaFolhaRecusadaException::SELFIE_INVALIDA];
        yield 'localização fora dos limites' => ['selfie', '{"latitude":91,"longitude":0,"precisao":5,"em":"2026-11-09T10:15:00-03:00"}', AssinaturaDaFolhaRecusadaException::LOCALIZACAO_INVALIDA];
        yield 'localização lida há mais de 30 min' => ['selfie', '{"latitude":-23.55052,"longitude":-46.633308,"precisao":12.5,"em":"2026-11-09T09:40:00-03:00"}', AssinaturaDaFolhaRecusadaException::LOCALIZACAO_DESATUALIZADA];
    }

    #[DataProvider('envioIncompleto')]
    #[TestDox('Exigindo, $_dataName: recusa e não grava aceite, folha vista, trilha nem arquivo')]
    public function testEnvioIncompletoRecusa(string $selfie, string $localizacao, string $motivo): void
    {
        $this->ligarSelfieNoEscritorio($this->escritorio, $this->maria);
        $selfie = $selfie === 'selfie' ? self::selfieDaJanela() : $selfie;
        $localizacao = $localizacao === 'localização' ? self::localizacaoDaJanela() : $localizacao;

        $recusa = $this->recusaDe(fn () => $this->assinarFolha(cofre: $this->cofre)->executar($this->pedido($selfie, $localizacao), $this->maria, $this->escritorio));

        self::assertSame($motivo, $recusa->motivo);
        if ($motivo === AssinaturaDaFolhaRecusadaException::SEM_SELFIE_E_LOCALIZACAO) {
            self::assertSame('Para assinar, tire a selfie e registre a localização.', $recusa->getMessage(), 'a frase do desenho (L840)');
        }
        $this->assertNadaGravado();
    }

    #[TestDox('Exigindo e o cofre sem chave configurada: recusa com o aviso ao usuário e nunca grava o aceite sem a selfie')]
    public function testCofreSemChaveRecusa(): void
    {
        $this->ligarSelfieNoEscritorio($this->escritorio, $this->maria);

        $recusa = $this->recusaDe(fn () => $this->assinarFolha(cofre: new CofreDaSelfie(''))->executar($this->pedido(), $this->maria, $this->escritorio));

        self::assertSame([AssinaturaDaFolhaRecusadaException::SELFIE_SEM_CHAVE, 'Assinatura reforçada sem chave configurada. Fale com o suporte.'], [$recusa->motivo, $recusa->getMessage()]);
        $this->assertNadaGravado();
    }

    #[TestDox('A chave do escritório nasce desligada: sem configurar nada, a selfie e a localização enviadas são ignoradas (selo formato 2 com as chaves nulas)')]
    public function testSemExigirIgnora(): void
    {
        $saida = $this->assinarFolha(cofre: $this->cofre)->executar($this->pedido(), $this->maria, $this->escritorio);

        $aceite = $this->aceiteRelido();
        self::assertSame([null, null, null, null, null], [$aceite->getSelfieChave(), $aceite->getLatitude(), $aceite->getLongitude(), $aceite->getPrecisao(), $aceite->getLocalizacaoEm()]);
        $selado = DadosDoAceiteDaFolha::deCanonico($aceite->getDadosAssinados());
        self::assertSame([2, null, null], [$selado->formato, $selado->selfieSha256, $selado->localizacao]);
        self::assertSame('Assinada em 09/11/2026', $saida->textoDoSelo());
        self::assertFalse(static::getContainer()->get(AssinaturaComSelfie::class)->exige($this->maria, $this->escritorio, new \DateTimeImmutable()));
    }

    #[TestDox('A escolha da pessoa vence a do escritório: "Ligada" na jornada exige com o escritório desligado; "Desligada" dispensa com ele ligado')]
    public function testPessoaVenceOEscritorio(): void
    {
        $regra = static::getContainer()->get(AssinaturaComSelfie::class);
        $jornada = static::getContainer()->get(JornadaColaboradorRepository::class)->historicoDe($this->maria, $this->escritorio)?->vigenteEm(new \DateTimeImmutable());
        self::assertNotNull($jornada);

        $jornada->setAssinaturaComSelfie(true);
        $this->em()->flush();
        $recusa = $this->recusaDe(fn () => $this->assinarFolha(cofre: $this->cofre)->executar(new AssinarFolhaInput(2026, 10, 'concordo'), $this->maria, $this->escritorio));
        self::assertSame(AssinaturaDaFolhaRecusadaException::SEM_SELFIE_E_LOCALIZACAO, $recusa->motivo);

        $this->ligarSelfieNoEscritorio($this->escritorio, $this->maria);
        $jornada->setAssinaturaComSelfie(false);
        $this->em()->flush();
        self::assertFalse($regra->exige($this->maria, $this->escritorio, new \DateTimeImmutable()));
        self::assertSame(1, $this->assinarFolha(cofre: $this->cofre)->executar(new AssinarFolhaInput(2026, 10, 'concordo'), $this->maria, $this->escritorio)->numero);
    }

    #[TestDox('Atomicidade: a trilha que falha depois de gravar o arquivo não deixa aceite, folha vista nem o arquivo da selfie')]
    public function testTrilhaQueFalhaApagaOArquivo(): void
    {
        $this->ligarSelfieNoEscritorio($this->escritorio, $this->maria);
        $antes = $this->arquivosDeSelfie();

        try {
            $this->assinarFolha($this->trilhaQueFalha(), cofre: $this->cofre)->executar($this->pedido(), $this->maria, $this->escritorio);
            self::fail('A falha da trilha deveria subir.');
        } catch (\RuntimeException $e) {
            self::assertSame('Falha simulada da trilha.', $e->getMessage());
        }

        $this->assertNadaGravado();
        self::assertSame([], $antes);
        self::assertSame([], $this->arquivosDeSelfie(), 'o arquivo órfão foi apagado depois do rollback');
    }

    #[TestDox('Localização mexida no banco depois do aceite: a linha não confere mais com o selo e a folha conta como alterada')]
    public function testLocalizacaoMexidaNoBanco(): void
    {
        $this->ligarSelfieNoEscritorio($this->escritorio, $this->maria);
        $this->assinarFolha(cofre: $this->cofre)->executar($this->pedido(), $this->maria, $this->escritorio);

        $this->em()->getConnection()->executeStatement('UPDATE ponto_folha_aceite SET latitude = latitude + 1 WHERE tenant_id = ?', [$this->escritorio->getId()]);
        $this->em()->clear();

        self::assertTrue($this->estadoDoAceite()->daCompetencia($this->escritorio, $this->maria, 2026, 10)->alterada);
    }

    #[TestDox('Folha emitida depois: o carimbo traz " · selfie e local" e a selfie aberta; com o cofre de outra chave, sai sem a miniatura e não quebra')]
    public function testFolhaEmitidaComAMiniatura(): void
    {
        $this->ligarSelfieNoEscritorio($this->escritorio, $this->maria);
        $this->assinarFolha(cofre: $this->cofre)->executar($this->pedido(), $this->maria, $this->escritorio);

        $comSelfie = $this->emitirFolha(cofre: $this->cofre)->executar($this->escritorio, $this->maria, 2026, 10, $this->maria);
        $semAbrir = $this->emitirFolha(cofre: new CofreDaSelfie(self::OUTRA_CHAVE))->executar($this->escritorio, $this->maria, 2026, 10, $this->maria);

        self::assertSame('Aceite eletrônico em 09/11/2026, 10:15:30 · selfie e local -23.55052, -46.63331', $comSelfie->carimbo?->texto());
        self::assertSame("\xFF\xD8", substr((string) $comSelfie->carimbo?->selfieJpeg, 0, 2));
        self::assertSame($comSelfie->carimbo?->texto(), $semAbrir->carimbo?->texto());
        self::assertNull($semAbrir->carimbo?->selfieJpeg);
    }

    private function pedido(?string $selfie = null, ?string $localizacao = null): AssinarFolhaInput
    {
        return new AssinarFolhaInput(2026, 10, 'concordo', '', '189.6.10.2', 'Mozilla/5.0', $selfie ?? self::selfieDaJanela(), $localizacao ?? self::localizacaoDaJanela());
    }

    private function aceiteRelido(): AceiteDaFolhaDoPonto
    {
        $id = (int) $this->aceitesNoBanco($this->escritorio, $this->maria)[0]['id'];
        $this->em()->clear();

        return $this->em()->find(AceiteDaFolhaDoPonto::class, $id) ?? throw new \LogicException('aceite sumiu');
    }

    private function armazenamento(): ArmazenamentoDeArquivos
    {
        return static::getContainer()->get(ArmazenamentoDeArquivos::class);
    }

    /** @return list<string> os arquivos de selfie do aceite deste escritório no disco */
    private function arquivosDeSelfie(): array
    {
        $resolvedor = static::getContainer()->get(ResolvedorDeCaminhoLocal::class);
        $pasta = \dirname($resolvedor->caminhoDe(new ChaveDeArquivo(EscopoDeArquivo::deTenant((int) $this->escritorio->getId()), CategoriaDeArquivo::PONTO_SELFIE_DO_ACEITE, 'x.cifrado')));

        return glob($pasta . '/*') ?: [];
    }

    private function recusaDe(callable $acao): AssinaturaDaFolhaRecusadaException
    {
        try {
            $acao();
        } catch (AssinaturaDaFolhaRecusadaException $recusa) {
            return $recusa;
        }
        self::fail('A assinatura deveria ter sido recusada.');
    }

    private function assertNadaGravado(): void
    {
        self::assertSame([], $this->aceitesNoBanco($this->escritorio, $this->maria));
        self::assertSame([], $this->folhasNoBanco($this->escritorio, $this->maria));
        self::assertSame([], $this->acoesNaTrilha($this->escritorio));
    }
}
