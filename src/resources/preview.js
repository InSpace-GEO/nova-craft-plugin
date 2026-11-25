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
  const shell = form.closest('[data-nova-wizard]');
  const entry = form.querySelector('select');
  const field = form.elements.field;
  const type = shell.querySelector('[data-type]');
  const purpose = form.elements.purpose;
  const instructions = form.elements.instructions;
  const label = form.elements.customPurpose;
  const save = form.querySelector('[data-save-layout]');
  const reload = form.querySelector('[data-reload-rule]');
  const status = form.querySelector('[data-rule-status]');
  const seo = form.querySelector('[data-seo-fields]');
  const edits = new Map();
  const scope = () => JSON.stringify([type.value, entry.value]);
  let model;
  let active;
  let ticket = 0;


  function seoSource(handle) {
    const key = handle.replace(/_/g, '').toLowerCase();
    if (['seotitle', 'metatitle'].includes(key)) return 'title';
    if (['seodescription', 'metadescription'].includes(key)) return 'meta_description';
    return null;
  }
  function rule(handle) {
    return model.changes[handle] ?? model.fields[handle] ?? {purpose:'unmapped', instructions:''};
  }
  function dirty(handle, value) {
    model.changes[handle] = value;
    status.textContent = 'Unsaved layout changes.';
  }
  function renderField() {
    if (!model) return;
    const handle = field.value;
    const current = rule(handle);
    const options = {...model.purposes[handle]};
    if (!(current.purpose in options)) options[current.purpose] = 'Existing mapping: ' + current.purpose;
    purpose.replaceChildren(...Object.entries(options).map(([value, text]) => new Option(text, value)));
    purpose.value = current.purpose;
    instructions.value = current.instructions || '';
    label.value = current.label || '';
    label.closest('label').hidden = current.purpose !== 'custom';
    form.querySelector('[data-guidance]').hidden = current.purpose === 'unmapped';
    if (current.purpose === 'custom') form.querySelector('[data-guidance]').open = true;
  }
  function renderSeo() {
    seo.replaceChildren();
    for (const dest of field.options) {
      const source = seoSource(dest.value);
      if (!source) continue;
      const handle = dest.value;
      const row = document.createElement('div');
      const title = document.createElement('label');
      const enabled = document.createElement('input');
      enabled.type = 'checkbox';
      enabled.checked = rule(handle).purpose === source;
      title.append(enabled, document.createTextNode(' ' + dest.textContent.trim() + ' ← NOVA ' + (source === 'title' ? 'title' : 'meta_description')));
      const guidance = document.createElement('label');
      guidance.textContent = 'Optional instructions';
      const text = document.createElement('textarea');
      text.maxLength = 1000;
      text.value = rule(handle).instructions || '';
      guidance.append(text);
      guidance.hidden = !enabled.checked;
      const update = () => {
        guidance.hidden = !enabled.checked;
        dirty(handle, {purpose:enabled.checked ? source : 'unmapped', instructions:text.value});
        if (field.value === handle) renderField();
      };
      enabled.onchange = update;
      text.oninput = update;
      row.append(title, guidance);
      seo.append(row);
    }
    if (!seo.children.length) seo.textContent = 'This design exposes no supported SEO title or meta description fields.';
  }
  function edit() {
    if (!model) return;
    const value = {purpose:purpose.value, instructions:instructions.value};
    if (value.purpose === 'custom') value.label = label.value;
    dirty(field.value, value);
    renderField();
    if (seoSource(field.value)) renderSeo();
  }
  async function load(operation = 'read') {
    if (!entry.value || shell.dataset.step !== '3') return;
    const identity = scope();
    if (operation === 'read' && edits.has(identity)) {
      ticket++;
      active = identity;
      model = edits.get(identity);
      renderField();
      renderSeo();
      save.disabled = Boolean(model.conflict || model.busy);
      form.querySelector('[data-rule-inputs]').disabled = save.disabled;
      reload.hidden = !model.conflict;
      status.textContent = model.conflict ? 'A newer layout revision exists. Reload before saving.' :
        Object.keys(model.changes).length ? 'Unsaved layout changes.' : model.revision ? 'Saved layout · Revision ' + model.revision : 'New layout.';
      return;
    }
    const seq = ++ticket;
    active = identity;
    const previous = edits.get(identity);
    const data = new FormData(form);
    data.delete('value');
    data.set('operation', operation);
    data.set('contentType', type.value);
    if (operation === 'saveLayout') {
      for (const change of Object.values(previous.changes)) {
        if (change.purpose === 'custom' && (!change.label?.trim() || !change.instructions?.trim())) {
          status.textContent = 'Enter a name and guidance for each custom purpose.';
          return;
        }
      }
      data.set('revision', String(previous.revision));
      data.set('changes', JSON.stringify(previous.changes));
    }
    if (form.dataset.ruleAction) data.set('action', form.dataset.ruleAction);
    const saving = operation === 'saveLayout';
    if (saving) previous.busy = true;
    save.disabled = true;
    form.querySelector('[data-rule-inputs]').disabled = true;
    reload.hidden = true;
    status.textContent = saving ? 'Saving layout…' : 'Loading layout…';
    try {
      const response = await fetch(form.dataset.ruleUrl, {method:'POST', body:data, credentials:'same-origin',
        headers:{Accept:'application/json','X-Requested-With':'XMLHttpRequest'}});
      if (!response.ok) throw new Error();
      const result = await response.json();
      if (result.conflict) {
        previous.conflict = true;
        if (active === identity) {
          status.textContent = 'Another editor saved a newer revision. Reload the layout before saving.';
          reload.hidden = false;
        }
        return;
      }
      if (!Number.isInteger(result.revision) || !result.purposes || !result.fields) throw new Error();
      const next = {revision:result.revision, purposes:result.purposes, fields:result.fields, changes:Object.create(null)};
      if (!result.revision) {
        for (const handle of Object.keys(result.purposes)) {
          const source = seoSource(handle);
          if (source) next.changes[handle] = {purpose:source, instructions:''};
        }
      }
      if (seq !== ticket && operation === 'read') return;
      edits.set(identity, next);
      if (active !== identity) return;
      model = next;
      renderField();
      renderSeo();
      save.disabled = false;
      status.textContent = result.revision ? 'Saved layout · Revision ' + result.revision : 'New layout.';
    } catch {
      if (seq === ticket) {
        status.textContent = 'Could not load or save the layout. Retry or check your access.';
        reload.hidden = false;
      }
    } finally {
      if (saving) previous.busy = false;
      if (active === identity && (seq === ticket || saving)) {
        form.querySelector('[data-rule-inputs]').disabled = !model || model.conflict;
      }
    }
  }
  purpose.onchange = edit;
  label.oninput = instructions.oninput = edit;
  field.addEventListener('change', renderField);
  entry.addEventListener('change', () => { model = null; load(); });
  form.addEventListener('nova-rules-open', () => load());
  save.onclick = () => load('saveLayout');
  reload.onclick = () => {
    if (model?.conflict && !confirm('Discard unsaved changes and reload the saved layout?')) return;
    edits.delete(scope()); model = null; load();
  };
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
