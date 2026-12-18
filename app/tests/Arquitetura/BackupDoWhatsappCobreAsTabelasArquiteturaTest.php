<?php

declare(strict_types=1);

namespace App\Tests\Arquitetura;

use App\Backup\Coletor\ColetorDoWhatsapp;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Toda tabela `whatsapp_*` passa pelo coletor de backup (spec whatsapp-api-oficial-1812, §8: "cada PR com tabela
 * atualiza o coletor de backup"). Quem cria uma tabela nova do WhatsApp precisa decidir: entra no backup
 * ({@see ColetorDoWhatsapp::TABELAS_NO_BACKUP}, e o coletor passa a levá-la) ou fica fora com o motivo escrito
 * ({@see ColetorDoWhatsapp::TABELAS_FORA_DO_BACKUP}). Confere o banco migrado e o mapeamento das entidades.
 */
#[CoversNothing]
final class BackupDoWhatsappCobreAsTabelasArquiteturaTest extends KernelTestCase
{
    #[TestDox('Toda tabela whatsapp_* do banco e do mapeamento está no backup ou fora dele com motivo')]
    public function testTodaTabelaDoWhatsappEstaDecidida(): void
    {
        $decididas = array_merge(ColetorDoWhatsapp::TABELAS_NO_BACKUP, array_keys(ColetorDoWhatsapp::TABELAS_FORA_DO_BACKUP));
        $semDecisao = array_values(array_diff($this->tabelasDoWhatsapp(), $decididas));

        self::assertSame(
            [],
            $semDecisao,
            'Tabela(s) do WhatsApp sem decisão de backup: ' . implode(', ', $semDecisao)
            . '. Leve-a no ColetorDoWhatsapp (TABELAS_NO_BACKUP) ou ponha em TABELAS_FORA_DO_BACKUP com o motivo.',
        );
    }

    #[TestDox('As listas do coletor só citam tabelas que existem, sem repetir e sem motivo vazio')]
    public function testListasSemTabelaVelha(): void
    {
        $existentes = $this->tabelasDoWhatsapp();
        $decididas = array_merge(ColetorDoWhatsapp::TABELAS_NO_BACKUP, array_keys(ColetorDoWhatsapp::TABELAS_FORA_DO_BACKUP));

        self::assertSame([], array_values(array_diff($decididas, $existentes)), 'Tabela citada no ColetorDoWhatsapp que não existe mais.');
        self::assertSame($decididas, array_values(array_unique($decididas)), 'Tabela nas duas listas do ColetorDoWhatsapp.');
        foreach (ColetorDoWhatsapp::TABELAS_FORA_DO_BACKUP as $tabela => $motivo) {
            self::assertNotSame('', trim($motivo), 'Motivo vazio para ' . $tabela);
        }
    }

    /** @return list<string> as tabelas `whatsapp_*` do banco de teste (migrado) somadas às do mapeamento */
    private function tabelasDoWhatsapp(): array
    {
        self::bootKernel();
        $conexao = static::getContainer()->get(Connection::class);
        /** @var list<string> $doBanco */
        $doBanco = $conexao->fetchFirstColumn(
            "SELECT table_name FROM information_schema.tables WHERE table_schema = 'public' AND table_name LIKE 'whatsapp\\_%' AND table_type = 'BASE TABLE'",
        );
        $doMapeamento = [];
        foreach (static::getContainer()->get(EntityManagerInterface::class)->getMetadataFactory()->getAllMetadata() as $metadados) {
            if (str_starts_with($metadados->getTableName(), 'whatsapp_')) {
                $doMapeamento[] = $metadados->getTableName();
            }
        }
        self::assertNotSame([], $doBanco, 'O banco de teste não tem as tabelas do WhatsApp: rode as migrations.');

        $todas = array_values(array_unique(array_merge($doBanco, $doMapeamento)));
        sort($todas);

        return $todas;
    }
}
