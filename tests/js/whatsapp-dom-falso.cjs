/*
 * DOM de mentira dos testes do WhatsApp (whatsapp-conexao, whatsapp-cadastro-meta, whatsapp-plano-b), no molde do de
 * duas-etapas-config.test.cjs: só o que os scripts usam (seletores de tag, classe e atributo, com descendente).
 */
class No {
    constructor(atributos = {}, filhos = []) {
        this.atributos = { ...atributos }; this.childNodes = []; this.ouvintes = {}; this.texto = ''; this.value = atributos.value ?? '';
        this.focado = 0; this.disabled = false; this.checked = 'checked' in atributos; this.dataset = {}; this.classes = new Set();
        this.hidden = 'hidden' in atributos;
        (atributos.class || '').split(' ').filter(Boolean).forEach((c) => this.classes.add(c));
        Object.keys(atributos).filter((a) => a.startsWith('data-')).forEach((a) => {
            this.dataset[a.slice(5).replace(/-(\w)/g, (_, l) => l.toUpperCase())] = atributos[a];
        });
        this.append(...filhos);
    }
    append(...nos) { nos.forEach((n) => { if (n instanceof No) { n.parentElement = this; } this.childNodes.push(n); }); }
    appendChild(n) { this.append(n); return n; }
    get textContent() { return this.texto + this.childNodes.map((n) => (n instanceof No ? n.textContent : n)).join(''); }
    set textContent(t) { this.childNodes = []; this.texto = String(t); }
    get classList() { return { toggle: (c, sim) => (sim ? this.classes.add(c) : this.classes.delete(c)), contains: (c) => this.classes.has(c) }; }
    getAttribute(n) { return this.atributos[n] ?? null; }
    setAttribute(n, v) { this.atributos[n] = v; }
    removeAttribute(n) { delete this.atributos[n]; }
    todos() { return this.childNodes.filter((n) => n instanceof No).flatMap((n) => [n, ...n.todos()]); }
    closest(seletor) { for (let n = this; n; n = n.parentElement) { if (n.bate && n.bate(seletor)) { return n; } } return null; }
    bate(seletor) {
        return seletor.split(',').some((s) => {
            const resto = s.trim();
            const tag = /^[a-z]+/.exec(resto);
            if (tag && this.atributos.tag !== tag[0]) { return false; }
            return [...resto.matchAll(/\.([\w-]+)/g)].every((m) => this.classes.has(m[1]))
                && [...resto.matchAll(/\[([\w-]+)(?:="([^"]*)")?\]/g)].every((m) => m[1] in this.atributos && (m[2] === undefined || this.atributos[m[1]] === m[2]));
        });
    }
    querySelectorAll(seletor) {
        if (seletor.includes(',')) { return this.todos().filter((n) => n.bate(seletor)); }
        const partes = seletor.split(/ (?![^[]*\])/);
        if (partes.length > 1) {
            return [...new Set(this.querySelectorAll(partes[0]).flatMap((n) => n.querySelectorAll(partes.slice(1).join(' '))))];
        }
        return this.todos().filter((n) => n.bate(seletor));
    }
    querySelector(seletor) { return this.querySelectorAll(seletor)[0] || null; }
    addEventListener(tipo, f) { (this.ouvintes[tipo] ||= []).push(f); }
    focus() { this.focado++; }
    click() { return this.disparar('click'); }
    async disparar(tipo, evento = {}) {
        const e = { target: this, padraoImpedido: false, preventDefault() { this.padraoImpedido = true; }, ...evento };
        for (const f of this.ouvintes[tipo] || []) { await f(e); }
        await depois();

        return e;
    }
}

/** select com options/selectedIndex a partir do value. */
class Selecao extends No {
    get options() { return this.childNodes.filter((n) => n instanceof No); }
    get selectedIndex() { return this.options.findIndex((o) => o.value === this.value); }
}

const no = (atributos, ...filhos) => new No(atributos, filhos);
const depois = () => new Promise((r) => setImmediate(r));
const esperar = async (vezes = 6) => { for (let i = 0; i < vezes; i++) { await depois(); } };

class FormDataFalso {
    constructor(form) { this.itens = []; this.form = form || null; }
    append(k, v) { this.itens.push([k, v]); }
}

/** fetch de mentira: `rotas` é {url: [respostas...]}; resposta = {status, dados} ou 'rede' (falha de rede). */
function fetchFalso(rotas, envios) {
    return async (url, opcoes = {}) => {
        const corpo = typeof opcoes.body === 'string' ? JSON.parse(opcoes.body) : opcoes.body;
        envios.push({ url, metodo: opcoes.method || 'GET', corpo, cabecalhos: opcoes.headers || {} });
        const fila = rotas[url] || [];
        const r = fila.length > 1 ? fila.shift() : fila[0];
        if (!r || r === 'rede') { throw new Error('sem rede'); }

        return { ok: r.status >= 200 && r.status < 300, status: r.status, json: async () => r.dados };
    };
}

/** BJ_T de mentira: devolve o fim da chave e os campos, para o teste ver qual texto foi usado. */
const bjT = { t: (chave, campos) => chave.split('.').pop() + (campos ? ':' + Object.values(campos).join('|') : '') };

module.exports = { No, Selecao, no, depois, esperar, FormDataFalso, fetchFalso, bjT };
