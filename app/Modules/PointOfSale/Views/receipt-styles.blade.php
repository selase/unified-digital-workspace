<style>
    body { margin: 0; font-family: ui-monospace, Menlo, Consolas, monospace; font-size: 12px; color: #000; background: #fff; }
    .receipt { width: {{ $receipt['width'] === 58 ? '48mm' : '72mm' }}; margin: 0 auto; padding: 4mm 0; }
    .center { text-align: center; } .strong { font-weight: 700; } .big { font-size: 14px; } .small { font-size: 11px; } .gap { margin-top: 4px; }
    .row { display: flex; justify-content: space-between; gap: 8px; }
    .rule { border-top: 1px dashed #000; margin: 6px 0; }
    .actions { text-align: center; margin: 12px 0; font-family: system-ui, sans-serif; }
    @page { size: {{ $receipt['width'] }}mm auto; margin: 0; }
    @media print { .actions { display: none; } }
</style>
