<?php

declare(strict_types=1);

namespace App\Master\Service;

use App\Master\Repository\ConfiguracaoGlobalRepository;

/**
 * A tag do Google Ads configurada pelo Master (grupo "Google Ads" das configurações globais). ID em branco: nenhuma tag
 * em lugar nenhum. Rótulo em branco: tag sem medir conversão. Lido uma vez por instância (o serviço vive uma requisição).
 */
final class GoogleAds
{
    /** @var array{id: string, rotulo: string|null, send_to: string|null}|null|false false: ainda não lido */
    private array|null|false $lido = false;

    public function __construct(private readonly ConfiguracaoGlobalRepository $repositorio)
    {
    }

    /** @return array{id: string, rotulo: string|null, send_to: string|null}|null null quando o ID está vazio */
    public function configuracao(): ?array
    {
        if ($this->lido === false) {
            $valores = array_merge(CatalogoDeConfiguracoes::padroes(), $this->repositorio->atual()?->getValores() ?? []);
            $id = $valores[CatalogoDeConfiguracoes::CAMPO_GOOGLE_ADS_ID];
            $rotulo = $valores[CatalogoDeConfiguracoes::CAMPO_GOOGLE_ADS_ROTULO];
            $this->lido = $id === '' ? null : [
                'id' => $id,
                'rotulo' => $rotulo === '' ? null : $rotulo,
                'send_to' => $rotulo === '' ? null : $id . '/' . $rotulo,
            ];
        }

        return $this->lido;
    }

    /** O `send_to` da conversão do cadastro, ou null sem ID ou sem rótulo. */
    public function sendTo(): ?string
    {
        return $this->configuracao()['send_to'] ?? null;
    }
}
