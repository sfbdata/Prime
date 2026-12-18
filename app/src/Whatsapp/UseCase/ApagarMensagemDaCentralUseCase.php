<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Shared\Armazenamento\ChaveDeArquivo;
use App\Shared\Armazenamento\RemocaoAposTransacao;
use App\Whatsapp\Armazenamento\ChavesDeWhatsapp;
use App\Whatsapp\Entity\AnexoDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Enum\SituacaoDoAnexo;
use App\Whatsapp\Enum\TipoDeMensagem;
use App\Whatsapp\Exception\ConversaDeOutroResponsavel;
use App\Whatsapp\Exception\MensagemNaoEncontrada;
use App\Whatsapp\Repository\MensagemDoWhatsappRepository;
use App\Whatsapp\Service\MensagemNaCentral;
use App\Whatsapp\Service\PapelNaTrilha;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * "Apagar aqui, para a equipe" (F68, F69) e "apagar o arquivo da conversa" (F86), na central (PR 2.4a).
 *
 * A Meta não apaga a mensagem no celular do contato (B7): o apagamento é só no BlueJus, para a equipe toda.
 *
 * 1. A mensagem é do escritório e a pessoa vê a conversa (B4); na conversa aberta de outro responsável, só o primário
 *    apaga (V4).
 * 2. Apagar a mensagem tira o conteúdo (texto, cartão, lugar), a estrela e o destaque, e o arquivo dela; o balão mostra
 *    quem apagou e quando. Apagar o arquivo tira só o arquivo, sem pedir confirmação, e deixa a nota do desenho na
 *    conversa.
 * 3. O arquivo sai do armazenamento só DEPOIS do commit ({@see RemocaoAposTransacao}).
 * 4. A trilha registra o fato, sem texto nem nome de arquivo (O4).
 */
final readonly class ApagarMensagemDaCentralUseCase
{
    public const NOTA_DO_ARQUIVO_APAGADO = 'Arquivo %s apagado da conversa.';
    /**
     * Na cópia encaminhada, o nome do arquivo é de outro contato: a nota não o repete, porque o B6 daquele contato não
     * alcança uma nota desta conversa.
     */
    public const NOTA_DO_ARQUIVO_ENCAMINHADO_APAGADO = 'Arquivo encaminhado apagado da conversa.';
    private const JA_APAGADA = 'Esta mensagem já foi apagada.';
    private const CONTEXTO = 'whatsapp: apagado na central';
    private const SEM_ARQUIVO = 'Esta mensagem não tem arquivo para apagar.';

    public function __construct(
        private MensagemNaCentral $mensagensNaCentral,
        private MensagemDoWhatsappRepository $mensagens,
        private EntityManagerInterface $em,
        private TrilhaDoWhatsapp $trilha,
        private PapelNaTrilha $papel,
        private RemocaoAposTransacao $remocao,
        private ClockInterface $relogio,
    ) {
    }

    /**
     * @throws MensagemNaoEncontrada
     * @throws ConversaDeOutroResponsavel
     * @throws \InvalidArgumentException mensagem já apagada
     */
    public function mensagem(User $usuario, Tenant $tenant, int $mensagemId): MensagemDoWhatsapp
    {
        $mensagem = $this->paraApagar($usuario, $tenant, $mensagemId);
        if ($mensagem->estaApagada()) {
            throw new \InvalidArgumentException(self::JA_APAGADA);
        }
        $anexo = $this->anexoDa($tenant, $mensagem);

        $apagado = $this->em->wrapInTransaction(function () use ($usuario, $tenant, $mensagem, $anexo): array {
            // Trava a mensagem e relê: dois "Apagar aqui" ao mesmo tempo (ou o B6 no meio) não gravam duas vezes.
            $this->em->refresh($mensagem, LockMode::PESSIMISTIC_WRITE);
            if ($mensagem->estaApagada()) {
                return ['apagou' => false, 'chave' => null];
            }
            $agora = \DateTimeImmutable::createFromInterface($this->relogio->now());
            ['chave' => $chave] = $this->apagarAnexoTravado($anexo, $usuario, $agora);
            $mensagem->apagarNoSistema($usuario, $agora);
            $mensagem->getConversa()->esquecerResumoSeForDa($mensagem->getMomento());
            $this->em->flush();
            $this->naTrilha($usuario, $tenant, 'mensagem_apagada', $mensagem, null !== $chave);
            $this->em->flush();

            return ['apagou' => true, 'chave' => $chave];
        });
        if (!$apagado['apagou']) {
            throw new \InvalidArgumentException(self::JA_APAGADA);
        }
        if (null !== $apagado['chave']) {
            $this->remocao->remover([$apagado['chave']], self::CONTEXTO . ': mensagem');
        }

        return $mensagem;
    }

    /**
     * @throws MensagemNaoEncontrada
     * @throws ConversaDeOutroResponsavel
     * @throws \InvalidArgumentException a mensagem não tem arquivo guardado
     */
    public function arquivo(User $usuario, Tenant $tenant, int $mensagemId): MensagemDoWhatsapp
    {
        $mensagem = $this->paraApagar($usuario, $tenant, $mensagemId);
        $anexo = $this->anexoDa($tenant, $mensagem);
        if (null === $anexo || SituacaoDoAnexo::Apagado === $anexo->getSituacao()) {
            throw new \InvalidArgumentException(self::SEM_ARQUIVO);
        }

        $resultado = $this->em->wrapInTransaction(function () use ($usuario, $tenant, $mensagem, $anexo): array {
            $agora = \DateTimeImmutable::createFromInterface($this->relogio->now());
            ['apagou' => $apagou, 'chave' => $chave, 'nome' => $nome] = $this->apagarAnexoTravado($anexo, $usuario, $agora);
            if (!$apagou) {
                return ['apagou' => false, 'chave' => null];
            }
            $conversa = $mensagem->getConversa();
            $this->em->persist(MensagemDoWhatsapp::nota($conversa, $conversa->getAtendimentoAtual(), self::notaDoArquivo($mensagem, $nome), $usuario, $agora));
            $this->em->flush();
            $this->naTrilha($usuario, $tenant, 'arquivo_apagado', $mensagem, null !== $chave);
            $this->em->flush();

            return ['apagou' => true, 'chave' => $chave];
        });
        if (!$resultado['apagou']) {
            throw new \InvalidArgumentException(self::SEM_ARQUIVO);
        }
        if (null !== $resultado['chave']) {
            $this->remocao->remover([$resultado['chave']], self::CONTEXTO . ': arquivo');
        }

        return $mensagem;
    }

    /** O aviso do sistema (tipo `sistema`) é registro da plataforma e não se apaga pela central. */
    private function paraApagar(User $usuario, Tenant $tenant, int $mensagemId): MensagemDoWhatsapp
    {
        $mensagem = $this->mensagensNaCentral->paraMudar($usuario, $tenant, $mensagemId);
        if (TipoDeMensagem::Sistema === $mensagem->getTipo()) {
            throw new \InvalidArgumentException('Aviso do sistema não pode ser apagado.');
        }

        return $mensagem;
    }

    /**
     * Trava a linha do anexo e relê (o download que termina agora espera e não ressuscita o arquivo), monta a chave
     * ANTES de apagar (depois a linha já não a tem) e apaga. Dentro da transação. `apagou` é falso quando não havia
     * anexo ou ele já estava apagado.
     *
     * @return array{apagou: bool, chave: ?ChaveDeArquivo, nome: string}
     */
    private function apagarAnexoTravado(?AnexoDoWhatsapp $anexo, User $usuario, \DateTimeImmutable $agora): array
    {
        if (null === $anexo) {
            return ['apagou' => false, 'chave' => null, 'nome' => ''];
        }
        $this->em->refresh($anexo, LockMode::PESSIMISTIC_WRITE);
        if (SituacaoDoAnexo::Apagado === $anexo->getSituacao()) {
            return ['apagou' => false, 'chave' => null, 'nome' => ''];
        }
        $chave = null === $anexo->getChave() ? null : ChavesDeWhatsapp::anexo($anexo);
        $nome = $anexo->getNomeOriginal() ?? 'sem nome';
        $anexo->apagar($usuario, $agora);

        return ['apagou' => true, 'chave' => $chave, 'nome' => $nome];
    }

    /** O registro na trilha, sem texto nem nome de arquivo: só o id da mensagem e se havia arquivo. */
    private function naTrilha(User $usuario, Tenant $tenant, string $acao, MensagemDoWhatsapp $mensagem, bool $comArquivo): void
    {
        $this->trilha->acrescentar(
            $tenant,
            CategoriaDaTrilha::Apagamento,
            $acao,
            ['mensagem_id' => $mensagem->getId(), 'com_arquivo' => $comArquivo],
            $usuario,
            $this->papel->de($usuario, $tenant),
            $mensagem->getConversa()->getId(),
        );
    }

    private static function notaDoArquivo(MensagemDoWhatsapp $mensagem, string $nome): string
    {
        return null === $mensagem->getEncaminhadaDe()
            ? \sprintf(self::NOTA_DO_ARQUIVO_APAGADO, $nome)
            : self::NOTA_DO_ARQUIVO_ENCAMINHADO_APAGADO;
    }

    private function anexoDa(Tenant $tenant, MensagemDoWhatsapp $mensagem): ?AnexoDoWhatsapp
    {
        return $this->mensagens->anexosDas($tenant, [(int) $mensagem->getId()])[(int) $mensagem->getId()] ?? null;
    }
}
