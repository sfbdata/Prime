<?php

declare(strict_types=1);

namespace App\Recompensa\Entity;

use App\Entity\Auth\User;
use App\Recompensa\Exception\RecompensaRecusada;
use App\Recompensa\Repository\MovimentoDoCaixaRepository;
use App\Shared\Contract\Auditavel;
use Doctrine\ORM\Mapping as ORM;

/**
 * Uma linha do caixa de recompensas do Master (pedido do dono M10.3, 01/12/2026; desenho 05 Perfis 1.2 VS 03.11.26,
 * bloco "CAIXA DE RECOMPENSAS"). É um LIVRO, como o extrato: só nasce, nunca muda nem some. O saldo do caixa é a soma das
 * entradas menos a soma das saídas. Entrada: `aporte` (o Master põe dinheiro) ou `receita_do_mes` (repasse de uma fatia
 * da receita recorrente). Saída: `pagamento` (a baixa de uma recompensa; guarda o indicador).
 *
 * `valorCentavos` é sempre positivo; o sinal vem do tipo. GLOBAL, sem tenant: dado da plataforma, escrito e lido só pelo
 * Master. O indicador e quem lançou viram nulos se a pessoa for apagada (LGPD) e a linha fica no livro.
 */
#[ORM\Entity(repositoryClass: MovimentoDoCaixaRepository::class, readOnly: true)]
#[ORM\Table(name: 'recompensa_caixa_movimento')]
#[ORM\Index(name: 'idx_recompensa_caixa_movimento_criado_em', columns: ['criado_em'])]
#[ORM\Index(name: 'idx_recompensa_caixa_movimento_indicador', columns: ['indicador_id'])]
#[ORM\Index(name: 'idx_recompensa_caixa_movimento_criado_por', columns: ['criado_por_id'])]
class MovimentoDoCaixa implements Auditavel
{
    public const TIPO_ENTRADA = 'entrada';
    public const TIPO_SAIDA = 'saida';
    public const ORIGEM_APORTE = 'aporte';
    public const ORIGEM_RECEITA_DO_MES = 'receita_do_mes';
    public const ORIGEM_PAGAMENTO = 'pagamento';
    /** R$ 9.999.999,99: o mesmo limite de dígitos do leitor de valores e dentro do inteiro do banco. */
    public const VALOR_MAXIMO = 999999999;
    public const DESCRICAO_MAXIMA = 255;
    public const DESCRICAO_PADRAO_DO_APORTE = 'Aporte do Master';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(length: 10)]
    private string $tipo;

    #[ORM\Column(length: 20)]
    private string $origem;

    #[ORM\Column(type: 'integer')]
    private int $valorCentavos;

    #[ORM\Column(length: 255)]
    private string $descricao;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'indicador_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $indicador;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'criado_por_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $criadoPor;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $criadoEm;

    /** @throws RecompensaRecusada valor fora de 1 centavo a R$ 9.999.999,99, descrição vazia ou longa */
    private function __construct(string $tipo, string $origem, int $valorCentavos, string $descricao, ?User $indicador, ?User $criadoPor, \DateTimeImmutable $criadoEm)
    {
        if ($valorCentavos < 1 || $valorCentavos > self::VALOR_MAXIMO) {
            throw new RecompensaRecusada('O valor deve ser maior que zero e ter no máximo R$ 9.999.999,99.');
        }
        $descricao = trim($descricao);
        if ($descricao === '' || mb_strlen($descricao) > self::DESCRICAO_MAXIMA) {
            throw new RecompensaRecusada('A descrição deve ter de 1 a 255 caracteres.');
        }

        $this->tipo = $tipo;
        $this->origem = $origem;
        $this->valorCentavos = $valorCentavos;
        $this->descricao = $descricao;
        $this->indicador = $indicador;
        $this->criadoPor = $criadoPor;
        $this->criadoEm = $criadoEm;
    }

    /**
     * O Master põe dinheiro no caixa. Sem descrição, vale "Aporte do Master".
     *
     * @throws RecompensaRecusada
     */
    public static function aporte(int $valorCentavos, ?string $descricao, ?User $criadoPor, \DateTimeImmutable $criadoEm): self
    {
        $descricao = $descricao === null || trim($descricao) === '' ? self::DESCRICAO_PADRAO_DO_APORTE : $descricao;

        return new self(self::TIPO_ENTRADA, self::ORIGEM_APORTE, $valorCentavos, $descricao, null, $criadoPor, $criadoEm);
    }

    /**
     * O repasse de uma fatia da receita do mês. A descrição é "N% da receita do mês" (desenho).
     *
     * @throws RecompensaRecusada
     */
    public static function receitaDoMes(int $valorCentavos, int $percentual, ?User $criadoPor, \DateTimeImmutable $criadoEm): self
    {
        return new self(self::TIPO_ENTRADA, self::ORIGEM_RECEITA_DO_MES, $valorCentavos, $percentual . '% da receita do mês', null, $criadoPor, $criadoEm);
    }

    /**
     * A baixa de uma recompensa tira do caixa: "Pagamento a <nome>" (desenho). O nome é cortado para caber nos 255.
     *
     * @throws RecompensaRecusada
     */
    public static function pagamento(int $valorCentavos, User $indicador, string $nomeDoIndicador, ?User $criadoPor, \DateTimeImmutable $criadoEm): self
    {
        $descricao = mb_substr('Pagamento a ' . trim($nomeDoIndicador), 0, self::DESCRICAO_MAXIMA);

        return new self(self::TIPO_SAIDA, self::ORIGEM_PAGAMENTO, $valorCentavos, $descricao, $indicador, $criadoPor, $criadoEm);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTipo(): string
    {
        return $this->tipo;
    }

    public function getOrigem(): string
    {
        return $this->origem;
    }

    public function getValorCentavos(): int
    {
        return $this->valorCentavos;
    }

    public function getDescricao(): string
    {
        return $this->descricao;
    }

    public function getIndicador(): ?User
    {
        return $this->indicador;
    }

    public function getCriadoPor(): ?User
    {
        return $this->criadoPor;
    }

    public function getCriadoEm(): \DateTimeImmutable
    {
        return $this->criadoEm;
    }

    public function ehEntrada(): bool
    {
        return $this->tipo === self::TIPO_ENTRADA;
    }
}
