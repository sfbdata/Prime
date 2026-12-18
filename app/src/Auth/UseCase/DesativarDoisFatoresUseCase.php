<?php

declare(strict_types=1);

namespace App\Auth\UseCase;

use App\Auth\DoisFatores\AvisoDeSeguranca;
use App\Auth\DoisFatores\CodigoRecusado;
use App\Auth\DoisFatores\ConferenciaDoCodigo;
use App\Auth\DoisFatores\ForaDeOrdem;
use App\Auth\DoisFatores\MudancaComCorteDeSessoes;
use App\Auth\DoisFatores\TentativasDemais;
use App\Auth\DoisFatores\TrilhaDosDoisFatores;
use App\Entity\Auth\User;

/**
 * História: nas Configurações, a pessoa logada desativa a verificação (troca de aparelho, por exemplo). Pede o código
 * atual do aplicativo ou, para quem está sem o celular, um código de recuperação: senha vazada (ou sessão esquecida
 * aberta) não desliga a proteção.
 *
 * Fluxo, numa transação com a linha travada: confere que a verificação está ativa, que ainda há tentativa livre e o
 * código (o mesmo limitador da entrada; o errado gasta tentativa); apaga segredo, passo e códigos; registra na
 * trilha. Pós-condições: as outras sessões e as séries de "Manter conectado" caem; a pessoa recebe o aviso por e-mail.
 * Código errado não muda nada.
 */
final class DesativarDoisFatoresUseCase
{
    public function __construct(
        private readonly MudancaComCorteDeSessoes $mudanca,
        private readonly ConferenciaDoCodigo $conferencia,
        private readonly TrilhaDosDoisFatores $trilha,
        private readonly AvisoDeSeguranca $aviso,
    ) {
    }

    /**
     * @return \DateTimeImmutable o instante do corte das outras sessões
     *
     * @throws ForaDeOrdem      sem a verificação ativa
     * @throws TentativasDemais
     * @throws CodigoRecusado
     */
    public function executar(User $usuario, string $codigo, bool $porRecuperacao = false): \DateTimeImmutable
    {
        [, $corte] = $this->mudanca->aplicar($usuario, function (User $u) use ($codigo, $porRecuperacao): void {
            if (!$u->temDoisFatores()) {
                throw new ForaDeOrdem(ForaDeOrdem::NAO_ATIVA);
            }
            $this->conferencia->exigirTentativaLivre($u);
            if (!$this->conferencia->conferir($u, $codigo, $porRecuperacao)) {
                throw new CodigoRecusado();
            }
            $forma = $u->getFormaDaSegundaEtapa()->value;
            $u->desligarDoisFatores();
            $this->trilha->registrar(TrilhaDosDoisFatores::DESATIVOU, $u, ['codigo' => $porRecuperacao ? 'recuperacao' : $forma, 'forma' => $forma]);
        });
        $this->aviso->enviar($usuario, AvisoDeSeguranca::DESATIVADA);

        return $corte;
    }
}
