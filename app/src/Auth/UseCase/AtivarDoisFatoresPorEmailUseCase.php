<?php

declare(strict_types=1);

namespace App\Auth\UseCase;

use App\Auth\DoisFatores\AvisoDeSeguranca;
use App\Auth\DoisFatores\CodigoRecusado;
use App\Auth\DoisFatores\CodigosDeRecuperacao;
use App\Auth\DoisFatores\ConferenciaDoCodigo;
use App\Auth\DoisFatores\ForaDeOrdem;
use App\Auth\DoisFatores\MudancaComCorteDeSessoes;
use App\Auth\DoisFatores\TentativasDemais;
use App\Auth\DoisFatores\TrilhaDosDoisFatores;
use App\Auth\DTO\CodigosDeRecuperacaoOutput;
use App\Auth\Enum\FormaDaSegundaEtapa;
use App\Entity\Auth\User;
use App\Master\Service\RegraDosMasters;
use Psr\Clock\ClockInterface;

/**
 * História: nas Configurações, a pessoa escolhe "Código por e-mail", recebe um código no e-mail da conta e o digita.
 * Certo, a verificação liga nessa forma e a janela mostra os oito códigos de recuperação, uma vez só. Sem provar que
 * recebe o e-mail, não ativa (spec entrada-google-apple-codigo-por-email, "O que a pessoa vê").
 *
 * Fluxo, numa transação com a linha travada: recusa o Master (só aplicativo) e quem já tem a verificação ativa;
 * confere que há tentativa livre e o código da ativação (o errado gasta tentativa do limitador de sempre); gera os
 * códigos (o banco guarda só os resumos); liga na forma e-mail; registra na trilha. Pós-condições: as outras sessões e
 * todas as séries de "Manter conectado" caem; a pessoa recebe o aviso por e-mail.
 */
final class AtivarDoisFatoresPorEmailUseCase
{
    public function __construct(
        private readonly MudancaComCorteDeSessoes $mudanca,
        private readonly ConferenciaDoCodigo $conferencia,
        private readonly CodigosDeRecuperacao $codigos,
        private readonly TrilhaDosDoisFatores $trilha,
        private readonly AvisoDeSeguranca $aviso,
        private readonly RegraDosMasters $regraDosMasters,
        private readonly ClockInterface $relogio,
    ) {
    }

    /**
     * @throws ForaDeOrdem      já ativa, ou o Master
     * @throws TentativasDemais
     * @throws CodigoRecusado   código errado, vencido ou de outra finalidade
     */
    public function executar(User $usuario, string $codigo): CodigosDeRecuperacaoOutput
    {
        [$visiveis, $corte] = $this->mudanca->aplicar($usuario, fn (User $u): array => $this->ativar($u, $codigo));
        $this->aviso->enviar($usuario, AvisoDeSeguranca::ATIVADA);

        return new CodigosDeRecuperacaoOutput($visiveis, $corte);
    }

    /** @return list<string> os códigos visíveis */
    private function ativar(User $usuario, string $codigo): array
    {
        if ($this->regraDosMasters->ehMaster($usuario)) {
            throw new ForaDeOrdem(ForaDeOrdem::SO_APLICATIVO);
        }
        if ($usuario->temDoisFatores()) {
            throw new ForaDeOrdem(ForaDeOrdem::JA_ATIVA);
        }
        $this->conferencia->exigirTentativaLivre($usuario);
        if (!$this->conferencia->conferirAtivacaoPorEmail($usuario, $codigo)) {
            throw new CodigoRecusado();
        }

        $novos = $this->codigos->gerar($usuario);
        $usuario->ativarDoisFatoresPorEmail($novos['resumos'], MudancaComCorteDeSessoes::emSegundosInteiros($this->relogio->now()));
        $this->trilha->registrar(TrilhaDosDoisFatores::ATIVOU, $usuario, ['forma' => FormaDaSegundaEtapa::Email->value]);

        return $novos['visiveis'];
    }
}
