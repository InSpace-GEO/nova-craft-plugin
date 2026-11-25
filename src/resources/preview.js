(() => {
function setupWizard(shell) {
  const destination = shell.querySelector('[data-destination]');
  const nav = shell.querySelector('.nova-steps');
  const steps = [...nav.querySelectorAll('button')];
  const editors = [...shell.querySelectorAll('.nova-editor')];
  const choices = destination.querySelector('.nova-choices');
  choices.replaceChildren();
  let active = editors.find(editor => editor.querySelector('form'));
  if (!active) return;
  let furthest = 1;
  function render(step) {
    shell.dataset.step = step;
    nav.hidden = false;
    destination.hidden = step !== 1;
    furthest = Math.max(furthest, step);
    steps.forEach((button, i) => {
      button.disabled = i + 1 > furthest;
      if (i + 1 === step) button.setAttribute('aria-current','step');
      else button.removeAttribute('aria-current');
    });
    editors.forEach(editor => { editor.hidden = editor !== active || step === 1; });
    if (step > 1) {
      if (step === 3) active.querySelector('form').dispatchEvent(new Event('nova-rules-open'));
      active.querySelector('.nova-head h2').textContent = step === 2 ? 'Choose a design' : 'Content rules';
    }
  }
  for (const editor of editors) {
    const form = editor.querySelector('form');
    const name = editor.dataset.destinationName || editor.querySelector('h2').textContent.trim();
    editor.dataset.destinationName = name;
    const choice = document.createElement('button');
    choice.type = 'button';
    choice.className = 'nova-choice';
    const title = document.createElement('strong');
    title.textContent = name;
    const description = document.createElement('span');
    description.textContent = form ? 'Static template · Choose an example →' : editor.querySelector('.nova-controls')?.textContent;
    choice.append(title, description);
    choice.disabled = !form;
    choice.addEventListener('click', () => {
      if (active !== editor) furthest = 1;
      active = editor;
      render(2);
      editor.querySelector('select')?.focus();
    });
    choices.append(choice);
    if (!form) continue;
    const controls = form.querySelector('.nova-controls');
    if (!controls.querySelector('[data-next]')) {
      const next = document.createElement('button');
      next.type = 'button';
      next.className = 'nova-save';
      next.dataset.next = '';
      next.textContent = 'Continue to content rules';
      controls.append(next);
    }
    const next = controls.querySelector('[data-next]');
    next.onclick = () => { render(3); form.elements.field.focus(); };
    next.disabled = !form.querySelector('select')?.options.length;
  }
  steps.forEach(button => button.onclick = () => render(Number(button.dataset.step)));
  render(1);
}

function setupRules(form) {
  const save = form.querySelector('[data-save-rule]');
  const reload = form.querySelector('[data-reload-rule]');
  const status = form.querySelector('[data-rule-status]');
  const purpose = form.elements.purpose;
  const instructions = form.elements.instructions;
  const entry = form.querySelector('select');
  const shell = form.closest('[data-nova-wizard]');
  const contentType = shell.querySelector('[data-type]');
  const pending = new Map();
  const binding = () => JSON.stringify([contentType.value,entry.value,form.elements.field.value]);
  let revision = null;
  let sequence = 0;
  function remember() {
    pending.set(binding(), {purpose:purpose.value,instructions:instructions.value,revision});
    status.textContent = 'Unsaved content rule.';
  }
  async function request(operation) {
    const key = binding();
    const ticket = ++sequence;
    save.disabled = true;
    reload.hidden = true;
    const data = new FormData(form);
    data.delete('value');
    data.set('operation', operation);
    data.set('contentType', contentType.value);
    data.set('revision', String(revision));
    if (form.dataset.ruleAction) data.set('action', form.dataset.ruleAction);
    status.textContent = operation === 'save' ? 'Saving…' : 'Loading content rule…';
    purpose.disabled = instructions.disabled = true;
    try {
      const reply = await fetch(form.dataset.ruleUrl, {method:'POST', body:data,
        credentials:'same-origin', headers:{Accept:'application/json','X-Requested-With':'XMLHttpRequest'}});
      if (!reply.ok) throw new Error();
      const result = await reply.json();
      if (ticket !== sequence || key !== binding()) return;
      const draft = pending.get(key);
      if (result.conflict || (draft && operation === 'read' && draft.revision !== result.revision)) {
        status.textContent = 'Another editor saved a new revision. Reload it before saving your changes.';
        reload.hidden = false;
        return;
      }
      if (!Number.isInteger(result.revision)) throw new Error();
      revision = result.revision;
      const saved = form.querySelector('[data-saved-fields]');
      const links = saved.querySelector('div');
      links.replaceChildren();
      for (const option of form.elements.field.options) {
        if (!result.mappedFields?.includes(option.value)) continue;
        const link = document.createElement('button');
        link.type = 'button';
        link.className = 'nova-button-text';
        link.textContent = option.textContent;
        link.onclick = () => {
          form.elements.field.value = option.value;
          form.elements.field.dispatchEvent(new Event('change'));
        };
        links.append(link);
      }
      saved.hidden = !links.childElementCount;
      if (operation === 'save') pending.delete(key);
      const rule = pending.get(key) || result.rule;
      purpose.value = rule?.purpose || 'content';
      instructions.value = rule?.instructions || '';
      status.textContent = pending.has(key) ? 'Unsaved content rule.' : result.rule
        ? 'Saved on this site · Revision ' + revision : 'No saved rule for this field.';
      save.disabled = false;
    } catch {
      if (ticket !== sequence) return;
      status.textContent = 'Could not load or save this site’s content rule. Check your access and retry.';
      reload.hidden = false;
    } finally {
      if (ticket === sequence) purpose.disabled = instructions.disabled = false;
    }
  }
  function read() {
    if (shell.dataset.step === '3' && entry.value) request('read');
  }
  form.addEventListener('nova-rules-open', read);
  entry.addEventListener('change', read);
  form.elements.field.addEventListener('change', read);
  purpose.addEventListener('change', remember);
  instructions.addEventListener('input', remember);
  save.addEventListener('click', () => request('save'));
  reload.addEventListener('click', () => { pending.delete(binding()); read(); });
}

function setup(form) {
  setupRules(form);
  const entry = form.querySelector('[name="entryId"], [name="entry"], [name="page_id"]');
  const field = form.elements.field;
  const copy = form.elements.value;
  const frame = form.querySelector('iframe');
  const status = form.querySelector('.nova-status');
  const submit = form.querySelector('[type="submit"]');
  const versions = form.querySelectorAll('[data-version]');
  const edits = new Map();
  const key = () => entry.value + ':' + field.value;
  let proposed = true;
  let restore = () => {};
  let target = null;
  let loading = false;

  function paint() {
    restore();
    restore = () => {};
    if (!target) return;
    const nodes = Array.from(target.childNodes);
    const outline = target.style.outline;
    target.style.outline = '3px solid #8511d9';
    if (proposed && copy.value) target.textContent = copy.value;
    restore = () => {
      if (proposed || nodes.some(node => node.parentNode !== target)) target.replaceChildren(...nodes);
      target.style.outline = outline;
    };
    status.textContent = proposed && copy.value
      ? 'Showing your proposed copy in the selected field.'
      : 'Showing the current page with the selected field outlined.';
  }

  function selectTarget() {
    restore();
    restore = () => {};
    target = null;
    if (loading) return;
    const region = frame.contentDocument?.querySelector('main');
    const matches = Array.from(region?.querySelectorAll('[data-nova-field]') ?? [])
      .filter(node => node.dataset.novaField === field.value);
    if (region && !region.dataset.novaBound) {
      region.dataset.novaBound = 'true';
      region.addEventListener('click', event => {
        event.preventDefault();
        const marker = event.target.closest('[data-nova-field]');
        if (!marker) return;
        const handle = marker.dataset.novaField;
        if (![...field.options].some(option => option.value === handle)) return;
        field.value = handle;
        field.dispatchEvent(new Event('change'));
      });
    }
    if (matches?.length === 1) {
      target = matches[0];
      paint();
      const offset = target.getBoundingClientRect().top;
      if (offset < 0 || offset > frame.clientHeight - 40) frame.contentWindow.scrollBy(0, offset - 32);
    } else {
      status.textContent = region
        ? 'This field has no unique visible target on the page. You can still review the entered text in the CMS copy.'
        : 'The page preview is unavailable.';
    }
  }

  function load() {
    restore();
    restore = () => {};
    target = null;
    copy.value = edits.get(key()) ?? '';
    const selected = entry.selectedOptions[0];
    const existing = form.querySelector('[data-existing]');
    if (existing) {
      existing.hidden = !selected?.dataset.workingCopy;
      if (!existing.hidden) existing.querySelector('a').href = selected.dataset.workingCopy;
    }
    submit.disabled = !selected || !field.value || Boolean(selected.dataset.workingCopy);
    const url = selected?.dataset.url;
    if (!url || new URL(url, location.href).origin !== location.origin) {
      frame.removeAttribute('src');
      frame.hidden = true;
      status.textContent = 'This entry has no same-origin preview URL.';
      return;
    }
    frame.hidden = false;
    status.textContent = 'Loading the selected page…';
    loading = true;
    frame.src = url;
  }

  versions.forEach(button => button.addEventListener('click', () => {
    proposed = button.dataset.version === 'proposed';
    versions.forEach(tab => tab.setAttribute('aria-pressed', String(tab === button)));
    paint();
  }));
  copy.addEventListener('input', () => {
    edits.set(key(), copy.value);
    paint();
  });
  entry.addEventListener('change', load);
  field.addEventListener('change', () => {
    copy.value = edits.get(key()) ?? '';
    selectTarget();
  });
  frame.addEventListener('load', () => { if (!frame.hidden) { loading = false; selectTarget(); } });
  load();
}
  const shells = new WeakSet();
  function initialize() {
    for (const shell of document.querySelectorAll('[data-nova-wizard]')) {
      if (shells.has(shell)) continue;
      shells.add(shell);
      shell.querySelectorAll('[data-nova-preview]').forEach(setup);
      setupWizard(shell);
    }
  }
  initialize();
  new MutationObserver(initialize).observe(document.body, {childList:true, subtree:true});
})();
