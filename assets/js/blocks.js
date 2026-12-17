/* Palette Payment: block checkout integration. No build step; uses the globals WooCommerce Blocks provides. */
(function () {
    var registry = window.wc && window.wc.wcBlocksRegistry;
    var settings = window.wc && window.wc.wcSettings;
    if (!registry || !settings) return;
    var el = window.wp.element.createElement;
    var decode = window.wp.htmlEntities.decodeEntities;
    var data = settings.getSetting('palette_c2c_data', {});

    var Content = function () {
        var rows = [];
        if (data.description) rows.push(el('p', { key: 'd' }, decode(data.description)));
        rows.push(el('div', {
            key: 'c',
            style: { background: 'linear-gradient(135deg,#1e293b,#334155)', color: '#fff', padding: '16px', borderRadius: '14px', direction: 'rtl' }
        }, [
            el('div', { key: 'm', style: { display: 'flex', justifyContent: 'space-between', fontSize: '12px', color: '#cbd5e1', marginBottom: '8px' } }, [
                el('span', { key: 'b' }, data.bank ? 'بانک ' + data.bank : ''),
                el('span', { key: 'h' }, data.holder ? 'به نام ' + data.holder : '')
            ]),
            el('div', { key: 'n', dir: 'ltr', style: { fontFamily: 'monospace', fontSize: '19px', letterSpacing: '3px', textAlign: 'center' } }, data.card),
            data.sheba ? el('div', { key: 's', dir: 'ltr', style: { fontFamily: 'monospace', fontSize: '12px', color: '#94a3b8', textAlign: 'center', marginTop: '6px' } }, 'IR' + data.sheba) : null
        ]));
        rows.push(el('p', { key: 'n2', style: { fontSize: '12px', opacity: 0.75 } }, 'پس از ثبت سفارش، در صفحهٔ بعد فیش یا کد پیگیری واریز را ثبت کنید.'));
        return el('div', null, rows);
    };

    var label = decode(data.title || 'کارت به کارت');
    registry.registerPaymentMethod({
        name: 'palette_c2c',
        label: el('span', null, label),
        ariaLabel: label,
        content: el(Content, null),
        edit: el(Content, null),
        canMakePayment: function () { return true; },
        supports: { features: data.supports || ['products'] }
    });
})();
