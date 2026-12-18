<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Entity\Tenant\Tenant;
use App\Shared\Telefone\TelefoneE164;
use App\Shared\Telefone\TelefoneInvalidoException;
use App\Whatsapp\DTO\DestinatarioDoAlertaOutput;
use App\Whatsapp\DTO\PublicoDoAlertaOutput;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Enum\SituacaoDoConsentimento;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use App\Whatsapp\Repository\ContatoDoWhatsappRepository;

/**
 * Monta o público do alerta de golpista ({@see PublicoDoAlertaOutput}): os contatos do escritório em ordem de nome,
 * separados em elegíveis e fora, com o corte no limite de 24 horas da conexão.
 */
final readonly class PublicoDoAlerta
{
    /** O limite de toda conta nova na Meta, enquanto ela não informa o do número (A7). */
    public const LIMITE_INICIAL = 250;

    public function __construct(
        private ContatoDoWhatsappRepository $contatos,
        private ConexaoWhatsappRepository $conexoes,
    ) {
    }

    public function doEscritorio(Tenant $tenant): PublicoDoAlertaOutput
    {
        $limiteDaMeta = $this->conexoes->doEscritorio($tenant)?->getLimiteDeDestinatarios();
        $limite = match (true) {
            null === $limiteDaMeta => self::LIMITE_INICIAL,
            $limiteDaMeta < 0 => null,
            default => $limiteDaMeta,
        };

        $fora = [
            PublicoDoAlertaOutput::BLOQUEADO => 0,
            PublicoDoAlertaOutput::DESCADASTRADO => 0,
            PublicoDoAlertaOutput::SEM_NUMERO => 0,
            PublicoDoAlertaOutput::ACIMA_DO_LIMITE => 0,
        ];
        $elegiveis = [];
        foreach ($this->emOrdemDeNome($tenant) as $contato) {
            $motivo = self::motivoDeFora($contato);
            if (null !== $motivo) {
                ++$fora[$motivo];
                continue;
            }
            if (null !== $limite && \count($elegiveis) >= $limite) {
                ++$fora[PublicoDoAlertaOutput::ACIMA_DO_LIMITE];
                continue;
            }
            $elegiveis[] = new DestinatarioDoAlertaOutput((int) $contato->getId(), $contato->getNomeParaMostrar(), self::telefone((string) $contato->getTelefoneE164()));
        }

        return new PublicoDoAlertaOutput($elegiveis, $fora, $limite, null !== $limiteDaMeta);
    }

    private static function telefone(string $digitos): string
    {
        try {
            return TelefoneE164::deDigitos($digitos)->formatado();
        } catch (TelefoneInvalidoException) {
            return '+' . $digitos;
        }
    }

    /** Na ordem do desenho: bloqueado, descadastrado, sem número. */
    private static function motivoDeFora(ContatoDoWhatsapp $contato): ?string
    {
        return match (true) {
            null !== $contato->getBloqueadoEm() => PublicoDoAlertaOutput::BLOQUEADO,
            SituacaoDoConsentimento::Retirado === $contato->getConsentimento() => PublicoDoAlertaOutput::DESCADASTRADO,
            null === $contato->getTelefoneE164() => PublicoDoAlertaOutput::SEM_NUMERO,
            default => null,
        };
    }

    /** @return list<ContatoDoWhatsapp> */
    private function emOrdemDeNome(Tenant $tenant): array
    {
        $contatos = $this->contatos->findBy(['tenant' => $tenant], ['id' => 'ASC']);
        $colacao = new \Collator('pt_BR');
        usort($contatos, static fn (ContatoDoWhatsapp $a, ContatoDoWhatsapp $b): int => (int) $colacao->compare($a->getNomeParaMostrar(), $b->getNomeParaMostrar()) ?: ((int) $a->getId() <=> (int) $b->getId()));

        return $contatos;
    }
}
