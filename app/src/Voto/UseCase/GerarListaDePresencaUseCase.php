<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Shared\Service\GeradorDePdf;
use App\Voto\DTO\DadosDoCodigoDaLista;
use App\Voto\DTO\ListaDePresenca;
use App\Voto\DTO\ListaDePresencaGerada;
use App\Voto\DTO\PresencaPorPauta;
use App\Voto\DTO\PresenteNaLista;
use App\Voto\DTO\ValidacaoDaLista;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Enum\EstadoDaAssembleia;
use App\Voto\Enum\EstadoDaPauta;
use App\Voto\Enum\FormatoDaMinuta;
use App\Voto\Exception\AssembleiaNaoEncontradaException;
use App\Voto\Exception\ModeloDeAtaInvalidoException;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Exception\SemPermissaoParaVerAsUnidadesException;
use App\Voto\Repository\AssembleiaRepository;
use App\Voto\Service\AcessoAAssembleia;
use App\Voto\Service\CodigoDaListaDePresenca;
use App\Voto\Service\ConversorDaMinutaParaDocx;
use App\Voto\Service\DocxDaMinuta;
use App\Voto\Service\EnderecoPublicoDaAssembleia;
use App\Voto\Service\HtmlDaListaDePresenca;
use App\Voto\Service\PresentesDaAssembleia;
use App\Voto\Service\QrCodeDaAssembleia;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Lista de presença da assembleia em Word (com o papel timbrado, se enviado) ou PDF, para compor os documentos de registro
 * em cartório (pedido e modelo de 14/12/2026): quem usou a cédula durante a assembleia ou votou, com a unidade, o nome, o CPF (se
 * pedido) e o espaço da assinatura. Pelo caminho da minuta de ata; não grava arquivo.
 *
 * Quem votou: a mesma base da relação de votantes da ata, isto é, sem pauta retirada nem cancelada. Uma linha por
 * unidade. Com presença registrada pela cédula, traz também "Votaram em cada pauta", só números (spec
 * voto-presenca-1612, seção 8). SIGILO: lê só se a unidade participou, nunca opção, contador, voto nominal nem hora de voto.
 *
 * Quem emite: comissão, auditoria e Administração ({@see AcessoAAssembleia::podeEmitirListaDePresenca()}), senão 403. 404
 * para outro escritório, rascunho e cenário sem lista de votantes. Arquivada pode: o cartório vem depois da assembleia.
 * Cada emissão vai para o `audit_log`, só com ids e se o CPF foi incluído.
 *
 * No fim vai o código de validação com QR ({@see CodigoDaListaDePresenca}), que {@see ValidarListaDePresencaUseCase} confere.
 */
final class GerarListaDePresencaUseCase
{
    public const NINGUEM_PARTICIPOU = 'Ninguém está presente ainda: a lista de presença sai depois da primeira presença.';

    public function __construct(
        private readonly AssembleiaRepository $assembleias,
        private readonly PresentesDaAssembleia $presentes,
        private readonly CodigoDaListaDePresenca $codigo,
        private readonly EnderecoPublicoDaAssembleia $endereco,
        private readonly QrCodeDaAssembleia $qr,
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
     * @throws OperacaoInvalidaNaAssembleiaException   ninguém presente ainda, ou histórico da assembleia excluído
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

        $pautas = PresentesDaAssembleia::pautasQueContam($assembleia);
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

    /** @param list<PautaDaAssembleia> $pautas */
    private function montar(Assembleia $assembleia, array $pautas, bool $comCpf): ListaDePresenca
    {
        $presentes = $this->presentes->listar($assembleia);
        if ([] === $presentes) {
            throw new OperacaoInvalidaNaAssembleiaException(self::NINGUEM_PARTICIPOU);
        }
        $parcial = [] !== array_filter($pautas, static fn (PautaDaAssembleia $p): bool => EstadoDaPauta::Encerrada !== $p->getEstado());
        $primeira = PresentesDaAssembleia::primeiraAberta($assembleia);
        $agora = $this->relogio->now();
        $porPauta = $this->presentes->porPauta($assembleia);

        return new ListaDePresenca(
            assembleia: $assembleia->getTitulo(),
            entidade: trim((string) $assembleia->getEntidadeNome()),
            cenario: $assembleia->getCenario(),
            rotuloUnidade: $assembleia->getRotuloUnidade(),
            simulacao: $assembleia->isSimulacao(),
            parcial: $parcial,
            comCpf: $comCpf,
            inicio: $primeira?->getAbertaEm(),
            convocacao: $primeira?->getConvocacao(),
            salaVirtual: self::salaSemSenha($assembleia->getLinkSalaVirtual()),
            presentes: $comCpf ? $presentes : array_map(static fn (PresenteNaLista $p): PresenteNaLista => new PresenteNaLista($p->identificacao, $p->nome, ''), $presentes),
            emitidaEm: $agora,
            validacao: $this->validacao($assembleia, $presentes, $porPauta, $parcial, $agora),
            porPauta: $porPauta,
            comPresenca: $this->presentes->comPresencaRegistrada($assembleia),
        );
    }

    /** O endereço da sala sem `usuario:senha@` e sem o que vem depois do "?", onde o link de reunião leva a senha de entrada. */
    private static function salaSemSenha(?string $link): string
    {
        return (string) preg_replace(['/[?#].*$/s', '#^(https?://)[^/]*@#i'], ['', '$1'], (string) $link);
    }

    /**
     * @param list<PresenteNaLista>  $presentes
     * @param list<PresencaPorPauta> $porPauta
     */
    private function validacao(Assembleia $assembleia, array $presentes, array $porPauta, bool $parcial, \DateTimeImmutable $agora): ValidacaoDaLista
    {
        $codigo = $this->codigo->emitir(new DadosDoCodigoDaLista(
            (int) $assembleia->getId(),
            $agora,
            $parcial,
            \count($presentes),
            $this->codigo->resumir($assembleia->getTitulo(), (string) $assembleia->getEntidadeNome(), PresentesDaAssembleia::primeiraAberta($assembleia)?->getAbertaEm(), $presentes, $porPauta),
        ));

        return new ValidacaoDaLista($codigo, $this->endereco->daValidacaoDaLista(), $this->qr->png($this->endereco->daValidacaoDaLista($codigo)));
    }

    private function arquivo(ListaDePresenca $lista, int $assembleiaId, FormatoDaMinuta $formato, ?string $modeloDocx): ListaDePresencaGerada
    {
        $conteudo = FormatoDaMinuta::Pdf === $formato
            ? $this->pdf->gerar($this->html->folhaDoPdf($lista))
            : $this->docx->montar($this->conversor->converter($this->html->corpo($lista)), $modeloDocx, numerarPaginas: true, imagem: $lista->validacao->qr);

        return new ListaDePresencaGerada($conteudo, $formato, 'lista-de-presenca-' . $assembleiaId . '.' . $formato->value);
    }
}
