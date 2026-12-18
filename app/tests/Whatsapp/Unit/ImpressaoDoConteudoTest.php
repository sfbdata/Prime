<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Shared\Telefone\TelefoneE164;
use App\Whatsapp\Entity\AnexoDoWhatsapp;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\TipoDeMensagem;
use App\Whatsapp\Service\ImpressaoDoConteudo;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * O formato canônico do `sha256_conteudo` (contrato do PR 2.6, §3): estável entre chamadas e fusos, sensível a um
 * caractere, às notas e à ordem (momento, id).
 */
#[CoversClass(ImpressaoDoConteudo::class)]
final class ImpressaoDoConteudoTest extends TestCase
{
    private ConversaDoWhatsapp $conversa;
    private User $autor;

    protected function setUp(): void
    {
        $tenant = self::comId(new Tenant(), 7);
        $contato = new ContatoDoWhatsapp($tenant, TelefoneE164::deDigitos('5561999998888'), null, new \DateTimeImmutable('2026-12-01 10:00:00 UTC'));
        $this->conversa = self::comId(new ConversaDoWhatsapp($tenant, $contato), 31);
        $this->autor = self::comId(new User(), 5);
    }

    #[TestDox('O texto canônico: cabeçalho, escritório, conversa, contato, notas, quantidade e uma linha por mensagem')]
    public function testFormatoCanonico(): void
    {
        $entrada = $this->recebida(101, 'Olá|mundo', '2026-12-01 13:05:09 UTC');
        $nota = $this->nota(102, 'Ligar amanhã', '2026-12-01 13:06:00 UTC');
        $anexoB = $this->anexo(9, $entrada, 'bb');
        $anexoA = $this->anexo(8, $entrada, 'aa');

        $texto = ImpressaoDoConteudo::texto($this->conversa, [$entrada, $nota], [101 => [$anexoB, $anexoA]], true);

        self::assertSame(implode("\n", [
            'BLUEJUS-WA-TRANSCRICAO|v1',
            'escritorio|7',
            'conversa|31',
            'contato|5561999998888',
            'notas|1',
            'mensagens|2',
            '101|2026-12-01T13:05:09Z|entrada|texto|||0|' . str_repeat('aa', 32) . ',' . str_repeat('bb', 32) . '|' . base64_encode('Olá|mundo'),
            '102|2026-12-01T13:06:00Z|nota|texto|5||0||' . base64_encode('Ligar amanhã'),
        ]), $texto);
        self::assertSame(hash('sha256', $texto), ImpressaoDoConteudo::calcular($this->conversa, [$entrada, $nota], [101 => [$anexoB, $anexoA]], true));
    }

    #[TestDox('A mesma conversa dá o mesmo hash em duas chamadas e com outro fuso padrão do PHP')]
    public function testEstavelEntreChamadasEFusos(): void
    {
        $mensagens = [$this->recebida(1, 'Bom dia', '2026-12-01 23:30:00 UTC'), $this->nota(2, 'Anotação', '2026-12-02 02:00:00 UTC')];
        $primeiro = ImpressaoDoConteudo::calcular($this->conversa, $mensagens, [], true);
        self::assertSame($primeiro, ImpressaoDoConteudo::calcular($this->conversa, $mensagens, [], true));

        $fuso = date_default_timezone_get();
        try {
            date_default_timezone_set('Asia/Tokyo');
            $outroFuso = [$this->recebida(1, 'Bom dia', '2026-12-01 23:30:00 UTC'), $this->nota(2, 'Anotação', '2026-12-02 02:00:00 UTC')];
            $outroFuso[0] = self::comMomento($outroFuso[0], new \DateTimeImmutable('2026-12-02 08:30:00', new \DateTimeZone('Asia/Tokyo')));
            self::assertSame($primeiro, ImpressaoDoConteudo::calcular($this->conversa, $outroFuso, [], true));
        } finally {
            date_default_timezone_set($fuso);
        }
    }

    #[TestDox('Um caractere a mais num texto muda o hash')]
    public function testUmCaractereMudaOHash(): void
    {
        $antes = ImpressaoDoConteudo::calcular($this->conversa, [$this->recebida(1, 'Bom dia', '2026-12-01 10:00:00 UTC')], [], false);
        $depois = ImpressaoDoConteudo::calcular($this->conversa, [$this->recebida(1, 'Bom dia!', '2026-12-01 10:00:00 UTC')], [], false);

        self::assertNotSame($antes, $depois);
    }

    #[TestDox('Com e sem notas dão hashes diferentes quando há nota')]
    public function testComESemNotas(): void
    {
        $entrada = $this->recebida(1, 'Bom dia', '2026-12-01 10:00:00 UTC');
        $nota = $this->nota(2, 'Anotação', '2026-12-01 10:01:00 UTC');

        self::assertNotSame(
            ImpressaoDoConteudo::calcular($this->conversa, [$entrada, $nota], [], true),
            ImpressaoDoConteudo::calcular($this->conversa, [$entrada], [], false),
        );
    }

    #[TestDox('A ordem conta: dois no mesmo momento vão pelo id, e trocar a ordem muda o hash')]
    public function testOrdemPorMomentoEId(): void
    {
        $a = $this->recebida(10, 'primeira', '2026-12-01 10:00:00 UTC');
        $b = $this->recebida(11, 'segunda', '2026-12-01 10:00:00 UTC');

        $texto = ImpressaoDoConteudo::texto($this->conversa, [$a, $b], [], false);
        self::assertLessThan(strpos($texto, "\n11|"), strpos($texto, "\n10|"));
        self::assertNotSame(ImpressaoDoConteudo::calcular($this->conversa, [$a, $b], [], false), ImpressaoDoConteudo::calcular($this->conversa, [$b, $a], [], false));
    }

    #[TestDox('Mensagem apagada entra sem texto e com a marca; anexo que não está disponível fica de fora')]
    public function testApagadaEAnexoIndisponivel(): void
    {
        $apagada = $this->recebida(1, 'segredo', '2026-12-01 10:00:00 UTC');
        $prop = new \ReflectionProperty(MensagemDoWhatsapp::class, 'apagadaEm');
        $prop->setValue($apagada, new \DateTimeImmutable('2026-12-02 10:00:00 UTC'));
        $baixando = self::comId(new AnexoDoWhatsapp($this->conversa->getTenant() ?? new Tenant(), $apagada, 'm1', 'image/jpeg'), 3);

        $texto = ImpressaoDoConteudo::texto($this->conversa, [$apagada], [1 => [$baixando]], false);

        self::assertStringEndsWith("\n1|2026-12-01T10:00:00Z|entrada|texto|||1||", $texto);
        self::assertStringNotContainsString(base64_encode('segredo'), $texto);
    }

    #[TestDox('O link do pacote entra mascarado no texto transcrito; outro hexadecimal e outro caminho ficam como estão')]
    public function testLinkDoPacoteMascarado(): void
    {
        $token = str_repeat('ab', 32);
        $texto = "Pacote 2026-1.\nhttps://app.bluejus.com.br/pacote/whatsapp/" . $token . ' e /validar/whatsapp/' . $token;

        self::assertSame(
            "Pacote 2026-1.\nhttps://app.bluejus.com.br/pacote/whatsapp/[link protegido] e /validar/whatsapp/" . $token,
            ImpressaoDoConteudo::textoTranscrito($texto),
        );
        self::assertNull(ImpressaoDoConteudo::textoTranscrito(null));

        $linha = ImpressaoDoConteudo::texto($this->conversa, [$this->recebida(1, $texto, '2026-12-01 10:00:00 UTC')], [], false);
        self::assertStringEndsWith('|' . base64_encode((string) ImpressaoDoConteudo::textoTranscrito($texto)), $linha);
    }

    private function recebida(int $id, string $texto, string $momento): MensagemDoWhatsapp
    {
        $quando = new \DateTimeImmutable($momento);

        return self::comId(MensagemDoWhatsapp::recebida($this->conversa, null, 'wamid.' . $id, TipoDeMensagem::Texto, $texto, $quando, $quando), $id);
    }

    private function nota(int $id, string $texto, string $momento): MensagemDoWhatsapp
    {
        return self::comId(MensagemDoWhatsapp::nota($this->conversa, null, $texto, $this->autor, new \DateTimeImmutable($momento)), $id);
    }

    private function anexo(int $id, MensagemDoWhatsapp $mensagem, string $par): AnexoDoWhatsapp
    {
        $anexo = new AnexoDoWhatsapp($mensagem->getTenant() ?? new Tenant(), $mensagem, 'm' . $id, 'application/pdf', 'a.pdf');
        $anexo->disponibilizar('chave-' . $id . '.pdf', 10, 'application/pdf', str_repeat($par, 32));

        return self::comId($anexo, $id);
    }

    private static function comMomento(MensagemDoWhatsapp $mensagem, \DateTimeImmutable $momento): MensagemDoWhatsapp
    {
        (new \ReflectionProperty(MensagemDoWhatsapp::class, 'momento'))->setValue($mensagem, $momento);

        return $mensagem;
    }

    /**
     * @template T of object
     *
     * @param T $entidade
     *
     * @return T
     */
    private static function comId(object $entidade, int $id): object
    {
        (new \ReflectionProperty($entidade, 'id'))->setValue($entidade, $id);

        return $entidade;
    }
}
