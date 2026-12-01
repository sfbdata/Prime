<?php

declare(strict_types=1);

namespace App\Indicacao\UseCase;

use App\Entity\Auth\User;
use App\Indicacao\DTO\TextoDoConviteOutput;
use App\Indicacao\Service\GuardaDoMaster;
use App\Indicacao\Service\TextoDoConvite;
use App\Master\Entity\ConfiguracaoGlobal;
use App\Master\Repository\ConfiguracaoGlobalRepository;
use App\Shared\Audit\EscopoDeAuditoriaDePlataforma;
use Psr\Clock\ClockInterface;

/**
 * O Master troca o corpo fixo do e-mail de convite "Convidar Amigos" (decisão do Samuel, 01/12/2026). Quem convida
 * continua sem texto livre. Vazio, ou igual ao padrão, volta ao padrão do catálogo (a chave sai do JSON). O nome de
 * quem indica entra no lugar de `{nome}`; o botão e o link entram sozinhos. A troca vai para a Trilha de Auditoria.
 */
final class AlterarTextoDoConviteUseCase
{
    public const LONGO_DEMAIS = 'O texto do convite passa de %d caracteres.';

    public function __construct(
        private readonly ConfiguracaoGlobalRepository $configuracoes,
        private readonly EscopoDeAuditoriaDePlataforma $escopoDePlataforma,
        private readonly ClockInterface $relogio,
        private readonly TextoDoConvite $texto,
    ) {
    }

    public function executar(string $texto, User $master): TextoDoConviteOutput
    {
        GuardaDoMaster::exigir($master);
        $limpo = TextoDoConvite::normalizar($texto);
        if (mb_strlen($limpo) > TextoDoConvite::LIMITE) {
            throw new \InvalidArgumentException(sprintf(self::LONGO_DEMAIS, TextoDoConvite::LIMITE));
        }
        $gravar = $limpo === '' || $limpo === TextoDoConvite::normalizar($this->texto->padrao()) ? null : $limpo;
        $agora = $this->relogio->now();
        $this->escopoDePlataforma->executar(function () use ($gravar, $master, $agora): void {
            $linha = $this->configuracoes->buscarUnica() ?? new ConfiguracaoGlobal();
            $linha->definirTextoDoConvite($gravar, $master, $agora);
            $this->configuracoes->salvar($linha, flush: true);
        });

        return $this->consultar();
    }

    public function consultar(): TextoDoConviteOutput
    {
        $personalizado = $this->texto->personalizado();
        $padrao = $this->texto->padrao();

        return new TextoDoConviteOutput($personalizado ?? $padrao, $padrao, $personalizado !== null, TextoDoConvite::LIMITE);
    }
}
