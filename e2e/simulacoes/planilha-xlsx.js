// Monta um .xlsx mínimo sem dependência externa (o e2e só tem o Playwright): um ZIP sem compressão com as cinco
// partes que o leitor de planilhas exige e as células como texto embutido (inlineStr).
const zlib = require('zlib');

function escaparXml(texto) {
    return String(texto).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&apos;' }[c]));
}

function coluna(indice) {
    return String.fromCharCode(65 + indice);
}

function folha(linhas) {
    const xml = linhas.map((celulas, l) => `<row r="${l + 1}">${celulas.map((valor, c) => (valor === '' || valor == null
        ? ''
        : `<c r="${coluna(c)}${l + 1}" t="inlineStr"><is><t xml:space="preserve">${escaparXml(valor)}</t></is></c>`)).join('')}</row>`).join('');
    return `<?xml version="1.0" encoding="UTF-8" standalone="yes"?>\n<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>${xml}</sheetData></worksheet>`;
}

function zipSemCompressao(arquivos) {
    const partes = [];
    const central = [];
    let posicao = 0;
    for (const [nome, conteudo] of arquivos) {
        const dados = Buffer.from(conteudo, 'utf8');
        const nomeBytes = Buffer.from(nome, 'utf8');
        const crc = zlib.crc32(dados);
        const local = Buffer.alloc(30);
        local.writeUInt32LE(0x04034b50, 0);
        local.writeUInt16LE(20, 4);
        local.writeUInt16LE(0x0800, 6);
        local.writeUInt16LE(0, 8);
        local.writeUInt16LE(0, 10);
        local.writeUInt16LE(0x21, 12);
        local.writeUInt32LE(crc, 14);
        local.writeUInt32LE(dados.length, 18);
        local.writeUInt32LE(dados.length, 22);
        local.writeUInt16LE(nomeBytes.length, 26);
        local.writeUInt16LE(0, 28);
        partes.push(local, nomeBytes, dados);

        const entrada = Buffer.alloc(46);
        entrada.writeUInt32LE(0x02014b50, 0);
        entrada.writeUInt16LE(20, 4);
        entrada.writeUInt16LE(20, 6);
        entrada.writeUInt16LE(0x0800, 8);
        entrada.writeUInt16LE(0, 10);
        entrada.writeUInt16LE(0, 12);
        entrada.writeUInt16LE(0x21, 14);
        entrada.writeUInt32LE(crc, 16);
        entrada.writeUInt32LE(dados.length, 20);
        entrada.writeUInt32LE(dados.length, 24);
        entrada.writeUInt16LE(nomeBytes.length, 28);
        entrada.writeUInt32LE(posicao, 42);
        central.push(entrada, nomeBytes);
        posicao += local.length + nomeBytes.length + dados.length;
    }
    const tamanhoCentral = central.reduce((soma, b) => soma + b.length, 0);
    const fim = Buffer.alloc(22);
    fim.writeUInt32LE(0x06054b50, 0);
    fim.writeUInt16LE(arquivos.length, 8);
    fim.writeUInt16LE(arquivos.length, 10);
    fim.writeUInt32LE(tamanhoCentral, 12);
    fim.writeUInt32LE(posicao, 16);
    return Buffer.concat([...partes, ...central, fim]);
}

/** @param {string} nomeDaAba @param {Array<Array<string>>} linhas a primeira é o cabeçalho */
function montarXlsx(nomeDaAba, linhas) {
    return zipSemCompressao([
        ['[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>\n<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>'],
        ['_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>\n<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>'],
        ['xl/workbook.xml', `<?xml version="1.0" encoding="UTF-8" standalone="yes"?>\n<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="${escaparXml(nomeDaAba)}" sheetId="1" r:id="rId1"/></sheets></workbook>`],
        ['xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>\n<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>'],
        ['xl/worksheets/sheet1.xml', folha(linhas)],
    ]);
}

module.exports = { montarXlsx };
