<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Entity\Auth\User;
use App\Whatsapp\Entity\ConsentimentoDoWhatsapp;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Enum\OrigemDoConsentimento;
use App\Whatsapp\Enum\TipoDeConsentimento;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Grava uma mudança de consentimento do contato: o registro que só se cria em `whatsapp_consentimento` (a prova da
 * LGPD e da política da Meta) e a situação atual no contato, mais a linha da trilha. Sem transação própria: chame dentro
 * da de quem pede (o recebimento do "SAIR", o descadastro da tela, a importação do 3.1).
 *
 * Retirar de quem já retirou não grava de novo (o "SAIR" repetido não enche a tabela).
 */
final readonly class RegistroDeConsentimento
{
    private const LOTE = 500;

    public function __construct(
        private EntityManagerInterface $em,
        private TrilhaDoWhatsapp $trilha,
        private ClockInterface $relogio,
    ) {
    }

    /** Devolve se gravou. */
    public function registrar(
        ContatoDoWhatsapp $contato,
        TipoDeConsentimento $tipo,
        OrigemDoConsentimento $origem,
        ?User $por,
        ?string $textoDaDeclaracao = null,
        ?string $importacaoChave = null,
        ?int $conversaId = null,
    ): bool {
        if (TipoDeConsentimento::Retirado === $tipo && $contato->estaDescadastrado()) {
            return false;
        }
        $tenant = $contato->getTenant();
        \assert(null !== $tenant);
        $agora = \DateTimeImmutable::createFromInterface($this->relogio->now());
        $this->em->persist(new ConsentimentoDoWhatsapp($tenant, $contato, $tipo, $origem, $agora, $textoDaDeclaracao, $importacaoChave, $por));
        $contato->mudarConsentimento($tipo);
        $this->em->flush();
        $this->trilha->acrescentar(
            $tenant,
            TipoDeConsentimento::Retirado === $tipo ? CategoriaDaTrilha::Bloqueio : CategoriaDaTrilha::Geral,
            TipoDeConsentimento::Retirado === $tipo ? 'descadastro_registrado' : 'consentimento_registrado',
            ['contato_id' => $contato->getId(), 'origem' => $origem->value],
            $por,
            conversaId: $conversaId,
        );

        return true;
    }

    /**
     * Consentimentos de muitos contatos de uma vez (a importação por planilha do 3.1): um registro de prova para cada
     * contato, a situação atual no contato, gravados em lotes. Sem uma linha de trilha por contato: quem chama
     * registra a importação inteira numa linha só (com a quantidade e a chave da planilha), para 5.000 linhas não
     * virarem 5.000 gravações encadeadas na mesma transação.
     *
     * @param list<array{contato: ContatoDoWhatsapp, declaracao: string}> $itens
     *
     * @return int quantos gravou
     */
    public function concederEmLote(array $itens, OrigemDoConsentimento $origem, ?User $por, ?string $importacaoChave): int
    {
        $agora = \DateTimeImmutable::createFromInterface($this->relogio->now());
        foreach ($itens as $i => ['contato' => $contato, 'declaracao' => $declaracao]) {
            $tenant = $contato->getTenant();
            \assert(null !== $tenant);
            $this->em->persist(new ConsentimentoDoWhatsapp($tenant, $contato, TipoDeConsentimento::Concedido, $origem, $agora, $declaracao, $importacaoChave, $por));
            $contato->mudarConsentimento(TipoDeConsentimento::Concedido);
            if (0 === ($i + 1) % self::LOTE) {
                $this->em->flush();
            }
        }
        $this->em->flush();

        return \count($itens);
    }
}
