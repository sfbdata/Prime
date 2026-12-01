<?php

declare(strict_types=1);

namespace App\Master\Twig;

use App\Master\Service\GoogleAds;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/** `google_ads()`: `{id, rotulo, send_to}` da tag do Google Ads, ou null com o ID vazio (só as páginas públicas do funil usam). */
final class GoogleAdsExtension extends AbstractExtension
{
    public function __construct(private readonly GoogleAds $googleAds)
    {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('google_ads', $this->googleAds->configuracao(...))];
    }
}
