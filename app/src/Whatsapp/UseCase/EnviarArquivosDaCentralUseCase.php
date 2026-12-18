<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Shared\Armazenamento\ArmazenamentoDeArquivos;
use App\Shared\Armazenamento\ChaveDeArquivo;
use App\Shared\Armazenamento\RemocaoAposTransacao;
use App\Shared\Doctrine\Transacao\TransacaoComArquivoNovo;
use App\Shared\Http\FonteDeUploadHttp;
use App\Whatsapp\Armazenamento\ChavesDeWhatsapp;
use App\Whatsapp\Entity\AnexoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\TipoDeMensagem;
use App\Whatsapp\Exception\ConversaDeOutroResponsavel;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\Exception\EnvioRecusado;
use App\Whatsapp\Service\SaidaDaCentral;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * "Anexar documento ou foto" (F90) e "Enviar vários arquivos, um a um, em fila" (F92 b), na central (PR 2.4a).
 *
 * 1. De 1 a 5 arquivos (a tela manda um por vez, na fila do navegador). Documento nos tipos que a Meta mostra (PDF,
 *    Word, Excel, PowerPoint, texto) até 60 MB (o servidor não recebe mais que isso; a Meta aceitaria 100); imagem JPG
 *    ou PNG até 5 MB (limite da Cloud API). O tipo é medido pelo CONTEÚDO, não pelo nome.
 * 2. A conversa passa pelas regras de envio ({@see SaidaDaCentral}): visível, não de outro responsável, janela aberta.
 * 3. Cada arquivo vira uma mensagem `pendente` com o anexo guardado (chave do escritório), na ordem (o id desempata o
 *    mesmo segundo); a legenda vai só no primeiro. Os arquivos são gravados antes da transação e só saem se o COMMIT
 *    falhou ({@see TransacaoComArquivoNovo}).
 * 4. A fila sobe cada arquivo para a Meta e envia; a trilha registra quantos, sem nomes nem texto.
 */
final readonly class EnviarArquivosDaCentralUseCase
{
    private const DOCUMENTO_GRANDE = 'O documento deve ter no máximo 60 MB.';
    public const MAXIMO_EM_FILA = 5;
    /** A Meta aceita 100 MB; o PHP e o nginx do servidor param antes (65 e 70 MB): subir é pendência de infraestrutura. */
    public const LIMITE_DOCUMENTO = 60 * 1024 * 1024;
    public const LIMITE_IMAGEM = 5 * 1024 * 1024;
    private const CONTEXTO = 'whatsapp: arquivo enviado pela central';

    /** O tipo medido pelo conteúdo e o que ele vira na mensagem. */
    private const ACEITOS = [
        'image/jpeg' => TipoDeMensagem::Imagem,
        'image/png' => TipoDeMensagem::Imagem,
        'application/pdf' => TipoDeMensagem::Documento,
        'application/msword' => TipoDeMensagem::Documento,
        // Word, Excel e PowerPoint antigos (.doc, .xls, .ppt) costumam ser medidos assim pelo conteúdo.
        'application/vnd.ms-office' => TipoDeMensagem::Documento,
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => TipoDeMensagem::Documento,
        'application/vnd.ms-excel' => TipoDeMensagem::Documento,
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => TipoDeMensagem::Documento,
        'application/vnd.ms-powerpoint' => TipoDeMensagem::Documento,
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => TipoDeMensagem::Documento,
        'text/plain' => TipoDeMensagem::Documento,
    ];

    public function __construct(
        private SaidaDaCentral $saida,
        private ArmazenamentoDeArquivos $armazenamento,
        private TransacaoComArquivoNovo $transacao,
        private RemocaoAposTransacao $remocao,
        private ClockInterface $relogio,
    ) {
    }

    /**
     * @param list<UploadedFile> $arquivos
     *
     * @return list<MensagemDoWhatsapp>
     *
     * @throws ConversaNaoEncontrada
     * @throws ConversaDeOutroResponsavel
     * @throws EnvioRecusado
     * @throws \InvalidArgumentException arquivo recusado (quantidade, tipo, tamanho, legenda)
     */
    public function executar(User $usuario, Tenant $tenant, int $conversaId, array $arquivos, ?string $legenda = null): array
    {
        $tipos = self::tiposAceitos($arquivos);
        $conversa = $this->saida->conversaParaEnviar($usuario, $tenant, $conversaId);
        [$mensagens, $anexos, $gravados] = $this->gravar($usuario, $tenant, $conversa, $arquivos, $tipos, $legenda);

        $this->transacao->executar(
            function () use ($usuario, $tenant, $conversa, $mensagens, $anexos): void {
                foreach ($anexos as $anexo) {
                    $this->saida->persistir($anexo);
                }
                $this->saida->registrar($usuario, $tenant, $conversa, $mensagens, 'arquivos_enviados', ['quantidade' => \count($mensagens)]);
            },
            static fn (): array => $gravados,
            self::CONTEXTO,
        );

        return $mensagens;
    }

    /**
     * @param list<UploadedFile> $arquivos
     *
     * @return list<TipoDeMensagem>
     */
    private static function tiposAceitos(array $arquivos): array
    {
        if ([] === $arquivos) {
            throw new \InvalidArgumentException('Escolha um arquivo.');
        }
        if (\count($arquivos) > self::MAXIMO_EM_FILA) {
            throw new \InvalidArgumentException('Envie no máximo 5 arquivos por vez.');
        }

        return array_map(self::tipoAceito(...), $arquivos);
    }

    /**
     * Cria as mensagens e guarda os arquivos, ANTES da transação. Se algo falhar no meio, o que já subiu sai agora
     * (nada foi gravado no banco).
     *
     * @param list<UploadedFile>     $arquivos
     * @param list<TipoDeMensagem>   $tipos
     *
     * @return array{list<MensagemDoWhatsapp>, list<AnexoDoWhatsapp>, list<ChaveDeArquivo>}
     */
    private function gravar(User $usuario, Tenant $tenant, ConversaDoWhatsapp $conversa, array $arquivos, array $tipos, ?string $legenda): array
    {
        $agora = \DateTimeImmutable::createFromInterface($this->relogio->now());
        $mensagens = [];
        $anexos = [];
        $gravados = [];
        try {
            foreach ($arquivos as $i => $arquivo) {
                $mensagem = MensagemDoWhatsapp::comArquivo(
                    $conversa,
                    $conversa->getAtendimentoAtual(),
                    $tipos[$i],
                    0 === $i ? $legenda : null,
                    $usuario,
                    $agora->modify('+' . $i . ' millisecond'),
                );
                $anexo = new AnexoDoWhatsapp($tenant, $mensagem, null, (string) $arquivo->getMimeType(), self::nomeOriginal($arquivo));
                $sha256 = hash_file('sha256', $arquivo->getPathname());
                $upload = FonteDeUploadHttp::de($arquivo);
                $armazenado = $upload->gravarEm($this->armazenamento, ChavesDeWhatsapp::novoAnexo($anexo, $upload->extensao));
                $gravados[] = $armazenado->chave;
                $anexo->disponibilizar($armazenado->chave->nome, $armazenado->tamanhoBytes, $armazenado->mimeType, false === $sha256 ? '' : $sha256);
                $mensagens[] = $mensagem;
                $anexos[] = $anexo;
            }
        } catch (\Throwable $e) {
            $this->remocao->remover($gravados, self::CONTEXTO . ': envio interrompido');

            throw $e;
        }

        return [$mensagens, $anexos, $gravados];
    }

    private static function tipoAceito(UploadedFile $arquivo): TipoDeMensagem
    {
        if (\in_array($arquivo->getError(), [\UPLOAD_ERR_INI_SIZE, \UPLOAD_ERR_FORM_SIZE], true)) {
            // Passou do limite do PHP (upload_max_filesize): tentar de novo não resolve.
            throw new \InvalidArgumentException(self::DOCUMENTO_GRANDE);
        }
        if (!$arquivo->isValid()) {
            throw new \InvalidArgumentException('O arquivo não chegou inteiro. Tente de novo.');
        }
        $tipo = self::ACEITOS[(string) $arquivo->getMimeType()] ?? null;
        if (null === $tipo) {
            throw new \InvalidArgumentException('Formato não aceito. Envie PDF, Word, Excel, PowerPoint, texto, JPG ou PNG.');
        }
        $limite = TipoDeMensagem::Imagem === $tipo ? self::LIMITE_IMAGEM : self::LIMITE_DOCUMENTO;
        if ((int) $arquivo->getSize() > $limite) {
            throw new \InvalidArgumentException(TipoDeMensagem::Imagem === $tipo ? 'A imagem deve ter no máximo 5 MB.' : self::DOCUMENTO_GRANDE);
        }

        return $tipo;
    }

    /** O nome enviado, sem pasta nem caractere de controle, no máximo 200 caracteres. */
    private static function nomeOriginal(UploadedFile $arquivo): string
    {
        $nome = basename(str_replace('\\', '/', $arquivo->getClientOriginalName()));
        $nome = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', '', $nome));

        return '' === $nome ? 'arquivo' : mb_substr($nome, 0, 200);
    }
}
