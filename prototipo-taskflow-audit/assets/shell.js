/* Prototipo · menú lateral común y comportamiento de botones, pestañas, ventanas y filtros. */
(function () {
  'use strict';
  const ICON = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#0A3A73" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="4" width="16" height="16" rx="3"></rect><path d="M9 9h6M9 13h4"></path></svg>';
  const GLOBAL = [
    ['sec', 'MENÚ'],
    ['Dashboard', 'Dashboard-Roles.html'], ['Mi trabajo', 'Mi-Trabajo.html'], ['Proyectos', 'Proyectos.html'],
    ['Hoja de ruta', 'Hoja-de-Ruta.html'], ['Objetivos', 'Objetivos.html'], ['Portafolios', 'Portafolios.html'],
    ['Ciclo de vida', 'Ciclo-de-Vida.html'], ['Equipos', 'Equipos.html'], ['Carga de trabajo', 'Carga-de-Trabajo.html'],
    ['Reportes', 'Reportes.html'], ['Tiempo', 'Tiempo.html'], ['Filtros', 'Filtros.html'], ['Notificaciones', 'Notificaciones.html'],
    ['Entregas', 'Semaforo-Entregas.html', 1], ['Auditorías', 'Auditorias-Lista.html', 1],
    ['sec', 'RECIENTES'], ['Mi dashboard', 'Mi-Dashboard.html'], ['Cursos Virtuales - SAAS', 'Proyecto-Resumen.html'],
    ['div'],
    ['Configuración', 'Config-General.html'], ['Plan y pagos', 'Plan-y-Pagos.html', 1], ['Plataforma', 'Plataforma-Organizaciones.html'],
    ['Ayuda', 'Centro-Ayuda.html'], ['Papelera', 'Papelera.html'], ['Salir', 'Login.html']
  ];
  const PROJECT = [
    ['back', '← Todos los proyectos', 'Proyectos.html'],
    ['sec', 'PROYECTO'],
    ['Resumen', 'Proyecto-Resumen.html'], ['Backlog y sprints', 'Proyecto-Backlog.html'], ['Tablero', 'Proyecto-Tablero.html'],
    ['Lista', 'Proyecto-Lista.html'], ['Tabla', 'Proyecto-Tabla.html'], ['Gantt', 'Proyecto-Gantt.html'], ['Calendario', 'Proyecto-Calendario.html'],
    ['Dependencias', 'Proyecto-Dependencias.html'], ['Carga de trabajo', 'Proyecto-Carga.html'], ['Informes', 'Proyecto-Informes.html'],
    ['Versiones', 'Proyecto-Versiones.html'], ['Ciclo de vida', 'Proyecto-Ciclo.html'], ['Código (GitHub)', 'Proyecto-Codigo.html'],
    ['Seguridad', 'Seguridad-Resumen.html', 1], ['Entrega', 'Entrega-Proyecto.html', 1], ['Modelo de amenazas', 'Modelo-Amenazas.html', 1],
    ['Documentación', 'Proyecto-Documentacion.html'], ['Archivos', 'Proyecto-Archivos.html'], ['Riesgos', 'Proyecto-Riesgos.html'],
    ['Formularios', 'Proyecto-Formularios.html'], ['Equipo', 'Proyecto-Equipo.html'], ['Actividad', 'Proyecto-Actividad.html'],
    ['Importar', 'Proyecto-Importar.html'], ['Configuración', 'Proyecto-Config.html'],
    ['div'],
    ['Dashboard', 'Dashboard-Roles.html'], ['Entregas', 'Semaforo-Entregas.html', 1], ['Auditorías', 'Auditorias-Lista.html', 1],
    ['Configuración general', 'Config-General.html'], ['Plataforma', 'Plataforma-Organizaciones.html'], ['Ayuda', 'Centro-Ayuda.html']
  ];
  // Pestañas comunes: las del sistema actual y las nuevas (marcadas), iguales en todas las pantallas del grupo
  const TABSETS = {
    config: [['General', 'Config-General.html'], ['Organización y apariencia', 'Config-Organizacion.html'], ['Usuarios', 'Config-Usuarios.html'],
      ['Roles y permisos', 'Config-Roles.html'], ['Tipos de incidencia', 'Config-Tipos.html'], ['Correo (SMTP)', 'Config-Correo.html'],
      ['Plantillas de correo', 'Config-Plantillas-Correo.html'], ['Recordatorios', 'Config-Recordatorios.html'], ['Seguridad de acceso', 'Config-Acceso.html'],
      ['Copias de seguridad', 'Plataforma-Copias.html'], ['Auditoría', 'Config-Bitacora.html'],
      ['Seguridad y entrega', 'Config-Seguridad.html', 1], ['Estándar mínimo', 'Entrega-Proyecto.html', 1], ['Licencias', 'Componentes-SBOM.html', 1],
      ['Integraciones externas', 'Config-Integraciones.html', 1], ['Asistente con IA', 'Asistente-IA.html', 1], ['Normas', 'Auditoria-Alcance.html', 1]],
    platform: [['Organizaciones', 'Plataforma-Organizaciones.html'], ['Usuarios', 'Plataforma-Usuarios.html'], ['Actividad', 'Plataforma-Actividad.html'],
      ['Incidentes', 'Plataforma-Incidentes.html'], ['Auditoría global', 'Plataforma-Auditoria.html'],
      ['Runners', 'Plataforma-Runners.html', 1], ['Negocio y planes', 'Negocio-Plataforma.html', 1]]
  };
  const HERE = (location.pathname.split('/').pop() || 'index.html');
  function unifyTabs() {
    document.querySelectorAll('nav').forEach((nav) => {
      if (nav.dataset.unified) return;
      const links = Array.from(nav.querySelectorAll(':scope > a.tb'));
      if (links.length < 3) return;
      const hrefs = links.map((a) => a.getAttribute('href'));
      const kind = hrefs.indexOf('Config-General.html') !== -1 ? 'config' : (hrefs.indexOf('Plataforma-Organizaciones.html') !== -1 ? 'platform' : '');
      if (!kind) return;
      const onA = links.find((a) => a.classList.contains('on'));
      const cur = TABSETS[kind].some((t) => t[1] === HERE) ? HERE : (onA ? onA.getAttribute('href') : '');
      nav.innerHTML = TABSETS[kind].map((t) => '<a class="tb' + (t[1] === cur ? ' on' : '') + '" href="' + t[1] + '">' + esc(t[0]) + (t[2] ? ' <span class="tf-new">NUEVO</span>' : '') + '</a>').join('');
      nav.dataset.unified = '1';
    });
  }
  const esc = (s) => String(s).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));

  function renderSide(aside) {
    if (aside.dataset.done) return;
    const kind = aside.dataset.shell, active = aside.dataset.active || '';
    const items = kind === 'project' ? PROJECT : GLOBAL;
    let h = '<a class="tf-brand" href="Dashboard-Roles.html"><i>' + ICON + '</i><b>Proyectos</b></a>';
    if (kind === 'project') {
      h += '<a class="tf-ctx" href="Proyecto-Resumen.html"><span class="av">PP</span><span><b style="font-size:14px">Portal de Pagos PCL</b><small>Proyecto Scrum · versión 2.4</small></span></a>';
    } else {
      h += '<a class="tf-ctx" href="Mi-Cuenta.html"><span class="av">M</span><span><b style="font-size:14px">Maximo</b><small>Superadministrador</small></span></a>';
    }
    for (const it of items) {
      if (it[0] === 'sec') { h += '<div class="tf-sec">' + it[1] + '</div>'; continue; }
      if (it[0] === 'div') { h += '<div class="tf-div"></div>'; continue; }
      if (it[0] === 'back') { h += '<a class="nv" href="' + it[2] + '">' + esc(it[1]) + '</a>'; continue; }
      const on = it[0] === active ? ' on' : '';
      h += '<a class="nv' + on + '" href="' + it[1] + '"><span>' + esc(it[0]) + '</span>' + (it[2] ? '<span class="tf-new">NUEVO</span>' : '') + '</a>';
    }
    h += '<a class="nv tf-back" href="index.html" style="margin-top:12px">← Índice del prototipo</a>';
    aside.className = 'tf-side';
    aside.innerHTML = h;
    aside.dataset.done = '1';
  }

  let toastTimer = null;
  function toast(msg) {
    let t = document.getElementById('tf-toast');
    if (!t) { t = document.createElement('div'); t.id = 'tf-toast'; t.setAttribute('role', 'status'); document.body.appendChild(t); }
    t.textContent = msg;
    t.classList.add('show');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => t.classList.remove('show'), 2600);
  }
  window.tfToast = toast;

  function label(el) {
    return (el.getAttribute('aria-label') || el.textContent || '').replace(/\s+/g, ' ').trim().slice(0, 60);
  }

  function init() {
    document.querySelectorAll('aside[data-shell]').forEach(renderSide);
    unifyTabs();
  }

  document.addEventListener('dc:rendered', init);
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();

  // Pestañas internas
  document.addEventListener('click', (e) => {
    const tab = e.target.closest('[data-tab]');
    if (tab) {
      const group = tab.closest('[data-tabs]');
      const g = group ? group.dataset.tabs : '';
      if (group) group.querySelectorAll('[data-tab]').forEach((b) => b.classList.toggle('on', b === tab));
      document.querySelectorAll('[data-panel][data-group="' + g + '"]').forEach((p) => p.classList.toggle('hidden', p.dataset.panel !== tab.dataset.tab));
      e.preventDefault();
      return;
    }
    const tg = e.target.closest('[data-toggle]');
    if (tg) { document.querySelectorAll(tg.dataset.toggle).forEach((x) => x.classList.toggle('hidden')); e.preventDefault(); return; }
    const md = e.target.closest('[data-modal]');
    if (md) { const m = document.getElementById(md.dataset.modal); if (m) m.classList.remove('hidden'); e.preventDefault(); return; }
    const cl = e.target.closest('[data-close]');
    if (cl) {
      const m = cl.closest('.tf-modal'); if (m) m.classList.add('hidden');
      if (cl.dataset.close) toast(cl.dataset.close);
      e.preventDefault(); return;
    }
    const sv = e.target.closest('[data-say]');
    if (sv) { toast(sv.dataset.say); if (sv.tagName === 'A' && (sv.getAttribute('href') || '#') === '#') e.preventDefault(); return; }
    // Botones y enlaces sin función propia: avisan que es una acción de ejemplo
    const el = e.target.closest('button, a');
    if (!el || el.dataset.bound) return;
    if (el.tagName === 'A') {
      const href = el.getAttribute('href');
      if (href && href !== '#') return;
      e.preventDefault();
      toast('Ejemplo: «' + label(el) + '». En el sistema real abre esta opción.');
      return;
    }
    if (el.disabled || el.type === 'submit') return;
    toast('Ejemplo: «' + label(el) + '». En el sistema real se ejecuta; en el prototipo no se guarda nada.');
  });

  // Marcar como hecho
  document.addEventListener('change', (e) => {
    const c = e.target.closest('[data-strike]');
    if (c) { const row = c.closest('tr, .item, .kb-card'); if (row) row.classList.toggle('done', c.checked); }
  });

  // Filtro de texto en tablas o listas
  document.addEventListener('input', (e) => {
    const f = e.target.closest('[data-filter]');
    if (!f) return;
    const q = f.value.trim().toLowerCase();
    document.querySelectorAll(f.dataset.filter).forEach((r) => { r.classList.toggle('hidden', q !== '' && r.textContent.toLowerCase().indexOf(q) === -1); });
  });

  // Formularios de ejemplo
  document.addEventListener('submit', (e) => {
    const f = e.target.closest('form');
    if (!f) return;
    e.preventDefault();
    if (f.dataset.next) { location.href = f.dataset.next; return; }
    toast(f.dataset.say || 'Guardado de ejemplo: en el prototipo no se guarda nada.');
  });

  // Tablero: arrastrar tarjetas entre columnas
  let dragged = null;
  document.addEventListener('dragstart', (e) => { const c = e.target.closest('.kb-card'); if (c) { dragged = c; e.dataTransfer.effectAllowed = 'move'; } });
  document.addEventListener('dragover', (e) => { const col = e.target.closest('.kb-col'); if (col && dragged) { e.preventDefault(); col.classList.add('over'); } });
  document.addEventListener('dragleave', (e) => { const col = e.target.closest('.kb-col'); if (col) col.classList.remove('over'); });
  document.addEventListener('drop', (e) => {
    const col = e.target.closest('.kb-col');
    if (!col || !dragged) return;
    e.preventDefault(); col.classList.remove('over'); col.appendChild(dragged);
    document.querySelectorAll('.kb-col').forEach((c) => { const n = c.querySelector('[data-count]'); if (n) n.textContent = c.querySelectorAll('.kb-card').length; });
    toast('Tarjeta movida a «' + (col.dataset.name || '') + '».');
    dragged = null;
  });
})();
