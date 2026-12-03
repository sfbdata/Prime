"""Prova de vida com detecções sintéticas: um caso para cada motivo e o caminho feliz, sem modelo nem foto."""

from __future__ import annotations

import numpy as np
import pytest

from facial import configuracao as c
from facial import vida

from .sinteticos import (
    cinzas,
    extrator,
    quadro,
    quadros_com_giros,
    rosto,
    vetor_base,
    vetores_do_mesmo_rosto,
)

# Frente, vira para a ESQUERDA da pessoa (giro positivo), volta para a frente.
GIROS_ESQUERDA = [0.0, 0.03, 0.12, 0.25, 0.30, 0.22, 0.04, -0.02]


def _avaliar(desafio, giros, vetores=None, quadros=None, imagens=None):
    quantidade = len(giros)
    extrair = extrator(vetores if vetores is not None else vetores_do_mesmo_rosto(quantidade))
    resultado = vida.avaliar(
        desafio,
        quadros if quadros is not None else quadros_com_giros(giros),
        imagens if imagens is not None else cinzas(quantidade),
        extrair,
    )
    return resultado, extrair.pedidos


# Caminho feliz ---------------------------------------------------------------------------------------------------


def test_caminho_feliz_esquerda_devolve_a_media_normalizada_dos_quadros_de_frente():
    vetores = vetores_do_mesmo_rosto(len(GIROS_ESQUERDA))

    resultado, pedidos = _avaliar('esquerda', GIROS_ESQUERDA, vetores)

    assert resultado.ok is True
    assert resultado.motivo is None
    assert len(resultado.vetor) == c.TAMANHO_DO_VETOR
    assert np.linalg.norm(resultado.vetor) == pytest.approx(1.0)
    de_frente = [0, 1, 6, 7]  # |giro| <= GIRO_DE_FRENTE
    esperado = vida.normalizar(np.mean([vida.normalizar(vetores[i]) for i in de_frente], axis=0))
    assert np.allclose(resultado.vetor, esperado)
    assert sorted(pedidos) == list(range(len(GIROS_ESQUERDA)))
    assert resultado.para_json() == {'ok': True, 'vetor': list(resultado.vetor), 'vida': {'passou': True}}


def test_caminho_feliz_direita_e_o_giro_negativo():
    resultado, _ = _avaliar('direita', [-g for g in GIROS_ESQUERDA])

    assert resultado.ok is True


@pytest.mark.parametrize('quantidade', [c.QUADROS_MINIMOS, c.QUADROS_MAXIMOS])
def test_aceita_de_6_a_12_quadros(quantidade):
    meio = quantidade - 4
    giros = [0.0, 0.05] + [0.3] * meio + [0.05, 0.0]

    resultado, _ = _avaliar('esquerda', giros)

    assert resultado.ok is True


# Rostos por quadro -----------------------------------------------------------------------------------------------


def _com_um_quadro_trocado(indice, trocado):
    quadros = quadros_com_giros(GIROS_ESQUERDA)
    quadros[indice] = trocado
    return quadros


@pytest.mark.parametrize(
    ('trocado', 'motivo'),
    [
        (quadro(), vida.SEM_ROSTO),
        (quadro(rosto(confianca=0.8)), vida.SEM_ROSTO),  # conta como rosto, mas não é claro o bastante
        (quadro(rosto(), rosto(cx=60, confianca=0.75)), vida.MAIS_DE_UM_ROSTO),
        (quadro(rosto(lado=40)), vida.ROSTO_PEQUENO),
    ],
    ids=['nenhum_rosto', 'rosto_pouco_confiavel', 'segundo_rosto_no_fundo', 'rosto_longe'],
)
def test_recusa_pelo_rosto_do_quadro(trocado, motivo):
    resultado, pedidos = _avaliar('esquerda', GIROS_ESQUERDA, quadros=_com_um_quadro_trocado(3, trocado))

    assert (resultado.ok, resultado.motivo) == (False, motivo)
    assert pedidos == [], 'o SFace só roda depois de todas as regras baratas passarem'
    assert resultado.para_json() == {'ok': False, 'motivo': motivo}


def test_deteccao_abaixo_da_confianca_de_deteccao_nao_conta_como_segundo_rosto():
    quadros = _com_um_quadro_trocado(3, quadro(rosto(0.3), rosto(cx=60, confianca=c.CONFIANCA_DE_DETECCAO - 0.01)))

    resultado, _ = _avaliar('esquerda', GIROS_ESQUERDA, quadros=quadros)

    assert resultado.ok is True


def test_rosto_no_tamanho_minimo_passa():
    lado = c.ROSTO_MINIMO * 240  # lado menor do quadro sintético
    quadros = [quadro(rosto(g, lado=lado)) for g in GIROS_ESQUERDA]

    resultado, _ = _avaliar('esquerda', GIROS_ESQUERDA, quadros=quadros)

    assert resultado.ok is True


# Desafio ---------------------------------------------------------------------------------------------------------


@pytest.mark.parametrize(
    ('desafio', 'giros'),
    [
        ('esquerda', [0.3, 0.3, 0.3, 0.0, 0.0, 0.0]),  # começa virado
        ('esquerda', [0.0, 0.0, 0.3, 0.3, 0.3, 0.3]),  # termina virado
        ('esquerda', [0.0] * 8),  # não virou (foto parada diante da câmera)
        ('esquerda', [0.0, 0.0, 0.3, 0.0, 0.0, 0.0]),  # um quadro virado só
        ('esquerda', [0.0, 0.0, 0.15, 0.15, 0.0, 0.0]),  # virou pouco
        ('esquerda', [0.0, 0.0, -0.3, -0.3, 0.0, 0.0]),  # virou para o lado errado
        ('direita', GIROS_ESQUERDA),  # virou para a esquerda quando pediram a direita
        ('esquerda', [0.0, 0.3, 0.3, -0.3, -0.3, 0.0]),  # balançou para os dois lados
        ('esquerda', [0.0, 0.3, 0.3, 0.3, 0.0, 0.0]),  # só 1 de frente no começo
        ('esquerda', [0.0, 0.0, 0.3, 0.3, 0.3, 0.0]),  # só 1 de frente no fim
        ('esquerda', [0.3, 0.0, 0.0, 0.3, 0.3, 0.0, 0.0]),  # virado antes do trecho de frente inicial
        ('esquerda', [0.0, 0.0, 0.3, 0.3, 0.0, 0.0, 0.3]),  # virado depois do trecho de frente final
        ('esquerda', [0.15, 0.0, 0.0, 0.3, 0.3, 0.0, 0.0]),  # transição antes do trecho de frente inicial
        ('esquerda', [0.0, 0.0, 0.3, 0.0, 0.0, -0.3, 0.3, 0.0, 0.0]),  # oposto no meio, mesmo com 2 virados
    ],
    ids=['comeca_virado', 'termina_virado', 'sem_giro', 'um_quadro_virado', 'giro_pequeno', 'lado_oposto',
         'desafio_direita_virou_esquerda', 'dois_lados', 'so_um_de_frente_no_comeco', 'so_um_de_frente_no_fim',
         'virado_antes_do_trecho_inicial', 'virado_depois_do_trecho_final', 'transicao_antes_do_trecho_inicial',
         'oposto_no_meio'],
)
def test_desafio_nao_cumprido(desafio, giros):
    resultado, pedidos = _avaliar(desafio, giros)

    assert (resultado.ok, resultado.motivo) == (False, vida.DESAFIO_NAO_CUMPRIDO)
    assert pedidos == []


@pytest.mark.parametrize(
    'giros',
    [
        [0.0, 0.0, 0.3, 0.0, 0.3, 0.0, 0.0],  # frente intercalado no meio
        [0.0, 0.0, 0.3, 0.15, 0.3, 0.0, 0.0],  # transição no meio
        [0.0, 0.0, 0.15, 0.3, 0.3, 0.15, 0.0, 0.0],  # transição na ida e na volta
        [0.0, 0.0, 0.3, 0.3, 0.0, 0.0],  # o mínimo: 2 de frente, 2 virados, 2 de frente
    ],
    ids=['frente_intercalado', 'transicao_no_meio', 'transicao_ida_e_volta', 'minimo_de_6'],
)
def test_desafio_cumprido_com_o_meio_tolerado(giros):
    resultado, _ = _avaliar('esquerda', giros)

    assert resultado.ok is True


def test_giro_positivo_quando_o_nariz_anda_para_a_direita_da_imagem():
    # Convenção do módulo: imagem sem espelho, nariz à direita da imagem = pessoa virou para a esquerda dela.
    assert vida.giro(rosto(0.3)) > 0
    assert vida.classificar(vida.giro(rosto(0.3)), 'esquerda') == vida.VIRADO
    assert vida.classificar(vida.giro(rosto(0.3)), 'direita') == vida.OPOSTO


@pytest.mark.parametrize('inclinacao', [-35.0, -10.0, 0.0, 20.0, 40.0])
def test_giro_nao_muda_com_a_cabeca_inclinada(inclinacao):
    assert vida.giro(rosto(0.25, inclinacao=inclinacao)) == pytest.approx(0.25)


def test_giro_nao_depende_da_ordem_dos_olhos():
    normal = rosto(0.2)
    linha = list(normal.linha)
    linha[4:6], linha[6:8] = linha[6:8], linha[4:6]

    assert vida.giro(vida.Deteccao.da_linha(linha)) == pytest.approx(vida.giro(normal))


def test_giro_com_os_olhos_no_mesmo_ponto_e_zero():
    linha = list(rosto().linha)
    linha[6:8] = linha[4:6]

    assert vida.giro(vida.Deteccao.da_linha(linha)) == 0.0


# Quadros iguais e rostos diferentes ------------------------------------------------------------------------------


def test_quadros_iguais_mesmo_longe_um_do_outro():
    imagens = cinzas(len(GIROS_ESQUERDA))
    imagens[6] = imagens[1].copy()

    resultado, pedidos = _avaliar('esquerda', GIROS_ESQUERDA, imagens=imagens)

    assert (resultado.ok, resultado.motivo) == (False, vida.QUADROS_IGUAIS)
    assert pedidos == []


def test_quadros_quase_iguais_contam_como_iguais():
    imagens = cinzas(len(GIROS_ESQUERDA))
    quase = imagens[2].astype(np.int16)
    quase[:10, :10] += 1  # 100 pixels de 76.800 mudam um nível: diferença média muito abaixo do limiar
    imagens[5] = np.clip(quase, 0, 255).astype(np.uint8)

    resultado, _ = _avaliar('esquerda', GIROS_ESQUERDA, imagens=imagens)

    assert resultado.motivo == vida.QUADROS_IGUAIS


def test_diferenca_media_de_tamanhos_diferentes_e_infinita():
    assert vida.diferenca_media(np.zeros((10, 10)), np.zeros((10, 12))) == float('inf')


def test_rosto_de_outra_pessoa_so_num_quadro_virado():
    vetores = vetores_do_mesmo_rosto(len(GIROS_ESQUERDA))
    vetores[3] = vetor_base(semente=1234)  # outro rosto: quase ortogonal ao primeiro

    resultado, _ = _avaliar('esquerda', GIROS_ESQUERDA, vetores)

    assert (resultado.ok, resultado.motivo) == (False, vida.ROSTOS_DIFERENTES)


def test_troca_de_pessoa_entre_o_trecho_de_frente_inicial_e_o_final():
    # A de frente, virados "meio a meio" (parecidos com A e com B), B de frente no fim. Com a referência na média dos
    # quadros de frente, cada um ficaria perto de 0,707 e passaria; par a par, A e B ficam bem abaixo de 0,363.
    a = vetor_base(semente=7)
    b = vetor_base(semente=1234)
    meio_a_meio = vida.normalizar(a + b)
    vetores = [a, a, meio_a_meio, meio_a_meio, meio_a_meio, meio_a_meio, b, b]
    assert vida.similaridade(meio_a_meio, a) > c.SIMILARIDADE_MINIMA_ENTRE_QUADROS
    assert vida.similaridade(a, vida.vetor_de_frente(vetores, [0, 1, 6, 7])) > c.SIMILARIDADE_MINIMA_ENTRE_QUADROS

    resultado, _ = _avaliar('esquerda', GIROS_ESQUERDA, vetores)

    assert (resultado.ok, resultado.motivo) == (False, vida.ROSTOS_DIFERENTES)
    assert resultado.vetor == ()


def test_quadros_de_frente_abaixo_do_limiar_de_mesma_pessoa_recusam():
    # Os virados parecidos com a âncora acima de 0,30, mas dois quadros de frente entre 0,30 e 0,363: recusa.
    a = vetor_base(semente=7)
    ortogonal = vida.normalizar(vetor_base(semente=55) - np.dot(vetor_base(semente=55), a) * a)
    parecido = vida.normalizar(0.33 * a + np.sqrt(1 - 0.33 ** 2) * ortogonal)
    vetores = [a, a, a, a, a, a, a, parecido]

    assert vida.conferir_mesmo_rosto(vetores, [0, 1, 6, 7]) == vida.ROSTOS_DIFERENTES
    assert vida.conferir_mesmo_rosto(vetores[:7] + [a], [0, 1, 6, 7]) is None
    assert vida.conferir_mesmo_rosto(vetores, [0, 1, 6]) is None, 'o mesmo vetor num quadro virado passa (0,33 > 0,30)'


def _com_similaridade(ancora: np.ndarray, cosseno: float, semente: int = 55) -> np.ndarray:
    """Um vetor normalizado com exatamente `cosseno` de similaridade com a âncora."""
    outro = vetor_base(semente=semente)
    ortogonal = vida.normalizar(outro - np.dot(outro, ancora) * ancora)
    return vida.normalizar(cosseno * ancora + np.sqrt(1 - cosseno ** 2) * ortogonal)


def test_frente_de_outra_pessoa_no_meio_da_sequencia():
    # F, F, V, F (pessoa B), V, F, F: o desafio passa (frente intercalada é tolerada), mas o quadro de frente do meio é
    # comparado par a par com os outros de frente e recusa.
    giros = [0.0, 0.0, 0.3, 0.0, 0.3, 0.0, 0.0]
    a = vetor_base(semente=7)
    vetores = [a] * len(giros)
    vetores[3] = vetor_base(semente=1234)
    assert vida.conferir_desafio('esquerda', giros) is None

    resultado, _ = _avaliar('esquerda', giros, vetores)

    assert (resultado.ok, resultado.motivo) == (False, vida.ROSTOS_DIFERENTES)


@pytest.mark.parametrize(('cosseno', 'passa'), [(0.29, False), (0.31, True)])
def test_limite_do_quadro_virado_com_a_ancora(cosseno, passa):
    # O quadro 4 de GIROS_ESQUERDA é virado: comparado só com a âncora, com o limiar de 0,30.
    a = vetor_base(semente=7)
    vetores = [a] * len(GIROS_ESQUERDA)
    vetores[4] = _com_similaridade(a, cosseno)
    assert vida.similaridade(vetores[4], a) == pytest.approx(cosseno)

    resultado, _ = _avaliar('esquerda', GIROS_ESQUERDA, vetores)

    assert resultado.ok is passa
    assert resultado.motivo == (None if passa else vida.ROSTOS_DIFERENTES)


def test_ancora_de_outra_pessoa_recusa():
    # O primeiro quadro de frente (a âncora) é da pessoa B e todo o resto da pessoa A.
    a = vetor_base(semente=7)
    vetores = [a] * len(GIROS_ESQUERDA)
    vetores[0] = vetor_base(semente=1234)

    resultado, _ = _avaliar('esquerda', GIROS_ESQUERDA, vetores)

    assert (resultado.ok, resultado.motivo) == (False, vida.ROSTOS_DIFERENTES)


def test_sem_quadro_de_frente_nao_ha_ancora():
    assert vida.conferir_mesmo_rosto(vetores_do_mesmo_rosto(6), []) == vida.ROSTOS_DIFERENTES


# Quantidade e protocolo ------------------------------------------------------------------------------------------


@pytest.mark.parametrize('quantidade', [0, c.QUADROS_MINIMOS - 1, c.QUADROS_MAXIMOS + 1])
def test_quantidade_fora_de_6_a_12_e_quadros_invalidos(quantidade):
    giros = [0.0] * quantidade

    resultado, pedidos = _avaliar('esquerda', giros)

    assert (resultado.ok, resultado.motivo) == (False, vida.QUADROS_INVALIDOS)
    assert pedidos == []


def test_desafio_fora_do_protocolo_e_erro_de_programacao():
    with pytest.raises(ValueError):
        _avaliar('cima', GIROS_ESQUERDA)


# Pose de um quadro -----------------------------------------------------------------------------------------------


@pytest.mark.parametrize(
    ('desafio', 'valor', 'esperado'),
    [
        ('esquerda', 0.0, vida.FRENTE),
        ('esquerda', c.GIRO_DE_FRENTE - 0.001, vida.FRENTE),
        ('esquerda', (c.GIRO_DE_FRENTE + c.GIRO_MINIMO) / 2, vida.TRANSICAO),
        ('esquerda', c.GIRO_MINIMO + 0.001, vida.VIRADO),
        ('esquerda', -c.GIRO_MINIMO - 0.001, vida.OPOSTO),
        ('direita', -c.GIRO_MINIMO - 0.001, vida.VIRADO),
        ('direita', c.GIRO_MINIMO + 0.001, vida.OPOSTO),
    ],
)
def test_pose_pelo_giro_no_sentido_do_desafio(desafio, valor, esperado):
    assert vida.pose(desafio, quadro(rosto(valor))) == esperado


@pytest.mark.parametrize(
    ('detectado', 'motivo'),
    [
        (quadro(), vida.SEM_ROSTO),
        (quadro(rosto(confianca=c.CONFIANCA_MINIMA - 0.01)), vida.SEM_ROSTO),
        (quadro(rosto(), rosto(cx=60, confianca=0.75)), vida.MAIS_DE_UM_ROSTO),
        (quadro(rosto(lado=40)), vida.ROSTO_PEQUENO),
    ],
    ids=['nenhum_rosto', 'rosto_pouco_confiavel', 'segundo_rosto_no_fundo', 'rosto_longe'],
)
def test_pose_do_quadro_sem_um_rosto_bom_e_o_motivo_da_analise(detectado, motivo):
    assert vida.pose('esquerda', detectado) == motivo


def test_pose_com_desafio_fora_do_protocolo_e_erro_de_programacao():
    with pytest.raises(ValueError):
        vida.pose('cima', quadro(rosto()))


@pytest.mark.parametrize('desafio', vida.DESAFIOS)
def test_a_sequencia_que_a_pose_aprova_a_analise_aprova(desafio):
    # Os casos-limite: cada quadro no extremo do que a pose aceita, com o rosto do menor tamanho.
    sentido = 1 if desafio == 'esquerda' else -1
    frente, virado = (c.GIRO_DE_FRENTE - 0.001) * sentido, (c.GIRO_MINIMO + 0.001) * sentido
    giros = [frente, -frente, virado, virado, -frente, frente]
    lado = c.ROSTO_MINIMO * 240 + 0.1
    quadros = [quadro(rosto(g, lado=lado, confianca=c.CONFIANCA_MINIMA)) for g in giros]

    assert [vida.pose(desafio, q) for q in quadros] == [vida.FRENTE] * 2 + [vida.VIRADO] * 2 + [vida.FRENTE] * 2
    resultado, _ = _avaliar(desafio, giros, quadros=quadros)
    assert resultado.ok is True


def test_a_posicao_do_rosto_e_o_centro_e_o_tamanho_em_fracao_da_imagem():
    # Caixa de 120 x 144 com o canto em (100, 60), num quadro de 320 x 240.
    assert vida.responder_pose('esquerda', quadro(rosto())) == {
        'pose': vida.FRENTE, 'rosto': {'x': 0.5, 'y': 0.55, 'largura': 0.375, 'altura': 0.6},
    }
    # Sem espelho: o rosto à esquerda da imagem tem o x menor, seja qual for o lado do desafio.
    assert vida.responder_pose('direita', quadro(rosto(cx=100)))['rosto']['x'] == 0.312


def test_o_rosto_pequeno_tambem_leva_a_posicao():
    resposta = vida.responder_pose('esquerda', quadro(rosto(lado=40)))

    assert resposta['pose'] == vida.ROSTO_PEQUENO
    assert resposta['rosto']['largura'] == 0.125


@pytest.mark.parametrize(
    'detectado',
    [quadro(), quadro(rosto(confianca=c.CONFIANCA_MINIMA - 0.01)), quadro(rosto(), rosto(cx=60, confianca=0.75))],
    ids=['nenhum_rosto', 'rosto_pouco_confiavel', 'dois_rostos'],
)
def test_sem_um_rosto_so_nao_ha_posicao(detectado):
    assert list(vida.responder_pose('esquerda', detectado)) == ['pose']


def test_a_caixa_que_passa_da_borda_fica_entre_0_e_1():
    posicao = vida.posicao_do_rosto(quadro(rosto(lado=400, cx=-10)))

    assert posicao == {'x': 0.0, 'y': 0.861, 'largura': 1.0, 'altura': 1.0}
