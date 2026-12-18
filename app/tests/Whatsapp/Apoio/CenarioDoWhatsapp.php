<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Apoio;

use App\Entity\Tenant\Tenant;
use App\Tests\Factory\Tenant\TenantFactory;
use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Enum\OrigemDaConexao;
use App\Whatsapp\Service\CofreDoWhatsapp;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Escritórios com o número do WhatsApp conectado, para os testes do recebimento.
 */
trait CenarioDoWhatsapp
{
    protected static function cofreDeTeste(): CofreDoWhatsapp
    {
        return new CofreDoWhatsapp(str_repeat('ab', 32));
    }

    /** @return array{Tenant, ConexaoWhatsapp} */
    protected function escritorioConectado(string $phoneNumberId, string $wabaId): array
    {
        $tenant = TenantFactory::createOne()->_real();
        $conexao = new ConexaoWhatsapp($tenant, OrigemDaConexao::Manual, null, null);
        $blob = self::cofreDeTeste()->cifrar('token-de-teste', (int) $tenant->getId(), $phoneNumberId);
        $conexao->concluir('+556130000000', $phoneNumberId, $wabaId, $blob, CofreDoWhatsapp::VERSAO, 'Escritório');
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->persist($conexao);
        $em->flush();

        return [$tenant, $conexao];
    }
}
