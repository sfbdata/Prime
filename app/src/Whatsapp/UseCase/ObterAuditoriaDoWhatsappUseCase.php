<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\EventoDaTrilhaDoWhatsapp;
use App\Whatsapp\Exception\AuditoriaDaEquipeSoDoPrimario;
use App\Whatsapp\Repository\EventoDaTrilhaDoWhatsappRepository;
use App\Whatsapp\Service\ApresentacaoDaAuditoria;
use App\Whatsapp\Service\FolhaDoRegistroDeAtendimento;
use App\Whatsapp\Service\PrimarioDoWhatsapp;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A janela "Auditoria e registro de uso" (desenho 22, inventário 7.6 e T5): os 8 KPIs por categoria, até 60 linhas
 * (mais recentes primeiro), o aviso e o rodapé de cada papel. Escopo `meu` (só a pessoa) ou `equipe` (o escritório
 * inteiro, só do primário, spec §5). O texto de cada linha é a tradução da ação com os `dados` do evento; a trilha
 * nunca guarda texto de mensagem, então a linha também não tem. Ação sem tradução: "Outro registro".
 */
final readonly class ObterAuditoriaDoWhatsappUseCase
{
    public const MEU = 'meu';
    public const EQUIPE = 'equipe';
    public const LINHAS = 60;

    public function __construct(
        private EventoDaTrilhaDoWhatsappRepository $eventos,
        private PrimarioDoWhatsapp $primario,
        private TranslatorInterface $tradutor,
    ) {
    }

    /**
     * @return array<string, mixed> o JSON da janela
     *
     * @throws AuditoriaDaEquipeSoDoPrimario
     * @throws \InvalidArgumentException escopo desconhecido
     */
    public function executar(User $usuario, Tenant $tenant, string $escopo): array
    {
        if (self::MEU !== $escopo && self::EQUIPE !== $escopo) {
            throw new \InvalidArgumentException('whatsapp.auditoria.erro.escopo');
        }
        $ehPrimario = $this->primario->ehPrimario($usuario, $tenant);
        if (self::EQUIPE === $escopo && !$ehPrimario) {
            throw new AuditoriaDaEquipeSoDoPrimario();
        }
        $papel = $ehPrimario ? 'primario' : 'colaborador';
        $filtro = self::MEU === $escopo ? $usuario->getId() : null;
        $contagens = $this->eventos->contarPorCategoria($tenant, $filtro);

        return [
            'papel' => $papel,
            'escopo' => $escopo,
            'quem' => self::EQUIPE === $escopo ? $this->t('equipe_inteira') : (string) $usuario->getFullName(),
            'total' => array_sum($contagens),
            'kpis' => $this->kpis($contagens),
            'linhas' => array_map(fn (EventoDaTrilhaDoWhatsapp $e): array => $this->linha($e), $this->eventos->recentes($tenant, $filtro, self::LINHAS)),
            'aviso' => ['titulo' => $this->t('aviso.' . $papel . '.titulo'), 'texto' => $this->t('aviso.' . $papel . '.texto')],
            'rodape' => $this->t('rodape.' . $papel),
        ];
    }

    /**
     * @param array<string, int> $contagens
     *
     * @return list<array{categoria: string, rotulo: string, icone: string, cor: string, valor: int}>
     */
    private function kpis(array $contagens): array
    {
        return array_map(fn (string $categoria): array => [
            'categoria' => $categoria,
            'rotulo' => $this->t('categoria.' . $categoria),
            'icone' => ApresentacaoDaAuditoria::CATEGORIAS[$categoria]['icone'],
            'cor' => ApresentacaoDaAuditoria::CATEGORIAS[$categoria]['cor'],
            'valor' => $contagens[$categoria] ?? 0,
        ], ApresentacaoDaAuditoria::KPIS);
    }

    /** @return array{quando: string, quem: string, texto: string, categoria: string, icone: string, cor: string} */
    private function linha(EventoDaTrilhaDoWhatsapp $evento): array
    {
        $visual = ApresentacaoDaAuditoria::de($evento->getCategoria());

        return [
            'quando' => $evento->getCriadoEm()->setTimezone(new \DateTimeZone(FolhaDoRegistroDeAtendimento::FUSO))->format('d/m H:i'),
            'quem' => $evento->getUsuario()?->getFullName() ?? $evento->getPapel(),
            'texto' => $this->texto($evento),
            'categoria' => $evento->getCategoria()->value,
            'icone' => $visual['icone'],
            'cor' => $visual['cor'],
        ];
    }

    private function texto(EventoDaTrilhaDoWhatsapp $evento): string
    {
        $parametros = [];
        foreach ($evento->getDados() as $nome => $valor) {
            if (\is_int($valor) || \is_string($valor)) {
                $parametros[(string) $nome] = $valor;
            } elseif (\is_bool($valor)) {
                $parametros[(string) $nome] = $valor ? 1 : 0;
            }
        }
        $chave = 'whatsapp.trilha.acao.' . $evento->getAcao();
        $texto = $this->tradutor->trans($chave, $parametros);

        return $texto === $chave ? $this->tradutor->trans('whatsapp.trilha.acao.outro') : $texto;
    }

    /** @param array<string, mixed> $parametros */
    private function t(string $chave, array $parametros = []): string
    {
        return $this->tradutor->trans('whatsapp.auditoria.' . $chave, $parametros);
    }
}
