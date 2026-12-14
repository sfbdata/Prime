<?php

declare(strict_types=1);

namespace App\Voto\Service;

use App\Voto\DTO\PautaNoPainel;
use App\Voto\Entity\PautaDaAssembleia;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * O guia "Como votar" (PDF) que vai anexo ao e-mail do link da unidade. Arquivo do repositório (`resources/voto`), não
 * de usuário: são duas versões fixas, escolhidas pelas eleições da assembleia.
 *  - alguma eleição com mais de uma vaga: a versão de até 3 nomes;
 *  - só eleições de uma vaga: a versão de 1 nome;
 *  - nenhuma eleição (só deliberação): sem guia.
 * Pauta retirada ou cancelada não conta: ninguém mais vota nela.
 *
 * O envio é síncrono e em lote: cada arquivo é lido uma vez só. Sem o arquivo, o e-mail segue sem anexo (só o log avisa).
 */
final class GuiaDoEleitor
{
    public const NOME = 'Como votar.pdf';
    public const UM_NOME = 'guia-1-nome.pdf';
    public const VARIOS_NOMES = 'guia-ate-3-nomes.pdf';

    /** @var array<string, ?string> bytes por arquivo; null quando a leitura falhou */
    private array $lidos = [];

    public function __construct(
        private readonly LoggerInterface $logger,
        #[Autowire('%kernel.project_dir%/resources/voto')]
        private readonly string $pasta,
    ) {
    }

    /**
     * Os bytes do guia desta assembleia; null se ela não tem eleição ou se o arquivo não pôde ser lido.
     *
     * @param iterable<PautaDaAssembleia|PautaNoPainel> $pautas
     */
    public function pdf(iterable $pautas): ?string
    {
        $arquivo = self::arquivo($pautas);
        if (null === $arquivo) {
            return null;
        }
        if (!\array_key_exists($arquivo, $this->lidos)) {
            $this->lidos[$arquivo] = $this->ler($arquivo);
        }

        return $this->lidos[$arquivo];
    }

    /** @param iterable<PautaDaAssembleia|PautaNoPainel> $pautas */
    private static function arquivo(iterable $pautas): ?string
    {
        $maiorNumeroDeVagas = 0;
        foreach ($pautas as $pauta) {
            [$tipo, $vagas] = $pauta instanceof PautaNoPainel ? [$pauta->tipo, $pauta->vagas] : [$pauta->getTipo(), $pauta->getVagas()];
            if ($tipo->eleitoral() && !$pauta->retirada() && !$pauta->cancelada()) {
                $maiorNumeroDeVagas = max($maiorNumeroDeVagas, $vagas);
            }
        }

        return match (true) {
            0 === $maiorNumeroDeVagas => null,
            1 === $maiorNumeroDeVagas => self::UM_NOME,
            default => self::VARIOS_NOMES,
        };
    }

    private function ler(string $arquivo): ?string
    {
        $caminho = $this->pasta . '/' . $arquivo;
        $bytes = is_file($caminho) ? @file_get_contents($caminho) : false;
        if (false === $bytes || '' === $bytes) {
            $this->logger->error('Guia do eleitor não pôde ser lido: o link de votar segue sem o anexo.', ['arquivo' => $arquivo]);

            return null;
        }

        return $bytes;
    }
}
