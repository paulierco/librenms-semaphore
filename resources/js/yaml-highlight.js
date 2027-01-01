(function (root, factory) {
    const api = factory();
    if (typeof module === 'object' && module.exports) {
        module.exports = api;
    }
    if (root && typeof root === 'object') {
        root.SemaphoreModules = root.SemaphoreModules || {};
        root.SemaphoreModules.yamlHighlight = api;
    }
})(typeof window !== 'undefined' ? window : globalThis, function () {
    'use strict';

    /**
     * Tokenize a single YAML line into safe typed spans (pure string ops, zero HTML).
     * Returns list of { type: 'indent'|'dash'|'key'|'punct'|'string'|'comment'|'scalar'|'text', value: string }.
     */
    function tokenizeLine(line) {
        const s = String(line || '');
        if (s === '') return [{ type: 'text', value: '' }];

        const tokens = [];
        let rest = s;

        const indentMatch = rest.match(/^(\s+)/);
        if (indentMatch) {
            tokens.push({ type: 'indent', value: indentMatch[1] });
            rest = rest.slice(indentMatch[1].length);
        }

        if (rest.startsWith('#')) {
            tokens.push({ type: 'comment', value: rest });
            return tokens;
        }

        if (rest.startsWith('- ') || rest === '-') {
            tokens.push({ type: 'dash', value: rest.slice(0, 1) });
            rest = rest.slice(1);
            const sp = rest.match(/^(\s+)/);
            if (sp) {
                tokens.push({ type: 'indent', value: sp[1] });
                rest = rest.slice(sp[1].length);
            }
        }

        // Check key: value
        const kvMatch = rest.match(/^([A-Za-z0-9_.\-\/]+)(\s*:)(\s*)(.*)$/);
        if (kvMatch) {
            tokens.push({ type: 'key', value: kvMatch[1] });
            tokens.push({ type: 'punct', value: kvMatch[2] });
            if (kvMatch[3]) tokens.push({ type: 'indent', value: kvMatch[3] });
            rest = kvMatch[4];
            if (rest === '') return tokens;
        }

        // Trailing comment (only when preceded by whitespace and not inside quotes)
        let valuePart = rest;
        let commentPart = '';
        if (!valuePart.startsWith('"') && !valuePart.startsWith("'")) {
            const hashIdx = valuePart.search(/\s+#/);
            if (hashIdx !== -1) {
                commentPart = valuePart.slice(hashIdx);
                valuePart = valuePart.slice(0, hashIdx);
            }
        }

        if (valuePart !== '') {
            if ((valuePart.startsWith('"') && valuePart.endsWith('"')) || (valuePart.startsWith("'") && valuePart.endsWith("'"))) {
                tokens.push({ type: 'string', value: valuePart });
            } else if (/^(true|false|yes|no|null|~|-?\d+(\.\d+)?)$/i.test(valuePart.trim())) {
                tokens.push({ type: 'scalar', value: valuePart });
            } else {
                tokens.push({ type: 'text', value: valuePart });
            }
        }

        if (commentPart !== '') {
            tokens.push({ type: 'comment', value: commentPart });
        }

        return tokens;
    }

    /**
     * Render YAML content into `container` with line numbers using pure DOM nodes (zero HTML parsing).
     */
    function renderYaml(container, content, docOpt) {
        if (!container) return;
        const doc = docOpt || (typeof document !== 'undefined' ? document : null);
        if (!doc) return;

        while (container.firstChild) {
            container.removeChild(container.firstChild);
        }

        const lines = String(content || '').split(/\r?\n/);
        lines.forEach(function (line, idx) {
            const row = doc.createElement('div');
            row.className = 'sem-yaml-line';

            const ln = doc.createElement('span');
            ln.className = 'sem-yaml-ln';
            ln.textContent = String(idx + 1);
            ln.setAttribute('aria-hidden', 'true');
            row.appendChild(ln);

            const code = doc.createElement('span');
            code.className = 'sem-yaml-src';
            tokenizeLine(line).forEach(function (tok) {
                if (tok.type === 'text' || tok.type === 'indent') {
                    code.appendChild(doc.createTextNode(tok.value));
                } else {
                    const span = doc.createElement('span');
                    span.className = 'sem-yaml-' + tok.type;
                    span.textContent = tok.value;
                    code.appendChild(span);
                }
            });
            row.appendChild(code);
            container.appendChild(row);
        });
    }

    return {
        tokenizeLine: tokenizeLine,
        renderYaml: renderYaml,
    };
});
