<?php

declare(strict_types=1);

namespace App\Ponto\Validacao;

use App\Shared\Validacao\TipoDeArquivoConferido;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\Sequentially;

/**
 * Regra única do anexo de justificativa de ponto — tipos e tamanho.
 *
 * Existe porque criação e edição divergiram: `JustificativaPontoType` validava com `Assert\File`
 * (10 MB, PDF/JPEG/PNG), enquanto a edição lia `$request->files->get('anexo')` cru e mandava direto
 * para o storage, sem limite de tamanho nem de tipo. Qualquer arquivo entrava pela porta da edição.
 *
 * Com a regra num lugar só, as duas portas não têm como divergir de novo.
 */
final class RestricoesAnexoJustificativa
{
    /**
     * O limite é declarado APENAS nesta forma. Uma constante em bytes conviveria mal com ela: o
     * `File` do Symfony trata o sufixo `M` como 1000*1000 (10.000.000), não 1024*1024
     * (10.485.760) — duas "mesmas" regras com 485.760 bytes de diferença. Quem precisar do valor
     * numérico deve derivá-lo daqui, não redeclará-lo.
     */
    public const MAX_LEGIVEL = '10M';

    /** @var string[] */
    public const MIMES_PERMITIDOS = ['application/pdf', 'image/jpeg', 'image/png'];

    public const MENSAGEM_TAMANHO = 'O arquivo não pode exceder 10 MB.';

    public const MENSAGEM_TIPO = 'Somente PDF, JPEG ou PNG são aceitos.';

    /** @var array<string, string> texto da constante MENSAGEM_* => chave no catálogo `ponto_servidor` */
    public const CHAVE_DO_TEXTO = [
        self::MENSAGEM_TAMANHO => 'ponto_servidor.recusa.anexo.tamanho',
        self::MENSAGEM_TIPO => 'ponto_servidor.recusa.anexo.tipo',
    ];

    /**
     * A chave no catálogo de uma das duas mensagens desta regra (a que a validação do anexo devolve); null para
     * qualquer outro texto, que quem chama mostra como veio.
     */
    public static function chaveDe(string $texto): ?string
    {
        return self::CHAVE_DO_TEXTO[$texto] ?? null;
    }

    /**
     * Tamanho primeiro (`Assert\File`), depois o tipo conferido pelo conteúdo ({@see TipoDeArquivoConferido}): o PDF
     * com bytes antes do `%PDF-` o finfo lê como `application/octet-stream`, e a justificativa legítima era recusada.
     */
    public static function constraint(): Sequentially
    {
        return new Sequentially([
            new File(
                maxSize: self::MAX_LEGIVEL,
                maxSizeMessage: self::MENSAGEM_TAMANHO,
            ),
            new TipoDeArquivoConferido(
                tipos: self::MIMES_PERMITIDOS,
                mensagem: self::MENSAGEM_TIPO,
            ),
        ]);
    }
}
