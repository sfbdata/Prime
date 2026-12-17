<?php

declare(strict_types=1);

namespace App\Voto\Controller;

use App\Entity\Auth\User;
use App\Voto\DTO\IncluirParticipanteInput;
use App\Voto\DTO\ResultadoDoEnvioDeLinks;
use App\Voto\Exception\AssembleiaNaoEncontradaException;
use App\Voto\Exception\InclusaoSoDaAdministracaoException;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Exception\SemPapelNaAvaliacaoException;
use App\Voto\Service\ArquivoDeUnidades;
use App\Voto\Service\AvisosDoVoto;
use App\Voto\Service\GuardaDaEquipeDoVoto;
use App\Voto\Service\LinkDaUnidadeMailer;
use App\Voto\UseCase\CorrigirContatoDaUnidadeUseCase;
use App\Voto\UseCase\EditarUnidadeUseCase;
use App\Voto\UseCase\EnfileirarEnvioDosLinksUseCase;
use App\Voto\UseCase\EnviarLinksPorEmailUseCase;
use App\Voto\UseCase\GerarNovoLinkDaUnidadeUseCase;
use App\Voto\UseCase\ImportarUnidadesUseCase;
use App\Voto\UseCase\IncluirParticipanteUseCase;
use App\Voto\UseCase\ObterAndamentoDoEnvioDeLinksUseCase;
use App\Voto\UseCase\ObterAssembleiaUseCase;
use App\Voto\UseCase\ObterUnidadesDaAssembleiaUseCase;
use App\Voto\UseCase\RegistrarOcorrenciaUseCase;
use App\Voto\UseCase\RemoverUnidadeUseCase;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Unidades e links" da assembleia (spec voto-assembleia-condominio, seções 1.4 e 1.6): colar a lista de unidades
 * (relatório de inválidas e duplicadas), remover unidade, copiar link e mensagem, gerar novo link e enviar os links
 * por e-mail (todas as unidades de uma vez, pela fila; o Reenviar de uma unidade é na hora), e registrar uma ocorrência da unidade (spec voto-avaliacoes-do-conselho-1611).
 */
#[Route('/voto/assembleias/{id}/unidades', requirements: ['id' => '\d+', 'unidade' => '\d+'])]
final class UnidadesDaAssembleiaController extends AbstractController
{
    public function __construct(
        private readonly GuardaDaEquipeDoVoto $guarda,
        private readonly AvisosDoVoto $avisos,
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    #[Route('', name: 'voto_assembleia_unidades', methods: ['GET'])]
    public function unidades(int $id, Request $request, ObterUnidadesDaAssembleiaUseCase $obter, LinkDaUnidadeMailer $mailer): Response
    {
        $tenant = $this->guarda->exigir();
        try {
            $usuario = $this->getUser();
            $tela = $obter->executar($tenant, $id, $usuario instanceof User ? $usuario : null, self::votacaoEscolhida($request));
        } catch (AssembleiaNaoEncontradaException) {
            throw $this->createNotFoundException();
        }

        return $this->render('voto/assembleia/unidades.html.twig', [
            'tela' => $tela,
            'assembleia' => $tela->assembleia,
            'relatorio' => $this->avisos->retirarRelatorio(),
            'acompanhar_envio' => $request->query->getBoolean('acompanhar'),
            // Prévia do e-mail na janela de confirmação do envio (só depois de publicada; nada é enviado aqui).
            'previa_do_email' => $tela->assembleia->publicada() ? $mailer->previa($tela->assembleia) : null,
        ]);
    }

    #[Route('/importar', name: 'voto_assembleia_unidades_importar', methods: ['POST'])]
    public function importar(int $id, Request $request, ImportarUnidadesUseCase $importar): RedirectResponse
    {
        $tenant = $this->guarda->exigir();
        $tabela = $request->request->has('linha_unidade') ? self::linhasDaTabela($request) : null;
        $texto = (string) $request->request->get('lista', '');
        $arquivo = $request->files->get('arquivo');
        $this->executar($request, $id, function () use ($importar, $tenant, $id, $texto, $arquivo, $tabela): void {
            if (null !== $arquivo && !$arquivo instanceof UploadedFile) {
                throw new OperacaoInvalidaNaAssembleiaException('Selecione um arquivo .xlsx ou .csv.');
            }
            $resultado = match (true) {
                null !== $tabela => $importar->executarTabela($tenant, $id, $tabela),
                $arquivo instanceof UploadedFile => $importar->executarArquivo($tenant, $id, $arquivo),
                default => $importar->executar($tenant, $id, $texto),
            };
            $this->avisos->guardarRelatorio(['invalidas' => $resultado->invalidas, 'duplicadas' => $resultado->duplicadas]);
            if (0 === $resultado->importadas) {
                $this->avisos->erro($this->tradutor->trans('voto.assembleia.gestor.unidades.nenhuma_valida'));

                return;
            }
            $this->avisos->ok($this->tradutor->trans($resultado->comCorrecao > 0 ? 'voto.assembleia.gestor.unidades.importadas_corrigir' : 'voto.assembleia.gestor.unidades.importadas', [
                'total' => $resultado->importadas, 'invalidas' => \count($resultado->invalidas), 'duplicadas' => \count($resultado->duplicadas),
                'corrigir' => $resultado->comCorrecao,
            ]));
        });

        return $this->redirectToRoute('voto_assembleia_unidades', ['id' => $id]);
    }

    /**
     * A tabela simples da etapa "Lista de aptos" (Unidade, Nome, E-mail e, no peso por fração, Fração) vira as linhas da
     * importação (`unidade; bloco; situação; fração; responsável; e-mail`), uma por linha da tela e na mesma ordem, para
     * o número da linha nos erros ser o que a pessoa vê. Linha toda vazia segue vazia (o leitor a ignora, mas conta).
     *
     * @return list<list<string>>
     */
    private static function linhasDaTabela(Request $request): array
    {
        $coluna = static function (string $campo) use ($request): array {
            return array_map(static fn (mixed $v): string => trim(\is_scalar($v) ? (string) $v : ''), array_values($request->request->all($campo)));
        };
        $unidades = $coluna('linha_unidade');
        $nomes = $coluna('linha_nome');
        $emails = $coluna('linha_email');
        $fracoes = $coluna('linha_fracao');
        $linhas = [];
        foreach ($unidades as $i => $unidade) {
            $linhas[] = [$unidade, '', '', $fracoes[$i] ?? '', $nomes[$i] ?? '', $emails[$i] ?? '', '', '', ''];
        }

        return $linhas;
    }

    #[Route('/modelo.xlsx', name: 'voto_assembleia_unidades_modelo', methods: ['GET'])]
    public function modelo(int $id, ArquivoDeUnidades $arquivos, ObterAssembleiaUseCase $obter): Response
    {
        $tenant = $this->guarda->exigir();
        try {
            $cenario = $obter->executar($tenant, $id)->cenario;
        } catch (AssembleiaNaoEncontradaException) {
            throw $this->createNotFoundException();
        }

        return $arquivos->modelo($cenario);
    }

    #[Route('/{unidade}/remover', name: 'voto_assembleia_unidade_remover', methods: ['POST'])]
    public function remover(int $id, int $unidade, Request $request, RemoverUnidadeUseCase $remover): RedirectResponse
    {
        $tenant = $this->guarda->exigir();
        $this->executar($request, $id, function () use ($remover, $tenant, $id, $unidade): void {
            $remover->executar($tenant, $id, $unidade);
            $this->avisar('voto.assembleia.gestor.aviso.unidade_removida');
        });

        return $this->voltarALista($request, $id);
    }

    #[Route('/{unidade}/editar', name: 'voto_assembleia_unidade_editar', methods: ['POST'])]
    public function editar(int $id, int $unidade, Request $request, EditarUnidadeUseCase $editar): RedirectResponse
    {
        $tenant = $this->guarda->exigir();
        $usuario = $this->getUser();
        $campos = [];
        foreach (['identificacao', 'bloco', 'situacao', 'fracao', 'responsavel', 'email', 'telefone', 'cpf'] as $campo) {
            $campos[$campo] = $request->request->getString($campo);
        }
        $this->executar($request, $id, function () use ($editar, $tenant, $id, $unidade, $campos, $usuario): void {
            $editar->executar($tenant, $id, $unidade, $campos, $usuario instanceof User ? $usuario : null);
            $this->avisar('voto.assembleia.gestor.unidades.editada');
        });

        return $this->voltarALista($request, $id, $unidade);
    }

    /** Inclui um participante com a assembleia iniciada: só a Administração, com motivo; a regra inteira está no UseCase. */
    #[Route('/incluir', name: 'voto_assembleia_unidade_incluir', methods: ['POST'])]
    public function incluir(int $id, Request $request, IncluirParticipanteUseCase $incluir): RedirectResponse
    {
        $tenant = $this->guarda->exigir();
        $usuario = $this->getUser();
        $input = self::participanteDoPedido($request);
        $por = $this->guarda->nomeDeQuemOpera();
        $incluida = null;
        $this->executar($request, $id, function () use ($incluir, $tenant, $id, $input, $usuario, $por, &$incluida): void {
            if (!$usuario instanceof User) {
                throw $this->createAccessDeniedException();
            }
            try {
                $incluida = $incluir->executar($tenant, $id, $input, $usuario, $por);
            } catch (InclusaoSoDaAdministracaoException) {
                throw $this->createAccessDeniedException($this->tradutor->trans('voto.assembleia.gestor.unidades.incluir.so_administracao'));
            }
            $this->avisar('voto.assembleia.gestor.unidades.incluir.incluida');
        });

        return $this->redirectToRoute('voto_assembleia_unidades', ['id' => $id] + (null === $incluida ? [] : ['_fragment' => 'unidade-' . $incluida]));
    }

    private static function participanteDoPedido(Request $request): IncluirParticipanteInput
    {
        $campo = static fn (string $nome): string => $request->request->getString($nome);

        return new IncluirParticipanteInput(
            identificacao: $campo('identificacao'),
            bloco: $campo('bloco'),
            situacao: $campo('situacao'),
            fracao: $campo('fracao'),
            responsavel: $campo('responsavel'),
            email: $campo('email'),
            telefone: $campo('telefone'),
            cpf: $campo('cpf'),
            motivo: $campo('motivo'),
        );
    }

    /** Corrige só o contato (responsável, e-mail, telefone e CPF) com a votação aberta; qualquer outro campo do POST é ignorado. */
    #[Route('/{unidade}/corrigir-contato', name: 'voto_assembleia_unidade_corrigir_contato', methods: ['POST'])]
    public function corrigirContato(int $id, int $unidade, Request $request, CorrigirContatoDaUnidadeUseCase $corrigir): RedirectResponse
    {
        $tenant = $this->guarda->exigir();
        $usuario = $this->getUser();
        $campos = ['responsavel' => '', 'email' => '', 'telefone' => '', 'cpf' => ''];
        foreach (array_keys($campos) as $campo) {
            $campos[$campo] = $request->request->getString($campo);
        }
        $this->executar($request, $id, function () use ($corrigir, $tenant, $id, $unidade, $campos, $usuario): void {
            if (!$usuario instanceof User) {
                throw $this->createAccessDeniedException();
            }
            $faltaReenviar = $corrigir->executar($tenant, $id, $unidade, $campos, $usuario);
            $this->avisar('voto.assembleia.gestor.unidades.corrigir.' . ($faltaReenviar ? 'corrigido_email' : 'corrigido'));
        });

        return $this->voltarALista($request, $id, $unidade);
    }

    #[Route('/{unidade}/novo-link', name: 'voto_assembleia_unidade_novo_link', methods: ['POST'])]
    public function novoLink(int $id, int $unidade, Request $request, GerarNovoLinkDaUnidadeUseCase $gerar): RedirectResponse
    {
        $tenant = $this->guarda->exigir();
        $usuario = $this->getUser();
        $this->executar($request, $id, function () use ($gerar, $tenant, $id, $unidade, $usuario): void {
            $presencaApagada = $gerar->executar($tenant, $id, $unidade, $usuario instanceof User ? $usuario : null);
            $this->avisar($presencaApagada ? 'voto.assembleia.gestor.aviso.novo_link_presenca' : 'voto.assembleia.gestor.aviso.novo_link');
        });

        return $this->voltarALista($request, $id, $unidade);
    }

    #[Route('/{unidade}/ocorrencia', name: 'voto_assembleia_unidade_ocorrencia', methods: ['POST'])]
    public function ocorrencia(int $id, int $unidade, Request $request, RegistrarOcorrenciaUseCase $registrar): RedirectResponse
    {
        $tenant = $this->guarda->exigir();
        $usuario = $this->getUser();
        $texto = (string) $request->request->get('ocorrencia', '');
        $por = $this->guarda->nomeDeQuemOpera();
        $this->executar($request, $id, function () use ($registrar, $tenant, $id, $unidade, $texto, $usuario, $por): void {
            if (!$usuario instanceof User) {
                throw $this->createAccessDeniedException();
            }
            try {
                $registrar->executar($tenant, $id, $unidade, $texto, $usuario, $por);
            } catch (SemPapelNaAvaliacaoException) {
                throw $this->createAccessDeniedException($this->tradutor->trans('voto.equipe.recusa.somente_leitura'));
            }
            $this->avisar('voto.assembleia.gestor.ocorrencia.registrada');
        });

        return $this->voltarALista($request, $id, $unidade);
    }

    /** Põe na fila todas as unidades pendentes e volta na hora; a tela acompanha pelo andamento. */
    #[Route('/enviar-links', name: 'voto_assembleia_unidades_enviar', methods: ['POST'])]
    public function enviar(int $id, Request $request, EnfileirarEnvioDosLinksUseCase $enfileirar): RedirectResponse
    {
        $tenant = $this->guarda->exigir();
        $usuario = $this->getUser();
        $this->executar($request, $id, fn () => $enfileirar->executar($tenant, $id, $usuario instanceof User ? $usuario : null));

        return $this->redirectToRoute('voto_assembleia_unidades', ['id' => $id, 'acompanhar' => 1]);
    }

    /** "Reenviar só as falhas": a mesma fila do envio a todos, só com as unidades cuja última tentativa falhou. */
    #[Route('/reenviar-falhas', name: 'voto_assembleia_unidades_reenviar_falhas', methods: ['POST'])]
    public function reenviarFalhas(int $id, Request $request, EnfileirarEnvioDosLinksUseCase $enfileirar): RedirectResponse
    {
        $tenant = $this->guarda->exigir();
        $usuario = $this->getUser();
        $this->executar($request, $id, fn () => $enfileirar->executar($tenant, $id, $usuario instanceof User ? $usuario : null, soFalhas: true));

        return $this->redirectToRoute('voto_assembleia_unidades', ['id' => $id, 'acompanhar' => 1]);
    }

    /** Só leitura: os números do último envio a todos, sem dado pessoal. Mesma permissão da tela. */
    #[Route('/andamento-do-envio', name: 'voto_assembleia_unidades_andamento', methods: ['GET'])]
    public function andamento(int $id, ObterAndamentoDoEnvioDeLinksUseCase $andamento): JsonResponse
    {
        $tenant = $this->guarda->exigir();
        try {
            $resposta = new JsonResponse($andamento->executar($tenant, $id)->paraJson());
        } catch (AssembleiaNaoEncontradaException) {
            throw $this->createNotFoundException();
        }
        $resposta->headers->set('Cache-Control', 'no-store, private');

        return $resposta;
    }

    #[Route('/{unidade}/reenviar', name: 'voto_assembleia_unidade_reenviar', methods: ['POST'])]
    public function reenviar(int $id, int $unidade, Request $request, EnviarLinksPorEmailUseCase $enviar): RedirectResponse
    {
        $tenant = $this->guarda->exigir();
        $usuario = $this->getUser();
        $this->executar($request, $id, fn () => $this->avisarEnvio($enviar->executar($tenant, $id, $unidade, $usuario instanceof User ? $usuario : null)));

        return $this->voltarALista($request, $id, $unidade);
    }

    /** A votação que abriu a lista de aptos (`?pauta=`); sem ela, a lista inteira. */
    private static function votacaoEscolhida(Request $request): ?int
    {
        $pauta = $request->query->getInt('pauta');

        return $pauta > 0 ? $pauta : null;
    }

    /** Volta à mesma lista (a inteira ou a da votação) em que a pessoa estava e, com `unidade`, na linha dela. */
    private function voltarALista(Request $request, int $id, ?int $unidade = null): RedirectResponse
    {
        $parametros = ['id' => $id, 'pauta' => self::votacaoEscolhida($request), '_fragment' => null === $unidade ? null : 'unidade-' . $unidade];

        return $this->redirectToRoute('voto_assembleia_unidades', array_filter($parametros, static fn (int|string|null $v): bool => null !== $v));
    }

    private function avisar(string $chave): void
    {
        $this->avisos->ok($this->tradutor->trans($chave));
    }

    private function avisarEnvio(ResultadoDoEnvioDeLinks $envio): void
    {
        $texto = $this->tradutor->trans('voto.assembleia.gestor.links.enviados', [
            'enviados' => $envio->enviados, 'falhas' => $envio->falhas, 'faltam' => $envio->faltam,
        ]);
        if ($envio->falhas > 0) {
            $this->avisos->erro($texto);

            return;
        }
        $this->avisos->ok($texto);
    }

    private function executar(Request $request, int $id, callable $acao): void
    {
        if (!$this->isCsrfTokenValid('voto_assembleia_' . $id, (string) $request->request->get('_token'))) {
            $this->avisos->erro($this->tradutor->trans('voto.assembleia.gestor.aviso.sessao_expirada'));

            return;
        }
        try {
            $acao();
        } catch (OperacaoInvalidaNaAssembleiaException $e) {
            $this->avisos->erro($e->getMessage());
        } catch (AssembleiaNaoEncontradaException) {
            throw $this->createNotFoundException();
        }
    }
}
