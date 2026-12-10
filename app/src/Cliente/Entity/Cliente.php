<?php

namespace App\Cliente\Entity;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Cliente\Repository\ClienteRepository;
use App\Shared\Contract\TenantAware;
use App\Shared\Service\DigitoVerificador;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: ClienteRepository::class)]
#[ORM\Table(name: 'cliente')]
// O cliente é único pelo documento DENTRO do escritório (M1 do Farlei, 10/12/2026): dois cadastros não podem ter o mesmo
// CPF ou CNPJ, com ou sem máscara. Sem documento (`documento` nulo), não há o que comparar.
#[ORM\UniqueConstraint(name: 'uniq_cliente_tenant_documento', columns: ['tenant_id', 'documento'], options: ['where' => '(documento IS NOT NULL)'])]
#[ORM\InheritanceType("JOINED")]
#[ORM\DiscriminatorColumn(name: "tipo", type: "string")]
#[ORM\DiscriminatorMap(["pf" => "ClientePF", "pj" => "ClientePJ"])]
#[ORM\HasLifecycleCallbacks]
abstract class Cliente implements TenantAware
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    private string $email;

    /**
     * CPF ou CNPJ normalizado, a chave do cliente no escritório: só dígitos (o CNPJ com letras fica em maiúsculas,
     * sem máscara). O `setCpf`/`setCnpj` das subclasses o mantém em dia; nulo quando o cadastro não tem documento.
     */
    #[ORM\Column(length: 14, nullable: true)]
    private ?string $documento = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $telefoneCelular = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $telefoneFixo = null;

    #[ORM\Column(length: 10)]
    private string $cep;

    #[ORM\Column(length: 255)]
    private string $endereco;

    #[ORM\Column(length: 100)]
    private string $cidade;

    #[ORM\Column(length: 2)]
    private string $estado;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $complemento = null;

    /** Número do endereço (Cadastro do desenho 1.2.3, aba Endereço). `endereco` é o logradouro. */
    #[ORM\Column(length: 20, nullable: true)]
    private ?string $numero = null;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $bairro = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $whatsapp = null;

    /**
     * Foto do cliente (cabeçalho da pasta, desenho 02 L1255): só o NOME da chave no armazenamento, como
     * `UserProfile.fotoUrl`; a chave inteira sai de `ChavesDeCliente::foto()`, com o escopo do escritório.
     */
    #[ORM\Column(name: 'foto', length: 255, nullable: true)]
    private ?string $foto = null;

    /** Quando a foto mudou: vai como `?v=` na URL, para o navegador não mostrar a anterior do cache. */
    #[ORM\Column(name: 'foto_atualizada_em', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $fotoAtualizadaEm = null;

    #[ORM\Column]
    private ?\DateTimeImmutable $criadoAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $modificadoEm = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true)]
    private ?User $criadoPor = null;

    #[ORM\ManyToOne(targetEntity: Tenant::class)]
    #[ORM\JoinColumn(nullable: false)]
    private ?Tenant $tenant = null;

    #[ORM\OneToMany(targetEntity: ClienteDocumento::class, mappedBy: 'cliente', cascade: ['persist', 'remove'], orphanRemoval: true)]
    private Collection $documentos;

    /** A chave de um CPF: só os dígitos; vazio vira nulo. */
    public static function documentoDoCpf(?string $cpf): ?string
    {
        $digitos = DigitoVerificador::digitos($cpf);

        return $digitos !== '' ? $digitos : null;
    }

    /** A chave de um CNPJ: só os dígitos, ou o CNPJ com letras em maiúsculas sem máscara; vazio vira nulo. */
    public static function documentoDoCnpj(?string $cnpj): ?string
    {
        $normal = DigitoVerificador::cnpjSemMascara($cnpj);

        return $normal !== '' ? $normal : null;
    }

    public function getDocumento(): ?string
    {
        return $this->documento;
    }

    /** Recebe a chave já normalizada ({@see documentoDoCpf()} ou {@see documentoDoCnpj()}). */
    protected function definirDocumento(?string $documento): void
    {
        $this->documento = $documento;
    }

    public function __construct()
    {
        $this->criadoAt = new \DateTimeImmutable();
        $this->modificadoEm = new \DateTimeImmutable();
        $this->documentos = new ArrayCollection();
    }

    #[ORM\PreUpdate]
    public function setModificadoEmValue(): void
    {
        $this->modificadoEm = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function setEmail(string $email): self
    {
        $this->email = $email;
        return $this;
    }

    public function getTelefoneCelular(): ?string
    {
        return $this->telefoneCelular;
    }

    public function setTelefoneCelular(?string $telefoneCelular): self
    {
        $this->telefoneCelular = $telefoneCelular;
        return $this;
    }

    public function getTelefoneFixo(): ?string
    {
        return $this->telefoneFixo;
    }

    public function setTelefoneFixo(?string $telefoneFixo): self
    {
        $this->telefoneFixo = $telefoneFixo;
        return $this;
    }

    public function getCep(): string
    {
        return $this->cep;
    }

    public function setCep(string $cep): self
    {
        $this->cep = $cep;
        return $this;
    }

    public function getEndereco(): string
    {
        return $this->endereco;
    }

    public function setEndereco(string $endereco): self
    {
        $this->endereco = mb_strtoupper(trim($endereco));
        return $this;
    }

    public function getCidade(): string
    {
        return $this->cidade;
    }

    public function setCidade(string $cidade): self
    {
        $this->cidade = mb_strtoupper(trim($cidade));
        return $this;
    }

    public function getEstado(): string
    {
        return $this->estado;
    }

    public function setEstado(string $estado): self
    {
        $this->estado = mb_strtoupper(trim($estado));
        return $this;
    }

    public function getComplemento(): ?string
    {
        return $this->complemento;
    }

    public function setComplemento(?string $complemento): self
    {
        $this->complemento = $complemento !== null ? mb_strtoupper(trim($complemento)) : null;
        return $this;
    }

    public function getCriadoAt(): ?\DateTimeImmutable
    {
        return $this->criadoAt;
    }

    public function setCriadoAt(\DateTimeImmutable $criadoAt): self
    {
        $this->criadoAt = $criadoAt;
        return $this;
    }

    public function getModificadoEm(): ?\DateTimeImmutable
    {
        return $this->modificadoEm;
    }

    public function setModificadoEm(?\DateTimeImmutable $modificadoEm): self
    {
        $this->modificadoEm = $modificadoEm;
        return $this;
    }

    public function getCriadoPor(): ?User
    {
        return $this->criadoPor;
    }

    public function setCriadoPor(?User $criadoPor): self
    {
        $this->criadoPor = $criadoPor;
        return $this;
    }

    public function getTenant(): ?Tenant
    {
        return $this->tenant;
    }

    public function setTenant(Tenant $tenant): self
    {
        $this->tenant = $tenant;
        return $this;
    }

    abstract public function getNomeExibicao(): string;

    /** @return Collection<int, ClienteDocumento> */
    public function getDocumentos(): Collection
    {
        return $this->documentos;
    }

    public function addDocumento(ClienteDocumento $documento): self
    {
        if (!$this->documentos->contains($documento)) {
            $this->documentos->add($documento);
            $documento->setCliente($this);
        }

        return $this;
    }

    public function removeDocumento(ClienteDocumento $documento): self
    {
        $this->documentos->removeElement($documento);

        return $this;
    }


    public function getNumero(): ?string
    {
        return $this->numero;
    }

    public function setNumero(?string $numero): self
    {
        $numero = $numero !== null ? mb_strtoupper(trim($numero)) : null;
        $this->numero = $numero !== '' ? $numero : null;

        return $this;
    }

    public function getBairro(): ?string
    {
        return $this->bairro;
    }

    public function setBairro(?string $bairro): self
    {
        $bairro = $bairro !== null ? mb_strtoupper(trim($bairro)) : null;
        $this->bairro = $bairro !== '' ? $bairro : null;

        return $this;
    }

    public function getWhatsapp(): ?string
    {
        return $this->whatsapp;
    }

    public function setWhatsapp(?string $whatsapp): self
    {
        $whatsapp = $whatsapp !== null ? trim($whatsapp) : null;
        $this->whatsapp = $whatsapp !== '' ? $whatsapp : null;

        return $this;
    }

    public function getFoto(): ?string
    {
        return $this->foto;
    }

    public function getFotoAtualizadaEm(): ?\DateTimeImmutable
    {
        return $this->fotoAtualizadaEm;
    }

    /** Troca a foto pelo nome recém-gravado e devolve o nome da anterior (null se não havia). */
    public function trocarFoto(string $nome, \DateTimeImmutable $em): ?string
    {
        $anterior = $this->foto;
        $this->foto = $nome;
        $this->fotoAtualizadaEm = $em;

        return $anterior;
    }

    /** Tira a foto e devolve o nome da que saiu (null se não havia). */
    public function removerFoto(\DateTimeImmutable $em): ?string
    {
        $anterior = $this->foto;
        $this->foto = null;
        $this->fotoAtualizadaEm = $anterior !== null ? $em : $this->fotoAtualizadaEm;

        return $anterior;
    }
}
