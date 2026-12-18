<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Tests\Whatsapp\Apoio\AvisoDaMeta;
use App\Whatsapp\Enum\SituacaoDaMensagem;
use App\Whatsapp\Enum\TipoDeMensagem;
use App\Whatsapp\Webhook\LeitorDoAvisoDaMeta;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversClass(LeitorDoAvisoDaMeta::class)]
final class LeitorDoAvisoDaMetaTest extends TestCase
{
    public function testTextoComNomeDoPerfilEBsuid(): void
    {
        $corpo = AvisoDaMeta::corpo([AvisoDaMeta::entrada(
            'WABA1',
            'PN1',
            [AvisoDaMeta::texto('wamid.A', '5561999998888', 'Bom dia, doutor')],
            contatos: [AvisoDaMeta::contato('5561999998888', 'Maria', 'BR.123')],
        )]);

        $entradas = (new LeitorDoAvisoDaMeta())->ler($corpo);

        self::assertCount(1, $entradas);
        self::assertSame('WABA1', $entradas[0]->wabaId);
        self::assertSame('PN1', $entradas[0]->phoneNumberId);
        $mensagem = $entradas[0]->mensagens[0];
        self::assertSame('wamid.A', $mensagem->wamid);
        self::assertSame('wamid.A', $mensagem->idDoEvento());
        self::assertSame('5561999998888', $mensagem->telefone);
        self::assertSame('BR.123', $mensagem->bsuid);
        self::assertSame('Maria', $mensagem->nomeNoWhatsapp);
        self::assertSame(TipoDeMensagem::Texto, $mensagem->tipo);
        self::assertSame('Bom dia, doutor', $mensagem->texto);
        self::assertSame(1766059200, $mensagem->momento->getTimestamp());
    }

    public function testDoisNumerosNoMesmoCorpoViramDuasEntradas(): void
    {
        $corpo = AvisoDaMeta::corpo([
            AvisoDaMeta::entrada('WABA1', 'PN1', [AvisoDaMeta::texto('wamid.A', '5561999998888', 'um')]),
            AvisoDaMeta::entrada('WABA2', 'PN2', [AvisoDaMeta::texto('wamid.B', '5511988887777', 'dois')]),
        ]);

        $entradas = (new LeitorDoAvisoDaMeta())->ler($corpo);

        self::assertSame(['PN1', 'PN2'], array_map(static fn ($e): string => $e->phoneNumberId, $entradas));
    }

    public function testImagemComLegendaEStatusComErro(): void
    {
        $corpo = AvisoDaMeta::corpo([AvisoDaMeta::entrada(
            'WABA1',
            'PN1',
            [AvisoDaMeta::imagem('wamid.I', '5561999998888', 'MID1', 'O contrato')],
            [AvisoDaMeta::status('wamid.S', 'failed', 131047)],
        )]);

        $entrada = (new LeitorDoAvisoDaMeta())->ler($corpo)[0];

        $imagem = $entrada->mensagens[0];
        self::assertSame(TipoDeMensagem::Imagem, $imagem->tipo);
        self::assertSame('O contrato', $imagem->texto);
        self::assertSame('MID1', $imagem->midia?->mediaId);
        self::assertSame('image/jpeg', $imagem->midia?->mime);
        $status = $entrada->status[0];
        self::assertSame(SituacaoDaMensagem::Falha, $status->situacao);
        self::assertSame(131047, $status->erroCodigo);
        self::assertSame('Fora da janela de 24 horas', $status->erroTexto);
        self::assertSame('wamid.S:falha', $status->idDoEvento());
    }

    public function testReacaoLocalizacaoETipoDesconhecido(): void
    {
        $base = ['from' => '5561999998888', 'timestamp' => '1766059200'];
        $corpo = AvisoDaMeta::corpo([AvisoDaMeta::entrada('WABA1', 'PN1', [
            $base + ['id' => 'wamid.R', 'type' => 'reaction', 'reaction' => ['message_id' => 'wamid.X', 'emoji' => '👍']],
            $base + ['id' => 'wamid.L', 'type' => 'location', 'location' => ['latitude' => -15.79, 'longitude' => -47.88, 'name' => 'Escritório']],
            $base + ['id' => 'wamid.U', 'type' => 'unsupported', 'unsupported' => []],
        ])]);

        [$reacao, $local, $outro] = (new LeitorDoAvisoDaMeta())->ler($corpo)[0]->mensagens;

        self::assertSame(TipoDeMensagem::Reacao, $reacao->tipo);
        self::assertSame('👍', $reacao->texto);
        self::assertSame('wamid.X', $reacao->reageAWamid, 'a reação liga à mensagem de origem pelo wamid (B10)');
        self::assertNull($reacao->respondeAWamid);
        self::assertSame(TipoDeMensagem::Localizacao, $local->tipo);
        self::assertSame('Escritório', $local->texto);
        self::assertSame(['latitude' => -15.79, 'longitude' => -47.88, 'nome' => 'Escritório', 'endereco' => null], $local->localizacao);
        self::assertSame(TipoDeMensagem::Sistema, $outro->tipo);
        self::assertNull($outro->texto);
    }

    #[TestDox('B10: áudio e figurinha são mídia; reação sem emoji é a reação tirada; coordenada fora da faixa não vira lugar')]
    public function testAudioFigurinhaReacaoTiradaELugarInvalido(): void
    {
        $base = ['from' => '5561999998888', 'timestamp' => '1766059200'];
        $corpo = AvisoDaMeta::corpo([AvisoDaMeta::entrada('WABA1', 'PN1', [
            $base + ['id' => 'wamid.A', 'type' => 'audio', 'audio' => ['id' => 'MIDA', 'mime_type' => 'audio/ogg; codecs=opus', 'voice' => true]],
            $base + ['id' => 'wamid.F', 'type' => 'sticker', 'sticker' => ['id' => 'MIDF', 'mime_type' => 'image/webp', 'animated' => false]],
            $base + ['id' => 'wamid.R', 'type' => 'reaction', 'reaction' => ['message_id' => 'wamid.X', 'emoji' => '']],
            $base + ['id' => 'wamid.L', 'type' => 'location', 'location' => ['latitude' => 95, 'longitude' => '-47.88', 'address' => 'SCS Quadra 1']],
            $base + ['id' => 'wamid.S', 'type' => 'location', 'location' => ['latitude' => '-15.5', 'longitude' => 47]],
        ])]);

        [$audio, $figurinha, $tirada, $fora, $semNome] = (new LeitorDoAvisoDaMeta())->ler($corpo)[0]->mensagens;

        self::assertSame(TipoDeMensagem::Audio, $audio->tipo);
        self::assertSame('MIDA', $audio->midia?->mediaId);
        self::assertSame(TipoDeMensagem::Figurinha, $figurinha->tipo);
        self::assertSame('image/webp', $figurinha->midia?->mime);
        self::assertSame(TipoDeMensagem::Reacao, $tirada->tipo);
        self::assertNull($tirada->texto);
        self::assertSame('wamid.X', $tirada->reageAWamid);
        self::assertNull($fora->localizacao);
        self::assertSame('SCS Quadra 1', $fora->texto);
        self::assertSame(['latitude' => -15.5, 'longitude' => 47.0, 'nome' => null, 'endereco' => null], $semNome->localizacao);
        self::assertNull($semNome->texto);
    }

    public function testCorpoInvalidoOutroObjetoOuOutroCampoNaoDaNada(): void
    {
        $leitor = new LeitorDoAvisoDaMeta();
        $outroCampo = ['object' => 'whatsapp_business_account', 'entry' => [['id' => 'WABA1', 'changes' => [['field' => 'account_update', 'value' => ['metadata' => ['phone_number_id' => 'PN1']]]]]]];

        self::assertSame([], $leitor->ler('não é json'));
        self::assertSame([], $leitor->ler('{"object":"page","entry":[]}'));
        self::assertSame([], $leitor->ler(json_encode($outroCampo, \JSON_THROW_ON_ERROR)));
        self::assertSame([], $leitor->ler(AvisoDaMeta::corpo([AvisoDaMeta::entrada('WABA1', 'PN1', [['id' => 'sem.remetente', 'timestamp' => '1766059200', 'type' => 'text']])])));
    }
}
