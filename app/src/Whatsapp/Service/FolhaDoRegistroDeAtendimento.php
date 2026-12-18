<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Shared\Service\GeradorDePdf;
use App\Shared\Telefone\TelefoneE164;
use App\Shared\Telefone\TelefoneInvalidoException;
use App\Whatsapp\DTO\LinhaDaTranscricao;
use App\Whatsapp\DTO\RegistroDeAtendimentoParaPdf;
use App\Whatsapp\Entity\AnexoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Entity\RegistroExportadoDoWhatsapp;
use App\Whatsapp\Enum\DirecaoDaMensagem;
use App\Whatsapp\Enum\SituacaoDaMensagem;
use App\Whatsapp\Enum\SituacaoDoAnexo;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * A folha do "Registro de atendimento por WhatsApp" (desenho 22, T7, inventário 1734 a 1741) em PDF, gerada no servidor
 * (§9 O5): cabeçalho, tabela do atendimento, transcrição, selo com o código, o QR do endereço público e a impressão do
 * conteúdo, e o rodapé legal. Datas no horário de Brasília. Não grava nada.
 */
final readonly class FolhaDoRegistroDeAtendimento
{
    public const FUSO = 'America/Sao_Paulo';
    private const COR_CONTATO = '#0b4f75';
    private const COR_NOTA = '#7a5200';
    private const COR_ESCRITORIO = '#1e7b45';

    public function __construct(
        private Environment $twig,
        private GeradorDePdf $gerador,
        private QrCodeDoWhatsapp $qr,
        private UrlGeneratorInterface $rotas,
        private TranslatorInterface $tradutor,
        private ConexaoWhatsappRepository $conexoes,
    ) {
    }

    /**
     * @param list<MensagemDoWhatsapp>          $mensagens as transcritas, na ordem
     * @param array<int, list<AnexoDoWhatsapp>> $anexos    por id de mensagem
     */
    public function pdf(RegistroExportadoDoWhatsapp $registro, array $mensagens, array $anexos): string
    {
        return $this->gerador->gerar($this->twig->render('whatsapp/pdf/registro_de_atendimento.html.twig', [
            'folha' => $this->montar($registro, $mensagens, $anexos),
        ]));
    }

    /**
     * @param list<MensagemDoWhatsapp>          $mensagens
     * @param array<int, list<AnexoDoWhatsapp>> $anexos
     */
    public function montar(RegistroExportadoDoWhatsapp $registro, array $mensagens, array $anexos): RegistroDeAtendimentoParaPdf
    {
        $conversa = $registro->getConversa();
        $validar = $this->rotas->generate('publico_whatsapp_validar_token', ['token' => $registro->getTokenValidacao()], UrlGeneratorInterface::ABSOLUTE_URL);
        $quantos = \count($mensagens);

        return new RegistroDeAtendimentoParaPdf(
            escritorio: (string) $registro->getTenant()?->getName(),
            geradoEm: self::data($registro->getEmitidoEm()),
            protocolo: $registro->getAtendimento()?->getProtocolo() ?? $this->t('sem_protocolo'),
            contato: $this->contato($conversa),
            pasta: null === $conversa->getPasta() ? $this->t('sem_pasta') : ($conversa->getPasta()->getNup() ?? $this->t('pasta_sem_nup', ['id' => $conversa->getPasta()->getId()])),
            responsavel: $conversa->getResponsavel()?->getFullName() ?? $this->t('sem_responsavel'),
            numero: $this->numeroDoEscritorio($conversa),
            periodo: 0 === $quantos ? $this->t('sem_periodo') : $this->t('periodo', ['de' => self::data($mensagens[0]->getMomento()), 'ate' => self::data($mensagens[$quantos - 1]->getMomento())]),
            mensagens: $this->t($registro->isComNotasInternas() ? 'mensagens_com_notas' : 'mensagens_sem_notas', ['n' => $quantos]),
            emitidoPor: $this->t('emitido_por', ['nome' => (string) $registro->getEmitidoPor()?->getFullName(), 'data' => self::data($registro->getEmitidoEm())]),
            linhas: array_map(fn (MensagemDoWhatsapp $m): LinhaDaTranscricao => $this->linha($m, $anexos[(int) $m->getId()] ?? []), $mensagens),
            codigo: $registro->getCodigo(),
            qr: $this->qr->dataUri($validar),
            urlDeValidacao: $this->rotas->generate('publico_whatsapp_validar', [], UrlGeneratorInterface::ABSOLUTE_URL),
            sha256Conteudo: $registro->getSha256Conteudo(),
            logo: $this->gerador->logoEmbutido(),
        );
    }

    public static function data(\DateTimeImmutable $momento): string
    {
        return $momento->setTimezone(new \DateTimeZone(self::FUSO))->format('d/m/Y H:i');
    }

    /** @param list<AnexoDoWhatsapp> $anexos */
    private function linha(MensagemDoWhatsapp $mensagem, array $anexos): LinhaDaTranscricao
    {
        $apagada = null !== $mensagem->getApagadaEm();
        $nomes = [];
        foreach ($anexos as $anexo) {
            if (!$apagada && SituacaoDoAnexo::Disponivel === $anexo->getSituacao()) {
                $nomes[] = $this->t('arquivo_anexado', ['nome' => $anexo->getNomeOriginal() ?? $anexo->getMime()]);
            }
        }
        [$autor, $cor] = $this->autor($mensagem);

        return new LinhaDaTranscricao(
            dataHora: self::data($mensagem->getMomento()),
            autor: $autor,
            cor: $cor,
            situacao: $this->t('situacao.' . self::situacao($mensagem)),
            conteudo: $apagada ? $this->t('apagada') : (ImpressaoDoConteudo::textoTranscrito($mensagem->getTexto()) ?? ([] === $nomes ? $this->t('tipo.' . $mensagem->getTipo()->value) : '')),
            anexos: $nomes,
            apagada: $apagada,
        );
    }

    /** @return array{string, string} o nome que aparece em "Autor" e a cor do desenho */
    private function autor(MensagemDoWhatsapp $mensagem): array
    {
        $escritorio = $this->t('escritorio');

        return match ($mensagem->getDirecao()) {
            DirecaoDaMensagem::Entrada => [$mensagem->getConversa()->getContato()->getNomeParaMostrar(), self::COR_CONTATO],
            DirecaoDaMensagem::Nota => [$this->t('nota_de', ['autor' => $mensagem->getAutor()?->getFullName() ?? $escritorio]), self::COR_NOTA],
            DirecaoDaMensagem::Saida => [$mensagem->getAutor()?->getFullName() ?? $escritorio, self::COR_ESCRITORIO],
        };
    }

    private static function situacao(MensagemDoWhatsapp $mensagem): string
    {
        return match ($mensagem->getDirecao()) {
            DirecaoDaMensagem::Entrada => 'recebida',
            DirecaoDaMensagem::Nota => 'interna',
            DirecaoDaMensagem::Saida => match ($mensagem->getSituacao()) {
                SituacaoDaMensagem::Lida => 'lida',
                SituacaoDaMensagem::Entregue => 'entregue',
                SituacaoDaMensagem::Falha => 'falha',
                default => 'enviada',
            },
        };
    }

    private function contato(ConversaDoWhatsapp $conversa): string
    {
        $contato = $conversa->getContato();
        $telefone = self::telefone($contato->getTelefoneE164());

        return null === $telefone ? $contato->getNomeParaMostrar() : $contato->getNomeParaMostrar() . ' · ' . $telefone;
    }

    private function numeroDoEscritorio(ConversaDoWhatsapp $conversa): string
    {
        $tenant = $conversa->getTenant();
        $numero = null === $tenant ? null : self::telefone($this->conexoes->doEscritorio($tenant)?->getNumeroE164());

        return null === $numero ? $this->t('sem_numero') : $this->t('numero', ['numero' => $numero]);
    }

    private static function telefone(?string $e164): ?string
    {
        $digitos = preg_replace('/\D/', '', (string) $e164);
        if ('' === $digitos || null === $digitos) {
            return null;
        }
        try {
            return TelefoneE164::deDigitos($digitos)->formatado();
        } catch (TelefoneInvalidoException) {
            return '+' . $digitos;
        }
    }

    /** @param array<string, mixed> $parametros */
    private function t(string $chave, array $parametros = []): string
    {
        return $this->tradutor->trans('whatsapp.registro.' . $chave, $parametros);
    }
}
