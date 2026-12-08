<?php

declare(strict_types=1);

namespace App\Master\Twig;

use App\Entity\Auth\User;
use App\Master\Service\RegraDosMasters;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `pode_administrar_o_med()`: se quem está logado abre a central do Med (`/master/med`). Condicionava o item
 * "MASTER MED" do menu de cima (base.html.twig; desenho docs/design/master-med-07-12-26/21 - Master MED - VS 07.12.26.html,
 * L149), que saiu em 08/12/2026 a pedido do dono (M5.1); a função fica registrada, hoje sem uso em template. A regra é a mesma da guarda do PainelMasterMedController, num lugar só: `RegraDosMasters::podeAdministrarOMed`
 * (spec docs/specs/master-med-perfil-e-casca.md, MM3). Anônimo e usuário comum recebem false.
 */
final class MasterMedExtension extends AbstractExtension
{
    public function __construct(
        private readonly Security $security,
        private readonly RegraDosMasters $regraDosMasters,
    ) {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('pode_administrar_o_med', $this->podeAdministrarOMed(...))];
    }

    public function podeAdministrarOMed(): bool
    {
        $usuario = $this->security->getUser();

        return $usuario instanceof User && $this->regraDosMasters->podeAdministrarOMed($usuario);
    }
}
