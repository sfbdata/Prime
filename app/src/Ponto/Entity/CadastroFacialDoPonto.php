<?php

declare(strict_types=1);

namespace App\Ponto\Entity;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\Enum\SituacaoDoCadastroFacial;
use App\Ponto\Repository\CadastroFacialDoPontoRepository;
use App\Shared\Contract\TenantAware;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * O cadastro facial de UMA pessoa em UM escritório (M19.1, spec facial-sem-fornecedor-m19-1, seção 4): a decisão da
 * janela "Cadastro facial" (autorizou ou não, com a versão do texto, o IP e o navegador) e, depois da primeira
 * passagem pela câmera, o template do rosto cifrado. O controlador do dado é o escritório: a mesma pessoa em outro
 * escritório tem outra linha (ou nenhuma).
 *
 * O template é o vetor de 128 números do SFace, nunca a foto, cifrado pelo
 * {@see \App\Ponto\Facial\CofreDoTemplateFacial} com o escritório e a pessoa nos dados associados: copiado para outra
 * linha, não abre. É nulo na recusa e antes da primeira captura.
 *
 * Os três contadores medem a falha por pessoa antes de ligar a facial para os clientes (PR 5) e contam as "3 falhas
 * seguidas" que liberam a batida sem facial (P2), sem tabela de tentativas.
 *
 * Fora do `audit_log` (está em `AuditavelCoberturaTest::NAO_AUDITAVEIS`): o template, o IP e o navegador não podem ir
 * para a trilha lida por quem administra, e os contadores mudam a cada batida. O rastro é a trilha encadeada do Ponto
 * ("Facial autorizada", "Facial não autorizada", "Cadastro facial excluído"), no mesmo COMMIT.
 *
 * A unicidade (escritório, pessoa) é uma constraint NOMEADA. Escritório e pessoa em cascata: o cadastro biométrico
 * nunca sobrevive a quem ele pertence. Na exclusão pela pessoa, no desligamento e na purga do escritório a linha sai
 * explicitamente.
 */
#[ORM\Entity(repositoryClass: CadastroFacialDoPontoRepository::class)]
#[ORM\Table(name: 'ponto_cadastro_facial')]
#[ORM\UniqueConstraint(name: 'uniq_ponto_cadastro_facial_pessoa', columns: ['tenant_id', 'user_id'])]
#[ORM\Index(name: 'idx_ponto_cadastro_facial_tenant', columns: ['tenant_id'])]
#[ORM\Index(name: 'idx_ponto_cadastro_facial_user', columns: ['user_id'])]
class CadastroFacialDoPonto implements TenantAware
{
    /** A versão do texto da janela "Cadastro facial": sobe quando o texto do aceite mudar. */
    public const VERSAO_DO_TEXTO = 1;

    /** O modelo que gera o vetor do rosto no serviço `facial` (PR 1): `face_recognition_sface_2021dec.onnx`. */
    public const MODELO_SFACE = 'sface_2021dec';

    public const LIMITE_DO_IP = 45;
    public const LIMITE_DO_NAVEGADOR = 255;
    public const LIMITE_DO_MODELO = 40;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    /** @var resource|string|null o BYTEA chega do banco como stream; o lido por {@see templateCifrado()} é sempre texto */
    #[ORM\Column(name: 'template_cifrado', type: Types::BLOB, nullable: true)]
    private mixed $templateCifrado = null;

    #[ORM\Column(name: 'versao_chave', type: 'smallint', nullable: true)]
    private ?int $versaoChave = null;

    #[ORM\Column(name: 'versao_modelo', length: self::LIMITE_DO_MODELO, nullable: true)]
    private ?string $versaoModelo = null;

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $tentativas = 0;

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $falhas = 0;

    #[ORM\Column(name: 'falhas_seguidas', type: 'integer', options: ['default' => 0])]
    private int $falhasSeguidas = 0;

    private function __construct(
        #[ORM\ManyToOne(targetEntity: Tenant::class)]
        #[ORM\JoinColumn(name: 'tenant_id', nullable: false, onDelete: 'CASCADE')]
        private Tenant $tenant,
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
        private User $user,
        #[ORM\Column(length: 10, enumType: SituacaoDoCadastroFacial::class)]
        private SituacaoDoCadastroFacial $situacao,
        #[ORM\Column(name: 'versao_texto_aceite', type: 'smallint')]
        private int $versaoTextoAceite,
        #[ORM\Column(name: 'decidido_em', type: 'datetime_immutable')]
        private \DateTimeImmutable $decididoEm,
        #[ORM\Column(length: self::LIMITE_DO_IP, nullable: true)]
        private ?string $ip,
        #[ORM\Column(length: self::LIMITE_DO_NAVEGADOR, nullable: true)]
        private ?string $navegador,
    ) {
    }

    /** A primeira decisão da pessoa no escritório: autorizou. O template vem depois, na primeira captura. */
    public static function autorizado(Tenant $escritorio, User $pessoa, int $versaoDoTexto, ?string $ip, ?string $navegador, \DateTimeImmutable $em): self
    {
        return new self($escritorio, $pessoa, SituacaoDoCadastroFacial::Autorizado, $versaoDoTexto, $em, self::limpo($ip, self::LIMITE_DO_IP), self::limpo($navegador, self::LIMITE_DO_NAVEGADOR));
    }

    /** A primeira decisão da pessoa no escritório: não autorizou. Sem template (P77: bate pelos outros meios). */
    public static function recusado(Tenant $escritorio, User $pessoa, int $versaoDoTexto, ?string $ip, ?string $navegador, \DateTimeImmutable $em): self
    {
        return new self($escritorio, $pessoa, SituacaoDoCadastroFacial::Recusado, $versaoDoTexto, $em, self::limpo($ip, self::LIMITE_DO_IP), self::limpo($navegador, self::LIMITE_DO_NAVEGADOR));
    }

    /**
     * A pessoa autoriza (de novo, ou depois de ter recusado): a autorização substitui a recusa. O template que já
     * existe (autorizado antes) fica: a nova autorização só renova o aceite.
     */
    public function autorizar(int $versaoDoTexto, ?string $ip, ?string $navegador, \DateTimeImmutable $em): void
    {
        $this->situacao = SituacaoDoCadastroFacial::Autorizado;
        $this->registrarDecisao($versaoDoTexto, $ip, $navegador, $em);
    }

    /** A pessoa não autoriza: o template, se havia, sai na hora, com as versões dele. Os contadores ficam (medição). */
    public function recusar(int $versaoDoTexto, ?string $ip, ?string $navegador, \DateTimeImmutable $em): void
    {
        $this->situacao = SituacaoDoCadastroFacial::Recusado;
        $this->templateCifrado = null;
        $this->versaoChave = null;
        $this->versaoModelo = null;
        $this->registrarDecisao($versaoDoTexto, $ip, $navegador, $em);
    }

    /**
     * O template cifrado da primeira captura (ou de uma nova, que o substitui). Só com a autorização.
     *
     * @throws \DomainException sem autorização
     * @throws \InvalidArgumentException template vazio, versão da chave fora de 1 a 255 ou modelo sem nome
     */
    public function gravarTemplate(string $cifrado, int $versaoChave, string $versaoModelo): void
    {
        if (!$this->estaAutorizado()) {
            throw new \DomainException('O template facial só é gravado com a autorização da pessoa.');
        }
        if ($cifrado === '' || $versaoChave < 1 || $versaoChave > 255 || $versaoModelo === '' || mb_strlen($versaoModelo) > self::LIMITE_DO_MODELO) {
            throw new \InvalidArgumentException('Template facial, versão da chave ou versão do modelo inválidos.');
        }
        $this->templateCifrado = $cifrado;
        $this->versaoChave = $versaoChave;
        $this->versaoModelo = $versaoModelo;
    }

    /** Uma passagem pela conferência: soma a tentativa; a falha soma nas falhas e nas seguidas, o acerto zera as seguidas. */
    public function registrarTentativa(bool $conferiu): void
    {
        ++$this->tentativas;
        if ($conferiu) {
            $this->falhasSeguidas = 0;

            return;
        }
        ++$this->falhas;
        ++$this->falhasSeguidas;
    }

    /**
     * O "Registrar sem facial" (P2) consumiu as falhas seguidas: elas voltam a zero, e o próximo só aparece depois de
     * novas falhas. A tentativa e as falhas totais ficam (medição do PR 5).
     */
    public function zerarFalhasSeguidas(): void
    {
        $this->falhasSeguidas = 0;
    }

    public function estaAutorizado(): bool
    {
        return $this->situacao === SituacaoDoCadastroFacial::Autorizado;
    }

    public function temTemplate(): bool
    {
        return $this->templateCifrado() !== null;
    }

    /** O template cifrado como texto binário (o BYTEA lido do banco chega como stream). */
    public function templateCifrado(): ?string
    {
        $valor = $this->templateCifrado;
        if (\is_resource($valor)) {
            rewind($valor);
            $valor = stream_get_contents($valor);
        }

        return \is_string($valor) && $valor !== '' ? $valor : null;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTenant(): ?Tenant
    {
        return $this->tenant;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getSituacao(): SituacaoDoCadastroFacial
    {
        return $this->situacao;
    }

    public function getVersaoTextoAceite(): int
    {
        return $this->versaoTextoAceite;
    }

    public function getDecididoEm(): \DateTimeImmutable
    {
        return $this->decididoEm;
    }

    public function getIp(): ?string
    {
        return $this->ip;
    }

    public function getNavegador(): ?string
    {
        return $this->navegador;
    }

    public function getVersaoChave(): ?int
    {
        return $this->versaoChave;
    }

    public function getVersaoModelo(): ?string
    {
        return $this->versaoModelo;
    }

    public function getTentativas(): int
    {
        return $this->tentativas;
    }

    public function getFalhas(): int
    {
        return $this->falhas;
    }

    public function getFalhasSeguidas(): int
    {
        return $this->falhasSeguidas;
    }

    private function registrarDecisao(int $versaoDoTexto, ?string $ip, ?string $navegador, \DateTimeImmutable $em): void
    {
        $this->versaoTextoAceite = $versaoDoTexto;
        $this->ip = self::limpo($ip, self::LIMITE_DO_IP);
        $this->navegador = self::limpo($navegador, self::LIMITE_DO_NAVEGADOR);
        $this->decididoEm = $em;
    }

    /**
     * O IP e o navegador como vêm do pedido, sem UTF-8 inválido nem NUL (o banco cortaria a coluna nele) e cortados no
     * tamanho da coluna; vazio vira nulo.
     */
    private static function limpo(?string $valor, int $limite): ?string
    {
        if ($valor === null) {
            return null;
        }
        $limpo = trim(str_replace("\0", '', mb_scrub($valor, 'UTF-8')));

        return $limpo === '' ? null : mb_substr($limpo, 0, $limite);
    }
}
