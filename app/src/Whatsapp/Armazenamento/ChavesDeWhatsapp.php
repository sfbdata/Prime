<?php

declare(strict_types=1);

namespace App\Whatsapp\Armazenamento;

use App\Entity\Tenant\Tenant;
use App\Shared\Armazenamento\CategoriaDeArquivo;
use App\Shared\Armazenamento\ChaveDeArquivo;
use App\Shared\Armazenamento\EscopoDeArquivo;
use App\Shared\Armazenamento\NovoArquivo;
use App\Whatsapp\Entity\AnexoDoWhatsapp;
use App\Whatsapp\Entity\ContatoDoWhatsapp;

/**
 * As chaves dos arquivos recebidos pelo WhatsApp. O escopo sai da ENTIDADE (o anexo): a chave de um escritório nunca
 * é montada com o id de outro. Categoria ISOLADA por escritório em disco (`uploads/pastas/whatsapp/<tenantId>/`):
 * a purga leva o diretório inteiro.
 */
final class ChavesDeWhatsapp
{
    private function __construct()
    {
    }

    /** O arquivo de um anexo já guardado. */
    public static function anexo(AnexoDoWhatsapp $anexo): ChaveDeArquivo
    {
        $chave = $anexo->getChave() ?? throw new \LogicException('Anexo do WhatsApp ainda sem arquivo.');

        return new ChaveDeArquivo(self::escopoDe($anexo->getTenant()), CategoriaDeArquivo::WHATSAPP_ANEXO, $chave);
    }

    /** O arquivo novo de um anexo que o worker baixou da Meta: o nome é cunhado pelo storage (D8). */
    public static function novoAnexo(AnexoDoWhatsapp $anexo, string $extensao): NovoArquivo
    {
        return new NovoArquivo(self::escopoDe($anexo->getTenant()), CategoriaDeArquivo::WHATSAPP_ANEXO, $extensao);
    }

    /** A foto do contato escolhida pela equipe (F78, PR 2.4b): mesma categoria isolada, a purga leva junto. */
    public static function fotoDoContato(ContatoDoWhatsapp $contato): ?ChaveDeArquivo
    {
        $chave = $contato->getFotoChave();

        return null === $chave ? null : self::fotoPorNome($contato, $chave);
    }

    /** A foto anterior, pelo nome que o contato guardava antes da troca: sai depois do COMMIT. */
    public static function fotoPorNome(ContatoDoWhatsapp $contato, string $nome): ChaveDeArquivo
    {
        return new ChaveDeArquivo(self::escopoDe($contato->getTenant()), CategoriaDeArquivo::WHATSAPP_ANEXO, $nome);
    }

    /** O arquivo novo da foto do contato: o nome é cunhado pelo storage (D8). */
    public static function novaFotoDoContato(ContatoDoWhatsapp $contato, string $extensao): NovoArquivo
    {
        return new NovoArquivo(self::escopoDe($contato->getTenant()), CategoriaDeArquivo::WHATSAPP_ANEXO, $extensao);
    }

    private static function escopoDe(?Tenant $tenant): EscopoDeArquivo
    {
        return EscopoDeArquivo::deTenant((int) ($tenant ?? throw new \LogicException('Anexo do WhatsApp sem escritório.'))->getId());
    }
}
