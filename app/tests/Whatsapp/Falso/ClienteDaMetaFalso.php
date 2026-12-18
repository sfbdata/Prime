<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Falso;

use App\Whatsapp\Meta\AcessoAMeta;
use App\Whatsapp\Meta\ClienteDaMeta;
use App\Whatsapp\Meta\ConexaoConcedida;
use App\Whatsapp\Meta\DadosDoNumero;
use App\Whatsapp\Meta\DestinoNaMeta;
use App\Whatsapp\Meta\FalhaNaMeta;
use App\Whatsapp\Meta\MidiaNaMeta;
use App\Whatsapp\Meta\ModeloCriadoNaMeta;
use App\Whatsapp\Meta\ModeloNaMeta;
use App\Whatsapp\Meta\PedidoDeModelo;
use App\Whatsapp\Meta\PerfilComercial;

/**
 * {@see ClienteDaMeta} de memória para os testes: nada sai para a rede. Guarda cada chamada em `$chamadas`
 * (`['metodo', 'phoneNumberId']`), devolve o que o teste preparou e lança `$falha` quando definida (em qualquer
 * método) ou `$falhaEm[metodo]` (só naquele passo).
 */
final class ClienteDaMetaFalso implements ClienteDaMeta
{
    /** @var list<array{0: string, 1: ?string}> */
    public array $chamadas = [];
    public ?FalhaNaMeta $falha = null;
    /** @var array<string, FalhaNaMeta> o nome do método => a falha que ele lança */
    public array $falhaEm = [];
    /** @var list<string> */
    public array $nomesPedidos = [];
    /** @var list<array{mime: string, bytes: int}> */
    public array $fotosEnviadas = [];
    /** A URL que `lerPerfil()` devolve (o valor de objeto descarta o que não é https). */
    public ?string $fotoUrl = 'https://pps.whatsapp.net/v/foto-de-teste.jpg';
    public string $tokenConcedido = 'token-falso-de-teste';
    public DadosDoNumero $numero;
    /** @var array<string, array{midia: MidiaNaMeta, bytes: string}> */
    public array $midias = [];

    /** @var list<ModeloNaMeta> O que a "conta na Meta" tem; `listarModelos` devolve isto. */
    public array $modelosNaMeta = [];

    /** @var list<PedidoDeModelo> */
    public array $modelosCriados = [];

    /** @var list<array{metaId: string, pedido: PedidoDeModelo}> */
    public array $modelosEditados = [];

    /** @var list<array{metaId: string, nome: string}> */
    public array $modelosExcluidos = [];

    /** @var list<array{destino: string, nome: string, idioma: string, valores: list<string>}> */
    public array $modelosEnviados = [];

    /** @var list<string> */
    public array $bloqueados = [];

    /** Roda depois de a Meta "aceitar" o modelo: o teste provoca ali a falha da gravação local. */
    public ?\Closure $depoisDeEnviarModelo = null;

    private int $sequencia = 0;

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

    public function listarModelos(AcessoAMeta $acesso): array
    {
        $this->registrar('listarModelos', $acesso->phoneNumberId);

        return $this->modelosNaMeta;
    }

    public function criarModelo(AcessoAMeta $acesso, PedidoDeModelo $pedido): ModeloCriadoNaMeta
    {
        $this->registrar('criarModelo', $acesso->phoneNumberId);
        $this->modelosCriados[] = $pedido;

        return new ModeloCriadoNaMeta('9000' . ++$this->sequencia, 'PENDING');
    }

    public function editarModelo(AcessoAMeta $acesso, string $metaId, PedidoDeModelo $pedido): void
    {
        $this->registrar('editarModelo', $acesso->phoneNumberId);
        $this->modelosEditados[] = ['metaId' => $metaId, 'pedido' => $pedido];
    }

    public function excluirModelo(AcessoAMeta $acesso, string $metaId, string $nome): void
    {
        $this->registrar('excluirModelo', $acesso->phoneNumberId);
        $this->modelosExcluidos[] = ['metaId' => $metaId, 'nome' => $nome];
    }

    public function enviarModelo(AcessoAMeta $acesso, DestinoNaMeta $destino, string $nome, string $idioma, array $valores): string
    {
        $this->registrar('enviarModelo', $acesso->phoneNumberId);
        $this->modelosEnviados[] = ['destino' => $destino->identificador(), 'nome' => $nome, 'idioma' => $idioma, 'valores' => $valores];
        if (null !== $this->depoisDeEnviarModelo) {
            ($this->depoisDeEnviarModelo)();
        }

        return 'wamid.falso.' . ++$this->sequencia;
    }

    public function bloquearUsuario(AcessoAMeta $acesso, DestinoNaMeta $destino): void
    {
        $this->registrar('bloquearUsuario', $acesso->phoneNumberId);
        $this->bloqueados[] = $destino->identificador();
    }

    public function desbloquearUsuario(AcessoAMeta $acesso, DestinoNaMeta $destino): void
    {
        $this->registrar('desbloquearUsuario', $acesso->phoneNumberId);
        $this->bloqueados = array_values(array_diff($this->bloqueados, [$destino->identificador()]));
    }

    public function pedirNomeExibido(AcessoAMeta $acesso, string $nome): void
    {
        $this->registrar('pedirNomeExibido', $acesso->phoneNumberId);
        $this->nomesPedidos[] = $nome;
    }

    public function trocarFotoDoPerfil(AcessoAMeta $acesso, string $caminho, string $mime): void
    {
        $this->registrar('trocarFotoDoPerfil', $acesso->phoneNumberId);
        $bytes = file_get_contents($caminho);
        if (false === $bytes || '' === $bytes) {
            throw new \RuntimeException('O falso recebeu um caminho sem a imagem.');
        }
        $this->fotosEnviadas[] = ['mime' => $mime, 'bytes' => \strlen($bytes)];
    }

    public function lerPerfil(AcessoAMeta $acesso): PerfilComercial
    {
        $this->registrar('lerPerfil', $acesso->phoneNumberId);

        return new PerfilComercial($this->fotoUrl);
    }

    private function registrar(string $metodo, ?string $phoneNumberId): void
    {
        if (null !== $this->falha) {
            throw $this->falha;
        }
        if (isset($this->falhaEm[$metodo])) {
            throw $this->falhaEm[$metodo];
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
