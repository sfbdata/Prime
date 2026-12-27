<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Entity\Auth\User;
use App\Shared\Telefone\TelefoneE164;
use App\Whatsapp\Entity\AnexoDoWhatsapp;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\EtiquetaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\DirecaoDaMensagem;
use App\Whatsapp\Enum\SituacaoDaConversa;
use App\Whatsapp\Enum\SituacaoDoAnexo;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Monta o JSON da central (PR 2.2) no formato do contrato com a tela: um item por conversa e uma linha por mensagem.
 * As regras que a tela só mostra (situação, cor do avatar, "sem nome") ficam aqui, num lugar só, com os valores do
 * desenho 22 (`situacao()` L794, `semNome` e `ini()` L788).
 */
final readonly class ApresentacaoDaCentral
{
    /** Cores dos avatares do desenho (as `cor` do dado de exemplo). */
    private const CORES = ['#0a6fa0', '#1e7b45', '#1f6f8a', '#1f8a5f', '#34505f', '#6a3f9c', '#7a5200', '#8a5a1f', '#a3232b'];

    public function __construct(private UrlGeneratorInterface $urls, private CodigoDoDia $codigoDoDia)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function item(ConversaDoWhatsapp $conversa, User $eu, ?string $ultimaDirecao, int $naoLidas): array
    {
        $contato = $conversa->getContato();
        $nome = trim((string) ($contato->getNome() ?? $contato->getNomeNoWhatsapp()));
        $semNome = '' === $nome || preg_match_all('/\d/', $nome) >= 8;
        $telefone = $this->telefone($contato->getTelefoneE164());
        $responsavel = $conversa->getResponsavel();
        $finalizada = SituacaoDaConversa::Finalizada === $conversa->getSituacao();

        return [
            'id' => $conversa->getId(),
            'nome' => '' === $nome ? $telefone : $nome,
            'semNome' => $semNome,
            'telefone' => $telefone,
            'iniciais' => self::iniciais('' === $nome ? '' : $nome),
            'cor' => self::CORES[((int) $contato->getId()) % \count(self::CORES)],
            'foto' => $this->foto($contato),
            'ultimaEm' => $conversa->getUltimaMensagemEm()?->format(\DATE_ATOM),
            'ultimaDe' => match ($ultimaDirecao) {
                DirecaoDaMensagem::Entrada->value => 'cli',
                DirecaoDaMensagem::Saida->value => 'nos',
                DirecaoDaMensagem::Nota->value => 'nota',
                default => null,
            },
            'resumo' => $conversa->getUltimaMensagemResumo(),
            'naoLidas' => $conversa->isLida() ? 0 : $naoLidas,
            'lida' => $conversa->isLida(),
            'finalizada' => $finalizada,
            'fixada' => $conversa->isFixada(),
            'arquivada' => $conversa->isArquivada(),
            'etiquetas' => array_map(static fn (EtiquetaDoWhatsapp $e): array => ['id' => (int) $e->getId(), 'nome' => $e->getNome()], $conversa->getEtiquetas()),
            'responsavel' => null === $responsavel ? null : ['id' => $responsavel->getId(), 'nome' => (string) $responsavel->getFullName()],
            'ehMinha' => null !== $responsavel && $responsavel->getId() === $eu->getId(),
            'bloqueado' => $contato->estaBloqueado(),
            'descadastrado' => $contato->estaDescadastrado(),
            'situacao' => self::situacao($conversa),
        ];
    }

    /**
     * O selo da lista, na ordem do desenho: bloqueado, finalizada, sem responsável, não respondida, em atendimento.
     *
     * @return array{texto: string, fundo: string, cor: string}
     */
    public static function situacao(ConversaDoWhatsapp $conversa): array
    {
        return match (true) {
            $conversa->getContato()->estaBloqueado() => ['texto' => 'Bloqueado', 'fundo' => '#fdecee', 'cor' => '#7f1c23'],
            SituacaoDaConversa::Finalizada === $conversa->getSituacao() => ['texto' => 'Finalizada', 'fundo' => '#eef3f6', 'cor' => '#5b7383'],
            null === $conversa->getResponsavel() => ['texto' => 'Sem responsável', 'fundo' => '#fff3cd', 'cor' => '#7a5200'],
            $conversa->isNaoRespondida() => ['texto' => 'Não respondida', 'fundo' => '#fdecee', 'cor' => '#7f1c23'],
            default => ['texto' => 'Em atendimento', 'fundo' => '#e5f1f7', 'cor' => '#0b4f75'],
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function mensagem(MensagemDoWhatsapp $mensagem, ?AnexoDoWhatsapp $anexo, ?string $reacao, bool $lidaPelaEquipe): array
    {
        $autor = $mensagem->getAutor();
        $apagadaEm = $mensagem->getApagadaEm();

        return [
            'id' => $mensagem->getId(),
            'direcao' => $mensagem->getDirecao()->value,
            'tipo' => $mensagem->getTipo()->value,
            'texto' => null === $apagadaEm ? $mensagem->getTexto() : null,
            'momento' => $mensagem->getMomento()->format(\DATE_ATOM),
            'situacao' => $mensagem->getSituacao()?->value,
            'erroTexto' => $mensagem->getErroTexto(),
            'autor' => null === $autor ? null : ['nome' => (string) $autor->getFullName(), 'iniciais' => self::iniciais((string) $autor->getFullName())],
            'apagada' => null === $apagadaEm ? null : ['por' => (string) $mensagem->getApagadaPor()?->getFullName(), 'em' => $apagadaEm->format(\DATE_ATOM)],
            'anexo' => null === $anexo || null !== $apagadaEm ? null : $this->anexo($anexo),
            'localizacao' => $mensagem->getLocalizacao(),
            'contato' => $mensagem->getContatoCompartilhado(),
            'reacoes' => null === $reacao ? [] : [['emoji' => $reacao, 'n' => 1]],
            'lidaPelaEquipe' => DirecaoDaMensagem::Entrada === $mensagem->getDirecao() && $lidaPelaEquipe,
            'codigo' => $this->codigoNaMensagem($mensagem),
        ];
    }

    /**
     * O endereço da foto que a equipe escolheu para o contato (F78, PR 2.4b); nulo sem foto. O `v` muda a cada troca,
     * para o navegador não mostrar a foto antiga.
     */
    public function foto(ContatoDoWhatsapp $contato): ?string
    {
        $chave = $contato->getFotoChave();

        return null === $chave ? null : $this->urls->generate('whatsapp_painel_foto', ['id' => $contato->getId(), 'v' => substr(hash('sha256', $chave), 0, 12)]);
    }

    /**
     * O selo do código do dia no balão do cliente (F64): `confere`, `vencido`, `nao_confere` ou nulo. Só mensagem
     * recebida e não apagada, conferida no dia em que chegou (o código de ontem numa mensagem de ontem confere).
     */
    private function codigoNaMensagem(MensagemDoWhatsapp $mensagem): ?string
    {
        $texto = $mensagem->getTexto();
        $tenant = $mensagem->getTenant();
        if (DirecaoDaMensagem::Entrada !== $mensagem->getDirecao() || null !== $mensagem->getApagadaEm() || null === $texto || '' === $texto || null === $tenant) {
            return null;
        }

        return $this->codigoDoDia->resultadoNoTexto($tenant, $texto, $mensagem->getMomento())?->value;
    }

    /** O telefone como a tela mostra ("+55 61 98256-9322"); vazio quando o contato só tem o identificador da Meta. */
    public function telefone(?string $digitos): string
    {
        if (null === $digitos || '' === $digitos) {
            return '';
        }

        try {
            return TelefoneE164::deDigitos($digitos)->formatado();
        } catch (\InvalidArgumentException) {
            return '+' . $digitos;
        }
    }

    /** As iniciais do desenho (`ini()`): a primeira letra das duas primeiras palavras, sem o que vem depois do "·". */
    public static function iniciais(string $nome): string
    {
        $palavras = preg_split('/\s+/', trim(explode('·', $nome)[0]), -1, \PREG_SPLIT_NO_EMPTY) ?: [];
        $iniciais = '';
        foreach (\array_slice($palavras, 0, 2) as $palavra) {
            $iniciais .= mb_strtoupper(mb_substr($palavra, 0, 1));
        }

        return '' === $iniciais ? '?' : $iniciais;
    }

    /**
     * @return array<string, mixed>
     */
    private function anexo(AnexoDoWhatsapp $anexo): array
    {
        $disponivel = SituacaoDoAnexo::Disponivel === $anexo->getSituacao();

        return [
            'id' => $anexo->getId(),
            'nome' => $anexo->getNomeOriginal() ?? 'arquivo',
            'mime' => $anexo->getMime(),
            'situacao' => match ($anexo->getSituacao()) {
                SituacaoDoAnexo::Disponivel => 'disponivel',
                SituacaoDoAnexo::Baixando => 'pendente',
                default => 'falha',
            },
            'url' => $disponivel ? $this->urls->generate('whatsapp_central_anexo', ['id' => $anexo->getId()]) : null,
            'tamanho' => $anexo->getTamanhoBytes(),
        ];
    }
}
