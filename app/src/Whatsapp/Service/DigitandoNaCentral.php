<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;

/**
 * "{quem} digitando…" dos colegas na central (desenho 22: F18 na lista, F52 no cabeçalho, F74 na emissão; spec §4.7,
 * E21, decisão A6). A Meta não entrega o "digitando" do cliente: aqui é só de colega do escritório.
 *
 * Presença passageira, fora do banco: uma entrada de cache por escritório com o que cada pessoa digita, cada marca
 * valendo {@see self::VALIDADE_EM_SEGUNDOS} segundos. Ninguém vê o próprio "digitando".
 */
final readonly class DigitandoNaCentral
{
    public const VALIDADE_EM_SEGUNDOS = 10;

    public function __construct(
        private CacheItemPoolInterface $cache,
        private ClockInterface $relogio,
    ) {
    }

    /** A pessoa está digitando nesta conversa agora. */
    public function marcar(Tenant $tenant, int $conversaId, User $usuario): void
    {
        $item = $this->cache->getItem(self::chave($tenant));
        $agora = $this->relogio->now()->getTimestamp();
        $marcas = self::valendo($item->isHit() ? $item->get() : [], $agora);
        $marcas[$conversaId][(int) $usuario->getId()] = ['nome' => (string) $usuario->getFullName(), 'ate' => $agora + self::VALIDADE_EM_SEGUNDOS];
        $item->set($marcas);
        $item->expiresAfter(self::VALIDADE_EM_SEGUNDOS);
        $this->cache->save($item);
    }

    /**
     * Quem está digitando em cada conversa, sem a própria pessoa: o nome do colega que digitou por último.
     *
     * @return array<int, string> id da conversa => nome
     */
    public function porConversa(Tenant $tenant, User $eu): array
    {
        $item = $this->cache->getItem(self::chave($tenant));
        $marcas = self::valendo($item->isHit() ? $item->get() : [], $this->relogio->now()->getTimestamp());
        $nomes = [];
        foreach ($marcas as $conversaId => $pessoas) {
            unset($pessoas[(int) $eu->getId()]);
            uasort($pessoas, static fn (array $a, array $b): int => $b['ate'] <=> $a['ate']);
            $primeira = reset($pessoas);
            if (false !== $primeira) {
                $nomes[$conversaId] = $primeira['nome'];
            }
        }

        return $nomes;
    }

    private static function chave(Tenant $tenant): string
    {
        return 'whatsapp_digitando_' . $tenant->getId();
    }

    /**
     * As marcas que ainda valem; o resto (vencido ou de formato estranho) sai.
     *
     * @return array<int, array<int, array{nome: string, ate: int}>>
     */
    private static function valendo(mixed $marcas, int $agora): array
    {
        $validas = [];
        foreach (\is_array($marcas) ? $marcas : [] as $conversaId => $pessoas) {
            foreach (\is_array($pessoas) ? $pessoas : [] as $usuarioId => $marca) {
                if (\is_array($marca) && \is_string($marca['nome'] ?? null) && \is_int($marca['ate'] ?? null) && $marca['ate'] > $agora) {
                    $validas[(int) $conversaId][(int) $usuarioId] = ['nome' => $marca['nome'], 'ate' => $marca['ate']];
                }
            }
        }

        return $validas;
    }
}
