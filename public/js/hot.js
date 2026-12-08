// Customers waiting (Clukie chats, live visitors, new requests): the red strip on every page stays up to date,
// the tab title shows the number, and a short tone sounds when something new comes in.
(() => {
    const box = document.getElementById('hot');
    if (!box) return;
    const base = document.title.replace(/^\(\d+\)\s*/, '');
    let last = parseInt(box.dataset.total || '0', 10);
    const title = n => { document.title = (n > 0 ? `(${n}) ` : '') + base; };
    const tone = () => {
        try {
            const ctx = new (window.AudioContext || window.webkitAudioContext)();
            [0, 0.18].forEach((t, i) => {
                const o = ctx.createOscillator(), g = ctx.createGain();
                o.frequency.value = i ? 990 : 660; g.gain.value = 0.06;
                o.connect(g); g.connect(ctx.destination); o.start(ctx.currentTime + t); o.stop(ctx.currentTime + t + 0.14);
            });
        } catch (e) {}
    };
    title(last);
    const poll = () => {
        if (document.hidden && Math.random() < 0.5) return; // background tabs ask less often
        fetch(box.dataset.url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then(r => r.ok ? r.json() : null).then(d => {
                if (!d) return;
                box.innerHTML = d.html || '';
                if (d.total > last) tone();
                last = d.total; title(last);
            }).catch(() => {});
    };
    setInterval(poll, 20000);
})();
