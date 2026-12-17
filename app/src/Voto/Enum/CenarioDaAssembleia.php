<?php

declare(strict_types=1);

namespace App\Voto\Enum;

/**
 * Cenário (categoria) da assembleia, como o assistente do desenho 18 (bj-voto-cenarios.js): o tipo de entidade que
 * promove a votação. Define só os RÓTULOS: o da entidade, as duas linhas de assinatura dos documentos (a1 e a2), o
 * aviso do passo 1, o ícone e o peso inicial sugerido. Não muda regra de apuração nem a cédula, por isso fica fora do
 * hash da configuração publicada. Padrão: condomínio (o comportamento de antes).
 */
enum CenarioDaAssembleia: string
{
    case Condominio = 'condominio';
    case Classe = 'classe';
    case Associacao = 'associacao';
    case Sindicato = 'sindicato';
    case Cooperativa = 'cooperativa';
    case Sociedade = 'sociedade';
    case Ensino = 'ensino';
    case Consulta = 'consulta';
    case Simples = 'simples';
    case Livre = 'livre';

    public function rotulo(): string
    {
        return match ($this) {
            self::Condominio => 'Assembleia de condomínio',
            self::Classe => 'Entidade de classe ou conselho',
            self::Associacao => 'Associação ou clube',
            self::Sindicato => 'Sindicato',
            self::Cooperativa => 'Cooperativa',
            self::Sociedade => 'Sócios ou acionistas',
            self::Ensino => 'Instituição de ensino',
            self::Consulta => 'Consulta interna',
            self::Simples => 'Voto simples',
            self::Livre => 'Personalizado',
        };
    }

    /** Rótulo do campo do nome da entidade (desenho: `rot.ent`). */
    public function entidade(): string
    {
        return match ($this) {
            self::Condominio => 'Condomínio',
            self::Associacao => 'Associação',
            self::Sindicato => 'Sindicato',
            self::Cooperativa => 'Cooperativa',
            self::Sociedade => 'Sociedade',
            self::Ensino => 'Instituição',
            self::Consulta => 'Organização',
            self::Simples => 'Grupo ou evento',
            self::Classe, self::Livre => 'Entidade',
        };
    }

    /** Primeira linha de assinatura dos documentos (desenho: `rot.a1`). */
    public function assinatura1(): string
    {
        return match ($this) {
            self::Classe, self::Sindicato => 'Presidência da comissão eleitoral',
            self::Sociedade => 'Presidência da reunião',
            self::Ensino, self::Livre => 'Presidência da comissão',
            self::Consulta => 'Responsável pela consulta',
            self::Simples => 'Responsável pela votação',
            self::Condominio, self::Associacao, self::Cooperativa => 'Presidência da assembleia',
        };
    }

    /** Segunda linha de assinatura dos documentos (desenho: `rot.a2`). Vazia no Voto simples: só uma pessoa assina. */
    public function assinatura2(): string
    {
        return match ($this) {
            self::Classe, self::Sindicato => 'Membro da comissão eleitoral',
            self::Sociedade => 'Secretaria da reunião',
            self::Ensino, self::Livre => 'Membro da comissão',
            self::Consulta => 'Auditoria',
            self::Simples => '',
            self::Condominio, self::Associacao, self::Cooperativa => 'Secretaria da assembleia',
        };
    }

    /** Aviso do passo 1 (desenho: `ajuda`). */
    public function ajuda(): string
    {
        return match ($this) {
            self::Condominio => 'Votos por fração ideal, salvo disposição diversa da convenção. Confira na convenção o quórum de cada pauta, a segunda convocação e quem está apto a votar.',
            self::Classe => 'Siga o regulamento eleitoral da entidade: registro de chapas, ordem de apresentação e lista de aptos.',
            self::Associacao => 'Confira no estatuto o quórum e a forma de votação.',
            self::Sindicato => 'Confira no estatuto as regras de chapa e de quórum.',
            self::Cooperativa => 'Confira no estatuto os quóruns e a representação.',
            self::Sociedade => 'Peso conforme quotas ou ações. Confira contrato social ou estatuto.',
            self::Ensino => 'Grêmios, centros acadêmicos e colegiados.',
            self::Consulta => 'Pesquisas e decisões internas.',
            self::Simples => 'Para eventos pequenos e informais: sem documentos, sem quórum e sem comissão. Você escreve a pergunta, cadastra os e-mails, envia o convite e abre a votação.',
            self::Livre => 'Configure livremente.',
        };
    }

    /** Rótulo da identificação da unidade ou do eleitor na lista de aptos (desenho: `rot.id`). */
    public function identificacao(): string
    {
        return match ($this) {
            self::Condominio => 'Unidade',
            self::Classe => 'Número de inscrição',
            self::Associacao => 'Unidade',
            self::Sindicato => 'Matrícula sindical',
            self::Cooperativa => 'Matrícula de cooperado',
            self::Sociedade => 'Identificação do sócio',
            self::Ensino, self::Consulta => 'Matrícula',
            self::Simples => 'E-mail',
            self::Livre => 'Identificação',
        };
    }

    /** Quem vota, no plural, para os textos das regras prontas ("Dois terços dos votos dos associados"). */
    public function votantes(): string
    {
        return match ($this) {
            self::Condominio => 'condôminos',
            self::Classe => 'inscritos',
            self::Associacao, self::Sindicato => 'associados',
            self::Cooperativa => 'cooperados',
            self::Sociedade => 'sócios',
            self::Ensino, self::Consulta, self::Simples, self::Livre => 'votantes',
        };
    }

    /** O documento que fixa os quóruns, para o exemplo das regras prontas (convenção no condomínio, estatuto nos demais). */
    public function documentoDasRegras(): string
    {
        return self::Condominio === $this ? 'convenção' : 'estatuto';
    }

    /**
     * O cenário prevê a relação nominal de votantes (desenho: `lista` de bj-voto-cenarios.js): condomínio, associação e
     * sociedade. Nos demais a ata não traz a relação (spec voto-equipe-e-master-1611, seção 2).
     */
    public function temListaDeVotantes(): bool
    {
        return \in_array($this, [self::Condominio, self::Associacao, self::Sociedade], true);
    }

    /** Rótulo do agrupamento da lista de aptos (desenho: `rot.gr`). */
    public function grupo(): string
    {
        return match ($this) {
            self::Condominio => 'Bloco ou torre',
            self::Classe => 'Regional',
            self::Associacao => 'Categoria',
            self::Sindicato => 'Base ou categoria',
            self::Cooperativa => 'Núcleo',
            self::Sociedade => 'Classe',
            self::Ensino => 'Curso',
            self::Consulta => 'Setor',
            // No desenho o Voto simples não tem grupo; o rótulo serve só para a coluna da planilha e da ata.
            self::Simples, self::Livre => 'Grupo',
        };
    }

    /**
     * Modalidade da votação (desenho: `modalidade` do cenário e `MODR`), a partir do tipo da pauta: chapa nos cenários de
     * chapa (classe e sindicato) e eleição individual nos demais; pauta de assembleia, ou consulta nos cenários de consulta e de Voto simples.
     * Não grava nada: é só o texto "entidade · modalidade" da cédula e da aba Votar.
     */
    public function modalidade(TipoDaPauta $tipo): string
    {
        if ($tipo->eleitoral()) {
            return \in_array($this, [self::Classe, self::Sindicato], true) ? 'chapa' : 'individual';
        }

        return \in_array($this, [self::Consulta, self::Simples], true) ? 'consulta' : 'pauta';
    }

    /**
     * Os cargos da equipe própria da categoria (desenho: `EQ` de bj-voto-cenarios.js, C16-27), na ordem do desenho:
     * comissão, conselho, auditoria e fiscal. Ficam de fora a Validação e o Guardião (dependem de C1 e C4). "Aplicar
     * cargos da categoria" cria uma linha "A designar" para cada um.
     *
     * @return list<array{papel: PapelNaEquipe, cargo: string}>
     */
    public function cargosDaEquipe(): array
    {
        [$comissao, $conselho, $auditoria, $fiscal] = match ($this) {
            self::Condominio => ['Presidência da assembleia', 'Conselho consultivo', 'Conselho fiscal', 'Fiscal da votação'],
            self::Classe => ['Comissão Eleitoral', 'Conselho Eleitoral', 'Auditoria', 'Fiscal de chapa'],
            self::Associacao => ['Presidência da assembleia', 'Conselho deliberativo', 'Conselho fiscal', 'Fiscal da votação'],
            self::Sindicato => ['Comissão Eleitoral', 'Conselho Eleitoral', 'Conselho fiscal', 'Fiscal de chapa'],
            self::Cooperativa => ['Presidência da assembleia', 'Conselho de administração', 'Conselho fiscal', 'Fiscal da votação'],
            self::Sociedade => ['Presidência da reunião', 'Conselho de sócios', 'Auditoria', 'Fiscal da votação'],
            self::Ensino => ['Comissão Eleitoral', 'Colegiado', 'Auditoria', 'Fiscal de chapa'],
            self::Consulta => ['Responsável pela consulta', 'Comitê de avaliação', 'Auditoria', 'Fiscal'],
            // O desenho não dá equipe própria ao Voto simples: vale a do Personalizado (`EQ[id] || EQ.livre`).
            self::Simples, self::Livre => ['Comissão Eleitoral', 'Conselho Eleitoral', 'Auditoria', 'Fiscal'],
        };

        return [
            ['papel' => PapelNaEquipe::Comissao, 'cargo' => $comissao],
            ['papel' => PapelNaEquipe::Conselho, 'cargo' => $conselho],
            ['papel' => PapelNaEquipe::Auditoria, 'cargo' => $auditoria],
            ['papel' => PapelNaEquipe::Fiscal, 'cargo' => $fiscal],
        ];
    }

    /** Ícone Bootstrap Icons do botão da categoria (mapa `edCens` do desenho). */
    public function icone(): string
    {
        return match ($this) {
            self::Condominio => 'bi-building',
            self::Classe => 'bi-award',
            self::Associacao => 'bi-people',
            self::Sindicato => 'bi-megaphone',
            self::Cooperativa => 'bi-diagram-3',
            self::Sociedade => 'bi-briefcase',
            self::Ensino => 'bi-mortarboard',
            self::Consulta => 'bi-chat-square-text',
            self::Simples => 'bi-lightning-charge',
            self::Livre => 'bi-sliders',
        };
    }

    /**
     * Peso com que a votação nova nasce (desenho: `ponderacao`: "peso" vira fração ideal, "um" vira um voto por unidade).
     * É o ÚNICO lugar do padrão. Desde o desenho de 17/12/2026 o condomínio nasce com um voto por unidade; para voltar à
     * fração ideal basta juntar `self::Condominio` ao `Sociedade`. A etapa "Regras e prazo" mostra o peso e deixa trocar.
     */
    public function pesoSugerido(): PesoDoVoto
    {
        return match ($this) {
            self::Sociedade => PesoDoVoto::Fracao,
            default => PesoDoVoto::Unidade,
        };
    }

    /** Voto simples: assistente de 4 etapas (sem "Regras e prazo"), "Evento" no lugar de "Assembleia" e uma pergunta só. */
    public function simples(): bool
    {
        return self::Simples === $this;
    }

    /**
     * Categorias à vista na etapa 1 (desenho: `edCens`), com o nome do botão. "Personalizar" não é categoria: abre as de
     * {@see self::doPersonalizar()} com o `Livre` escolhido.
     *
     * @return array<string, string> valor da categoria => nome do botão
     */
    public static function aVista(): array
    {
        return [
            self::Condominio->value => 'Assembleia de condomínio',
            self::Associacao->value => 'Associação ou entidade de classe',
            self::Simples->value => 'Voto simples',
        ];
    }

    /**
     * As categorias que o "Personalizar" abre (desenho: `edCensMais`), com o nome do botão.
     *
     * @return array<string, string> valor da categoria => nome do botão
     */
    public static function doPersonalizar(): array
    {
        $nomes = [self::Classe->value => 'Conselho profissional (OAB, CRM, CRC)'];
        foreach ([self::Sindicato, self::Cooperativa, self::Sociedade, self::Ensino, self::Consulta, self::Livre] as $cenario) {
            $nomes[$cenario->value] = $cenario->rotulo();
        }

        return $nomes;
    }

    /** Exemplo do campo da entidade (desenho: `edPhEnt`). */
    public function exemploDeEntidade(): string
    {
        return match ($this) {
            self::Condominio => 'Condomínio Edifício Rio Negro',
            self::Classe => 'OAB/DF, Subseção de Taguatinga',
            self::Associacao => 'Associação de Moradores do Setor Norte',
            self::Sindicato => 'Sindicato dos Servidores do DF',
            self::Cooperativa => 'Cooperativa de Crédito Central',
            self::Sociedade => 'Prime Gestão Empresarial Ltda',
            self::Ensino => 'Colégio Projeção, unidade Taguatinga',
            self::Consulta => 'Nome de quem faz a consulta',
            self::Simples, self::Livre => 'Nome da entidade',
        };
    }

    /** Exemplo do campo "o que será votado" (desenho: `edPhPauta`). */
    public function exemploDePauta(): string
    {
        return match ($this) {
            self::Condominio => 'Prestação de contas do exercício de 2026',
            self::Classe => 'Eleição da diretoria',
            self::Sindicato => 'Pauta de reivindicações',
            self::Cooperativa => 'Destinação das sobras do exercício',
            self::Sociedade => 'Aprovação das contas da administração',
            self::Ensino => 'Representante de turma',
            self::Consulta => 'Horário de funcionamento da piscina',
            self::Associacao, self::Simples, self::Livre => 'Eleição do conselho fiscal',
        };
    }
}
