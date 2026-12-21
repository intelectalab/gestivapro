<style>
    @page { margin: 28px 30px 44px; }
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 9.5px; color: #1f2937; }
    .head { border-bottom: 3px solid {{ $color }}; padding-bottom: 8px; margin-bottom: 10px; }
    .brand { color: {{ $color }}; font-weight: bold; font-size: 12px; }
    h1 { font-size: 18px; margin: 4px 0 2px; }
    h2 { font-size: 12px; margin: 14px 0 6px; color: {{ $color }}; }
    .sub { color: #6b7280; }
    table { width: 100%; border-collapse: collapse; }
    /* Anchos fijos: una ruta larga se parte en su columna en vez de empujar las demás fuera de la hoja. */
    table.data { table-layout: fixed; margin-bottom: 8px; }
    table.data td, table.data th, .info td { word-wrap: break-word; }
    /* El título y el encabezado no se quedan solos al pie de la hoja. */
    h2, h3, thead tr { page-break-after: avoid; }
    h3 { font-size: 10.5px; margin: 10px 0 4px; }
    .info { table-layout: fixed; }
    .info td { padding: 2px 6px 2px 0; vertical-align: top; }
    .info td:first-child { color: #6b7280; width: 22%; }
    table.data th { background: #f3f4f6; text-align: left; padding: 4px 5px; border-bottom: 1px solid #d1d5db; font-size: 8.5px; }
    table.data td { padding: 3px 5px; border-bottom: 1px solid #eef0f2; vertical-align: top; }
    table.data tr { page-break-inside: avoid; }
    .counts td { text-align: center; padding: 6px; border: 1px solid #e5e7eb; }
    .counts b { font-size: 15px; display: block; }
    .warn { background: #fef3c7; border: 1px solid #f59e0b; padding: 6px 8px; margin: 8px 0; }
    .lv { font-weight: bold; }
    .lv-critica { color: #b42318; } .lv-alta { color: #c2410c; } .lv-media { color: #a16207; } .lv-baja { color: #1d4ed8; }
    .where { font-family: 'DejaVu Sans Mono', monospace; font-size: 8px; word-break: break-all; }
    .foot { position: fixed; bottom: -30px; left: 0; right: 0; color: #9ca3af; font-size: 7.5px; }
</style>
