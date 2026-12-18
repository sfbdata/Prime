<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Falso;

use App\Whatsapp\Meta\AcessoAMeta;
use App\Whatsapp\Meta\ClienteDaMeta;
use App\Whatsapp\Meta\ConexaoConcedida;
use App\Whatsapp\Meta\DadosDoNumero;
use App\Whatsapp\Meta\FalhaNaMeta;
use App\Whatsapp\Meta\MidiaNaMeta;

/**
 * {@see ClienteDaMeta} de memória para os testes: nada sai para a rede. Guarda cada chamada em `$chamadas`
 * (`['metodo', 'phoneNumberId']`), devolve o que o teste preparou e lança `$falha` quando definida.
 */
final class ClienteDaMetaFalso implements ClienteDaMeta
{
    /** @var list<array{0: string, 1: ?string}> */
    public array $chamadas = [];
    public ?FalhaNaMeta $falha = null;
    public string $tokenConcedido = 'token-falso-de-teste';
    public DadosDoNumero $numero;
    /** @var array<string, array{midia: MidiaNaMeta, bytes: string}> */
    public array $midias = [];

    public function __construct()
    {
        $this->numero = new DadosDoNumero('+55 61 90000-0000', 'Escritório de Teste', 'GREEN', false);
    }

    public function prepararMidia(string $mediaId, string $bytes, string $mime = 'image/jpeg'): void
    {
        $this->midias[$mediaId] = [
            'midia' => new MidiaNaMeta($mediaId, 'https://midia.teste/' . $mediaId, $mime, hash('sha256', $bytes), \strlen($bytes)),
            'bytes' => $bytes,
        ];
    }

    public function trocarCodigoPorToken(#[\SensitiveParameter] string $codigo): ConexaoConcedida
    {
        $this->registrar('trocarCodigoPorToken', null);

        return new ConexaoConcedida($this->tokenConcedido);
    }

    public function assinarWebhooks(AcessoAMeta $acesso): void
    {
        $this->registrar('assinarWebhooks', $acesso->phoneNumberId);
    }

    public function removerAssinatura(AcessoAMeta $acesso): void
    {
        $this->registrar('removerAssinatura', $acesso->phoneNumberId);
    }

    public function registrarNumero(AcessoAMeta $acesso, #[\SensitiveParameter] string $pin): void
    {
        $this->registrar('registrarNumero', $acesso->phoneNumberId);
    }

    public function lerNumero(AcessoAMeta $acesso): DadosDoNumero
    {
        $this->registrar('lerNumero', $acesso->phoneNumberId);

        return $this->numero;
    }

    public function localizarMidia(AcessoAMeta $acesso, string $mediaId): MidiaNaMeta
    {
        $this->registrar('localizarMidia', $acesso->phoneNumberId);

        return ($this->midias[$mediaId] ?? null)['midia'] ?? throw new FalhaNaMeta(100, 'Mídia inexistente.', 404);
    }

    /** O que acontece no sistema enquanto o arquivo baixa (por exemplo, alguém apaga o anexo). */
    public ?\Closure $aoBaixar = null;

    /** Roda no meio da subida da mídia (o arquivo apagado enquanto subia para a Meta). */
    public ?\Closure $aoSubir = null;

    public function baixarMidia(AcessoAMeta $acesso, MidiaNaMeta $midia, string $destino, int $limiteBytes): int
    {
        $this->registrar('baixarMidia', $acesso->phoneNumberId);
        if (null !== $this->aoBaixar) {
            ($this->aoBaixar)();
        }
        $bytes = ($this->midias[$midia->mediaId] ?? null)['bytes'] ?? throw new FalhaNaMeta(100, 'Mídia inexistente.', 404);
        if (\strlen($bytes) > $limiteBytes) {
            throw new FalhaNaMeta(FalhaNaMeta::MIDIA_GRANDE_DEMAIS, 'A mídia passa do limite de tamanho.');
        }
        file_put_contents($destino, $bytes);

        return \strlen($bytes);
    }

    private function registrar(string $metodo, ?string $phoneNumberId): void
    {
        if (null !== $this->falha) {
            throw $this->falha;
        }
        $this->chamadas[] = [$metodo, $phoneNumberId];
    }

    /** @var list<array{para: string, texto: string, respondeA: ?string, wamid: string}> o que o envio de texto mandou */
    public array $textosEnviados = [];

    public function enviarTexto(AcessoAMeta $acesso, string $paraE164Digitos, string $texto, ?string $respondeAWamid = null): string
    {
        $this->registrar('enviarTexto', $acesso->phoneNumberId);
        $wamid = 'wamid.enviada.' . (\count($this->textosEnviados) + 1);
        $this->textosEnviados[] = ['para' => $paraE164Digitos, 'texto' => $texto, 'respondeA' => $respondeAWamid, 'wamid' => $wamid];

        return $wamid;
    }

    /** @var list<array{caminho: string, mime: string, nome: string, bytes: string, mediaId: string}> o que subiu para a Meta */
    public array $midiasSubidas = [];

    /** @var list<array{para: string, tipo: string, mediaId: string, legenda: ?string, nome: ?string, respondeA: ?string, wamid: string}> */
    public array $midiasEnviadas = [];

    /** @var list<array{para: string, cartoes: list<array{nome: string, telefones: list<string>}>, wamid: string}> */
    public array $contatosEnviados = [];

    public function subirMidia(AcessoAMeta $acesso, string $caminhoLocal, string $mime, string $nomeDoArquivo): string
    {
        $this->registrar('subirMidia', $acesso->phoneNumberId);
        $mediaId = 'midia.subida.' . (\count($this->midiasSubidas) + 1);
        $this->midiasSubidas[] = ['caminho' => $caminhoLocal, 'mime' => $mime, 'nome' => $nomeDoArquivo, 'bytes' => (string) file_get_contents($caminhoLocal), 'mediaId' => $mediaId];
        if (null !== $this->aoSubir) {
            ($this->aoSubir)();
        }

        return $mediaId;
    }

    public function enviarMidia(
        AcessoAMeta $acesso,
        string $paraE164Digitos,
        string $tipoNaMeta,
        string $mediaId,
        ?string $legenda,
        ?string $nomeDoArquivo,
        ?string $respondeAWamid = null,
    ): string {
        $this->registrar('enviarMidia', $acesso->phoneNumberId);
        $wamid = 'wamid.midia.' . (\count($this->midiasEnviadas) + 1);
        $this->midiasEnviadas[] = ['para' => $paraE164Digitos, 'tipo' => $tipoNaMeta, 'mediaId' => $mediaId, 'legenda' => $legenda, 'nome' => $nomeDoArquivo, 'respondeA' => $respondeAWamid, 'wamid' => $wamid];

        return $wamid;
    }

    public function enviarContatos(AcessoAMeta $acesso, string $paraE164Digitos, array $cartoes, ?string $respondeAWamid = null): string
    {
        $this->registrar('enviarContatos', $acesso->phoneNumberId);
        $wamid = 'wamid.contato.' . (\count($this->contatosEnviados) + 1);
        $this->contatosEnviados[] = ['para' => $paraE164Digitos, 'cartoes' => $cartoes, 'wamid' => $wamid];

        return $wamid;
    }
}
