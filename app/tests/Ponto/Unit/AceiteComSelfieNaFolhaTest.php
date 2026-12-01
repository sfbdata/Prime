<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Unit;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\DTO\AceiteDaFolhaOutput;
use App\Ponto\DTO\CarimboDoAceiteNaFolha;
use App\Ponto\DTO\DadosDoAceiteDaFolha;
use App\Ponto\DTO\LocalizacaoDoAceite;
use App\Ponto\Entity\AceiteDaFolhaDoPonto;
use App\Ponto\Entity\FolhaEmitidaDoPonto;
use App\Ponto\Enum\SituacaoDoAceiteDaFolha;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * O aceite assinado com selfie e localização (spec ponto-folha-code128-e-selfie, M16.1, §4 e §5): a entidade guarda a
 * chave da selfie e a posição uma vez só, o selo da tela diz "com selfie e localização" e o carimbo da folha ganha
 * " · selfie e local lat, lng" com a miniatura.
 */
#[CoversClass(AceiteDaFolhaDoPonto::class)]
#[CoversClass(AceiteDaFolhaOutput::class)]
#[CoversClass(CarimboDoAceiteNaFolha::class)]
#[Group('ponto')]
final class AceiteComSelfieNaFolhaTest extends TestCase
{
    private const JPEG = "\xFF\xD8\xFF\xE0 selfie \xFF\xD9";

    #[TestDox('A entidade guarda a chave da selfie e a localização; uma segunda selfie no mesmo aceite é recusada')]
    public function testEntidadeGuardaUmaVez(): void
    {
        $aceite = $this->aceite(SituacaoDoAceiteDaFolha::Concordo, null);
        self::assertFalse($aceite->temSelfie());

        $aceite->registrarSelfieELocalizacao('ponto-selfies/1/aceite.cifrado', $this->localizacao());

        self::assertTrue($aceite->temSelfie());
        self::assertSame(['ponto-selfies/1/aceite.cifrado', '-23.55052000', '-46.63330800', '12.50'], [$aceite->getSelfieChave(), $aceite->getLatitude(), $aceite->getLongitude(), $aceite->getPrecisao()]);
        self::assertSame('2026-11-03 09:04:30', $aceite->getLocalizacaoEm()?->format('Y-m-d H:i:s'));
        $this->expectException(\LogicException::class);
        $aceite->registrarSelfieELocalizacao('outra', $this->localizacao());
    }

    #[TestDox('Selo da tela: "Assinada em dd/mm/aaaa, com selfie e localização" (L145); sem selfie e na folha alterada, como antes')]
    public function testSeloDaTela(): void
    {
        $comSelfie = $this->aceite(SituacaoDoAceiteDaFolha::Concordo, null);
        $comSelfie->registrarSelfieELocalizacao('chave', $this->localizacao());
        $ressalva = $this->aceite(SituacaoDoAceiteDaFolha::Ressalva, 'O dia 12 foi de folga.');
        $ressalva->registrarSelfieELocalizacao('chave', $this->localizacao());

        self::assertSame('Assinada em 03/11/2026, com selfie e localização', AceiteDaFolhaOutput::doAceiteGravado($comSelfie)->textoDoSelo());
        self::assertSame('Ressalva em 03/11/2026, com selfie e localização', AceiteDaFolhaOutput::doAceiteGravado($ressalva)->textoDoSelo());
        self::assertSame('Assinada em 03/11/2026', AceiteDaFolhaOutput::doAceiteGravado($this->aceite(SituacaoDoAceiteDaFolha::Concordo, null))->textoDoSelo());
        self::assertSame('Alterada depois do aceite', AceiteDaFolhaOutput::daCompetencia(2026, 10, $comSelfie, true, null)->textoDoSelo());
    }

    #[TestDox('Carimbo com selfie: " · selfie e local lat, lng" com 5 casas e a selfie aberta para a miniatura (L726 e L727)')]
    public function testCarimboComSelfie(): void
    {
        $aceite = $this->aceite(SituacaoDoAceiteDaFolha::Concordo, null);
        $aceite->registrarSelfieELocalizacao('chave', $this->localizacao());

        $carimbo = CarimboDoAceiteNaFolha::doAceite($aceite, self::JPEG);

        self::assertTrue($carimbo->comSelfie());
        self::assertSame('Aceite eletrônico em 03/11/2026, 09:05:00 · selfie e local -23.55052, -46.63331', $carimbo->texto());
        self::assertSame(self::JPEG, $carimbo->selfieJpeg);
    }

    #[TestDox('Carimbo com selfie que não abriu: o texto continua com a localização, a folha sai sem a miniatura')]
    public function testCarimboSemAMiniatura(): void
    {
        $aceite = $this->aceite(SituacaoDoAceiteDaFolha::Ressalva, 'O dia 12 foi de folga.');
        $aceite->registrarSelfieELocalizacao('chave', $this->localizacao());

        $carimbo = CarimboDoAceiteNaFolha::doAceite($aceite);

        self::assertSame('Aceite com ressalva em 03/11/2026, 09:05:00 · selfie e local -23.55052, -46.63331', $carimbo->texto());
        self::assertNull($carimbo->selfieJpeg);
    }

    #[TestDox('Carimbo sem selfie: o texto de antes e nenhuma imagem, mesmo se alguém passar bytes')]
    public function testCarimboSemSelfie(): void
    {
        $carimbo = CarimboDoAceiteNaFolha::doAceite($this->aceite(SituacaoDoAceiteDaFolha::Concordo, null), self::JPEG);

        self::assertFalse($carimbo->comSelfie());
        self::assertSame('Aceite eletrônico em 03/11/2026, 09:05:00', $carimbo->texto());
        self::assertNull($carimbo->selfieJpeg);
    }

    #[TestDox('O contexto da cifra da selfie amarra escritório, pessoa, competência e número do aceite')]
    public function testContextoDaSelfie(): void
    {
        self::assertSame('|ponto-aceite|escritorio:7|pessoa:11|competencia:2026-10|aceite:2', DadosDoAceiteDaFolha::contextoDaSelfieDo($this->aceite(SituacaoDoAceiteDaFolha::Concordo, null)));
    }

    private function localizacao(): LocalizacaoDoAceite
    {
        return new LocalizacaoDoAceite('-23.55052000', '-46.63330800', '12.50', new \DateTimeImmutable('2026-11-03 09:04:30'));
    }

    private function aceite(SituacaoDoAceiteDaFolha $situacao, ?string $ressalva): AceiteDaFolhaDoPonto
    {
        $escritorio = new Tenant();
        $escritorio->setName('Escritório Modelo');
        (new \ReflectionProperty(Tenant::class, 'id'))->setValue($escritorio, 7);
        $pessoa = new User();
        $pessoa->setEmail('maria@teste.com');
        (new \ReflectionProperty(User::class, 'id'))->setValue($pessoa, 11);
        $folha = new FolhaEmitidaDoPonto($escritorio, $pessoa, $pessoa, 2026, 10, 'BJF-ABCD-EFGH-JK23', str_repeat('f', 64), 1, new \DateTimeImmutable('2026-11-03 09:05:00'), hash('sha256', 'resumo'), '{"formato":1}');

        return new AceiteDaFolhaDoPonto($folha, 2, $situacao, $ressalva, new \DateTimeImmutable('2026-11-03 09:05:00'), null, null, str_repeat('e', 64), 1, '{"formato":2}');
    }
}
