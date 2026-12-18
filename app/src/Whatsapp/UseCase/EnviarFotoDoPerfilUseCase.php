<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Shared\Armazenamento\AreaTemporariaPrivada;
use App\Whatsapp\DTO\EnviarFotoDoPerfilInput;
use App\Whatsapp\Exception\ConexaoNaoPermiteAAcao;
use App\Whatsapp\Exception\MetaNaoConcluiuOPedido;
use App\Whatsapp\Exception\PedidoDaConexaoInvalido;
use App\Whatsapp\Exception\SoOPrimarioConfiguraOWhatsapp;
use App\Whatsapp\Exception\WhatsappNaoConfiguradoNoServidor;
use App\Whatsapp\Meta\ClienteDaMeta;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use App\Whatsapp\Service\PassosDaConexaoNaMeta;
use App\Whatsapp\Service\PrimarioNaConexaoDoWhatsapp;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Troca a foto do perfil do WhatsApp (aba Conexão; decisão A20 da spec whatsapp-api-oficial-1812): a foto mora só na
 * Meta. A imagem passa por uma área temporária privada, sobe à Meta e a área é apagada no `finally`; nada vai para o
 * banco nem para o armazenamento de arquivos. O tipo é conferido pelo conteúdo, não pelo nome nem pelo cabeçalho.
 */
final class EnviarFotoDoPerfilUseCase
{
    public const LIMITE_EM_BYTES = 5 * 1024 * 1024;

    /** O tipo pelo conteúdo => a extensão do temporário. */
    private const TIPOS = ['image/jpeg' => 'jpg', 'image/png' => 'png'];

    public function __construct(
        private readonly PrimarioNaConexaoDoWhatsapp $primario,
        private readonly ConexaoWhatsappRepository $conexoes,
        private readonly ClienteDaMeta $meta,
        private readonly PassosDaConexaoNaMeta $passos,
    ) {
    }

    /**
     * @throws SoOPrimarioConfiguraOWhatsapp
     * @throws PedidoDaConexaoInvalido
     * @throws ConexaoNaoPermiteAAcao
     * @throws WhatsappNaoConfiguradoNoServidor
     * @throws MetaNaoConcluiuOPedido
     */
    public function executar(EnviarFotoDoPerfilInput $input): void
    {
        $this->primario->exigir($input->usuario, $input->tenant);
        $mime = self::tipoDaImagem($input->arquivo);
        $conexao = $this->conexoes->doEscritorio($input->tenant) ?? throw new ConexaoNaoPermiteAAcao('whatsapp.conexao.recusa.nao_conectada');
        $acesso = $this->passos->acessoDaConectada($conexao);

        $area = AreaTemporariaPrivada::criar('whatsappfoto');
        try {
            $caminho = $area->gravar((string) $input->arquivo?->getContent(), self::TIPOS[$mime]);
            $this->passos->naMeta('trocarFotoDoPerfil', fn () => $this->meta->trocarFotoDoPerfil($acesso, $caminho, $mime));
        } finally {
            $area->liberar();
        }
    }

    /**
     * JPEG ou PNG até 5 MB: o tipo pelo conteúdo (`getMimeType()` lê os bytes) e a imagem precisa abrir como esse tipo.
     *
     * @return 'image/jpeg'|'image/png'
     *
     * @throws PedidoDaConexaoInvalido
     */
    private static function tipoDaImagem(?UploadedFile $arquivo): string
    {
        if (null === $arquivo || !$arquivo->isValid()) {
            throw new PedidoDaConexaoInvalido('whatsapp.conexao.recusa.foto_ausente');
        }
        if ((int) $arquivo->getSize() > self::LIMITE_EM_BYTES) {
            throw new PedidoDaConexaoInvalido('whatsapp.conexao.recusa.foto_grande');
        }
        $mime = $arquivo->getMimeType();
        $imagem = @getimagesize($arquivo->getPathname());
        if (('image/jpeg' !== $mime && 'image/png' !== $mime) || false === $imagem || $imagem['mime'] !== $mime) {
            throw new PedidoDaConexaoInvalido('whatsapp.conexao.recusa.foto_formato');
        }

        return $mime;
    }
}
