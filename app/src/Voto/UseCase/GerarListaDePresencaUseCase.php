<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Shared\Service\GeradorDePdf;
use App\Voto\DTO\ListaDePresenca;
use App\Voto\DTO\ListaDePresencaGerada;
use App\Voto\DTO\PresenteNaLista;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Enum\EstadoDaAssembleia;
use App\Voto\Enum\EstadoDaPauta;
use App\Voto\Enum\FormatoDaMinuta;
use App\Voto\Exception\AssembleiaNaoEncontradaException;
use App\Voto\Exception\ModeloDeAtaInvalidoException;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Exception\SemPermissaoParaVerAsUnidadesException;
use App\Voto\Repository\AssembleiaRepository;
use App\Voto\Repository\UnidadeDaAssembleiaRepository;
use App\Voto\Service\AcessoAAssembleia;
use App\Voto\Service\ConversorDaMinutaParaDocx;
use App\Voto\Service\DocxDaMinuta;
use App\Voto\Service\HtmlDaListaDePresenca;
use App\Voto\Service\IdentificacaoDaUnidade;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Lista de presença da assembleia em Word (com o papel timbrado, se enviado) ou PDF, para compor os documentos de registro
 * em cartório (pedido e modelo de 14/12/2026): quem participou de pelo menos uma votação, com a unidade, o nome, o CPF (se
 * pedido) e o espaço da assinatura. Pelo caminho da minuta de ata; não grava arquivo.
 *
 * Quem participou: a mesma base da relação de votantes da ata, isto é, sem pauta retirada nem cancelada. Uma linha por
 * unidade. SIGILO: lê só se a unidade participou, nunca opção, contador, voto nominal nem hora de voto.
 *
 * Quem emite: comissão, auditoria e Administração ({@see AcessoAAssembleia::podeEmitirListaDePresenca()}), senão 403. 404
 * para outro escritório, rascunho e cenário sem lista de votantes. Arquivada pode: o cartório vem depois da assembleia.
 * Cada emissão vai para o `audit_log`, só com ids e se o CPF foi incluído.
 */
final class GerarListaDePresencaUseCase
{
    public const NINGUEM_PARTICIPOU = 'Ninguém votou ainda: a lista de presença sai depois do primeiro voto.';

    public function __construct(
        private readonly AssembleiaRepository $assembleias,
        private readonly UnidadeDaAssembleiaRepository $unidades,
        private readonly EncerrarPautaPorPrazoVencidoUseCase $encerrarVencidas,
        private readonly AcessoAAssembleia $acesso,
        private readonly RegistrarAuditoriaDaRelacaoDeVotantesUseCase $trilha,
        private readonly HtmlDaListaDePresenca $html,
        private readonly ConversorDaMinutaParaDocx $conversor,
        private readonly DocxDaMinuta $docx,
        private readonly GeradorDePdf $pdf,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $relogio,
    ) {
    }

    /**
     * @param ?string $modeloDocx bytes do .docx com o papel timbrado; só vale para o formato Word
     *
     * @throws AssembleiaNaoEncontradaException       404
     * @throws SemPermissaoParaVerAsUnidadesException  403
     * @throws OperacaoInvalidaNaAssembleiaException   ninguém votou ainda, ou histórico da assembleia excluído
     * @throws ModeloDeAtaInvalidoException
     */
    public function executar(Tenant $tenant, int $assembleiaId, User $ator, bool $comCpf, FormatoDaMinuta $formato, ?string $modeloDocx = null): ListaDePresencaGerada
    {
        $assembleia = $this->assembleiaComLista($tenant, $assembleiaId);
        if (!$this->acesso->podeEmitirListaDePresenca($ator, $assembleia)) {
            throw new SemPermissaoParaVerAsUnidadesException();
        }
        $assembleia->exigirHistoricoPresente();
        $this->encerrarVencidas->executar($assembleia, $this->relogio->now());

        $pautas = self::pautasQueContam($assembleia);
        $gerada = $this->arquivo($this->montar($assembleia, $pautas, $comCpf), $assembleiaId, $formato, $modeloDocx);
        $this->trilha->emitiuListaDePresenca($tenant, $ator, $assembleia, array_map(static fn (PautaDaAssembleia $p): int => (int) $p->getId(), $pautas), $comCpf);
        $this->em->flush();

        return $gerada;
    }

    private function assembleiaComLista(Tenant $tenant, int $assembleiaId): Assembleia
    {
        $assembleia = $this->assembleias->buscarDoEscritorio($assembleiaId, $tenant);
        if (null === $assembleia || EstadoDaAssembleia::Publicada !== $assembleia->getEstado() || !$assembleia->getCenario()->temListaDeVotantes()) {
            throw new AssembleiaNaoEncontradaException();
        }

        return $assembleia;
    }

    /** @return list<PautaDaAssembleia> as da ordem do dia que valem: nem retirada nem cancelada */
    private static function pautasQueContam(Assembleia $assembleia): array
    {
        return array_values(array_filter(
            $assembleia->getPautas()->toArray(),
            static fn (PautaDaAssembleia $p): bool => !$p->retirada() && !$p->cancelada(),
        ));
    }

    /** @param list<PautaDaAssembleia> $pautas */
    private function montar(Assembleia $assembleia, array $pautas, bool $comCpf): ListaDePresenca
    {
        $presentes = $this->presentes($assembleia, $comCpf);
        if ([] === $presentes) {
            throw new OperacaoInvalidaNaAssembleiaException(self::NINGUEM_PARTICIPOU);
        }
        $parcial = [] !== array_filter($pautas, static fn (PautaDaAssembleia $p): bool => EstadoDaPauta::Encerrada !== $p->getEstado());
        $abertas = array_values(array_filter($pautas, static fn (PautaDaAssembleia $p): bool => null !== $p->getAbertaEm()));
        usort($abertas, static fn (PautaDaAssembleia $x, PautaDaAssembleia $y): int => $x->getAbertaEm() <=> $y->getAbertaEm());

        return new ListaDePresenca(
            assembleia: $assembleia->getTitulo(),
            entidade: trim((string) $assembleia->getEntidadeNome()),
            cenario: $assembleia->getCenario(),
            rotuloUnidade: $assembleia->getRotuloUnidade(),
            simulacao: $assembleia->isSimulacao(),
            parcial: $parcial,
            comCpf: $comCpf,
            inicio: ($abertas[0] ?? null)?->getAbertaEm(),
            convocacao: ($abertas[0] ?? null)?->getConvocacao(),
            salaVirtual: self::salaSemSenha($assembleia->getLinkSalaVirtual()),
            presentes: $presentes,
            emitidaEm: $this->relogio->now(),
        );
    }

    /** O endereço da sala sem `usuario:senha@` e sem o que vem depois do "?", onde o link de reunião leva a senha de entrada. */
    private static function salaSemSenha(?string $link): string
    {
        return (string) preg_replace(['/[?#].*$/s', '#^(https?://)[^/]*@#i'], ['', '$1'], (string) $link);
    }

    /**
     * Uma linha por unidade que votou, em ordem de unidade ("2" antes de "10"). O bloco vem na frente em todas quando a
     * assembleia repete identificação em blocos diferentes.
     *
     * @return list<PresenteNaLista>
     */
    private function presentes(Assembleia $assembleia, bool $comCpf): array
    {
        $comBloco = [] !== IdentificacaoDaUnidade::repetidas($this->unidades->listarDaAssembleia($assembleia));
        $presentes = array_map(static fn (UnidadeDaAssembleia $u): PresenteNaLista => new PresenteNaLista(
            IdentificacaoDaUnidade::exibir($u, $comBloco),
            trim((string) $u->getResponsavel()),
            $comCpf ? PresenteNaLista::formatarCpf((string) $u->getCpf()) : '',
        ), $this->unidades->listarQueVotaram($assembleia));
        $colacao = new \Collator('pt_BR');
        $colacao->setAttribute(\Collator::NUMERIC_COLLATION, \Collator::ON);
        usort($presentes, static fn (PresenteNaLista $x, PresenteNaLista $y): int => (int) $colacao->compare($x->identificacao, $y->identificacao));

        return $presentes;
    }

    private function arquivo(ListaDePresenca $lista, int $assembleiaId, FormatoDaMinuta $formato, ?string $modeloDocx): ListaDePresencaGerada
    {
        $conteudo = FormatoDaMinuta::Pdf === $formato
            ? $this->pdf->gerar($this->html->folhaDoPdf($lista))
            : $this->docx->montar($this->conversor->converter($this->html->corpo($lista)), $modeloDocx, numerarPaginas: true);

        return new ListaDePresencaGerada($conteudo, $formato, 'lista-de-presenca-' . $assembleiaId . '.' . $formato->value);
    }
}
