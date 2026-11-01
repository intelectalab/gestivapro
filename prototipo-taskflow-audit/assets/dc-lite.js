/* Prototipo TaskFlow Audit · motor mínimo para las pantallas HTML (sin dependencias).
 * Lee la plantilla de <template id="dc-root">, la lógica de <script type="text/x-dc">, y pinta la pantalla.
 * Soporta {{ ruta }} en textos y atributos, <template data-sc="for|if">, eventos onclick/onchange/oninput
 * y vuelve a pintar con setState conservando el foco del campo que se está escribiendo. */
(function () {
  'use strict';

  class DCLogic {
    constructor(props) { this.props = props || {}; this.state = {}; }
    setState(patch) {
      const p = typeof patch === 'function' ? patch(this.state) : patch;
      this.state = Object.assign({}, this.state, p);
      if (this.__render) this.__render();
    }
    forceUpdate() { if (this.__render) this.__render(); }
  }
  window.DCLogic = DCLogic;

  const HOLE = /\{\{\s*([^}]+?)\s*\}\}/g;
  const WHOLE = /^\s*\{\{\s*([^}]+?)\s*\}\}\s*$/;
  const BOOL = { checked: 1, disabled: 1, selected: 1, readonly: 1 };

  function lookup(scope, path) {
    path = path.trim();
    if (path === 'true') return true;
    if (path === 'false') return false;
    if (path === 'null') return null;
    if (/^-?\d+(\.\d+)?$/.test(path)) return Number(path);
    if (/^'.*'$|^".*"$/.test(path)) return path.slice(1, -1);
    let v = scope;
    for (const part of path.split('.')) {
      if (v == null) return undefined;
      v = v[part];
    }
    return v;
  }
  function text(v) { return v == null ? '' : String(v); }
  function interp(str, scope) { return str.replace(HOLE, (_, p) => text(lookup(scope, p))); }

  function processAttrs(el, scope) {
    for (const attr of Array.from(el.attributes)) {
      const name = attr.name, val = attr.value;
      if (name.startsWith('on')) {
        const m = val.match(WHOLE);
        el.removeAttribute(name);
        if (m) {
          const fn = lookup(scope, m[1]);
          if (typeof fn === 'function') { el.addEventListener(name.slice(2), (ev) => fn(ev)); el.setAttribute('data-bound', '1'); }
        }
        continue;
      }
      if (val.indexOf('{{') === -1) continue;
      const whole = val.match(WHOLE);
      if (BOOL[name] && whole) {
        const on = !!lookup(scope, whole[1]);
        if (on) el.setAttribute(name, ''); else el.removeAttribute(name);
        if (name in el) el[name] = on;
        continue;
      }
      const out = interp(val, scope);
      el.setAttribute(name, out);
      if (name === 'value' && 'value' in el) el.value = out;
    }
  }

  function processNode(node, scope) {
    if (node.nodeType === 3) {
      if (node.nodeValue.indexOf('{{') !== -1) node.nodeValue = interp(node.nodeValue, scope);
      return;
    }
    if (node.nodeType !== 1) return;
    if (node.tagName === 'TEMPLATE' && node.dataset.sc) {
      const frag = document.createDocumentFragment();
      if (node.dataset.sc === 'for') {
        const list = lookup(scope, node.dataset.list) || [];
        const as = node.dataset.as || 'item';
        Array.from(list).forEach((item, i) => {
          const c = node.content.cloneNode(true);
          const s = Object.assign(Object.create(scope), { [as]: item, $index: i });
          Array.from(c.childNodes).forEach((n) => processNode(n, s));
          frag.appendChild(c);
        });
      } else if (lookup(scope, node.dataset.value)) {
        const c = node.content.cloneNode(true);
        Array.from(c.childNodes).forEach((n) => processNode(n, scope));
        frag.appendChild(c);
      }
      node.replaceWith(frag);
      return;
    }
    processAttrs(node, scope);
    const kids = node.tagName === 'TEMPLATE' ? [] : Array.from(node.childNodes);
    kids.forEach((n) => processNode(n, scope));
  }

  function pathOf(el, root) {
    const p = [];
    while (el && el !== root) {
      const parent = el.parentNode;
      if (!parent) return null;
      p.unshift(Array.prototype.indexOf.call(parent.childNodes, el));
      el = parent;
    }
    return el === root ? p : null;
  }
  function nodeAt(root, p) {
    let n = root;
    for (const i of p) { if (!n || !n.childNodes[i]) return null; n = n.childNodes[i]; }
    return n;
  }

  function boot() {
    const tpl = document.getElementById('dc-root');
    const host = document.getElementById('dc-host');
    const logic = document.querySelector('script[type="text/x-dc"]');
    let Component = class extends DCLogic { renderVals() { return {}; } };
    if (logic) {
      try { Component = new Function('DCLogic', logic.textContent + '\n;return Component;')(DCLogic); }
      catch (e) { console.error('Error en la lógica de la pantalla', e); }
    }
    let props = {};
    try { props = JSON.parse(logic && logic.getAttribute('data-props') || '{}'); } catch (e) { props = {}; }
    const inst = new Component({});
    const render = () => {
      const active = document.activeElement;
      const ap = active && host.contains(active) ? pathOf(active, host) : null;
      const sel = ap && 'selectionStart' in active ? [active.selectionStart, active.selectionEnd] : null;
      let vals = {};
      try { vals = inst.renderVals() || {}; } catch (e) { console.error('Error al calcular la pantalla', e); }
      const frag = tpl.content.cloneNode(true);
      Array.from(frag.childNodes).forEach((n) => processNode(n, vals));
      host.replaceChildren(frag);
      document.dispatchEvent(new CustomEvent('dc:rendered'));
      if (ap) {
        const again = nodeAt(host, ap);
        if (again && again.focus) {
          again.focus();
          if (sel && again.setSelectionRange) { try { again.setSelectionRange(sel[0], sel[1]); } catch (e) { /* sin selección */ } }
        }
      }
    };
    inst.__render = render;
    render();
    if (typeof inst.componentDidMount === 'function') inst.componentDidMount();
    void props;
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
  else boot();
})();
