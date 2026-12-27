<?php

declare(strict_types=1);

namespace App\Djen\Service;

use App\Djen\Entity\OabMonitorada;
use App\Djen\Repository\OabMonitoradaRepository;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;

/**
 * Quando a janela "Cadastre a sua OAB no Push Processual" aparece (decisão A38, pedido do Farlei de 26/12/2026): para
 * quem entrou num escritório que ainda não monitora nenhuma OAB (nenhuma ativa), ou cuja OAB do perfil não está entre
 * as monitoradas do escritório. Quem não tem OAB no perfil (secretaria, estagiário) só vê a janela quando o
 * escritório não monitora nenhuma. A condição do menu (produto, módulo e permissão) e o "Agora não" ficam fora daqui:
 * o primeiro é da extensão Twig, o segundo é do navegador (uma vez por dia).
 */
final class JanelaDaOabMonitorada
{
    public function __construct(
        private readonly OabMonitoradaRepository $oabs,
    ) {
    }

    /**
     * Null quando a janela não aparece; senão, a OAB do perfil que falta no monitoramento (ou null nos dois campos,
     * quando o perfil não tem OAB).
     *
     * @return array{numero: ?string, uf: ?string}|null
     */
    public function pedido(User $usuario, Tenant $tenant): ?array
    {
        $ativas = $this->oabs->listarAtivasDoTenant($tenant);
        $doPerfil = $this->oabDoPerfil($usuario);

        if ($ativas === []) {
            return $doPerfil ?? ['numero' => null, 'uf' => null];
        }
        if ($doPerfil === null || $this->monitorada($doPerfil, $ativas)) {
            return null;
        }

        return $doPerfil;
    }

    /** @return array{numero: string, uf: string}|null */
    private function oabDoPerfil(User $usuario): ?array
    {
        $numero = self::numero((string) $usuario->getOabNumero());
        $uf = strtoupper(trim((string) $usuario->getOabUf()));

        return $numero !== '' && $uf !== '' ? ['numero' => $numero, 'uf' => $uf] : null;
    }

    /**
     * @param array{numero: string, uf: string} $oab
     * @param OabMonitorada[]                   $ativas
     */
    private function monitorada(array $oab, array $ativas): bool
    {
        foreach ($ativas as $ativa) {
            if (self::numero($ativa->getNumero()) === $oab['numero'] && strtoupper($ativa->getUf()) === $oab['uf']) {
                return true;
            }
        }

        return false;
    }

    /** Só os dígitos, sem zeros à esquerda: "012.345" e "12345" são a mesma inscrição. */
    private static function numero(string $numero): string
    {
        return ltrim(preg_replace('/\D+/', '', $numero) ?? '', '0');
    }
}
