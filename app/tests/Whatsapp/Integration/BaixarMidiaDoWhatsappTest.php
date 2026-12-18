<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Integration;

use App\Shared\Armazenamento\ArmazenamentoDeArquivos;
use App\Shared\Doctrine\Transacao\TransacaoComArquivoNovo;
use App\Tests\Whatsapp\Apoio\AvisoDaMeta;
use App\Tests\Whatsapp\Apoio\CenarioDoWhatsapp;
use App\Tests\Whatsapp\Falso\ClienteDaMetaFalso;
use App\Whatsapp\Armazenamento\ChavesDeWhatsapp;
use App\Whatsapp\Entity\AnexoDoWhatsapp;
use App\Whatsapp\Entity\EventoDaTrilhaDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Enum\SituacaoDoAnexo;
use App\Whatsapp\Message\ProcessarAvisoDaMeta;
use App\Whatsapp\MessageHandler\ProcessarAvisoDaMetaHandler;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use App\Whatsapp\UseCase\BaixarMidiaDoWhatsappUseCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * O worker baixa a mídia recebida e a guarda no armazenamento do escritório, com o tipo medido pelo conteúdo e o hash
 * conferido; o que não passa fica `falha` e vai para a trilha.
 */
#[CoversClass(BaixarMidiaDoWhatsappUseCase::class)]
final class BaixarMidiaDoWhatsappTest extends KernelTestCase
{
    use CenarioDoWhatsapp;

    private const PNG = "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89\x00\x00\x00\rIDATx\x9cc\xf8\xff\xff?\x00\x05\xfe\x02\xfe\xa7\x35\x81\x84\x00\x00\x00\x00IEND\xaeB`\x82";

    private EntityManagerInterface $em;
    private ClienteDaMetaFalso $meta;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->meta = new ClienteDaMetaFalso();
    }

    #[TestDox('Imagem de verdade: fica disponível, com o tipo e o tamanho medidos, na chave do escritório')]
    public function testGuardaAImagem(): void
    {
        $anexo = $this->anexoRecebido('MID-OK');
        $this->meta->prepararMidia('MID-OK', self::PNG, 'image/jpeg');

        $this->baixar()->executar((int) $anexo->getId());

        $anexo = $this->recarregar($anexo);
        self::assertSame(SituacaoDoAnexo::Disponivel, $anexo->getSituacao());
        self::assertSame('image/png', $anexo->getMime(), 'o tipo é o do conteúdo, não o que a Meta declarou');
        self::assertSame(\strlen(self::PNG), $anexo->getTamanhoBytes());
        self::assertSame(hash('sha256', self::PNG), $anexo->getSha256());
        $chave = ChavesDeWhatsapp::anexo($anexo);
        self::assertSame($anexo->getTenant()?->getId(), $chave->escopo->tenantIdOuNull());
        $armazenamento = static::getContainer()->get(ArmazenamentoDeArquivos::class);
        self::assertSame(self::PNG, $armazenamento->ler($chave));
        $armazenamento->excluir($chave);
    }

    #[TestDox('HTML disfarçado de imagem: recusado, anexo em falha e registro na trilha sem conteúdo')]
    public function testRecusaHtml(): void
    {
        $anexo = $this->anexoRecebido('MID-HTML');
        $this->meta->prepararMidia('MID-HTML', '<html><script>alert(1)</script></html>', 'image/jpeg');

        $this->baixar()->executar((int) $anexo->getId());

        self::assertSame(SituacaoDoAnexo::Falha, $this->recarregar($anexo)->getSituacao());
        $evento = $this->em->getRepository(EventoDaTrilhaDoWhatsapp::class)->findOneBy(['acao' => 'anexo_recusado']);
        self::assertSame(CategoriaDaTrilha::Geral, $evento?->getCategoria());
        self::assertSame('tipo_recusado', $evento?->getDados()['motivo'] ?? null);
        self::assertSame('text/html', $evento?->getDados()['tipo'] ?? null);
    }

    #[TestDox('Mídia que a Meta não tem mais: anexo em falha; e o pedido repetido não faz nada')]
    public function testMidiaInexistenteEPedidoRepetido(): void
    {
        $anexo = $this->anexoRecebido('MID-SUMIU');

        $this->baixar()->executar((int) $anexo->getId());
        $this->baixar()->executar((int) $anexo->getId());

        self::assertSame(SituacaoDoAnexo::Falha, $this->recarregar($anexo)->getSituacao());
        self::assertCount(1, $this->em->getRepository(EventoDaTrilhaDoWhatsapp::class)->findBy(['acao' => 'anexo_recusado']));
    }

    private function anexoRecebido(string $mediaId): AnexoDoWhatsapp
    {
        [$tenant] = $this->escritorioConectado('PN-' . $mediaId, 'WABA-' . $mediaId);
        static::getContainer()->get(ProcessarAvisoDaMetaHandler::class)(new ProcessarAvisoDaMeta(AvisoDaMeta::corpo([
            AvisoDaMeta::entrada('WABA-' . $mediaId, 'PN-' . $mediaId, [AvisoDaMeta::imagem('wamid.' . $mediaId, '5561999998888', $mediaId)]),
        ])));
        $anexo = $this->em->getRepository(AnexoDoWhatsapp::class)->findOneBy(['tenant' => $tenant]);
        self::assertNotNull($anexo);

        return $anexo;
    }

    private function recarregar(AnexoDoWhatsapp $anexo): AnexoDoWhatsapp
    {
        $this->em->clear();
        $recarregado = $this->em->find(AnexoDoWhatsapp::class, $anexo->getId());
        self::assertNotNull($recarregado);

        return $recarregado;
    }

    private function baixar(): BaixarMidiaDoWhatsappUseCase
    {
        $c = static::getContainer();

        return new BaixarMidiaDoWhatsappUseCase(
            $this->em,
            $c->get(ConexaoWhatsappRepository::class),
            self::cofreDeTeste(),
            $this->meta,
            $c->get(ArmazenamentoDeArquivos::class),
            $c->get(TransacaoComArquivoNovo::class),
            $c->get(TrilhaDoWhatsapp::class),
            new NullLogger(),
        );
    }
}
