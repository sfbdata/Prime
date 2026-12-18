<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Pasta\Armazenamento\ChavesDePasta;
use App\Pasta\Armazenamento\GeradorDeCodigoDeDocumento;
use App\Pasta\Entity\ArquivoArmazenado;
use App\Pasta\Entity\Pasta;
use App\Pasta\Entity\PastaDocumento;
use App\Pasta\Service\AvisoDePastaAcompanhada;
use App\Pasta\Service\RegistroDoSistemaNaPasta;
use App\Shared\Armazenamento\ArmazenamentoDeArquivos;
use App\Shared\Armazenamento\Exception\ArquivoNaoEncontrado;
use App\Shared\Armazenamento\FonteDeConteudo;
use App\Shared\Doctrine\Transacao\TransacaoComArquivoNovo;
use App\Sync\Service\SincronizacaoPastaDispatcher;
use App\Whatsapp\Armazenamento\ChavesDeWhatsapp;
use App\Whatsapp\Entity\AnexoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Exception\ConversaDeOutroResponsavel;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\Exception\PastaRecusadaNaConversa;
use App\Whatsapp\Repository\MensagemDoWhatsappRepository;
use App\Whatsapp\Service\ConversaDoPainelDoContato;
use App\Whatsapp\Service\PapelNaTrilha;
use App\Whatsapp\Service\PastaDaConversa;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * "Guardar na pasta" da janela do arquivo (F86; PR 2.4b): o arquivo recebido ou enviado pela conversa vira documento
 * da pasta vinculada, nos passos do vínculo da Assinatura (`ArquivoAssinadoNaPasta`): cópia por chave para uma chave
 * nova da pasta (FORA da transação), código DOC, cartão `whatsapp` no Registro, nota do desenho na conversa
 * ("Arquivo X guardado na pasta P.") e trilha só com ids. Depois do COMMIT: aviso de quem acompanha e Drive.
 */
final readonly class GuardarArquivoNaPastaUseCase
{
    private const CONTEXTO = 'arquivo do WhatsApp guardado na pasta';

    public function __construct(
        private EntityManagerInterface $em,
        private ConversaDoPainelDoContato $conversaDoPainel,
        private PastaDaConversa $pastaDaConversa,
        private MensagemDoWhatsappRepository $mensagens,
        private ArmazenamentoDeArquivos $armazenamento,
        private GeradorDeCodigoDeDocumento $codigos,
        private TransacaoComArquivoNovo $transacao,
        private RegistroDoSistemaNaPasta $registro,
        private TrilhaDoWhatsapp $trilha,
        private PapelNaTrilha $papel,
        private ClockInterface $relogio,
        private ?AvisoDePastaAcompanhada $aviso = null,
        private ?SincronizacaoPastaDispatcher $drive = null,
    ) {
    }

    /**
     * @throws ConversaNaoEncontrada conversa que a pessoa não vê ou arquivo de outra conversa, indisponível ou apagado
     * @throws ConversaDeOutroResponsavel
     * @throws PastaRecusadaNaConversa
     * @throws \InvalidArgumentException o arquivo não existe mais no armazenamento
     */
    public function executar(User $usuario, Tenant $tenant, int $conversaId, int $anexoId): PastaDocumento
    {
        $conversa = $this->conversaDoPainel->paraMudar($usuario, $tenant, $conversaId);
        $pasta = $this->pastaDaConversa->vinculadaParaMovimentar($usuario, $conversa);
        $anexo = $this->mensagens->anexoDoPainel($conversa, $anexoId) ?? throw new ConversaNaoEncontrada();
        $documento = $this->copiar($anexo, $pasta, $usuario, $tenant);
        $chave = ChavesDePasta::documento($documento);

        $this->transacao->executar(function () use ($usuario, $tenant, $conversa, $pasta, $anexo, $documento): void {
            $this->guardar($usuario, $tenant, $conversa, $pasta, $anexo, $documento);
        }, static fn (): array => [$chave], self::CONTEXTO);

        $this->aviso?->aoIncluirDocumento($documento, $pasta, $tenant, $usuario);
        $this->drive?->despachar($pasta, $usuario, $tenant);

        return $documento;
    }

    /** A cópia por chave e o documento da pasta, ainda não persistido. O código DOC sai antes: se falhar, não sobra arquivo. */
    private function copiar(AnexoDoWhatsapp $anexo, Pasta $pasta, User $usuario, Tenant $tenant): PastaDocumento
    {
        $origem = $this->abrirOrigem($anexo);
        $documento = (new PastaDocumento())->setTenant($tenant);
        $codigo = $this->codigos->gerar((int) $tenant->getId());
        $extensao = pathinfo((string) $anexo->getChave(), \PATHINFO_EXTENSION) ?: 'bin';
        try {
            $gravado = $this->armazenamento->gravar(ChavesDePasta::novoDocumento($documento, $extensao), FonteDeConteudo::deStream($origem));
        } finally {
            if (\is_resource($origem)) {
                fclose($origem);
            }
        }
        $nome = $anexo->getNomeOriginal() ?? ('arquivo.' . $extensao);

        return $documento->setPasta($pasta)->setTitulo($nome)->setNomeOriginal($nome)->setCategoria(PastaDocumento::CATEGORIA_DEMAIS)
            ->setCaminhoArquivo($gravado->chave->nome)->setMimeType($anexo->getMime())->setTamanhoBytes($gravado->tamanhoBytes)
            ->setSha256($anexo->getSha256())->setEnviadoPor($usuario)
            ->setArquivo(new ArquivoArmazenado($tenant, $codigo, $gravado->chave->nome, $gravado->tamanhoBytes, $anexo->getSha256()));
    }

    /**
     * O arquivo da conversa, aberto para a cópia. Se ele não existe mais no armazenamento (a ausência provada), a tela
     * recebe a frase em vez de erro 500; falha do armazenamento continua subindo (D10).
     *
     * @return resource
     */
    private function abrirOrigem(AnexoDoWhatsapp $anexo): mixed
    {
        try {
            return $this->armazenamento->abrir(ChavesDeWhatsapp::anexo($anexo));
        } catch (ArquivoNaoEncontrado $e) {
            throw new \InvalidArgumentException('Este arquivo não está mais disponível para guardar na pasta.', 0, $e);
        }
    }

    private function guardar(User $usuario, Tenant $tenant, ConversaDoWhatsapp $conversa, Pasta $pasta, AnexoDoWhatsapp $anexo, PastaDocumento $documento): void
    {
        $this->em->persist($documento->getArquivo() ?? throw new \LogicException('Documento da pasta sem arquivo.'));
        $this->em->persist($documento);
        $nome = $documento->getNomeOriginal();
        $quem = $this->pastaDaConversa->quem($conversa->getContato());
        $this->registro->registrar($pasta, $usuario, 'whatsapp', \sprintf('Arquivo %s da conversa do WhatsApp com %s guardado nos documentos da pasta.', $nome, $quem));
        $agora = \DateTimeImmutable::createFromInterface($this->relogio->now());
        $nota = \sprintf('Arquivo %s guardado na pasta %s.', $nome, PastaDaConversa::texto($pasta));
        $this->em->persist(MensagemDoWhatsapp::nota($conversa, $conversa->getAtendimentoAtual(), $nota, $usuario, $agora));
        $this->em->flush();
        $dados = ['pasta_id' => $pasta->getId(), 'anexo_id' => $anexo->getId(), 'documento_id' => $documento->getId()];
        $this->trilha->acrescentar($tenant, CategoriaDaTrilha::Pasta, 'arquivo_guardado_na_pasta', $dados, $usuario, $this->papel->de($usuario, $tenant), $conversa->getId());
    }
}
