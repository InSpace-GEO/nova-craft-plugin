(() => {
  for (const panel of document.querySelectorAll('[data-nova-preview]')) {
    const entry = panel.querySelector('[name="entryId"], [name="entry"]');
    const field = panel.querySelector('[name="field"]');
    const frame = panel.querySelector('iframe');
    const status = panel.querySelector('[role="status"]');
    let previous;
    function highlight() {
      previous?.style.removeProperty('outline');
      previous = null;
      const page = frame.contentDocument;
      const region = page?.querySelector('main');
      const matches = Array.from(region?.querySelectorAll('[data-nova-field]') ?? [])
        .filter(node => node.dataset.novaField === field.value);
      if (matches.length !== 1) {
        status.textContent = 'This field has no unique marker in the page template. Select it from the field list.';
        return;
      }
      previous = matches[0];
      previous.style.outline = '3px solid #157347';
      previous.scrollIntoView({ block: 'nearest' });
      status.textContent = 'Highlighted ' + field.selectedOptions[0].textContent.trim() + '.';
    }
    function load() {
      const url = entry.selectedOptions[0]?.dataset.url;
      if (!url || new URL(url, location.href).origin !== location.origin) {
        frame.removeAttribute('src');
        status.textContent = 'This entry has no same-origin preview URL.';
        return;
      }
      status.textContent = 'Loading example page…';
      frame.src = url;
    }
    frame.addEventListener('load', highlight);
    entry.addEventListener('change', load);
    field.addEventListener('change', highlight);
    load();
  }
})();
