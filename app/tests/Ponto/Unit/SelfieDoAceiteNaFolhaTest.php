<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Unit;

use App\AssinaturaEletronica\Service\CofreDaSelfie;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\DTO\DadosDoAceiteDaFolha;
use App\Ponto\DTO\LocalizacaoDoAceite;
use App\Ponto\Entity\AceiteDaFolhaDoPonto;
use App\Ponto\Entity\FolhaEmitidaDoPonto;
use App\Ponto\Enum\SituacaoDoAceiteDaFolha;
use App\Ponto\Service\SelfieDoAceiteNaFolha;
use App\Shared\Armazenamento\ArmazenamentoDeArquivos;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * A miniatura da selfie na folha (spec ponto-folha-code128-e-selfie, M16.1, §5): depois de aberta pelo cofre, a foto só
 * sai se o sha256 dela for o `selfie_sha256` do selo do aceite; diferente, a folha sai sem a miniatura e o log registra o
 * motivo, sem a foto nem dado pessoal.
 */
#[CoversClass(SelfieDoAceiteNaFolha::class)]
#[Group('ponto')]
final class SelfieDoAceiteNaFolhaTest extends TestCase
{
    private const JPEG = "\xFF\xD8\xFF\xE0 selfie da pessoa \xFF\xD9";
    private const CHAVE_DO_COFRE = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    /** @var list<array{string, string, array<mixed>}> */
    private array $registros = [];

    #[TestDox('A foto aberta confere com o selfie_sha256 do selo: sai para a miniatura, sem nada no log')]
    public function testConfereComOSelo(): void
    {
        $aceite = $this->aceiteComSelfie(hash('sha256', self::JPEG));

        self::assertSame(self::JPEG, $this->sut($aceite, self::JPEG)->jpeg($aceite));
        self::assertSame([], $this->registros);
    }

    #[TestDox('A foto aberta não confere com o selo: a folha sai sem a miniatura e o log diz só o motivo')]
    public function testNaoConfereComOSelo(): void
    {
        $aceite = $this->aceiteComSelfie(hash('sha256', self::JPEG));

        self::assertNull($this->sut($aceite, "\xFF\xD8\xFF\xE0 outra foto \xFF\xD9")->jpeg($aceite));

        self::assertCount(1, $this->registros);
        [$nivel, $mensagem, $contexto] = $this->registros[0];
        self::assertSame('error', $nivel);
        self::assertSame('Ponto: a selfie do aceite não confere com o selo; a folha sai sem a miniatura.', $mensagem);
        self::assertSame(['aceite_id' => null, 'escritorio_id' => 7, 'erro' => 'sha256_diferente'], $contexto);
    }

    private function sut(AceiteDaFolhaDoPonto $aceite, string $jpegGuardado): SelfieDoAceiteNaFolha
    {
        $cofre = new CofreDaSelfie(self::CHAVE_DO_COFRE);
        $armazenamento = $this->createStub(ArmazenamentoDeArquivos::class);
        $armazenamento->method('ler')->willReturn($cofre->cifrarComContexto($jpegGuardado, DadosDoAceiteDaFolha::contextoDaSelfieDo($aceite)));
        $registros = &$this->registros;
        $logger = new class ($registros) extends AbstractLogger {
            /** @param list<array{string, string, array<mixed>}> $registros */
            public function __construct(private array &$registros)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->registros[] = [(string) $level, (string) $message, $context];
            }
        };

        return new SelfieDoAceiteNaFolha($armazenamento, $cofre, $logger);
    }

    /** Um aceite com selfie cujo selo (texto assinado) traz o sha256 dado. */
    private function aceiteComSelfie(string $sha256DoSelo): AceiteDaFolhaDoPonto
    {
        $escritorio = new Tenant();
        $escritorio->setName('Escritório Modelo');
        (new \ReflectionProperty(Tenant::class, 'id'))->setValue($escritorio, 7);
        $pessoa = new User();
        $pessoa->setEmail('maria@teste.com');
        (new \ReflectionProperty(User::class, 'id'))->setValue($pessoa, 11);
        $folha = new FolhaEmitidaDoPonto($escritorio, $pessoa, $pessoa, 2026, 10, 'BJF-ABCD-EFGH-JK23', str_repeat('f', 64), 1, new \DateTimeImmutable('2026-11-03 09:05:00'), hash('sha256', 'resumo'), '{"formato":1}');
        $localizacao = new LocalizacaoDoAceite('-23.55052000', '-46.63330800', '12.50', new \DateTimeImmutable('2026-11-03 09:04:30'));
        $aceitoEm = new \DateTimeImmutable('2026-11-03 09:05:00');
        $selo = DadosDoAceiteDaFolha::daAssinatura($folha, 2, SituacaoDoAceiteDaFolha::Concordo, null, $aceitoEm, null, null, $sha256DoSelo, $localizacao);
        $aceite = new AceiteDaFolhaDoPonto($folha, 2, SituacaoDoAceiteDaFolha::Concordo, null, $aceitoEm, null, null, str_repeat('e', 64), 1, $selo->canonico());
        $aceite->registrarSelfieELocalizacao('aceite.cifrado', $localizacao);

        return $aceite;
    }
}
