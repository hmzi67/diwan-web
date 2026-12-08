// Docs pages: highlight the "On this page" entry for the section in view,
// and close the mobile menu once a link in it is followed.
(() => {
  const toc = document.getElementById('docs-toc');
  if (toc) {
    const links = new Map([...toc.querySelectorAll('a[href^="#"]')].map((a) => [a.hash.slice(1), a]));
    const heads = [...links.keys()].map((id) => document.getElementById(id)).filter(Boolean);
    const setActive = (id) => links.forEach((a, key) => a.toggleAttribute('data-active', key === id));
    // The active section is the last heading above the top ~third of the viewport.
    const update = () => {
      const line = window.innerHeight * 0.3;
      let current = heads[0];
      for (const h of heads) {
        if (h.getBoundingClientRect().top <= line) current = h; else break;
      }
      // Short closing sections can never reach that line: at the bottom, the last one wins.
      if (window.innerHeight + window.scrollY >= document.documentElement.scrollHeight - 2) current = heads[heads.length - 1];
      if (current) setActive(current.id);
    };
    let ticking = false;
    window.addEventListener('scroll', () => {
      if (ticking) return;
      ticking = true;
      requestAnimationFrame(() => { update(); ticking = false; });
    }, { passive: true });
    update();
  }

  document.querySelectorAll('details nav a').forEach((a) => {
    a.addEventListener('click', () => a.closest('details').removeAttribute('open'));
  });
})();
