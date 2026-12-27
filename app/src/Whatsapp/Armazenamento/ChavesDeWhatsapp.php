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
use App\Whatsapp\Entity\RegistroExportadoDoWhatsapp;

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

    /**
     * A planilha de contatos importada (3.1), guardada como prova do consentimento: o nome vai para
     * `whatsapp_consentimento.importacao_chave`. Recebe o escritório por fora porque, na hora da gravação, ainda não
     * existe a entidade dona: os registros de consentimento nascem depois, apontando para o arquivo. Mesma categoria
     * dos anexos, isolada por escritório (sai na purga).
     */
    public static function novaPlanilhaDeImportacao(Tenant $tenant): NovoArquivo
    {
        return new NovoArquivo(self::escopoDe($tenant), CategoriaDeArquivo::WHATSAPP_ANEXO, 'csv');
    }

    /** A planilha importada já guardada, pelo nome gravado em `whatsapp_consentimento.importacao_chave`. */
    public static function planilhaDeImportacao(Tenant $tenant, string $chave): ChaveDeArquivo
    {
        return new ChaveDeArquivo(self::escopoDe($tenant), CategoriaDeArquivo::WHATSAPP_ANEXO, $chave);
    }

    /** O PDF de uma conversa exportada (PR 2.6): mesma pasta do escritório no WhatsApp. */
    public static function registroExportado(RegistroExportadoDoWhatsapp $registro): ChaveDeArquivo
    {
        $chave = $registro->getArquivoChave();
        if ('' === $chave) {
            throw new \LogicException('Registro exportado do WhatsApp ainda sem arquivo.');
        }

        return new ChaveDeArquivo(self::escopoDe($registro->getTenant()), CategoriaDeArquivo::WHATSAPP_ANEXO, $chave);
    }

    /** O arquivo novo do PDF de uma conversa exportada: o nome é cunhado pelo storage (D8). */
    public static function novoRegistroExportado(RegistroExportadoDoWhatsapp $registro): NovoArquivo
    {
        return new NovoArquivo(self::escopoDe($registro->getTenant()), CategoriaDeArquivo::WHATSAPP_ANEXO, 'pdf');
    }

    private static function escopoDe(?Tenant $tenant): EscopoDeArquivo
    {
        return EscopoDeArquivo::deTenant((int) ($tenant ?? throw new \LogicException('Anexo do WhatsApp sem escritório.'))->getId());
    }
}
