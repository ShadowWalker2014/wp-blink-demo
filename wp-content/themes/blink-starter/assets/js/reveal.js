document.addEventListener('DOMContentLoaded', () => {
  const io = new IntersectionObserver(entries => {
    entries.forEach(e => { if (e.isIntersecting) { e.target.classList.add('visible'); io.unobserve(e.target); }});
  }, { threshold: 0.08, rootMargin: '0px 0px -40px 0px' });

  document.querySelectorAll('.anim, .anim-s').forEach(el => io.observe(el));

  document.querySelectorAll('.stagger').forEach(group => {
    const gio = new IntersectionObserver(([e]) => {
      if (!e.isIntersecting) return;
      group.querySelectorAll('.anim').forEach(c => c.classList.add('visible'));
      gio.unobserve(group);
    }, { threshold: 0.08 });
    gio.observe(group);
  });

  document.querySelectorAll('[data-count]').forEach(el => {
    const raw = el.dataset.count;
    const cio = new IntersectionObserver(([e]) => {
      if (!e.isIntersecting) return; cio.unobserve(el);
      const num = parseFloat(raw);
      if (isNaN(num)) { el.textContent = raw; return; }
      const prefix = raw.match(/^[<>]/)?.[0] || '';
      const suffix = raw.replace(/^[<>]?\d+\.?\d*/, '');
      const start = performance.now(), dur = 1800;
      (function tick(now) {
        const p = Math.min((now - start) / dur, 1), eased = 1 - Math.pow(1 - p, 3);
        const v = Number.isInteger(num) ? Math.round(num * eased) : (num * eased).toFixed(1);
        el.textContent = prefix + v.toLocaleString() + suffix;
        if (p < 1) requestAnimationFrame(tick);
      })(performance.now());
    }, { threshold: 0.5 });
    cio.observe(el);
  });
});
