<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Shared\Armazenamento\ArmazenamentoDeArquivos;
use App\Shared\Armazenamento\Exception\ArquivoNaoEncontrado;
use App\Shared\Armazenamento\ChaveDeArquivo;
use App\Shared\Armazenamento\FonteDeConteudo;
use App\Shared\Armazenamento\RemocaoAposTransacao;
use App\Shared\Doctrine\Transacao\TransacaoComArquivoNovo;
use App\Whatsapp\Armazenamento\ChavesDeWhatsapp;
use App\Whatsapp\Entity\AnexoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Enum\DirecaoDaMensagem;
use App\Whatsapp\Enum\SituacaoDoAnexo;
use App\Whatsapp\Enum\TipoDeMensagem;
use App\Whatsapp\Exception\ConversaDeOutroResponsavel;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\Exception\EnvioRecusado;
use App\Whatsapp\Exception\MensagemNaoEncontrada;
use App\Whatsapp\Repository\MensagemDoWhatsappRepository;
use App\Whatsapp\Service\PapelNaTrilha;
use App\Whatsapp\Service\SaidaDaCentral;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use App\Whatsapp\Service\VisibilidadeDasConversas;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * "Encaminhar" (F69, F93) e o encaminhar em lote da seleção (F70), na central (PR 2.4a).
 *
 * 1. Até 20 mensagens, todas de conversas que a pessoa vê (B4); a de destino passa pelas regras de envio
 *    ({@see SaidaDaCentral}).
 * 2. Encaminha texto (do cliente ou do escritório), arquivo e cartão de contato. Não encaminha nota interna, mensagem
 *    apagada, lugar, modelo nem aviso do sistema; arquivo que não está mais guardado também não.
 * 3. O texto vai como "Encaminhado: {texto}" (como no desenho); o arquivo vai com a legenda, numa CÓPIA própria (apagar
 *    um não apaga o outro); o cartão vai igual. Tudo como mensagem de quem encaminhou, na ordem original (o id desempata o
 *    mesmo segundo).
 * 4. A trilha registra nas duas conversas (de onde e para onde), sem texto (O4).
 */
final readonly class EncaminharMensagensDaCentralUseCase
{
    public const MAXIMO = 20;
    private const CONTEXTO = 'whatsapp: arquivo encaminhado pela central';
    private const NAO_ENCAMINHA = 'Esta mensagem não pode ser encaminhada.';

    public function __construct(
        private SaidaDaCentral $saida,
        private MensagemDoWhatsappRepository $mensagens,
        private VisibilidadeDasConversas $visibilidade,
        private ArmazenamentoDeArquivos $armazenamento,
        private TransacaoComArquivoNovo $transacao,
        private RemocaoAposTransacao $remocao,
        private TrilhaDoWhatsapp $trilha,
        private PapelNaTrilha $papel,
        private ClockInterface $relogio,
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * @param list<int> $mensagemIds
     *
     * @return list<MensagemDoWhatsapp> as mensagens novas, na conversa de destino
     *
     * @throws MensagemNaoEncontrada
     * @throws ConversaNaoEncontrada
     * @throws ConversaDeOutroResponsavel
     * @throws EnvioRecusado
     * @throws \InvalidArgumentException nada escolhido, demais, ou mensagem que não se encaminha
     */
    public function executar(User $usuario, Tenant $tenant, array $mensagemIds, int $conversaDestinoId): array
    {
        [$originais, $anexos] = $this->originais($usuario, $tenant, $mensagemIds);
        $destino = $this->saida->conversaParaEnviar($usuario, $tenant, $conversaDestinoId);
        [$novas, $anexosNovos, $gravados] = $this->copiar($usuario, $tenant, $destino, $originais, $anexos);

        $gravou = $this->transacao->executar(
            function () use ($usuario, $tenant, $destino, $originais, $novas, $anexosNovos): bool {
                if (!$this->originaisContinuam($originais)) {
                    return false;
                }
                foreach ($anexosNovos as $anexo) {
                    $this->saida->persistir($anexo);
                }
                $this->registrar($usuario, $tenant, $destino, $originais, $novas);

                return true;
            },
            static fn (): array => $gravados,
            self::CONTEXTO,
        );
        if (!$gravou) {
            // Nada foi gravado no banco: as cópias dos arquivos saem agora.
            $this->remocao->remover($gravados, self::CONTEXTO . ': original apagado durante o encaminhamento');

            throw new \InvalidArgumentException(self::NAO_ENCAMINHA);
        }

        return $novas;
    }

    /**
     * Trava os originais (em ordem de id) e relê: se um foi apagado enquanto as cópias subiam ("Apagar aqui" ou o B6,
     * que trava as mesmas linhas antes de apagar), nada se grava. Quem chega depois espera esta transação e já vê as
     * cópias. Dentro da transação.
     *
     * @param list<MensagemDoWhatsapp> $originais
     */
    private function originaisContinuam(array $originais): bool
    {
        $porId = $originais;
        usort($porId, static fn (MensagemDoWhatsapp $a, MensagemDoWhatsapp $b): int => $a->getId() <=> $b->getId());
        foreach ($porId as $original) {
            $this->em->refresh($original, LockMode::PESSIMISTIC_WRITE);
            if ($original->estaApagada()) {
                return false;
            }
        }

        return true;
    }

    /**
     * As mensagens escolhidas, na ordem em que aconteceram, só se a pessoa vê todas e todas se encaminham.
     *
     * @param list<int> $mensagemIds
     *
     * @return array{list<MensagemDoWhatsapp>, array<int, AnexoDoWhatsapp>}
     */
    private function originais(User $usuario, Tenant $tenant, array $mensagemIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $mensagemIds)));
        if ([] === $ids) {
            throw new \InvalidArgumentException('Escolha as mensagens para encaminhar.');
        }
        if (\count($ids) > self::MAXIMO) {
            throw new \InvalidArgumentException('Encaminhe no máximo 20 mensagens por vez.');
        }
        $originais = $this->mensagens->doEscritorioNaOrdem($tenant, $ids);
        if (\count($originais) !== \count($ids)) {
            throw new MensagemNaoEncontrada();
        }
        foreach ($originais as $original) {
            if (TipoDeMensagem::Reacao === $original->getTipo() || !$this->visibilidade->podeVer($usuario, $tenant, $original->getConversa())) {
                throw new MensagemNaoEncontrada();
            }
        }
        $anexos = $this->mensagens->anexosDas($tenant, $ids);
        foreach ($originais as $original) {
            self::exigirEncaminhavel($original, $anexos[(int) $original->getId()] ?? null);
        }

        return [$originais, $anexos];
    }

    /**
     * As mensagens novas e as cópias dos arquivos, ANTES da transação. Se algo falhar no meio, as cópias que já
     * subiram saem agora (nada foi gravado no banco).
     *
     * @param list<MensagemDoWhatsapp>      $originais
     * @param array<int, AnexoDoWhatsapp>   $anexos
     *
     * @return array{list<MensagemDoWhatsapp>, list<AnexoDoWhatsapp>, list<ChaveDeArquivo>}
     */
    private function copiar(User $usuario, Tenant $tenant, ConversaDoWhatsapp $destino, array $originais, array $anexos): array
    {
        $agora = \DateTimeImmutable::createFromInterface($this->relogio->now());
        $novas = [];
        $anexosNovos = [];
        $gravados = [];
        try {
            foreach ($originais as $i => $original) {
                $nova = $this->copia($usuario, $destino, $original, $agora->modify('+' . $i . ' millisecond'));
                $anexo = $anexos[(int) $original->getId()] ?? null;
                if ($original->getTipo()->enviavelComArquivo() && null !== $anexo) {
                    [$anexoNovo, $chave] = $this->copiarArquivo($tenant, $nova, $anexo);
                    $gravados[] = $chave;
                    $anexosNovos[] = $anexoNovo;
                }
                $novas[] = $nova;
            }
        } catch (\Throwable $e) {
            $this->remocao->remover($gravados, self::CONTEXTO . ': encaminhamento interrompido');

            throw $e;
        }

        return [$novas, $anexosNovos, $gravados];
    }

    /**
     * A saída na conversa de destino e o registro na trilha das duas pontas. Dentro da transação.
     *
     * @param list<MensagemDoWhatsapp> $originais
     * @param list<MensagemDoWhatsapp> $novas
     */
    private function registrar(User $usuario, Tenant $tenant, ConversaDoWhatsapp $destino, array $originais, array $novas): void
    {
        $deConversas = $this->idsDasConversas($originais);
        $this->saida->registrar(
            $usuario,
            $tenant,
            $destino,
            $novas,
            'mensagens_encaminhadas',
            ['de_conversa_ids' => array_keys($deConversas), 'quantidade' => \count($novas)],
            CategoriaDaTrilha::Encaminhamento,
        );
        $papel = $this->papel->de($usuario, $tenant);
        foreach ($deConversas as $conversaId => $originaisDaConversa) {
            $this->trilha->acrescentar(
                $tenant,
                CategoriaDaTrilha::Encaminhamento,
                'mensagens_encaminhadas_para',
                ['mensagem_ids' => $originaisDaConversa, 'para_conversa_id' => $destino->getId()],
                $usuario,
                $papel,
                $conversaId,
            );
        }
    }

    private static function exigirEncaminhavel(MensagemDoWhatsapp $original, ?AnexoDoWhatsapp $anexo): void
    {
        if (DirecaoDaMensagem::Nota === $original->getDirecao() || $original->estaApagada()) {
            throw new \InvalidArgumentException(self::NAO_ENCAMINHA);
        }
        $tipo = $original->getTipo();
        if ($tipo->enviavelComArquivo()) {
            if (null === $anexo || SituacaoDoAnexo::Disponivel !== $anexo->getSituacao() || null === $anexo->getChave()) {
                throw new \InvalidArgumentException('O arquivo de uma das mensagens não está mais disponível.');
            }

            return;
        }
        if (TipoDeMensagem::Contato === $tipo) {
            if ([] === self::cartoesValidos($original)) {
                throw new \InvalidArgumentException(self::NAO_ENCAMINHA);
            }

            return;
        }
        $texto = $original->getTexto();
        if (TipoDeMensagem::Texto !== $tipo || null === $texto || '' === trim($texto)) {
            throw new \InvalidArgumentException(self::NAO_ENCAMINHA);
        }
    }

    private function copia(User $usuario, ConversaDoWhatsapp $destino, MensagemDoWhatsapp $original, \DateTimeImmutable $momento): MensagemDoWhatsapp
    {
        $atendimento = $destino->getAtendimentoAtual();
        $tipo = $original->getTipo();
        if ($tipo->enviavelComArquivo()) {
            $legenda = $original->getTexto();
            if (null !== $legenda) {
                $legenda = mb_substr($legenda, 0, MensagemDoWhatsapp::MAX_LEGENDA);
            }

            return MensagemDoWhatsapp::comArquivo($destino, $atendimento, $tipo, $legenda, $usuario, $momento, $original);
        }
        if (TipoDeMensagem::Contato === $tipo) {
            return MensagemDoWhatsapp::contatoEnviado($destino, $atendimento, self::cartoesValidos($original), $usuario, $momento, $original);
        }

        return MensagemDoWhatsapp::textoEncaminhado($destino, $atendimento, $original, $usuario, $momento);
    }

    /**
     * Uma cópia própria do arquivo, com chave nova do escritório: apagar o original não apaga o encaminhado.
     *
     * @return array{0: AnexoDoWhatsapp, 1: ChaveDeArquivo}
     */
    private function copiarArquivo(Tenant $tenant, MensagemDoWhatsapp $nova, AnexoDoWhatsapp $original): array
    {
        $anexo = new AnexoDoWhatsapp($tenant, $nova, null, $original->getMime(), $original->getNomeOriginal());
        $extensao = pathinfo((string) $original->getChave(), \PATHINFO_EXTENSION);
        try {
            $stream = $this->armazenamento->abrir(ChavesDeWhatsapp::anexo($original));
        } catch (ArquivoNaoEncontrado) {
            throw new \InvalidArgumentException('O arquivo de uma das mensagens não está mais disponível.');
        }
        try {
            $armazenado = $this->armazenamento->gravar(ChavesDeWhatsapp::novoAnexo($anexo, $extensao), FonteDeConteudo::deStream($stream));
        } finally {
            if (\is_resource($stream)) {
                fclose($stream);
            }
        }
        $anexo->disponibilizar($armazenado->chave->nome, $armazenado->tamanhoBytes, $original->getMime(), (string) $original->getSha256());

        return [$anexo, $armazenado->chave];
    }

    /** @return list<array{nome: string, telefones: list<string>}> */
    private static function cartoesValidos(MensagemDoWhatsapp $original): array
    {
        return array_values(array_filter(
            $original->getContatoCompartilhado() ?? [],
            static fn (array $cartao): bool => '' !== trim($cartao['nome']) && [] !== $cartao['telefones'],
        ));
    }

    /**
     * @param list<MensagemDoWhatsapp> $originais
     *
     * @return array<int, list<int>> id da conversa de origem => ids das mensagens encaminhadas dela
     */
    private function idsDasConversas(array $originais): array
    {
        $porConversa = [];
        foreach ($originais as $original) {
            $porConversa[(int) $original->getConversa()->getId()][] = (int) $original->getId();
        }

        return $porConversa;
    }
}
