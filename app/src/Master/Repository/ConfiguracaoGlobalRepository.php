<?php

declare(strict_types=1);

namespace App\Master\Repository;

use App\Master\Entity\ConfiguracaoGlobal;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * A linha única de `configuracao_global`. Sem filtro de tenant de propósito: é configuração GLOBAL da plataforma
 * (ver {@see ConfiguracaoGlobal}).
 *
 * `atual()` roda em toda página logada (o aviso de manutenção do layout): uma consulta por requisição PRINCIPAL
 * (WeakMap), como o {@see TemaConfigRepository}. Sem a tabela (código publicado antes da migration), devolve nulo
 * com aviso no log e a página não cai.
 *
 * @extends ServiceEntityRepository<ConfiguracaoGlobal>
 */
class ConfiguracaoGlobalRepository extends ServiceEntityRepository
{
    /** @var \WeakMap<Request, array{0: ?ConfiguracaoGlobal}> */
    private \WeakMap $porRequisicao;

    public function __construct(
        ManagerRegistry $registry,
        private readonly RequestStack $requestStack,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct($registry, ConfiguracaoGlobal::class);
        $this->porRequisicao = new \WeakMap();
    }

    /** Leitura cacheada por requisição, para o layout. */
    public function atual(): ?ConfiguracaoGlobal
    {
        $requisicao = $this->requestStack->getMainRequest();
        if ($requisicao === null) {
            return $this->carregar();
        }

        $this->porRequisicao[$requisicao] ??= [$this->carregar()];

        return $this->porRequisicao[$requisicao][0];
    }

    /** Leitura direta (sem cache), para quem vai gravar. */
    public function buscarUnica(): ?ConfiguracaoGlobal
    {
        return $this->find(ConfiguracaoGlobal::ID_UNICO);
    }

    /**
     * O envio de campanhas gravado pelo painel, lido direto do banco a cada chamada: o worker do Messenger vive horas e
     * a entidade em memória ficaria velha. Null: ninguém mexeu ainda, ou a leitura falhou (quem chama usa o padrão).
     */
    public function envioDeCampanhas(): ?bool
    {
        try {
            $valor = $this->getEntityManager()->getConnection()->fetchOne(
                'SELECT valores ->> :chave FROM configuracao_global WHERE id = :id',
                ['chave' => ConfiguracaoGlobal::chaveDoEnvioDeCampanhas(), 'id' => ConfiguracaoGlobal::ID_UNICO],
            );
        } catch (\Throwable $e) {
            $this->logger->warning('Configurações globais: falha ao ler a chave do envio de campanhas; vale o padrão do ambiente.', ['exception' => $e]);

            return null;
        }

        return \is_string($valor) ? $valor === '1' : null;
    }

    /**
     * O intervalo (dias) entre convites ao mesmo contato salvo, lido direto do banco a cada chamada (o worker vive horas).
     * Null: ninguém gravou ainda, o valor não é um inteiro, ou a leitura falhou (quem chama usa o padrão).
     */
    public function intervaloDeConviteDias(): ?int
    {
        try {
            $valor = $this->getEntityManager()->getConnection()->fetchOne(
                'SELECT valores ->> :chave FROM configuracao_global WHERE id = :id',
                ['chave' => ConfiguracaoGlobal::chaveDoIntervaloDeConvite(), 'id' => ConfiguracaoGlobal::ID_UNICO],
            );
        } catch (\Throwable $e) {
            $this->logger->warning('Configurações globais: falha ao ler o intervalo entre convites; vale o padrão.', ['exception' => $e]);

            return null;
        }

        return \is_string($valor) && ctype_digit($valor) ? (int) $valor : null;
    }

    /**
     * O percentual da receita do mês repassado ao caixa de recompensas, lido direto do banco a cada chamada. Null:
     * ninguém gravou ainda, o valor não é um inteiro, ou a leitura falhou (quem chama usa o padrão).
     */
    public function repassePercentDoCaixa(): ?int
    {
        try {
            $valor = $this->getEntityManager()->getConnection()->fetchOne(
                'SELECT valores ->> :chave FROM configuracao_global WHERE id = :id',
                ['chave' => ConfiguracaoGlobal::chaveDoRepassePercentDoCaixa(), 'id' => ConfiguracaoGlobal::ID_UNICO],
            );
        } catch (\Throwable $e) {
            $this->logger->warning('Configurações globais: falha ao ler o percentual do repasse ao caixa; vale o padrão.', ['exception' => $e]);

            return null;
        }

        return \is_string($valor) && ctype_digit($valor) ? (int) $valor : null;
    }

    /**
     * O texto fixo do e-mail de convite "Convidar Amigos" gravado pelo Master, lido direto do banco a cada chamada.
     * Null: ninguém gravou ainda, ou a leitura falhou (quem chama usa o padrão do catálogo).
     */
    public function textoDoConvite(): ?string
    {
        try {
            $valor = $this->getEntityManager()->getConnection()->fetchOne(
                'SELECT valores ->> :chave FROM configuracao_global WHERE id = :id',
                ['chave' => ConfiguracaoGlobal::chaveDoTextoDoConvite(), 'id' => ConfiguracaoGlobal::ID_UNICO],
            );
        } catch (\Throwable $e) {
            $this->logger->warning('Configurações globais: falha ao ler o texto do convite; vale o padrão.', ['exception' => $e]);

            return null;
        }

        return \is_string($valor) && $valor !== '' ? $valor : null;
    }

    /**
     * O teto mensal (centavos de dólar) que a I.A. ligada pelo dono recebe, lido direto do banco (spec multiproduto,
     * §9, regra 3). Null: ninguém gravou ainda, o valor não é um inteiro, ou a leitura falhou (quem chama usa a reserva).
     */
    public function tetoPadraoDaIaCentavos(): ?int
    {
        try {
            $valor = $this->getEntityManager()->getConnection()->fetchOne(
                'SELECT valores ->> :chave FROM configuracao_global WHERE id = :id',
                ['chave' => ConfiguracaoGlobal::chaveDoTetoPadraoDaIa(), 'id' => ConfiguracaoGlobal::ID_UNICO],
            );
        } catch (\Throwable $e) {
            $this->logger->warning('Configurações globais: falha ao ler o teto padrão da I.A.; vale a reserva.', ['exception' => $e]);

            return null;
        }

        return \is_string($valor) && ctype_digit($valor) ? (int) $valor : null;
    }

    public function salvar(ConfiguracaoGlobal $configuracao, bool $flush = false): void
    {
        $this->getEntityManager()->persist($configuracao);
        if ($flush) {
            $this->getEntityManager()->flush();
        }

        $requisicao = $this->requestStack->getMainRequest();
        if ($requisicao !== null) {
            $this->porRequisicao[$requisicao] = [$configuracao];
        }
    }

    private function carregar(): ?ConfiguracaoGlobal
    {
        try {
            return $this->buscarUnica();
        } catch (TableNotFoundException $e) {
            $this->logger->warning('Configurações globais: tabela configuracao_global inexistente (migration pendente); valem os padrões.', ['exception' => $e]);

            return null;
        }
    }
}
