<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Shared\Telefone\NormalizadorDeTelefone;
use App\Whatsapp\DTO\AlertaDoWhatsappOutput;
use App\Whatsapp\DTO\ModeloDeAlertaOutput;
use App\Whatsapp\Exception\AlertaRecusado;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use App\Whatsapp\Repository\ModeloDeAlertaRepository;
use App\Whatsapp\Service\PrimarioDoWhatsapp;
use App\Whatsapp\Service\PublicoDoAlerta;
use App\Whatsapp\Service\TextoDoAlerta;

/**
 * Abre a aba Alerta (F121, PR 5.2), só do primário (§5).
 *
 * 1. O número do golpista é opcional; informado, tem de ser um telefone (o normalizador do sistema) e entra no texto
 *    padrão já formatado. Número que não fecha: recusa, sem montar nada.
 * 2. O texto padrão leva o nome do escritório e o número conectado; a prévia troca as variáveis pelo cliente de exemplo.
 * 3. Junta os modelos salvos e o público (elegíveis, fora por motivo, limite).
 */
final readonly class ObterAlertaDoWhatsappUseCase
{
    public function __construct(
        private PrimarioDoWhatsapp $primario,
        private ConexaoWhatsappRepository $conexoes,
        private ModeloDeAlertaRepository $modelos,
        private PublicoDoAlerta $publico,
        private NormalizadorDeTelefone $normalizador,
    ) {
    }

    public function executar(User $usuario, Tenant $tenant, ?string $numeroDoGolpista = null): AlertaDoWhatsappOutput
    {
        if (!$this->primario->ehPrimario($usuario, $tenant)) {
            throw AlertaRecusado::soPrimario();
        }
        $golpista = $this->numero($numeroDoGolpista);

        $numeroOficial = $this->conexoes->doEscritorio($tenant)?->getNumeroE164();
        $padrao = TextoDoAlerta::padrao(
            (string) $tenant->getName(),
            $this->numeroOficial($numeroOficial),
            $golpista,
        );

        return new AlertaDoWhatsappOutput(
            $padrao,
            TextoDoAlerta::previa($padrao),
            $golpista,
            array_map(ModeloDeAlertaOutput::de(...), $this->modelos->doEscritorio($tenant)),
            $this->publico->doEscritorio($tenant),
        );
    }

    /** O número conectado (gravado como veio da Meta, com ou sem "+") na forma de mostrar; o que não fecha vai como está. */
    private function numeroOficial(?string $gravado): ?string
    {
        if (null === $gravado || '' === $gravado) {
            return null;
        }

        return $this->normalizador->tentarNormalizar($gravado)?->formatado() ?? $gravado;
    }

    private function numero(?string $digitado): ?string
    {
        if (null === $digitado || '' === trim($digitado)) {
            return null;
        }
        $telefone = $this->normalizador->tentarNormalizar($digitado);
        if (null === $telefone) {
            throw AlertaRecusado::numeroInvalido();
        }

        return $telefone->formatado();
    }
}
