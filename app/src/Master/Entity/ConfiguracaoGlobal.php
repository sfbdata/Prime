<?php

declare(strict_types=1);

namespace App\Master\Entity;

use App\Entity\Auth\User;
use App\Master\Repository\ConfiguracaoGlobalRepository;
use App\Shared\Contract\Auditavel;
use Doctrine\ORM\Mapping as ORM;

/**
 * Configurações globais do sistema (seção "Configurações globais" do /master; spec
 * docs/specs/perfis-1.2-vs-25-10-metas-mapa-config.md, P2). Linha ÚNICA (id 1), escrita só pelo Master.
 *
 * GLOBAL, sem tenant, de propósito: vale para a plataforma inteira, como o {@see TemaConfig}. Guarda só os campos
 * que não têm outra fonte: o espaço do Plano Free e o aviso de espaço moram em Plano e ConfiguracaoDoEspaco.
 * Sem a linha, valem os padrões do {@see \App\Master\Service\CatalogoDeConfiguracoes}.
 * Auditável: o AuditLogSubscriber grava cada mudança, no escopo de plataforma.
 *
 * Na mesma linha, com prefixo próprio, mora a validação automática da Revisão de OAB (desenho 05 - Perfis 1.2 de
 * 31/10). Ela não é campo do catálogo: {@see getValores()} não a devolve e {@see definirValores()} a preserva, para
 * que salvar a tela de configurações não a apague nem a mostre.
 *
 * Do mesmo jeito, com o prefixo `comercial.`, mora a chave do envio de campanhas (pedido do Farlei M8.1, 23/11/2026): a
 * Central de envios a liga e desliga, e cada troca entra na Trilha de Auditoria pelo AuditLogSubscriber.
 *
 * Com o prefixo `convenio.` mora a chave geral do Convênio OAB (pedido do Farlei M2.1, 24/11/2026): o Master a liga e
 * desliga em Planos e limites; desligada, a faixa, a tag do Free e os selos do Contribua somem. A cobrança não muda.
 *
 * Com o prefixo `serviceDesk.` moram as cinco chaves da cobrança do Service Desk (Financeiro do Master, desenho 05 VS
 * 03.11.26): cobrar, pedirAceite, cartao, pix e saldo. Sem gravação, quem lê aplica o padrão (só `cobrar` desligada).
 */
#[ORM\Entity(repositoryClass: ConfiguracaoGlobalRepository::class)]
#[ORM\Table(name: 'configuracao_global')]
#[ORM\Index(name: 'idx_configuracao_global_alterado_por', columns: ['alterado_por_id'])]
class ConfiguracaoGlobal implements Auditavel
{
    public const ID_UNICO = 1;
    private const PREFIXO_REVISAO_OAB = 'revisaoOab.';
    private const PREFIXO_COMERCIAL = 'comercial.';
    private const ENVIO_DE_CAMPANHAS = self::PREFIXO_COMERCIAL . 'campanhasLigadas';
    /** O intervalo mínimo, em dias, entre dois convites ao mesmo contato salvo (decisão do Samuel, 25/11/2026). */
    private const INTERVALO_DE_CONVITE = self::PREFIXO_COMERCIAL . 'intervaloConviteDias';
    private const PREFIXO_IA = 'ia.';
    private const PREFIXO_INDICACAO = 'indicacao.';
    /** O texto fixo do e-mail de convite "Convidar Amigos", editado pelo Master (decisão do Samuel, 01/12/2026). */
    private const TEXTO_DO_CONVITE = self::PREFIXO_INDICACAO . 'textoDoConvite';
    /** A fatia (0 a 100) da receita recorrente que o Master repassa ao caixa de recompensas (pedido M10.3, 01/12/2026). */
    private const REPASSE_PERCENT_DO_CAIXA = self::PREFIXO_INDICACAO . 'repassePercent';
    private const PREFIXO_CONVENIO = 'convenio.';
    /** A chave geral do Convênio OAB (M2.1). O nome é o ponto de partida da spec docs/specs/convenios.md: não renomear. */
    private const CONVENIO_ATIVO = self::PREFIXO_CONVENIO . 'ativo';
    /** Quando a primeira sincronização completa dos vínculos terminou: daí em diante o convênio OAB não vale mais implícito. */
    private const CONVENIO_VINCULOS_SINCRONIZADOS_EM = self::PREFIXO_CONVENIO . 'vinculosSincronizadosEm';
    /** O teto mensal (centavos de dólar) que a I.A. ligada pelo dono recebe (spec multiproduto, §9, regra 3, e §10). */
    private const TETO_PADRAO_DA_IA = self::PREFIXO_IA . 'tetoPadraoCentavos';
    private const PREFIXO_SERVICE_DESK = 'serviceDesk.';
    /** As cinco chaves da cobrança do Service Desk (o nome curto, sem o prefixo). */
    private const CHAVES_DA_COBRANCA_DO_SERVICE_DESK = ['cobrar', 'pedirAceite', 'cartao', 'pix', 'saldo'];
    /** Chaves com estes prefixos não são campos do catálogo: a tela de configurações não as mostra nem as apaga. */
    private const PREFIXOS_FORA_DO_CATALOGO = [self::PREFIXO_REVISAO_OAB, self::PREFIXO_COMERCIAL, self::PREFIXO_IA, self::PREFIXO_CONVENIO, self::PREFIXO_INDICACAO, self::PREFIXO_SERVICE_DESK];

    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    private int $id = self::ID_UNICO;

    /** @var array<string, string> chave do catálogo => valor já normalizado */
    #[ORM\Column(type: 'json')]
    private array $valores = [];

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'alterado_por_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $alteradoPor = null;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $alteradoEm;

    public function __construct()
    {
        $this->alteradoEm = new \DateTimeImmutable();
    }

    /** @param array<string, string> $valores já validados pelo catálogo */
    public function definirValores(array $valores, ?User $por, \DateTimeImmutable $em): void
    {
        $this->valores = $valores + $this->foraDoCatalogo();
        $this->alteradoPor = $por;
        $this->alteradoEm = $em;
    }

    /** @return array<string, string> */
    public function getValores(): array
    {
        return array_diff_key($this->valores, $this->foraDoCatalogo());
    }

    /**
     * Liga ou desliga o envio de campanhas. Registra quem e quando, como a tela de configurações: o estado mostrado na
     * Central de envios e a trilha dizem quem mexeu por último.
     */
    public function definirEnvioDeCampanhas(bool $ligado, ?User $por, \DateTimeImmutable $em): void
    {
        $this->valores[self::ENVIO_DE_CAMPANHAS] = $ligado ? '1' : '0';
        $this->alteradoPor = $por;
        $this->alteradoEm = $em;
    }

    /** Null: ninguém mexeu na chave pelo painel ainda (vale o padrão do ambiente). */
    public function getEnvioDeCampanhas(): ?bool
    {
        $valor = $this->valores[self::ENVIO_DE_CAMPANHAS] ?? null;

        return $valor === null ? null : $valor === '1';
    }

    /**
     * Grava o intervalo, em dias, entre dois convites ao mesmo contato salvo. Registra quem e quando, como a chave das
     * campanhas: a troca entra na Trilha de Auditoria pelo AuditLogSubscriber. A faixa é conferida por quem chama.
     */
    public function definirIntervaloDeConvite(int $dias, ?User $por, \DateTimeImmutable $em): void
    {
        $this->valores[self::INTERVALO_DE_CONVITE] = (string) $dias;
        $this->alteradoPor = $por;
        $this->alteradoEm = $em;
    }

    /** Null: o Master ainda não mexeu (vale o padrão). */
    public function getIntervaloDeConvite(): ?int
    {
        $valor = $this->valores[self::INTERVALO_DE_CONVITE] ?? null;

        return \is_string($valor) && ctype_digit($valor) ? (int) $valor : null;
    }

    /** O nome da chave do intervalo dentro do JSON `valores`, para a leitura direta do banco. */
    public static function chaveDoIntervaloDeConvite(): string
    {
        return self::INTERVALO_DE_CONVITE;
    }

    /**
     * Grava o texto fixo do e-mail de convite "Convidar Amigos" (null volta ao padrão do catálogo). Registra quem e
     * quando, como as outras chaves do painel: a troca entra na Trilha de Auditoria. Tamanho e limpeza são de quem chama.
     */
    public function definirTextoDoConvite(?string $texto, ?User $por, \DateTimeImmutable $em): void
    {
        if ($texto === null) {
            unset($this->valores[self::TEXTO_DO_CONVITE]);
        } else {
            $this->valores[self::TEXTO_DO_CONVITE] = $texto;
        }
        $this->alteradoPor = $por;
        $this->alteradoEm = $em;
    }

    /**
     * Grava o percentual da receita do mês que o Master repassa ao caixa de recompensas. Registra quem e quando, como as
     * outras chaves do painel: a troca entra na Trilha de Auditoria. A faixa (0 a 100) é conferida por quem chama.
     */
    public function definirRepassePercentDoCaixa(int $percentual, ?User $por, \DateTimeImmutable $em): void
    {
        $this->valores[self::REPASSE_PERCENT_DO_CAIXA] = (string) $percentual;
        $this->alteradoPor = $por;
        $this->alteradoEm = $em;
    }

    /** Null: o Master ainda não mexeu (vale o padrão). */
    public function getRepassePercentDoCaixa(): ?int
    {
        $valor = $this->valores[self::REPASSE_PERCENT_DO_CAIXA] ?? null;

        return \is_string($valor) && ctype_digit($valor) ? (int) $valor : null;
    }

    /** O nome da chave do percentual do repasse dentro do JSON `valores`, para a leitura direta do banco. */
    public static function chaveDoRepassePercentDoCaixa(): string
    {
        return self::REPASSE_PERCENT_DO_CAIXA;
    }

    /** Null: o Master ainda não trocou o texto (vale o padrão do catálogo). */
    public function getTextoDoConvite(): ?string
    {
        $valor = $this->valores[self::TEXTO_DO_CONVITE] ?? null;

        return \is_string($valor) && $valor !== '' ? $valor : null;
    }

    /** O nome da chave do texto do convite dentro do JSON `valores`, para a leitura direta do banco. */
    public static function chaveDoTextoDoConvite(): string
    {
        return self::TEXTO_DO_CONVITE;
    }

    /**
     * Liga ou desliga o Convênio OAB na plataforma inteira. Registra quem e quando, como a chave das campanhas: a troca
     * entra na Trilha de Auditoria pelo AuditLogSubscriber.
     */
    public function definirConvenioAtivo(bool $ativo, ?User $por, \DateTimeImmutable $em): void
    {
        $this->valores[self::CONVENIO_ATIVO] = $ativo ? '1' : '0';
        $this->alteradoPor = $por;
        $this->alteradoEm = $em;
    }

    /** Null: ninguém mexeu na chave ainda (vale o padrão, ligado, que é como o sistema sempre foi). */
    public function getConvenioAtivo(): ?bool
    {
        $valor = $this->valores[self::CONVENIO_ATIVO] ?? null;

        return $valor === null ? null : $valor === '1';
    }

    /**
     * Liga ou desliga uma das cinco chaves da cobrança do Service Desk. Registra quem e quando, como as outras chaves: a
     * troca entra na Trilha de Auditoria pelo AuditLogSubscriber.
     *
     * @throws \InvalidArgumentException chave que não é uma das cinco
     */
    public function definirCobrancaDoServiceDesk(string $chave, bool $ligado, ?User $por, \DateTimeImmutable $em): void
    {
        $this->valores[self::chaveDaCobrancaDoServiceDesk($chave)] = $ligado ? '1' : '0';
        $this->alteradoPor = $por;
        $this->alteradoEm = $em;
    }

    /** Null: o Master ainda não mexeu na chave (quem lê aplica o padrão). */
    public function getCobrancaDoServiceDesk(string $chave): ?bool
    {
        $valor = $this->valores[self::chaveDaCobrancaDoServiceDesk($chave)] ?? null;

        return $valor === null ? null : $valor === '1';
    }

    private static function chaveDaCobrancaDoServiceDesk(string $chave): string
    {
        if (!\in_array($chave, self::CHAVES_DA_COBRANCA_DO_SERVICE_DESK, true)) {
            throw new \InvalidArgumentException('Chave de cobrança do Service Desk desconhecida: ' . $chave);
        }

        return self::PREFIXO_SERVICE_DESK . $chave;
    }

    /**
     * A sincronização diária dos vínculos de convênio terminou (spec docs/specs/convenios.md, §3.4, decisão de 24/11). Ato
     * do sistema: não muda quem alterou por último.
     */
    public function marcarVinculosDeConvenioSincronizados(\DateTimeImmutable $em): void
    {
        $this->valores[self::CONVENIO_VINCULOS_SINCRONIZADOS_EM] = $em->format(\DateTimeInterface::ATOM);
    }

    /** Null: a primeira sincronização completa ainda não rodou (o convênio OAB vale implícito). */
    public function getVinculosDeConvenioSincronizadosEm(): ?\DateTimeImmutable
    {
        $valor = $this->valores[self::CONVENIO_VINCULOS_SINCRONIZADOS_EM] ?? null;

        return $valor === null ? null : new \DateTimeImmutable($valor);
    }

    /** O nome da chave dentro do JSON `valores`, para a leitura direta do banco (o worker não guarda a entidade). */
    public static function chaveDoEnvioDeCampanhas(): string
    {
        return self::ENVIO_DE_CAMPANHAS;
    }

    /** O nome da chave do teto padrão da I.A. dentro do JSON `valores`, para a leitura direta do banco. */
    public static function chaveDoTetoPadraoDaIa(): string
    {
        return self::TETO_PADRAO_DA_IA;
    }

    /**
     * Grava o teto mensal padrão (centavos de dólar) da I.A. ligada pelo dono (spec multiproduto, §10). Registra quem e
     * quando, como a chave das campanhas. A faixa é conferida por quem chama; não mexe nos tetos já gravados por escritório.
     */
    public function definirTetoPadraoDaIa(int $centavos, ?User $por, \DateTimeImmutable $em): void
    {
        $this->valores[self::TETO_PADRAO_DA_IA] = (string) $centavos;
        $this->alteradoPor = $por;
        $this->alteradoEm = $em;
    }

    /** Null: o Master ainda não mexeu (vale a reserva do PR 8). */
    public function getTetoPadraoDaIa(): ?int
    {
        $valor = $this->valores[self::TETO_PADRAO_DA_IA] ?? null;

        return \is_string($valor) && ctype_digit($valor) ? (int) $valor : null;
    }

    /**
     * Grava a configuração da Revisão de OAB sem mexer nos campos do catálogo nem em alteradoPor/alteradoEm (que são
     * da tela de configurações).
     *
     * @param array<string, string> $valores chave curta (sem prefixo) => valor
     */
    public function definirRevisaoOab(array $valores): void
    {
        foreach ($valores as $chave => $valor) {
            $this->valores[self::PREFIXO_REVISAO_OAB . $chave] = $valor;
        }
    }

    /** @return array<string, string> chave curta (ou com prefixo, para preservar) => valor */
    public function getRevisaoOab(bool $comPrefixo = false): array
    {
        $saida = [];
        foreach ($this->valores as $chave => $valor) {
            if (str_starts_with($chave, self::PREFIXO_REVISAO_OAB)) {
                $saida[$comPrefixo ? $chave : substr($chave, \strlen(self::PREFIXO_REVISAO_OAB))] = $valor;
            }
        }

        return $saida;
    }

    /** @return array<string, string> as chaves fora do catálogo, com o prefixo, para preservar ao salvar o catálogo */
    private function foraDoCatalogo(): array
    {
        return array_filter($this->valores, static function (string $chave): bool {
            foreach (self::PREFIXOS_FORA_DO_CATALOGO as $prefixo) {
                if (str_starts_with($chave, $prefixo)) {
                    return true;
                }
            }

            return false;
        }, ARRAY_FILTER_USE_KEY);
    }

    public function getAlteradoPor(): ?User
    {
        return $this->alteradoPor;
    }

    public function getAlteradoEm(): \DateTimeImmutable
    {
        return $this->alteradoEm;
    }

    public function getId(): int
    {
        return $this->id;
    }
}
