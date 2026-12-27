<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Shared\Formato\CelulaDeCsv;
use App\Shared\Telefone\TelefoneE164;
use App\Shared\Telefone\TelefoneInvalidoException;
use App\Whatsapp\DTO\PlanilhaExportada;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Enum\DirecaoDaMensagem;
use App\Whatsapp\Enum\SituacaoDaConversa;
use App\Whatsapp\Enum\SituacaoDoConsentimento;
use App\Whatsapp\Envio\PublicoDoEnvio;
use App\Whatsapp\Exception\SoOPrimarioConectaOWhatsappException;
use App\Whatsapp\Service\PrimarioDoWhatsapp;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * As planilhas CSV da aba Envios (3.1, desenho 22): todos os contatos, os elegíveis e os excluídos do envio em massa
 * (pela regra única do {@see PublicoDoEnvio}), e o modelo de importação. Só o usuário primário (spec §5), e só os
 * contatos do próprio escritório (o escritório vai explícito em toda consulta).
 *
 * Formato: BOM (o Excel abre os acentos), separador `;`, cada célula pela {@see CelulaDeCsv::segura()} (nome e
 * telefone vêm de fora e a planilha não pode executá-los como fórmula). O telefone sai formatado, `(61) 99999-8888`,
 * e a planilha exportada volta como importação. Cada exportação vai à trilha com o tipo e a quantidade, sem nome nem
 * telefone. Duas consultas fixas além dos contatos: as conversas (com responsável e pasta) e a contagem das mensagens.
 */
final readonly class ExportarContatosDoWhatsappUseCase
{
    public const ARQUIVO_DO_MODELO = 'modelo-importacao-whatsapp.csv';
    public const ACAO_NA_TRILHA = 'contatos_exportados';
    public const CABECALHO_DA_IMPORTACAO = ['Nome', 'Telefone', 'Etiqueta', 'Consentimento', 'Origem do consentimento'];
    private const CABECALHO_DOS_CONTATOS = ['Nome', 'Telefone', 'Situação', 'Responsável', 'Pasta', 'Etiquetas', 'Consentimento', 'Descadastrado', 'Bloqueado', 'Primeiro contato', 'Mensagens'];
    private const CABECALHO_DOS_ELEGIVEIS = ['Nome', 'Telefone', 'Etiquetas', 'Pasta', 'Responsável', 'Consentimento', 'Última mensagem'];
    private const CABECALHO_DOS_EXCLUIDOS = ['Nome', 'Telefone', 'Motivo da exclusão'];
    /** Pessoas e números fictícios (DDD e prefixo de exemplo), nunca dado de cliente. */
    private const EXEMPLOS_DO_MODELO = [
        ['Maria Exemplo', '(11) 90000-0001', 'Clientes', 'Sim', 'Ficha de atendimento assinada'],
        ['João Modelo', '(21) 90000-0002', '', 'Não', ''],
        ['Ana Teste', '31 90000-0003', 'Audiência', 'Sim', 'Pedido por e-mail'],
    ];

    public function __construct(
        private EntityManagerInterface $em,
        private PublicoDoEnvio $publico,
        private PrimarioDoWhatsapp $primario,
        private TrilhaDoWhatsapp $trilha,
        private ClockInterface $relogio,
    ) {
    }

    /** @throws SoOPrimarioConectaOWhatsappException */
    public function contatos(User $usuario, Tenant $tenant): PlanilhaExportada
    {
        $this->primario->exigir($usuario, $tenant);
        $conversas = $this->conversasPorContato($tenant);
        $mensagens = $this->mensagensPorConversa($tenant);
        $linhas = [];
        foreach ($this->contatosDoEscritorio($tenant) as $contato) {
            $conversa = $conversas[(int) $contato->getId()] ?? null;
            $linhas[] = [
                self::nomeDe($contato),
                self::telefoneDe($contato),
                self::situacaoDa($conversa),
                self::responsavelDa($conversa),
                (string) $conversa?->getPasta()?->getNup(),
                '',
                self::consentimentoDe($contato),
                $contato->estaDescadastrado() ? 'Sim' : 'Não',
                $contato->estaBloqueado() ? 'Sim' : 'Não',
                $contato->getCriadoEm()->format('d/m/Y'),
                (string) (null === $conversa ? 0 : ($mensagens[(int) $conversa->getId()] ?? 0)),
            ];
        }

        return $this->entregar($usuario, $tenant, 'contatos', 'contatos-whatsapp', self::CABECALHO_DOS_CONTATOS, $linhas);
    }

    /** @throws SoOPrimarioConectaOWhatsappException */
    public function elegiveis(User $usuario, Tenant $tenant): PlanilhaExportada
    {
        $this->primario->exigir($usuario, $tenant);
        $conversas = $this->conversasPorContato($tenant);
        $linhas = [];
        foreach ($this->publico->avaliar($tenant) as ['contato' => $contato, 'motivo' => $motivo]) {
            if (null !== $motivo) {
                continue;
            }
            $conversa = $conversas[(int) $contato->getId()] ?? null;
            $linhas[] = [
                self::nomeDe($contato),
                self::telefoneDe($contato),
                '',
                (string) $conversa?->getPasta()?->getNup(),
                self::responsavelDa($conversa),
                self::consentimentoDe($contato),
                (string) $conversa?->getUltimaMensagemEm()?->format('d/m/Y H:i'),
            ];
        }

        return $this->entregar($usuario, $tenant, 'elegiveis', 'envio-elegiveis', self::CABECALHO_DOS_ELEGIVEIS, $linhas);
    }

    /** @throws SoOPrimarioConectaOWhatsappException */
    public function excluidos(User $usuario, Tenant $tenant): PlanilhaExportada
    {
        $this->primario->exigir($usuario, $tenant);
        $linhas = [];
        foreach ($this->publico->avaliar($tenant) as ['contato' => $contato, 'motivo' => $motivo]) {
            if (null !== $motivo) {
                $linhas[] = [self::nomeDe($contato), self::telefoneDe($contato), $motivo->rotulo()];
            }
        }

        return $this->entregar($usuario, $tenant, 'excluidos', 'envio-excluidos', self::CABECALHO_DOS_EXCLUIDOS, $linhas);
    }

    /** O modelo de importação: o cabeçalho e três linhas de exemplo fictícias. Não lê nada do escritório. */
    public function modelo(): PlanilhaExportada
    {
        return new PlanilhaExportada(self::ARQUIVO_DO_MODELO, self::csv(self::CABECALHO_DA_IMPORTACAO, self::EXEMPLOS_DO_MODELO), \count(self::EXEMPLOS_DO_MODELO));
    }

    /**
     * Monta o CSV, registra a exportação na trilha (só o tipo e a quantidade) e devolve o arquivo com a data no nome.
     *
     * @param list<string>       $cabecalho
     * @param list<list<string>> $linhas
     */
    private function entregar(User $usuario, Tenant $tenant, string $tipo, string $prefixo, array $cabecalho, array $linhas): PlanilhaExportada
    {
        $this->em->wrapInTransaction(fn () => $this->trilha->acrescentar(
            $tenant,
            CategoriaDaTrilha::Exportacao,
            self::ACAO_NA_TRILHA,
            ['tipo' => $tipo, 'quantidade' => \count($linhas)],
            $usuario,
        ));
        $nome = $prefixo . '-' . $this->relogio->now()->format('Y-m-d') . '.csv';

        return new PlanilhaExportada($nome, self::csv($cabecalho, $linhas), \count($linhas));
    }

    /**
     * @param list<string>       $cabecalho
     * @param list<list<string>> $linhas
     */
    private static function csv(array $cabecalho, array $linhas): string
    {
        $texto = array_map(
            static fn (array $celulas): string => implode(';', array_map(CelulaDeCsv::segura(...), $celulas)),
            [$cabecalho, ...$linhas],
        );

        return "\u{FEFF}" . implode("\n", $texto);
    }

    /** @return list<ContatoDoWhatsapp> */
    private function contatosDoEscritorio(Tenant $tenant): array
    {
        return $this->em->createQueryBuilder()
            ->select('c')
            ->from(ContatoDoWhatsapp::class, 'c')
            ->andWhere('c.tenant = :tenant')
            ->setParameter('tenant', $tenant)
            ->orderBy('c.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * As conversas do escritório pelo id do contato (uma por contato), com o responsável e a pasta já carregados.
     *
     * @return array<int, ConversaDoWhatsapp>
     */
    private function conversasPorContato(Tenant $tenant): array
    {
        /** @var list<ConversaDoWhatsapp> $conversas */
        $conversas = $this->em->createQueryBuilder()
            ->select('conversa', 'responsavel', 'pasta')
            ->from(ConversaDoWhatsapp::class, 'conversa')
            ->leftJoin('conversa.responsavel', 'responsavel')
            ->leftJoin('conversa.pasta', 'pasta')
            ->andWhere('conversa.tenant = :tenant')
            ->setParameter('tenant', $tenant)
            ->getQuery()
            ->getResult();
        $porContato = [];
        foreach ($conversas as $conversa) {
            $porContato[(int) $conversa->getContato()->getId()] = $conversa;
        }

        return $porContato;
    }

    /**
     * Quantas mensagens cada conversa do escritório tem, numa consulta agrupada. Nota interna da equipe não conta: não
     * foi trocada com o contato.
     *
     * @return array<int, int> id da conversa => mensagens
     */
    private function mensagensPorConversa(Tenant $tenant): array
    {
        /** @var list<array{conversa: int|string, total: int|string}> $linhas */
        $linhas = $this->em->createQueryBuilder()
            ->select('IDENTITY(m.conversa) AS conversa', 'COUNT(m.id) AS total')
            ->from(MensagemDoWhatsapp::class, 'm')
            ->andWhere('m.tenant = :tenant')
            ->andWhere('m.direcao <> :nota')
            ->setParameter('tenant', $tenant)
            ->setParameter('nota', DirecaoDaMensagem::Nota->value)
            ->groupBy('m.conversa')
            ->getQuery()
            ->getArrayResult();
        $porConversa = [];
        foreach ($linhas as $linha) {
            $porConversa[(int) $linha['conversa']] = (int) $linha['total'];
        }

        return $porConversa;
    }

    /** O nome dado pelo escritório, senão o do WhatsApp; vazio quando não há nenhum (o telefone tem coluna própria). */
    private static function nomeDe(ContatoDoWhatsapp $contato): string
    {
        return $contato->getNome() ?? $contato->getNomeNoWhatsapp() ?? '';
    }

    private static function telefoneDe(ContatoDoWhatsapp $contato): string
    {
        $digitos = $contato->getTelefoneE164();
        if (null === $digitos) {
            return '';
        }
        try {
            return TelefoneE164::deDigitos($digitos)->formatado();
        } catch (TelefoneInvalidoException) {
            return '+' . $digitos;
        }
    }

    private static function situacaoDa(?ConversaDoWhatsapp $conversa): string
    {
        return match (true) {
            null === $conversa => 'Sem conversa',
            $conversa->isArquivada() => 'Arquivada',
            SituacaoDaConversa::Finalizada === $conversa->getSituacao() => 'Finalizada',
            default => 'Aberta',
        };
    }

    private static function responsavelDa(?ConversaDoWhatsapp $conversa): string
    {
        $responsavel = $conversa?->getResponsavel();

        return null === $responsavel ? '' : ($responsavel->getFullName() ?? (string) $responsavel->getEmail());
    }

    private static function consentimentoDe(ContatoDoWhatsapp $contato): string
    {
        return match ($contato->getConsentimento()) {
            SituacaoDoConsentimento::Concedido => 'Sim',
            SituacaoDoConsentimento::Sem => 'Não',
            SituacaoDoConsentimento::Retirado => 'Retirado',
        };
    }
}
