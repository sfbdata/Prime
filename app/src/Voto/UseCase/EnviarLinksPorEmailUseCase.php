<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Voto\DTO\ResultadoDoEnvioDeLinks;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Enum\EstadoDaAssembleia;
use App\Voto\Enum\MotivoDaFalhaDoEnvio;
use App\Voto\Exception\AssembleiaNaoEncontradaException;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Repository\AssembleiaRepository;
use App\Voto\Repository\UnidadeDaAssembleiaRepository;
use App\Voto\Service\HistoricoDoEnvioDeLinks;
use App\Voto\Service\LinkDaUnidadeMailer;
use Symfony\Component\Mime\Exception\RfcComplianceException;

/**
 * "Reenviar" o link de UMA unidade apta, na hora e com resposta na tela (spec voto-assembleia-condominio, seção 1.6),
 * mesmo que ela já tenha recebido. Só depois de publicada. O envio a todas as unidades virou fila
 * ({@see EnfileirarEnvioDosLinksUseCase} e {@see EnviarLinkDaUnidadeUseCase}): não há mais lote de 25 na requisição.
 *
 * Envio aceito marca a unidade, só se ela ainda tem a semente e o endereço usados no e-mail (link novo ou e-mail corrigido no meio não é marcado), e é gravado na hora; a falha do transporte ou o endereço recusado pela RFC só conta (a
 * unidade segue como estava). Cada tentativa vai para o histórico (`audit_log`), com o modo `reenvio`. Devolve o "faltam N".
 */
final class EnviarLinksPorEmailUseCase
{
    public function __construct(
        private readonly AssembleiaRepository $assembleias,
        private readonly UnidadeDaAssembleiaRepository $unidades,
        private readonly LinkDaUnidadeMailer $mailer,
        private readonly HistoricoDoEnvioDeLinks $historico,
    ) {
    }

    public function executar(Tenant $tenant, int $assembleiaId, int $unidadeId, ?User $ator = null): ResultadoDoEnvioDeLinks
    {
        $assembleia = $this->assembleias->buscarDoEscritorio($assembleiaId, $tenant)
            ?? throw new AssembleiaNaoEncontradaException();
        if (EstadoDaAssembleia::Publicada !== $assembleia->getEstado()) {
            throw new OperacaoInvalidaNaAssembleiaException('Publique a assembleia antes de enviar os links.');
        }
        $enviou = $this->enviar($this->unidadeParaReenvio($assembleia, $unidadeId), $ator, $tenant);

        return new ResultadoDoEnvioDeLinks($enviou ? 1 : 0, $enviou ? 0 : 1, $this->unidades->contarParaEnvioDoLink($assembleia));
    }

    private function enviar(UnidadeDaAssembleia $unidade, ?User $ator, Tenant $tenant): bool
    {
        $semente = $unidade->getSemente();
        $email = $unidade->getEmail();
        try {
            $this->mailer->enviar($unidade);
        } catch (RfcComplianceException $falha) {
            // Endereço fora da RFC (Mime\Address): recusado, não adianta tentar de novo.
            return $this->registrarFalha($unidade, HistoricoDoEnvioDeLinks::RECUSADO, $ator, $falha);
        } catch (\InvalidArgumentException|\RuntimeException $falha) {
            // O transporte recusou, ou outro erro de argumento: falha (a unidade segue como estava).
            return $this->registrarFalha($unidade, HistoricoDoEnvioDeLinks::FALHOU, $ator, $falha);
        }
        // A marca só pega com a semente e o endereço usados: "Gerar novo link" ou e-mail corrigido no meio não é marcado como enviado.
        $marcou = $this->unidades->marcarEnvioDoLink((int) $unidade->getId(), (int) $tenant->getId(), $semente, $email, new \DateTimeImmutable(), soSeNaoEnviada: false);
        $this->historico->registrar($unidade, HistoricoDoEnvioDeLinks::MODO_REENVIO, $marcou ? HistoricoDoEnvioDeLinks::ENVIADO : HistoricoDoEnvioDeLinks::IGNORADA, $ator);
        $this->unidades->salvar($unidade, flush: true);

        return true;
    }

    private function registrarFalha(UnidadeDaAssembleia $unidade, string $resultado, ?User $ator, \Throwable $falha): bool
    {
        $this->historico->registrar($unidade, HistoricoDoEnvioDeLinks::MODO_REENVIO, $resultado, $ator, MotivoDaFalhaDoEnvio::de($falha));
        $this->unidades->salvar($unidade, flush: true);

        return false;
    }

    private function unidadeParaReenvio(Assembleia $assembleia, int $unidadeId): UnidadeDaAssembleia
    {
        $unidade = $this->unidades->buscarDaAssembleia($unidadeId, $assembleia) ?? throw new AssembleiaNaoEncontradaException();
        if (!$unidade->isApta()) {
            throw new OperacaoInvalidaNaAssembleiaException('Unidade inapta não vota e não recebe o link.');
        }
        if (null === $unidade->getEmail() || '' === $unidade->getEmail()) {
            throw new OperacaoInvalidaNaAssembleiaException('Esta unidade não tem e-mail.');
        }

        return $unidade;
    }
}
