<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Shared\Armazenamento\ArmazenamentoDeArquivos;
use App\Shared\Armazenamento\RemocaoAposTransacao;
use App\Shared\Doctrine\Transacao\TransacaoComArquivoNovo;
use App\Shared\Http\FonteDeUploadHttp;
use App\Whatsapp\Armazenamento\ChavesDeWhatsapp;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Exception\ConversaDeOutroResponsavel;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\Service\ConversaDoPainelDoContato;
use App\Whatsapp\Service\PapelNaTrilha;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * "Adicionar foto" / "Trocar foto" do painel (F78; PR 2.4b). A Meta não entrega a foto do cliente (A6): vale só a que a
 * equipe escolhe. A tela já recorta e reduz (96 x 96, JPEG, como no desenho); aqui o servidor confere que é imagem e o
 * tamanho. O arquivo vai pela chave do escritório; a foto anterior sai só depois do COMMIT.
 */
final readonly class TrocarFotoDoContatoUseCase
{
    public const EXTENSOES = ['jpg', 'jpeg', 'png', 'webp'];
    public const MAXIMO_BYTES = 5 * 1024 * 1024;
    private const CONTEXTO = 'foto do contato do WhatsApp';

    public function __construct(
        private ConversaDoPainelDoContato $conversaDoPainel,
        private ArmazenamentoDeArquivos $armazenamento,
        private TransacaoComArquivoNovo $transacao,
        private RemocaoAposTransacao $remocao,
        private TrilhaDoWhatsapp $trilha,
        private PapelNaTrilha $papel,
    ) {
    }

    /**
     * @throws ConversaNaoEncontrada
     * @throws ConversaDeOutroResponsavel
     * @throws \InvalidArgumentException arquivo que não é imagem ou grande demais
     */
    public function executar(User $usuario, Tenant $tenant, int $conversaId, ?UploadedFile $arquivo): void
    {
        $conversa = $this->conversaDoPainel->paraMudar($usuario, $tenant, $conversaId);
        $contato = $conversa->getContato();
        $fonte = $this->fonte($arquivo);
        $chave = $fonte->gravarEm($this->armazenamento, ChavesDeWhatsapp::novaFotoDoContato($contato, $fonte->extensao))->chave;

        $anterior = $this->transacao->executar(function () use ($usuario, $tenant, $contato, $conversa, $chave): ?string {
            $anterior = $contato->trocarFoto($chave->nome);
            $this->trilha->acrescentar($tenant, CategoriaDaTrilha::Geral, 'foto_do_contato', ['contato_id' => $contato->getId()], $usuario, $this->papel->de($usuario, $tenant), $conversa->getId());

            return $anterior;
        }, static fn (): array => [$chave], self::CONTEXTO);

        $this->removerAnterior($contato, $anterior);
    }

    private function fonte(?UploadedFile $arquivo): FonteDeUploadHttp
    {
        if (null === $arquivo || !$arquivo->isValid() || $arquivo->getSize() > self::MAXIMO_BYTES) {
            throw new \InvalidArgumentException('Escolha uma imagem de até 5 MB.');
        }
        $fonte = FonteDeUploadHttp::de($arquivo);
        if (!\in_array(strtolower($fonte->extensao), self::EXTENSOES, true)) {
            throw new \InvalidArgumentException('A foto precisa ser uma imagem JPG, PNG ou WEBP.');
        }

        return $fonte;
    }

    private function removerAnterior(ContatoDoWhatsapp $contato, ?string $anterior): void
    {
        if (null !== $anterior && '' !== $anterior) {
            $this->remocao->remover([ChavesDeWhatsapp::fotoPorNome($contato, $anterior)], self::CONTEXTO . ': foto anterior');
        }
    }
}
