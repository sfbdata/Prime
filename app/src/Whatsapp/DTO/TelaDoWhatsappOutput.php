<?php

declare(strict_types=1);

namespace App\Whatsapp\DTO;

use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Enum\SituacaoDaConexao;

/**
 * O que a tela /whatsapp precisa saber da conexão do escritório e de quem olha. `situacao` é o valor do
 * {@see SituacaoDaConexao}, ou `sem_conexao` quando o escritório nunca deu o aceite. `topo` só com o número conectado.
 */
final readonly class TelaDoWhatsappOutput
{
    public const SEM_CONEXAO = 'sem_conexao';

    public function __construct(
        public string $situacao,
        public bool $ehPrimario,
        public ?\DateTimeImmutable $aceitoEm = null,
        public ?string $aceitoPor = null,
        public ?TopoDoWhatsappOutput $topo = null,
    ) {
    }

    public static function de(?ConexaoWhatsapp $conexao, bool $ehPrimario, ?TopoDoWhatsappOutput $topo = null): self
    {
        if ($conexao === null) {
            return new self(self::SEM_CONEXAO, $ehPrimario);
        }
        $aceite = $conexao->getAceite();

        return new self(
            $conexao->getSituacao()->value,
            $ehPrimario,
            $aceite?->getAceitoEm(),
            $aceite?->getUser()->getFullName(),
            $topo,
        );
    }

    /** Sem número conectado: a tela "Conectar WhatsApp" do desenho (`semLigar`). */
    public function semLigar(): bool
    {
        return \in_array($this->situacao, [self::SEM_CONEXAO, SituacaoDaConexao::Conectando->value, SituacaoDaConexao::Desconectada->value], true);
    }

    /** O aceite foi dado e o cadastro na Meta ainda não terminou. */
    public function conectando(): bool
    {
        return $this->situacao === SituacaoDaConexao::Conectando->value;
    }

    public function conectada(): bool
    {
        return $this->situacao === SituacaoDaConexao::Conectada->value;
    }
}
